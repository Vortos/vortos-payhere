<?php

declare(strict_types=1);

namespace Vortos\PayHere\Merchant;

/** The PayHere account in the deployment's configuration, and no other; none for a sellers-only deployment. */
final class ConfiguredMerchantDirectory implements PayHereMerchantDirectoryInterface
{
    public function __construct(private readonly ?PayHereMerchant $merchant = null) {}

    public function platform(): ?PayHereMerchant
    {
        return $this->merchant;
    }

    public function find(string $merchantId): ?PayHereMerchant
    {
        return $this->merchant !== null && hash_equals($this->merchant->merchantId, $merchantId) ? $this->merchant : null;
    }
}
