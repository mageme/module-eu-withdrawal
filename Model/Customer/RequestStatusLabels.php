<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Customer;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Model\Mail\StatusChangeNotifier;

/**
 * Customer-facing wording of a withdrawal request's status and of its latest status-change note.
 */
class RequestStatusLabels
{
    /**
     * Status as the customer sees it; an unknown status is returned as is.
     *
     * @param string $status
     * @return string
     */
    public function label(string $status): string
    {
        return match ($status) {
            RequestInterface::STATUS_PENDING       => (string) __('In Progress'),
            RequestInterface::STATUS_APPROVED        => (string) __('Approved'),
            RequestInterface::STATUS_DENIED          => (string) __('Denied'),
            RequestInterface::STATUS_CANCELLED       => (string) __('Cancelled'),
            RequestInterface::STATUS_ANONYMISED      => (string) __('Anonymised'),
            default                                  => $status,
        };
    }

    /**
     * Heading of the status-change note ("Reason for denial", "Your cancellation note",
     * "Note from our team"), or null when the request carries neither a note nor a legal basis.
     *
     * @param WithdrawalRequestView $v
     * @return ?string
     */
    public function reason(WithdrawalRequestView $v): ?string
    {
        // First-class request state (StatusMachine persists it); the Pro audit
        // log keeps the immutable history but is not required to display this.
        $note       = (string) ($v->statusChangeNote ?? '');
        $legalBasis = (string) ($v->statusChangeLegalBasis ?? '');
        $adminId    = (string) ($v->statusChangeActor ?? '');
        if ($note === '' && $legalBasis === '') {
            return null;
        }
        return match ($v->status) {
            RequestInterface::STATUS_DENIED    => (string) __('Reason for denial'),
            RequestInterface::STATUS_CANCELLED => $adminId === StatusChangeNotifier::ACTOR_CUSTOMER_SELF
                ? (string) __('Your cancellation note')
                : (string) __('Note from our team'),
            default     => (string) __('Note from our team'),
        };
    }
}
