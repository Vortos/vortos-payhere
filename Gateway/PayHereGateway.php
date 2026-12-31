<?php

declare(strict_types=1);

namespace Vortos\PayHere\Gateway;

use Vortos\PayHere\Api\PayHereApiClient;
use Vortos\PayHere\Checkout\PayHereAmountFormatter;
use Vortos\PayHere\Checkout\PayHereCheckoutBuilder;
use Vortos\PayHere\Enum\PayHerePaymentStatus;
use Vortos\PayHere\Enum\PayHereStatusCode;
use Vortos\PayHere\Exception\MissingPayerDetailsException;
use Vortos\PayHere\Exception\PayHereApiException;
use Vortos\PayHere\Exception\PayHereException;
use Vortos\PayHere\Exception\PayHereUnavailableException;
use Vortos\PayHere\Merchant\PayHereMerchant;
use Vortos\PayHere\Merchant\PayHereMerchantDirectoryInterface;
use Vortos\Payments\Contract\GatewayInterface;
use Vortos\Payments\Enum\CheckoutMode;
use Vortos\Payments\Enum\PaymentEnvironment;
use Vortos\Payments\Enum\TransactionStatus;
use Vortos\Payments\Exception\ChargeRejectedException;
use Vortos\Payments\Exception\CurrencyNotSupportedException;
use Vortos\Payments\Exception\GatewayUnavailableException;
use Vortos\Payments\Exception\RefundNotSupportedException;
use Vortos\Payments\Exception\TransactionNotFoundException;
use Vortos\Payments\ValueObject\ChargeRequest;
use Vortos\Payments\ValueObject\ChargeResult;
use Vortos\Payments\ValueObject\GatewayTransaction;
use Vortos\Payments\ValueObject\Money;
use Vortos\Payments\ValueObject\PayoutTotals;
use Vortos\Payments\ValueObject\ProcessorFee;
use Vortos\Payments\ValueObject\RailCapabilities;
use Vortos\Payments\ValueObject\RefundRequest;
use Vortos\Payments\ValueObject\RefundResult;

/**
 * PayHere as one interchangeable payment rail.
 *
 * ── Why this rail exists ──────────────────────────────────────────────────
 * It bills LKR natively. That single fact is the whole point: an organiser
 * pricing in LKR is charged in LKR, no quote is taken, no spread is applied,
 * and the organisation is credited exactly the fee it published. On a rail that
 * cannot bill LKR the same registration converts to USD and lands short by the
 * spread, which no amount of tuning fixes.
 *
 * ── What PayHere is, and is not ───────────────────────────────────────────
 * A gateway, not a merchant of record. The money is collected in our name, so
 * the tax registration, the filing and the chargeback liability are ours, and
 * {@see RailCapabilities} says so explicitly rather than leaving it to be
 * discovered. It also does not report a per-transaction fee, which is why
 * reconciliation on this rail must record "could not check" rather than a zero.
 *
 * ── Several merchant accounts ─────────────────────────────────────────────
 * A charge is opened on the account its request names (`ChargeRequest::$account`,
 * a PayHere merchant id), or on the platform's own when it names none, and the
 * result names the account it was opened on. A refund goes to the account its
 * request names in the same way. An account the directory does not hold is
 * refused rather than replaced with the default: money meant for one account
 * must never be collected into another.
 *
 * ── No outbound call at checkout ──────────────────────────────────────────
 * PayHere's hosted checkout is a signed form the payer's own browser posts, so
 * `createCharge()` builds and signs — it never leaves the process. This rail
 * therefore cannot time out while opening a checkout, and equally knows nothing
 * about the payment until the notification arrives.
 */
final class PayHereGateway implements GatewayInterface
{
    public const ID = 'payhere';

    /**
     * What PayHere can bill.
     *
     * LKR first because it is the reason this rail is here. The others are
     * PayHere's published support and are listed so that routing by currency
     * has the truth to work from — not so that traffic is steered onto them.
     */
    private const SUPPORTED_CURRENCIES = ['LKR', 'USD', 'GBP', 'EUR', 'AUD'];

    public function __construct(
        private readonly PayHereCheckoutBuilder            $checkout,
        private readonly PayHereApiClient                  $api,
        private readonly PayHereMerchantDirectoryInterface $merchants,
    ) {}

    public function id(): string
    {
        return self::ID;
    }

    public function capabilities(): RailCapabilities
    {
        return new RailCapabilities(
            // A gateway: PayHere moves the money, we are the seller. Everything
            // in the next three flags follows from that, and each of them is a
            // liability that is ours rather than the rail's.
            isMerchantOfRecord:         false,
            remitsTax:                  false,
            handlesChargebacks:         false,
            // PayHere nets its cut at settlement and publishes nothing per
            // transaction. Reconciliation must say so rather than book a zero.
            reportsPerTransactionFee:   false,
            // The platform's own account; false when there is none. A seller's
            // account answers for itself: refund() refuses one whose
            // merchant-API app is not connected.
            supportsRefunds:            $this->merchants->platform()?->hasApiCredentials() ?? false,
            supportedCurrencies:        self::SUPPORTED_CURRENCIES,
            settlementCurrency:         'LKR',
            // Null on purpose, and load-bearing. This rail converts nothing: a
            // currency it cannot bill is a currency it refuses, so no
            // conversion can ever happen here that nobody quoted.
            conversionFallbackCurrency: null,
            checkoutMode:               CheckoutMode::Redirect,
        );
    }

    public function createCharge(ChargeRequest $request): ChargeResult
    {
        $currency = $request->currency()->code;

        if (!$this->capabilities()->supports($currency)) {
            throw CurrencyNotSupportedException::forRail(self::ID, $currency, $this->capabilities());
        }

        $merchant = $this->merchantFor($request->account);
        if ($merchant === null) {
            throw new ChargeRejectedException(
                'The PayHere account this charge is for is not connected.',
                self::ID,
                'merchant_account_unknown',
            );
        }

        try {
            $instruction = $this->checkout->build($request, $merchant);
        } catch (MissingPayerDetailsException $e) {
            // The payer's own form is missing something PayHere insists on.
            // Terminal: retrying sends them to the same refusal.
            throw new ChargeRejectedException($e->getMessage(), self::ID, 'missing_payer_details', $e);
        } catch (PayHereException $e) {
            throw new ChargeRejectedException($e->getMessage(), self::ID, null, $e);
        }

        return new ChargeResult(
            reference: $request->reference,
            // PayHere issues a payment_id only once the payer has paid, so
            // until then its own handle on this charge *is* our order_id — that
            // is the key its retrieval API searches by. Returning it here is
            // honest rather than convenient: there is no other identifier yet.
            gatewayReference: $request->reference,
            total:            $request->total,
            checkout:         $instruction,
            environment:      $merchant->mode->isLive() ? PaymentEnvironment::Live : PaymentEnvironment::Test,
            account:          $merchant->merchantId,
        );
    }

    /**
     * Reads from the platform's own account; the contract names no account to read from, so a
     * deployment with none (sellers' accounts only) cannot read one here.
     *
     * @param string $gatewayReference Our order id, or PayHere's payment id.
     */
    public function fetchTransaction(string $gatewayReference): GatewayTransaction
    {
        try {
            $platform = $this->merchants->platform()
                ?? throw GatewayUnavailableException::for(self::ID, 'This deployment has no PayHere account of its own to read a payment from.');
            $payments = $this->api->searchPaymentsByOrderId($platform, $gatewayReference);
        } catch (PayHereUnavailableException $e) {
            throw GatewayUnavailableException::for(self::ID, $e->getMessage(), $e);
        } catch (PayHereApiException $e) {
            throw GatewayUnavailableException::for(self::ID, $e->getMessage(), $e);
        }

        if ($payments === []) {
            throw TransactionNotFoundException::for(self::ID, $gatewayReference);
        }

        // Newest last in PayHere's ordering; a retried payment against the same
        // order id means the most recent attempt is the one that counts.
        $payment = $payments[array_key_last($payments)];

        $status   = $this->mapStatus($payment);
        $currency = is_string($payment['currency'] ?? null) ? $payment['currency'] : 'LKR';
        $amount   = $this->minorUnits($payment['amount'] ?? null, $currency);
        $paidAt   = $this->parseDate($payment['date'] ?? null);

        return new GatewayTransaction(
            reference:        is_string($payment['order_id'] ?? null) ? $payment['order_id'] : $gatewayReference,
            gatewayReference: (string) ($payment['payment_id'] ?? $gatewayReference),
            status:           $status,
            total:            Money::fromMinor($amount, $currency),
            payout:           $this->payoutFor($status, Money::fromMinor($amount, $currency)),
            // PayHere's own payment date when it gives one. When it does not,
            // this is our observation time standing in — imprecise by up to a
            // polling interval, and only ever used for bucketing, never to
            // decide whether something settled.
            settledAt:        $status->isSettled() ? ($paidAt ?? new \DateTimeImmutable()) : null,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $merchant = $this->merchantFor($request->account);
        if ($merchant === null) {
            throw new RefundNotSupportedException('The PayHere account this payment was taken on is not connected.');
        }

        if (!$merchant->hasApiCredentials()) {
            throw RefundNotSupportedException::byRail(self::ID);
        }

        $formatted = $request->amount !== null
            ? PayHereAmountFormatter::format($request->amount)
            : null;

        try {
            $response = $this->api->refund(
                merchant:        $merchant,
                paymentId:       $request->gatewayReference,
                formattedAmount: $formatted,
                reason:          $request->reason,
            );
        } catch (PayHereUnavailableException $e) {
            // Unknown, not failed. A retry here could refund twice, so the
            // caller must reconcile against PayHere before trying again.
            throw GatewayUnavailableException::for(self::ID, $e->getMessage(), $e);
        } catch (PayHereApiException $e) {
            throw new RefundNotSupportedException($e->getMessage(), 0, $e);
        }

        return new RefundResult(
            gatewayRefundReference: (string) ($response['data']['payment_id'] ?? $request->gatewayReference),
            // A partial refund is exactly what we asked for. A full one is
            // whatever PayHere captured, which it does not report back — so it
            // is reported as unknown rather than as a number we made up.
            amount:                 $request->amount,
            isImmediate:            false,
        );
    }

    /** The account a request names, or the platform's own when it names none; null when it is not held. */
    private function merchantFor(?string $account): ?PayHereMerchant
    {
        return $account === null ? $this->merchants->platform() : $this->merchants->find($account);
    }

    /**
     * A settled PayHere payment reports a gross and nothing else.
     *
     * The fee is explicitly unknown — not zero. Booking zero would make every
     * reconciliation report a match it never made and leave the drift alert
     * green forever, which is the failure mode this codebase has already been
     * bitten by once.
     */
    private function payoutFor(TransactionStatus $status, Money $gross): ?PayoutTotals
    {
        if (!$status->isSettled()) {
            return null;
        }

        return new PayoutTotals(
            gross:    $gross,
            fee:      ProcessorFee::unknown(),
            // Equal to gross only because the fee is unknown, not because it is
            // nil. Consumers must read `fee->isKnown` before trusting this.
            earnings: $gross,
        );
    }

    /**
     * The payment search answers in words ({@see PayHerePaymentStatus}); a notification answers in
     * numbers ({@see PayHereStatusCode}). Both are read. Anything else is refused, never guessed.
     *
     * @param array<string, mixed> $payment
     */
    private function mapStatus(array $payment): TransactionStatus
    {
        $raw    = $payment['status_code'] ?? $payment['status'] ?? null;
        $status = match (true) {
            is_numeric($raw) => PayHereStatusCode::tryFrom((int) $raw),
            is_string($raw)  => PayHerePaymentStatus::tryFrom($raw),
            default          => null,
        };

        if ($status === null) {
            throw new PayHereException(sprintf(
                'PayHere returned a payment with a status we do not know (%s); refusing to guess whether it settled.',
                var_export($raw, true),
            ));
        }

        return $status->toTransactionStatus();
    }

    /**
     * PayHere's amount in minor units, never by float arithmetic. The payment search sends a JSON
     * number, so an amount with cents arrives as a float: it is written out at the currency's own
     * precision, and refused when that is not the same number.
     */
    private function minorUnits(mixed $amount, string $currency): int
    {
        $exponent = Money::zero($currency)->currency->exponent();

        if (is_float($amount)) {
            $written = number_format($amount, $exponent, '.', '');
            if ((float) $written !== $amount) {
                throw new PayHereException(sprintf('PayHere returned "%s", which is finer than %s allows.', $amount, $currency));
            }
            $amount = $written;
        }

        $decimal = is_string($amount) || is_int($amount) ? trim((string) $amount) : '';

        if (preg_match('/^\d+(\.\d+)?$/', $decimal) !== 1) {
            throw new PayHereException(sprintf('PayHere returned an unparseable amount "%s".', $decimal));
        }

        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');

        if (strlen($fraction) > $exponent) {
            throw new PayHereException(sprintf('PayHere returned "%s", which is finer than %s allows.', $decimal, $currency));
        }

        return (int) ($whole . str_pad($fraction, $exponent, '0'));
    }

    private function parseDate(mixed $raw): ?\DateTimeImmutable
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($raw);
        } catch (\Exception) {
            return null;
        }
    }
}
