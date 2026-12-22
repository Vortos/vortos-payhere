<?php

declare(strict_types=1);

namespace Vortos\PayHere\Merchant;

/**
 * The PayHere merchant accounts this application may open checkouts on and accept notifications for.
 *
 * The package's own ({@see ConfiguredMerchantDirectory}) knows the account in the deployment's
 * configuration, when there is one. An application that lets sellers use their own PayHere accounts
 * supplies its own directory, which adds theirs; such an application may have no account of its own
 * at all (`PAYHERE_SELLER_ACCOUNTS`), and then every charge names a seller's account.
 *
 * ── The rule an implementation must keep ──────────────────────────────────
 * `find()` answers only for an account that is in use now. A notification is verified with the
 * secret `find()` returns for the merchant id it claims, so an account that was disconnected, or a
 * merchant id that was never connected, must find nothing: its notifications are then refused.
 */
interface PayHereMerchantDirectoryInterface
{
    /** The deployment's own account, from configuration; null when it takes payments only into sellers' accounts. */
    public function platform(): ?PayHereMerchant;

    /** The account with this PayHere merchant id, when it is in use; the platform's own included. */
    public function find(string $merchantId): ?PayHereMerchant;
}
