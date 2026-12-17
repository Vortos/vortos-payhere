<?php

declare(strict_types=1);

namespace Vortos\PayHere\Tests\Inbox;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Vortos\PayHere\Inbox\PayHereInboxWorker;
use Vortos\PayHere\Inbox\PayHereIpnHandlerInterface;
use Vortos\PayHere\Webhook\PayHereIpnEvent;

final class PayHereInboxWorkerTest extends TestCase
{
    /** @var list<array{sql: string, params: array<string, mixed>}> */
    private array $statements = [];

    private string $claim = '';

    public function testTheClaimCountsTheAttemptBeforeTheHandlerRuns(): void
    {
        $this->worker([], $this->handler())->run();

        $sql = (string) preg_replace('/\s+/', ' ', $this->claim);
        self::assertStringStartsWith('UPDATE ', $sql);
        self::assertStringContainsString('attempts = attempts + 1', $sql);
        self::assertStringContainsString('FOR UPDATE SKIP LOCKED', $sql);
    }

    public function testAFailureIsRescheduledWithTheAttemptTheClaimCounted(): void
    {
        $result = $this->worker([$this->row(attempts: 3)], $this->handler(throws: true))->run();

        self::assertSame(['processed' => 0, 'failed' => 1, 'dead' => 0], $result);
        self::assertSame(3, $this->last('next_attempt_at = :next')['params']['attempts'] ?? null);
    }

    public function testTheLastAllowedAttemptFailingDeadLetters(): void
    {
        $result = $this->worker([$this->row(attempts: 12)], $this->handler(throws: true))->run();

        self::assertSame(1, $result['dead']);
    }

    public function testARowThatStoppedTheWorkerEveryTimeIsDeadLetteredWithoutRunning(): void
    {
        // Twelve claims, twelve crashes, no result written: the thirteenth claim finds 13.
        $handler = $this->handler();
        $result  = $this->worker([$this->row(attempts: 13)], $handler)->run();

        self::assertSame(['processed' => 0, 'failed' => 0, 'dead' => 1], $result);
        self::assertSame(0, $handler->calls);
    }

    public function testASuccessIsMarkedProcessed(): void
    {
        $handler = $this->handler();
        $result  = $this->worker([$this->row(attempts: 1)], $handler)->run();

        self::assertSame(1, $result['processed']);
        self::assertSame(1, $handler->calls);
    }

    /** @param list<array<string, mixed>> $rows */
    private function worker(array $rows, PayHereIpnHandlerInterface $handler): PayHereInboxWorker
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(function (string $sql) use ($rows): array {
            $this->claim = $sql;

            return $rows;
        });
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []): int {
            $this->statements[] = ['sql' => $sql, 'params' => $params];

            return 1;
        });

        return new PayHereInboxWorker($connection, $handler, new NullLogger(), 'payhere_ipn_inbox');
    }

    /** @return array<string, mixed> */
    private function row(int $attempts): array
    {
        return [
            'id'       => 1,
            'event_id' => '320027039',
            'attempts' => $attempts,
            'payload'  => json_encode([
                'merchant_id' => '1221149', 'order_id' => 'pay-1', 'payment_id' => '320027039',
                'payhere_amount' => '6000.00', 'payhere_currency' => 'LKR', 'status_code' => '2',
            ], JSON_THROW_ON_ERROR),
        ];
    }

    private function handler(bool $throws = false): PayHereIpnHandlerInterface
    {
        return new class ($throws) implements PayHereIpnHandlerInterface {
            public int $calls = 0;

            public function __construct(private readonly bool $throws) {}

            public function handle(PayHereIpnEvent $event): void
            {
                ++$this->calls;
                if ($this->throws) {
                    throw new \RuntimeException('handler exploded');
                }
            }
        };
    }

    /** @return array{sql: string, params: array<string, mixed>}|array{} */
    private function last(string $needle): array
    {
        foreach (array_reverse($this->statements) as $statement) {
            if (str_contains($statement['sql'], $needle)) {
                return $statement;
            }
        }

        return [];
    }
}
