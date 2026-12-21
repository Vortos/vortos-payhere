<?php

declare(strict_types=1);

namespace Vortos\PayHere\Merchant;

use Vortos\PayHere\Enum\PayHereMode;

/**
 * One PayHere merchant account: who checkouts are opened for, the secret that signs them and their
 * notifications, and optionally the merchant-API app that reads and refunds them.
 *
 * A platform can hold several: its own, from deployment configuration, and accounts sellers hold in
 * their own names, from wherever the platform keeps them ({@see PayHereMerchantDirectoryInterface}).
 * Every one carries its own mode, because a sandbox secret against the live host fails as a hash
 * mismatch rather than as an obvious error, so host and credentials are chosen together.
 *
 * The secrets are private and kept out of dumps: a merchant printed in a log, an exception trace or
 * a debugger shows its id and mode, never what signs for it.
 */
final readonly class PayHereMerchant
{
    public function __construct(
        /** PayHere's id for the account. Public: it is on every checkout form and notification. */
        public string      $merchantId,
        #[\SensitiveParameter] private string $merchantSecret,
        public PayHereMode $mode,
        #[\SensitiveParameter] private string $appId = '',
        #[\SensitiveParameter] private string $appSecret = '',
    ) {
        if (preg_match('/^[A-Za-z0-9]{1,32}$/', $merchantId) !== 1) {
            throw new \InvalidArgumentException('A PayHere merchant id is up to 32 letters and digits.');
        }

        if (trim($merchantSecret) === '') {
            throw new \InvalidArgumentException(
                'A PayHere merchant needs its secret: without it every checkout is signed with a hash of nothing and rejected.'
            );
        }

        if ((trim($appId) === '') !== (trim($appSecret) === '')) {
            throw new \InvalidArgumentException('A PayHere merchant-API app needs both its id and its secret, or neither.');
        }
    }

    public function merchantSecret(): string
    {
        return $this->merchantSecret;
    }

    /** Whether this account can be read and refunded through the merchant API. */
    public function hasApiCredentials(): bool
    {
        return trim($this->appId) !== '';
    }

    public function appId(): string
    {
        return $this->appId;
    }

    public function appSecret(): string
    {
        return $this->appSecret;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'merchantId'     => $this->merchantId,
            'mode'           => $this->mode->value,
            'merchantSecret' => '[redacted]',
            'api'            => $this->hasApiCredentials() ? '[redacted]' : 'none',
        ];
    }
}
