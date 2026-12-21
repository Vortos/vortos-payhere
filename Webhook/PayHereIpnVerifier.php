<?php

declare(strict_types=1);

namespace Vortos\PayHere\Webhook;

use Vortos\PayHere\Checkout\PayHereSigner;
use Vortos\PayHere\Merchant\PayHereMerchantDirectoryInterface;
use Vortos\Payments\Contract\SignatureVerifierInterface;
use Vortos\Payments\Exception\SignatureVerificationException;
use Vortos\Payments\Webhook\SignedPayload;

/**
 * Proves an IPN came from PayHere.
 *
 * ── What is signed, and what that means for the endpoint ──────────────────
 * PayHere signs five form fields, not the request body: merchant_id, order_id,
 * payhere_amount, payhere_currency and status_code. So this reads
 * `SignedPayload::$fields`, and the endpoint in front of it must parse the form
 * body faithfully. It notably does *not* read the raw body — re-signing a
 * re-encoded body would prove nothing about what PayHere sent.
 *
 * ── What this does not prove ──────────────────────────────────────────────
 * That the amount is the amount we charged. A valid signature only says PayHere
 * sent these five values; it says nothing about whether they match the payment
 * we opened. The endpoint must still compare `payhere_amount` and
 * `payhere_currency` against the frozen pricing snapshot for that order before
 * anything is credited. Signature first, then reconciliation — neither
 * substitutes for the other.
 *
 * ── Several merchant accounts ─────────────────────────────────────────────
 * The secret is the one belonging to the merchant the notification names, looked up in the
 * {@see PayHereMerchantDirectoryInterface}; a merchant it does not know is refused. That proves
 * which account sent it, and only that: a seller holding their own account's secret can sign
 * anything for that account. So the verified merchant travels on with the event, and the reader
 * must check it is the account the checkout was opened on.
 */
final class PayHereIpnVerifier implements SignatureVerifierInterface
{
    public const SIGNATURE_FIELD = 'md5sig';

    /** The fields PayHere's signature covers, in signing order. */
    private const SIGNED_FIELDS = [
        'merchant_id', 'order_id', 'payhere_amount', 'payhere_currency', 'status_code',
    ];

    public function __construct(
        private readonly PayHereMerchantDirectoryInterface $merchants,
    ) {}

    public function verify(SignedPayload $payload): void
    {
        $received = $payload->field(self::SIGNATURE_FIELD) ?? '';

        // Absent is checked before anything else. A bare POST from someone who
        // found the URL must be turned away before it gets to influence a
        // single comparison.
        if (trim($received) === '') {
            throw SignatureVerificationException::missing(self::gatewayId());
        }

        $values = [];
        foreach (self::SIGNED_FIELDS as $field) {
            $value = $payload->field($field);

            // A signed field that is absent cannot be verified, and filling it
            // with '' would make the digest of a truncated notification
            // reproducible by anyone who knows the scheme.
            if ($value === null) {
                throw SignatureVerificationException::malformed(self::gatewayId(), sprintf('%s is missing', $field));
            }

            $values[] = $value;
        }

        // A notification from a merchant we do not hold is not ours to act on,
        // whatever it is signed with. Refused before any digest is computed.
        $merchant = $this->merchants->find($values[0]);
        if ($merchant === null) {
            throw SignatureVerificationException::mismatch(self::gatewayId());
        }

        $signer   = PayHereSigner::forMerchant($merchant);
        $expected = $signer->notificationSignature(...$values);
        if (!$signer->matches($expected, $received)) {
            throw SignatureVerificationException::mismatch(self::gatewayId());
        }
    }

    private static function gatewayId(): string
    {
        return 'payhere';
    }
}
