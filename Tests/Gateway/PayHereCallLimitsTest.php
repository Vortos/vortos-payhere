<?php

declare(strict_types=1);

namespace Vortos\PayHere\Tests\Gateway;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Vortos\PayHere\Api\PayHereApiClient;
use Vortos\PayHere\Enum\PayHereMode;
use Vortos\PayHere\Exception\PayHereUnavailableException;
use Vortos\PayHere\Failover\PayHereCircuitBreaker;
use Vortos\PayHere\Merchant\PayHereMerchant;

/** PayHere not answering is given up after a while, whatever the HTTP client was built with. */
final class PayHereCallLimitsTest extends TestCase
{
    /** @var array<int, array{options: array<string, mixed>}> */
    private array $calls = [];

    public function testEveryCallHasALimitAndARefundTheLongerOne(): void
    {
        $api = $this->api([
            new Response(200, [], '{"access_token":"t","expires_in":599}'),
            new Response(200, [], '{"status":1,"data":[]}'),
            new Response(200, [], '{"status":1,"data":1}'),
        ]);
        $api->searchPaymentsByOrderId($this->merchant(), 'o-1');
        $api->refund($this->merchant(), '32', null, 'Withdrawn');

        self::assertSame([8, 8, 20], array_map(static fn (array $c): mixed => $c['options']['timeout'], $this->calls));
        self::assertSame([4, 4, 4], array_map(static fn (array $c): mixed => $c['options']['connect_timeout'], $this->calls));
    }

    public function testNoAnswerInTimeIsUnknownAndNotARefusal(): void
    {
        $this->expectException(PayHereUnavailableException::class);
        $this->api([new ConnectException('timed out', new Request('POST', '/'))])->searchPaymentsByOrderId($this->merchant(), 'o-1');
    }

    /** An error page is an answer too: read by its status, not thrown by the client. */
    public function testAGatewayErrorIsUnknown(): void
    {
        $this->expectException(PayHereUnavailableException::class);
        $this->expectExceptionMessage('522');
        $this->api([new Response(522, [], '<html>')])->searchPaymentsByOrderId($this->merchant(), 'o-1');
    }

    /** @param list<Response|\Throwable> $answers */
    private function api(array $answers): PayHereApiClient
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->calls));
        $factory = new HttpFactory();

        return new PayHereApiClient(new Client(['handler' => $stack]), $factory, $factory, new PayHereCircuitBreaker());
    }

    private function merchant(): PayHereMerchant
    {
        return new PayHereMerchant('1221149', 'c2VjcmV0', PayHereMode::Sandbox, 'app', 'app_secret');
    }
}
