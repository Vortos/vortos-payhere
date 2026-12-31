<?php

declare(strict_types=1);

namespace Vortos\PayHere\Tests\Merchant;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vortos\PayHere\Api\PayHereApiClient;
use Vortos\PayHere\Checkout\PayHereCheckoutBuilder;
use Vortos\PayHere\Checkout\PayHereSigner;
use Vortos\PayHere\Enum\PayHereMode;
use Vortos\PayHere\Failover\PayHereCircuitBreaker;
use Vortos\PayHere\Gateway\PayHereGateway;
use Vortos\PayHere\Merchant\PayHereMerchant;
use Vortos\PayHere\Merchant\PayHereMerchantDirectoryInterface;
use Vortos\PayHere\Tests\Fake\FakeHttpClient;
use Vortos\PayHere\Tests\Fake\FakeMessageFactory;
use Vortos\PayHere\Webhook\PayHereIpnEvent;
use Vortos\PayHere\Webhook\PayHereIpnVerifier;
use Vortos\Payments\Exception\ChargeRejectedException;
use Vortos\Payments\Exception\RefundNotSupportedException;
use Vortos\Payments\Exception\SignatureVerificationException;
use Vortos\Payments\ValueObject\ChargeLine;
use Vortos\Payments\ValueObject\ChargeRequest;
use Vortos\Payments\ValueObject\Money;
use Vortos\Payments\ValueObject\PayerDetails;
use Vortos\Payments\ValueObject\RefundRequest;
use Vortos\Payments\Webhook\SignedPayload;

/**
 * A platform's own PayHere account beside a seller's own: each charge, notification and refund is
 * the account's it names, and no account's secret ever speaks for another.
 */
final class SeveralMerchantAccountsTest extends TestCase
{
    private const PLATFORM        = '1221149';
    private const PLATFORM_SECRET = 'cGxhdGZvcm0tc2VjcmV0';
    private const SELLER          = '1300001';
    private const SELLER_SECRET   = 'c2VsbGVyLXNlY3JldA';

    private FakeHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->http->willRespond('/payment/refund', 200, ['status' => 1, 'data' => ['payment_id' => '320027039']]);
    }

    public function testAChargeOnTheSellersAccountIsOpenedAndNamedAsTheirs(): void
    {
        $result = $this->gateway()->createCharge($this->charge(self::SELLER));

        self::assertSame(self::SELLER, $result->account);
        self::assertSame(self::SELLER, $result->checkout->fields['merchant_id']);
        self::assertSame('https://www.payhere.lk/pay/checkout', $result->checkout->actionUrl);
    }

    public function testAChargeNamingNoAccountIsThePlatformsAndSaysSo(): void
    {
        $result = $this->gateway()->createCharge($this->charge(null));

        self::assertSame(self::PLATFORM, $result->account);
        self::assertSame(self::PLATFORM, $result->checkout->fields['merchant_id']);
    }

    /** Money meant for one account is never collected into another, the platform's included. */
    public function testAChargeOnAnAccountNotHeldIsRefusedNotMovedToTheDefault(): void
    {
        try {
            $this->gateway()->createCharge($this->charge('1999999'));
            self::fail('A charge on an account nobody holds was opened.');
        } catch (ChargeRejectedException $e) {
            self::assertSame('merchant_account_unknown', $e->gatewayCode);
        }
    }

    public function testANotificationSignedWithTheSellersSecretVerifiesAsTheSellersAccount(): void
    {
        $fields = $this->notification(self::SELLER, self::SELLER_SECRET);

        $this->verifier()->verify(new SignedPayload(rawBody: http_build_query($fields), fields: $fields));

        self::assertSame(self::SELLER, PayHereIpnEvent::fromVerifiedFields($fields)->toPaymentEvent(new \DateTimeImmutable())->account);
    }

    /**
     * The attack this whole arrangement must stop: a seller knows their own secret, so they can sign
     * anything as themselves. Signing as the platform with it must fail.
     */
    public function testTheSellersSecretCannotSpeakForThePlatformsAccount(): void
    {
        $fields = $this->notification(self::PLATFORM, self::SELLER_SECRET);

        $this->expectException(SignatureVerificationException::class);
        $this->verifier()->verify(new SignedPayload(rawBody: http_build_query($fields), fields: $fields));
    }

    public function testANotificationFromAMerchantNotHeldIsRefused(): void
    {
        $fields = $this->notification('1999999', 'b3RoZXI');

        $this->expectException(SignatureVerificationException::class);
        $this->verifier()->verify(new SignedPayload(rawBody: http_build_query($fields), fields: $fields));
    }

    public function testARefundGoesToTheAccountItNamesWithThatAccountsAppCredentials(): void
    {
        $this->gateway()->refund(new RefundRequest('320027039', null, 'Withdrawn', 'key-1', self::SELLER));

        $token = $this->http->sent[0];
        self::assertSame('www.payhere.lk', $token->getUri()->getHost());
        self::assertSame('Basic ' . base64_encode('seller_app:seller_app_secret'), $token->getHeaderLine('Authorization'));
        self::assertStringContainsString('/payment/refund', $this->http->sent[1]->getUri()->getPath());
    }

    /** @return iterable<string, array{int, string}> as PayHere documents them */
    public static function refusedRefunds(): iterable
    {
        yield 'could not start'  => [0, 'Error initiating the refund'];
        yield 'failed'           => [-1, 'Error processing refund'];
        yield 'not authorised'   => [-2, 'Authentication error'];
    }

    /** PayHere says so in the body, whatever the HTTP status: money that did not move is never reported as sent back. */
    #[DataProvider('refusedRefunds')]
    public function testARefundPayHereDidNotMakeIsRefused(int $status, string $message): void
    {
        $this->http->willRespond('/payment/refund', 200, ['status' => $status, 'msg' => $message, 'data' => null]);

        $this->expectException(RefundNotSupportedException::class);
        $this->expectExceptionMessage($message);
        $this->gateway()->refund(new RefundRequest('320027039', null, 'Withdrawn', 'key-1', self::SELLER));
    }

    public function testARefundOnAnAccountWithoutAnAppIsRefusedNotSentElsewhere(): void
    {
        $directory = $this->directory(sellerHasApp: false);

        $this->expectException(RefundNotSupportedException::class);
        try {
            $this->gateway($directory)->refund(new RefundRequest('320027039', null, 'Withdrawn', 'key-1', self::SELLER));
        } finally {
            self::assertSame([], $this->http->sent);
        }
    }

    /** One account's token is never used for another's call. */
    public function testEachAccountAuthenticatesForItself(): void
    {
        $this->http->willRespond('/payment/search', 200, ['status' => 1, 'data' => []]);
        $api = new PayHereApiClient($this->http, new FakeMessageFactory(), new FakeMessageFactory(), new PayHereCircuitBreaker());
        $dir = $this->directory();

        $api->searchPaymentsByOrderId($dir->platform(), 'reg-1');
        $api->searchPaymentsByOrderId($dir->find(self::SELLER), 'reg-2');
        $api->searchPaymentsByOrderId($dir->platform(), 'reg-3');

        $tokenCalls = array_values(array_filter($this->http->sent, static fn ($r): bool => str_contains($r->getUri()->getPath(), '/oauth/token')));
        self::assertCount(2, $tokenCalls);
    }

    /** A deployment that takes payments only into sellers' accounts: nothing defaults to an account of its own. */
    public function testWithNoAccountOfItsOwnAChargeNamingNoAccountIsRefused(): void
    {
        $gateway = $this->gateway(self::directoryOf(null, new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live)));

        try {
            $gateway->createCharge($this->charge(null));
            self::fail('A charge naming no account was opened on a deployment with no account of its own.');
        } catch (ChargeRejectedException $e) {
            self::assertSame('merchant_account_unknown', $e->gatewayCode);
        }

        self::assertSame(self::SELLER, $gateway->createCharge($this->charge(self::SELLER))->account);
        self::assertFalse($gateway->capabilities()->supportsRefunds, 'Refunds from the platform\'s own account, which it does not have.');
    }

    public function testWithNoAccountOfItsOwnNothingIsReadFromOne(): void
    {
        $gateway = $this->gateway(self::directoryOf(null, new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live)));

        $this->expectException(\Vortos\Payments\Exception\GatewayUnavailableException::class);
        try {
            $gateway->fetchTransaction('reg-1');
        } finally {
            self::assertSame([], $this->http->sent);
        }
    }

    public function testTheConfiguredDirectoryWithNoAccountFindsNothing(): void
    {
        $directory = new \Vortos\PayHere\Merchant\ConfiguredMerchantDirectory();

        self::assertNull($directory->platform());
        self::assertNull($directory->find(self::PLATFORM));
    }

    public function testAMerchantsSecretsNeverShowInADump(): void
    {
        $dump = print_r(new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live, 'seller_app', 'seller_app_secret'), true);

        self::assertStringNotContainsString(self::SELLER_SECRET, $dump);
        self::assertStringNotContainsString('seller_app_secret', $dump);
        self::assertStringContainsString(self::SELLER, $dump);
    }

    public function testAnAppNeedsBothItsIdAndSecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live, 'seller_app', '');
    }

    private function gateway(?PayHereMerchantDirectoryInterface $directory = null): PayHereGateway
    {
        $factory = new FakeMessageFactory();

        return new PayHereGateway(
            checkout:  new PayHereCheckoutBuilder(notifyUrl: 'https://api.example.com/webhooks/payhere'),
            api:       new PayHereApiClient($this->http, $factory, $factory, new PayHereCircuitBreaker()),
            merchants: $directory ?? $this->directory(),
        );
    }

    private function verifier(): PayHereIpnVerifier
    {
        return new PayHereIpnVerifier($this->directory());
    }

    private function directory(bool $sellerHasApp = true): PayHereMerchantDirectoryInterface
    {
        $platform = new PayHereMerchant(self::PLATFORM, self::PLATFORM_SECRET, PayHereMode::Sandbox, 'platform_app', 'platform_app_secret');
        $seller   = $sellerHasApp
            ? new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live, 'seller_app', 'seller_app_secret')
            : new PayHereMerchant(self::SELLER, self::SELLER_SECRET, PayHereMode::Live);

        return self::directoryOf($platform, $seller);
    }

    private static function directoryOf(?PayHereMerchant $platform, PayHereMerchant $seller): PayHereMerchantDirectoryInterface
    {
        return new class ($platform, $seller) implements PayHereMerchantDirectoryInterface {
            public function __construct(private ?PayHereMerchant $platform, private PayHereMerchant $seller) {}

            public function platform(): ?PayHereMerchant
            {
                return $this->platform;
            }

            public function find(string $merchantId): ?PayHereMerchant
            {
                return match ($merchantId) {
                    $this->platform?->merchantId => $this->platform,
                    $this->seller->merchantId    => $this->seller,
                    default                      => null,
                };
            }
        };
    }

    /** @return array<string, string> */
    private function notification(string $merchantId, string $signingSecret): array
    {
        $fields = [
            'merchant_id'      => $merchantId,
            'order_id'         => 'reg-1',
            'payment_id'       => '320027039',
            'payhere_amount'   => '6000.00',
            'payhere_currency' => 'LKR',
            'status_code'      => '2',
        ];
        $fields['md5sig'] = (new PayHereSigner($signingSecret))->notificationSignature(
            $fields['merchant_id'], $fields['order_id'], $fields['payhere_amount'], $fields['payhere_currency'], $fields['status_code'],
        );

        return $fields;
    }

    private function charge(?string $account): ChargeRequest
    {
        return new ChargeRequest(
            reference: 'reg-1',
            total:     Money::fromMinor(600_000, 'LKR'),
            lines:     [new ChargeLine('Tournament registration', Money::fromMinor(600_000, 'LKR'))],
            payer:     new PayerDetails(
                email:        'payer@example.com',
                firstName:    'Nimal',
                lastName:     'Perera',
                phone:        '+94771234567',
                addressLine1: '221 Galle Road',
                city:         'Colombo',
                countryCode:  'LK',
            ),
            returnUrl: 'https://app.example.com/pay/complete',
            cancelUrl: 'https://app.example.com/pay/cancelled',
            account:   $account,
        );
    }
}
