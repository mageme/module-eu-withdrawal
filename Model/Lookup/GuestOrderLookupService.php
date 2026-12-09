<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Lookup;

use MageMe\EUWithdrawal\Api\Lookup\GuestLookupConfirmationInterface;
use MageMe\EUWithdrawal\Model\Scope\WithdrawalScope;
use MageMe\EUWithdrawal\Model\Security\LookupRateLimitGuard;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\Data\OrderInterface;

/**
 * Verifies that a guest's order number and email belong together and that
 * the order is inside the configured withdrawal scope. Only orders of the current website are looked up; an order
 * of another website gets the answer of a wrong email. The per-IP attempt
 * budget is checked before any order is loaded. Response-time padding is
 * the caller's job; a throttled attempt reads no order, so it can be
 * answered without the pad.
 */
class GuestOrderLookupService
{
    public const FAILURE_THROTTLED = 'throttled';
    public const FAILURE_MISMATCH = 'mismatch';
    public const FAILURE_OUT_OF_SCOPE = 'out_of_scope';

    /**
     * @var string|null
     */
    private ?string $lastFailure = null;

    /**
     * Constructor.
     *
     * @param LookupRateLimitGuard $rateLimitGuard
     * @param OrderLookupByIncrementId $orderLookup
     * @param WithdrawalScope $withdrawalScope
     * @param GuestLookupConfirmationInterface $confirmation
     * @param GuestLookupConfirmationRule $confirmationRule
     */
    public function __construct(
        private readonly LookupRateLimitGuard $rateLimitGuard,
        private readonly OrderLookupByIncrementId $orderLookup,
        private readonly WithdrawalScope $withdrawalScope,
        private readonly GuestLookupConfirmationInterface $confirmation,
        private readonly GuestLookupConfirmationRule $confirmationRule,
    ) {
    }

    /**
     * What a guest's order number and email lead to.
     *
     * Without email confirmation a match is GRANTED with the order and anything else is DENIED. With it, every
     * attempt within the limit is CONFIRMATION_REQUESTED without an order, so the answer never tells whether the pair
     * matched; a match has the confirmation link mailed first. The confirmation also applies, whatever the email, when
     * the number belongs to an order of a deleted store view and any website requires it. An attempt over the lookup
     * limit is THROTTLED under either setting: it reads no order and asks for no confirmation.
     *
     * @param string $orderNumber Order increment ID.
     * @param string $email
     * @return GuestLookupDecision
     */
    public function decide(string $orderNumber, string $email): GuestLookupDecision
    {
        $candidates = $this->candidatesWithinLimit($orderNumber);
        if ($candidates === null) {
            return new GuestLookupDecision(GuestLookupDecision::THROTTLED, null, true);
        }
        $order = $this->orderAmong($candidates, $email);

        if (!$this->confirmationRule->appliesToLookup($candidates)) {
            return $order === null
                ? new GuestLookupDecision(GuestLookupDecision::DENIED, null, false)
                : new GuestLookupDecision(GuestLookupDecision::GRANTED, $order, false);
        }

        if ($order !== null) {
            $this->confirmation->request($order);
        }
        return new GuestLookupDecision(GuestLookupDecision::CONFIRMATION_REQUESTED, null, false);
    }

    /**
     * The verified order, or null when throttled, not found, the email differs or the order is out of scope.
     *
     * Applies no email confirmation; access decisions go through decide().
     *
     * @param string $orderNumber Order increment ID.
     * @param string $email
     * @return OrderInterface|null
     */
    public function verify(string $orderNumber, string $email): ?OrderInterface
    {
        $candidates = $this->candidatesWithinLimit($orderNumber);
        return $candidates === null ? null : $this->orderAmong($candidates, $email);
    }

    /**
     * The current website's orders with this number, or null when the attempt is over the limit.
     *
     * @param string $orderNumber
     * @return list<OrderInterface>|null
     */
    private function candidatesWithinLimit(string $orderNumber): ?array
    {
        $this->lastFailure = null;

        if (!$this->rateLimitGuard->allow()) {
            $this->lastFailure = self::FAILURE_THROTTLED;
            return null;
        }

        try {
            return $this->orderLookup->findAllInCurrentWebsite($orderNumber);
        } catch (NoSuchEntityException) {
            return [];
        }
    }

    /**
     * Of the candidates, the order of this email when it is inside the withdrawal scope; null otherwise.
     *
     * @param list<OrderInterface> $candidates
     * @param string $email
     * @return OrderInterface|null
     */
    private function orderAmong(array $candidates, string $email): ?OrderInterface
    {
        $order = $this->orderOfEmail($candidates, $email);
        if ($order === null) {
            $this->lastFailure = self::FAILURE_MISMATCH;
            return null;
        }

        if (!$this->withdrawalScope->orderInScope($order)) {
            $this->lastFailure = self::FAILURE_OUT_OF_SCOPE;
            return null;
        }

        return $order;
    }

    /**
     * Of the orders sharing the number (store views of one website can reuse it), the one placed with this email.
     * Two or more with the same email are never told apart: the answer is none, like a wrong email.
     *
     * @param list<OrderInterface> $orders
     * @param string $email
     * @return OrderInterface|null
     */
    private function orderOfEmail(array $orders, string $email): ?OrderInterface
    {
        $matching = array_values(array_filter(
            $orders,
            static fn (OrderInterface $order): bool => strcasecmp((string) $order->getCustomerEmail(), $email) === 0,
        ));
        return count($matching) === 1 ? $matching[0] : null;
    }

    /**
     * Why the last verify() call returned null (one of the FAILURE_* constants), or null after a success.
     *
     * For callers that answer differently by reason: a throttled attempt is answered without the response-time pad.
     * Every other failure, an out-of-scope order included, gets one answer.
     *
     * @return string|null
     */
    public function lastFailure(): ?string
    {
        return $this->lastFailure;
    }
}
