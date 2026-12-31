<?php

declare(strict_types=1);

namespace Vortos\PayHere\Tests\Gateway;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vortos\PayHere\Api\PayHereApiClient;
use Vortos\PayHere\Checkout\PayHereCheckoutBuilder;
use Vortos\PayHere\Enum\PayHereMode;
use Vortos\PayHere\Exception\PayHereException;
use Vortos\PayHere\Failover\PayHereCircuitBreaker;
use Vortos\PayHere\Gateway\PayHereGateway;
use Vortos\PayHere\Merchant\ConfiguredMerchantDirectory;
use Vortos\PayHere\Merchant\PayHereMerchant;
use Vortos\PayHere\Tests\Fake\FakeHttpClient;
use Vortos\PayHere\Tests\Fake\FakeMessageFactory;
use Vortos\Payments\Enum\TransactionStatus;
use Vortos\Payments\Exception\TransactionNotFoundException;
use Vortos\Payments\ValueObject\GatewayTransaction;

/** A payment read back from PayHere's Retrieval API, in the shape its documentation shows. */
final class PayHereFetchTransactionTest extends TestCase
{
    /** @return iterable<string, array{string, TransactionStatus}> */
    public static function documentedWords(): iterable
    {
        yield 'received'          => ['RECEIVED', TransactionStatus::Completed];
        yield 'refund requested'  => ['REFUND REQUESTED', TransactionStatus::Refunded];
        yield 'refund processing' => ['REFUND PROCESSING', TransactionStatus::Refunded];
        yield 'refunded'          => ['REFUNDED', TransactionStatus::Refunded];
        yield 'chargebacked'      => ['CHARGEBACKED', TransactionStatus::ChargedBack];
    }

    #[DataProvider('documentedWords')]
    public function testEachDocumentedWordIsRead(string $word, TransactionStatus $expected): void
    {
        $transaction = $this->fetch(['status' => $word]);

        self::assertSame($expected, $transaction->status);
        // Only a payment received, and not on its way back, is money to owe onward.
        self::assertSame($word === 'RECEIVED', $transaction->status->isSettled());
        self::assertSame($word === 'RECEIVED', $transaction->settledAt !== null);
        self::assertSame($word === 'RECEIVED', $transaction->payout !== null);
    }

    public function testAReceivedPaymentIsReadWhole(): void
    {
        $transaction = $this->fetch([]);

        self::assertSame('LP8006126139', $transaction->reference);
        self::assertSame('320025071278', $transaction->gatewayReference);
        self::assertSame(5000, $transaction->total->minorUnits);
        self::assertSame('2020-01-16 16:21:02', $transaction->settledAt?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{int|string, TransactionStatus}> */
    public static function notificationCodes(): iterable
    {
        foreach ([[2, TransactionStatus::Completed], [0, TransactionStatus::Pending], [-1, TransactionStatus::Cancelled],
            [-2, TransactionStatus::Failed], [-3, TransactionStatus::ChargedBack]] as [$code, $status]) {
            yield "$code"           => [$code, $status];
            yield "$code as text"   => [(string) $code, $status];
        }
    }

    #[DataProvider('notificationCodes')]
    public function testTheNumbersOfANotificationStillWork(int|string $code, TransactionStatus $expected): void
    {
        self::assertSame($expected, $this->fetch(['status' => $code])->status);
        self::assertSame($expected, $this->fetch(['status_code' => $code])->status, 'status_code outranks the word.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function unknown(): iterable
    {
        yield 'a new word'       => ['SETTLED'];
        yield 'another spelling' => ['received'];
        yield 'empty'            => [''];
        yield 'nothing'          => [null];
        yield 'a new number'     => [7];
        yield 'not text'         => [true];
    }

    #[DataProvider('unknown')]
    public function testAnythingElseIsRefusedNotGuessed(mixed $status): void
    {
        $this->expectException(PayHereException::class);
        $this->expectExceptionMessage('refusing to guess');
        $this->fetch(['status' => $status]);
    }

    /** @return iterable<string, array{int|float|string, int}> */
    public static function amounts(): iterable
    {
        yield 'whole'               => [50, 5000];
        yield 'cents'               => [6000.5, 600050];
        yield 'cents a float blurs' => [19.99, 1999];
        yield 'text'                => ['6000.00', 600000];
    }

    /** The search sends the amount as a JSON number, so one with cents arrives as a float. */
    #[DataProvider('amounts')]
    public function testTheAmountIsExact(int|float|string $amount, int $minor): void
    {
        self::assertSame($minor, $this->fetch(['amount' => $amount])->total->minorUnits);
    }

    public function testAnAmountFinerThanTheCurrencyIsRefused(): void
    {
        $this->expectException(PayHereException::class);
        $this->fetch(['amount' => 10.005]);
    }

    public function testNoPaymentsIsNotFound(): void
    {
        $this->expectException(TransactionNotFoundException::class);
        $this->gateway(['status' => -1, 'msg' => 'No payments found', 'data' => null])->fetchTransaction('LP8006126139');
    }

    /** @param array<string, mixed> $changes to the documented example */
    private function fetch(array $changes): GatewayTransaction
    {
        return $this->gateway(['status' => 1, 'msg' => 'Payments with order_id:LP8006126139', 'data' => [$changes + [
            'payment_id' => 320025071278, 'order_id' => 'LP8006126139', 'date' => '2020-01-16 16:21:02',
            'status' => 'RECEIVED', 'currency' => 'LKR', 'amount' => 50,
        ]]])->fetchTransaction('LP8006126139');
    }

    /** @param array<string, mixed> $answer */
    private function gateway(array $answer): PayHereGateway
    {
        $http = new FakeHttpClient();
        $http->willRespond('/payment/search', 200, $answer);
        $factory = new FakeMessageFactory();

        return new PayHereGateway(
            new PayHereCheckoutBuilder(notifyUrl: 'https://api.example.com/webhooks/payhere'),
            new PayHereApiClient($http, $factory, $factory, new PayHereCircuitBreaker()),
            new ConfiguredMerchantDirectory(new PayHereMerchant('1221149', 'c2VjcmV0', PayHereMode::Sandbox, 'app', 'app_secret')),
        );
    }
}
