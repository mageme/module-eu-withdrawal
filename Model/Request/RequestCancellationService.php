<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Api\RequestRepositoryInterface;
use MageMe\EUWithdrawal\Api\Request\StatusMachineInterface;
use MageMe\EUWithdrawal\Model\Customer\CustomerIdentity;
use MageMe\EUWithdrawal\Model\Customer\OrderWithdrawalHistoryService;
use MageMe\EUWithdrawal\Model\Mail\StatusChangeNotifier;
use MageMe\EUWithdrawal\Model\Request\Exception\InvalidTransitionException;
use MageMe\EUWithdrawal\Model\Request\Exception\RequestNotCancellableException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Customer self-cancel of a withdrawal request, for any channel.
 *
 * A request the caller may not see, a missing request and a request whose status changed
 * concurrently all raise the same "not found" error, so the answer does not reveal which
 * requests exist.
 */
class RequestCancellationService
{
    /**
     * Constructor.
     *
     * @param RequestRepositoryInterface $requestRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param StatusMachineInterface $statusMachine
     */
    public function __construct(
        private readonly RequestRepositoryInterface $requestRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StatusMachineInterface $statusMachine,
    ) {
    }

    /**
     * Cancel a request on behalf of the customer who filed it.
     *
     * @param int $requestId
     * @param CustomerIdentity $who
     * @param string $ip
     * @param ?string $userAgent
     * @return RequestInterface The request in its cancelled state.
     * @throws NoSuchEntityException Missing request or order, no access, or a concurrent status change.
     * @throws RequestNotCancellableException The status no longer allows a self-cancel.
     */
    public function cancelByCustomer(
        int $requestId,
        CustomerIdentity $who,
        string $ip,
        ?string $userAgent,
    ): RequestInterface {
        try {
            $request = $this->requestRepository->get($requestId);
            $order = $this->orderRepository->get((int) $request->getOrderId());
        } catch (NoSuchEntityException) {
            throw $this->notFound();
        }

        if (!$who->canSeeRequest($order, (int) $request->getOrderId())) {
            throw $this->notFound();
        }

        if (!in_array((string) $request->getStatus(), OrderWithdrawalHistoryService::CANCELLABLE_STATUSES, true)) {
            throw new RequestNotCancellableException((int) $order->getEntityId());
        }

        try {
            return $this->statusMachine->transition(
                $request,
                RequestInterface::STATUS_CANCELLED,
                [
                    // Sentinel value consumed by `Observer\StatusChangeNotifier` to pick
                    // the self-cancel email template instead of the admin-cancel one.
                    'admin_id'    => StatusChangeNotifier::ACTOR_CUSTOMER_SELF,
                    'customer_id' => $who->customerId,
                    'ip'          => $ip,
                    'user_agent'  => $userAgent ?? '',
                    // No `note` for customer-initiated self-cancels: there is no
                    // input field in the storefront JS confirm prompt, so a
                    // static literal "cancelled by customer" would just be noise
                    // on the order-view detail card.
                ],
            );
        } catch (InvalidTransitionException) {
            throw $this->notFound();
        }
    }

    /**
     * The one error for every request the caller cannot cancel by id.
     *
     * @return NoSuchEntityException
     */
    private function notFound(): NoSuchEntityException
    {
        return new NoSuchEntityException(__('Withdrawal not found.'));
    }
}
