<?php

declare(strict_types=1);

namespace Vortos\PayHere\Merchant;

/** The one PayHere account in the deployment's configuration, and no other. */
final class ConfiguredMerchantDirectory implements PayHereMerchantDirectoryInterface
{
    public function __construct(private readonly PayHereMerchant $merchant) {}

    public function default(): PayHereMerchant
    {
        return $this->merchant;
    }

    public function find(string $merchantId): ?PayHereMerchant
    {
        return hash_equals($this->merchant->merchantId, $merchantId) ? $this->merchant : null;
    }
}
