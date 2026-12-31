<?php

declare(strict_types=1);

namespace Vortos\PayHere\Api;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Vortos\PayHere\Exception\PayHereApiException;
use Vortos\PayHere\Exception\PayHereUnavailableException;
use Vortos\PayHere\Failover\PayHereCircuitBreaker;
use Vortos\PayHere\Merchant\PayHereMerchant;

/**
 * PayHere's merchant API — OAuth token, payment retrieval, refunds.
 *
 * Separate credentials from the checkout: the checkout is signed with the
 * merchant *secret*, while this authenticates with an app id and app secret
 * created in the merchant portal. They are not interchangeable, and a
 * deployment that has only the checkout credentials can still take payments —
 * it just cannot read or refund them, which is why the gateway degrades
 * explicitly rather than failing at boot.
 *
 * ── Several merchant accounts ─────────────────────────────────────────────
 * Every call names the account it is for, and is sent to that account's host
 * with that account's app credentials. Tokens are held per account, so one
 * account's token can never authorise a call for another.
 *
 * ── Token handling ────────────────────────────────────────────────────────
 * The token is short-lived and cached only for the life of this object, never
 * on a property that outlives a request in a long-lived worker beyond its own
 * expiry check. Four workers each fetching their own token is cheaper than one
 * stale token producing 401s that look like revoked credentials.
 */
final class PayHereApiClient
{
    /** How many accounts' tokens are held at once; the oldest is dropped past this. */
    private const MAX_TOKENS = 64;

    /**
     * How long a call may take. PSR-18 has no word for it, and a client left without one waits as long
     * as PayHere does, while the caller holds what it is asking about. A question is given up soon: it
     * can be asked again. A refund is given longer, because giving up on it leaves its outcome unknown.
     */
    private const CONNECT_SECONDS = 4;
    private const READ_SECONDS    = 8;
    private const REFUND_SECONDS  = 20;

    /** @var array<string, array{token: string, expires: float}> by a hash of the account and its app credentials */
    private array $tokens = [];

    public function __construct(
        private readonly ClientInterface         $http,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface  $streams,
        private readonly PayHereCircuitBreaker   $breaker,
    ) {}

    /**
     * The payments recorded against one of our order ids.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchPaymentsByOrderId(PayHereMerchant $merchant, string $orderId): array
    {
        $response = $this->send(
            $merchant,
            'GET',
            '/merchant/v1/payment/search?order_id=' . rawurlencode($orderId),
        );

        $data = $response['data'] ?? [];

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function refund(PayHereMerchant $merchant, string $paymentId, ?string $formattedAmount, string $reason): array
    {
        $body = ['payment_id' => $paymentId, 'description' => $reason];

        // Omitted means full. Sending an explicit amount equal to the capture
        // would be equivalent, but only if our idea of the capture is right —
        // and letting PayHere decide what "all of it" means removes a way to be
        // wrong about someone's money.
        if ($formattedAmount !== null) {
            $body['amount'] = $formattedAmount;
        }

        $response = $this->send($merchant, 'POST', '/merchant/v1/payment/refund', $body);

        // PayHere says a refund failed in the body (0 or below), and does not document an HTTP error
        // for it. Read as accepted, money that never moved would be booked as paid back.
        $status = $response['status'] ?? null;
        if (is_numeric($status) && (int) $status !== 1) {
            throw new PayHereApiException(sprintf(
                '%s (PayHere code %d)',
                is_string($response['msg'] ?? null) && $response['msg'] !== '' ? $response['msg'] : 'No reason given',
                (int) $status,
            ));
        }

        return $response;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function send(PayHereMerchant $merchant, string $method, string $path, ?array $body = null): array
    {
        if (!$merchant->hasApiCredentials()) {
            throw new PayHereApiException(
                'This PayHere account has no merchant-API app; it cannot be read or refunded from here.'
            );
        }

        if (!$this->breaker->isAvailable()) {
            throw new PayHereUnavailableException('PayHere merchant API circuit is open.');
        }

        try {
            $request = $this->requests
                ->createRequest($method, $merchant->mode->apiBaseUrl() . $path)
                ->withHeader('Authorization', 'Bearer ' . $this->token($merchant))
                ->withHeader('Accept', 'application/json');

            if ($body !== null) {
                $request = $request
                    ->withHeader('Content-Type', 'application/json')
                    ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
            }

            $response = $this->exchange($request, $method === 'GET' ? self::READ_SECONDS : self::REFUND_SECONDS);
        } catch (ClientExceptionInterface $e) {
            // The request never reached a decision. The caller must treat the
            // outcome as unknown rather than as a failure.
            $this->breaker->recordFailure();

            throw new PayHereUnavailableException('PayHere merchant API is unreachable: ' . $e->getMessage(), 0, $e);
        } catch (\JsonException $e) {
            throw new PayHereApiException('Could not encode a PayHere request body: ' . $e->getMessage(), 0, $e);
        }

        $status = $response->getStatusCode();

        if ($status >= 500) {
            $this->breaker->recordFailure();

            throw new PayHereUnavailableException(sprintf('PayHere merchant API returned %d.', $status));
        }

        $this->breaker->recordSuccess();

        $decoded = json_decode((string) $response->getBody(), associative: true);

        if (!is_array($decoded)) {
            throw new PayHereApiException('PayHere merchant API returned a body that is not JSON.');
        }

        if ($status >= 400) {
            throw new PayHereApiException(sprintf(
                'PayHere merchant API rejected the request (%d): %s',
                $status,
                is_string($decoded['msg'] ?? null) ? $decoded['msg'] : 'no message',
            ));
        }

        return $decoded;
    }

    /**
     * Proves the account's merchant-API app credentials work, by asking PayHere for a token with them.
     *
     * For checking credentials when they are entered, before anything depends on them.
     *
     * @throws PayHereApiException         when PayHere refuses them
     * @throws PayHereUnavailableException when PayHere could not be reached; nothing is known
     */
    public function verifyCredentials(PayHereMerchant $merchant): void
    {
        if (!$merchant->hasApiCredentials()) {
            throw new PayHereApiException('This PayHere account has no merchant-API app to check.');
        }

        unset($this->tokens[$this->tokenKey($merchant)]);
        $this->token($merchant);
    }

    /** Guzzle is told the limits; any other client keeps the ones it was built with. */
    private function exchange(RequestInterface $request, int $seconds): ResponseInterface
    {
        if (!$this->http instanceof \GuzzleHttp\ClientInterface) {
            return $this->http->sendRequest($request);
        }

        // As Guzzle's own sendRequest() does: an error status is an answer, and a redirect is not followed.
        return $this->http->send($request, [
            'http_errors'     => false,
            'allow_redirects' => false,
            'connect_timeout' => min(self::CONNECT_SECONDS, $seconds),
            'timeout'         => $seconds,
        ]);
    }

    private function token(PayHereMerchant $merchant): string
    {
        $key    = $this->tokenKey($merchant);
        $cached = $this->tokens[$key] ?? null;
        if ($cached !== null && microtime(true) < $cached['expires']) {
            return $cached['token'];
        }

        try {
            $request = $this->requests
                ->createRequest('POST', $merchant->mode->apiBaseUrl() . '/merchant/v1/oauth/token')
                ->withHeader('Authorization', 'Basic ' . base64_encode($merchant->appId() . ':' . $merchant->appSecret()))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withHeader('Accept', 'application/json')
                ->withBody($this->streams->createStream('grant_type=client_credentials'));

            $response = $this->exchange($request, self::READ_SECONDS);
        } catch (ClientExceptionInterface $e) {
            $this->breaker->recordFailure();

            throw new PayHereUnavailableException('Could not reach PayHere to authenticate: ' . $e->getMessage(), 0, $e);
        }

        if ($response->getStatusCode() >= 500) {
            // PayHere failed, not the credentials: unknown, never reported as a refusal.
            $this->breaker->recordFailure();

            throw new PayHereUnavailableException(sprintf('PayHere returned %d while authenticating.', $response->getStatusCode()));
        }

        $decoded = json_decode((string) $response->getBody(), associative: true);
        $token   = is_array($decoded) ? ($decoded['access_token'] ?? null) : null;

        if (!is_string($token) || $token === '') {
            throw new PayHereApiException('PayHere did not return an access token; check the merchant app credentials.');
        }

        $lifetime = is_numeric($decoded['expires_in'] ?? null) ? (int) $decoded['expires_in'] : 600;

        if (count($this->tokens) >= self::MAX_TOKENS) {
            unset($this->tokens[array_key_first($this->tokens)]);
        }
        // Expire early on purpose. A token used in the last seconds of its life
        // arrives expired often enough to be a recurring, unexplained 401.
        $this->tokens[$key] = ['token' => $token, 'expires' => microtime(true) + max(30, $lifetime - 60)];

        return $token;
    }

    /**
     * Keyed on the credentials themselves, hashed, so replacing an account's app credentials never
     * reuses the old ones' token, and the cache holds no secret in its keys.
     */
    private function tokenKey(PayHereMerchant $merchant): string
    {
        return hash('sha256', $merchant->mode->value . "\0" . $merchant->merchantId . "\0" . $merchant->appId() . "\0" . $merchant->appSecret());
    }
}
