<?php

declare(strict_types=1);

namespace Vortos\PayHere\Enum;

use Vortos\Payments\Enum\TransactionStatus;

/**
 * How PayHere's Retrieval API (the payment search) names where a payment stands, as documented.
 *
 * Words, where a checkout notification has a signed number ({@see PayHereStatusCode}): the two are
 * separate vocabularies for the same thing. The search only lists payments that went through, so
 * there is no word for pending, cancelled or failed.
 *
 * As there, a word not listed here is unknown and must never be mapped optimistically.
 */
enum PayHerePaymentStatus: string
{
    case Received         = 'RECEIVED';
    /** Asked for; PayHere is waiting for the money from the merchant account. */
    case RefundRequested  = 'REFUND REQUESTED';
    /** Taken from the merchant account; PayHere has still to send it on. */
    case RefundProcessing = 'REFUND PROCESSING';
    case Refunded         = 'REFUNDED';
    case ChargedBack      = 'CHARGEBACKED';

    public function toTransactionStatus(): TransactionStatus
    {
        return match ($this) {
            self::Received         => TransactionStatus::Completed,
            // On its way back counts as back. Completed would credit money that is leaving, and
            // Pending would say it was never paid.
            self::RefundRequested,
            self::RefundProcessing,
            self::Refunded         => TransactionStatus::Refunded,
            self::ChargedBack      => TransactionStatus::ChargedBack,
        };
    }
}
