<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Eligibility;

/**
 * The moment the withdrawal period of one order is measured at instead of now: when the guest requested the
 * lookup link the page was opened through. One shared instance per process; whoever builds the visitor's identity
 * binds it again, so nothing is left over from an earlier visitor.
 */
class DeadlineReferenceTime
{
    /** @var int|null Order the bound time belongs to */
    private ?int $orderEntityId = null;

    /** @var \DateTimeImmutable|null When the guest requested the lookup link */
    private ?\DateTimeImmutable $requestedAt = null;

    /**
     * Replace the whole state: the grace of one guest link for one order, or nothing.
     *
     * @param ?int $orderEntityId
     * @param ?\DateTimeImmutable $requestedAt
     * @return void
     */
    public function bind(?int $orderEntityId, ?\DateTimeImmutable $requestedAt): void
    {
        $isPair = $orderEntityId !== null && $requestedAt !== null;
        $this->orderEntityId = $isPair ? $orderEntityId : null;
        $this->requestedAt = $isPair ? $requestedAt : null;
    }

    /**
     * The bound time when it belongs to this order, else null.
     *
     * @param int $orderEntityId
     * @return ?\DateTimeImmutable
     */
    public function forOrder(int $orderEntityId): ?\DateTimeImmutable
    {
        return $this->orderEntityId === $orderEntityId ? $this->requestedAt : null;
    }
}
