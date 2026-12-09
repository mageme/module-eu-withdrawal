<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use MageMe\EUWithdrawal\Api\ItemRepositoryInterface;
use MageMe\EUWithdrawal\Api\RequestRepositoryInterface;
use MageMe\EUWithdrawal\Exception\ItemCapacityExceededException;
use MageMe\EUWithdrawal\Exception\NoEligibleItemsException;
use MageMe\EUWithdrawal\Exception\TooManyAttemptsException;
use MageMe\EUWithdrawal\Model\Lookup\OrderLookupByIncrementId;
use MageMe\EUWithdrawal\Model\Security\AntiEnumeration;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Files a withdrawal request for the storefront and the API: decides whose name and email the
 * statement is filed under, runs the rate-limited create pipeline and summarises the stored request.
 * It keeps no session state; the caller records whatever its channel needs after an accepted outcome.
 */
class WithdrawalSubmissionService
{
    public function __construct(
        private readonly AntiEnumeration $antiEnumeration,
        private readonly RequestCreator $requestCreator,
        private readonly StatementIdentityResolver $statementIdentity,
        private readonly OrderLookupByIncrementId $orderLookup,
        private readonly SubmissionInputNormalizer $normalizer,
        private readonly ItemRepositoryInterface $itemRepository,
        private readonly RequestRepositoryInterface $requestRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Throttling, an unmatched order or email, and the refusals of the selection map to an outcome.
     * Any other failure of the create pipeline is thrown, so the caller decides what to show.
     *
     * @throws LocalizedException
     * @throws \Throwable
     */
    public function submit(SubmitCommand $command): SubmitOutcome
    {
        $orderNumber = trim($command->orderNumber);
        ['name' => $name, 'email' => $email] = $this->resolveIdentity($command, $orderNumber);
        if ($orderNumber === '' || $email === '' || $name === '') {
            return SubmitOutcome::uniformFailure();
        }

        $items = $this->normalizer->items($command->items);
        $input = new CreateRequestInput(
            orderIncrementId: $orderNumber,
            customerName: $name,
            customerEmail: $email,
            reasonText: null,
            jurisdiction: 'EU',
            locale: $command->locale,
            ip: $command->ip,
            userAgent: $command->userAgent,
            customerId: $command->identity->customerId,
            items: $items,
            itemReasons: $this->normalizer->itemReasons($command->itemReasons, $items),
            referrerHost: $command->referrerHost,
            sealAnswers: $this->normalizer->sealAnswers($command->sealAnswers),
            extensionData: $command->extensionData,
            orderEntityId: $command->identity->customerId === null
                ? $command->identity->boundOrderEntityId
                : $command->orderEntityId,
        );

        try {
            $created = $this->antiEnumeration->process(
                $input,
                fn (CreateRequestInput $i) => $this->requestCreator->create($i),
            );
        } catch (TooManyAttemptsException $e) {
            return SubmitOutcome::throttled($e->getMessage());
        } catch (ItemCapacityExceededException) {
            return SubmitOutcome::refused(
                (string) __('One or more items are no longer available for withdrawal. Please refresh and try again.'),
            );
        } catch (NoEligibleItemsException) {
            return SubmitOutcome::refused((string) __('None of the selected items are eligible for withdrawal.'));
        }

        if (!$created->isSuccess()) {
            return SubmitOutcome::uniformFailure();
        }

        return $this->accepted($created, $orderNumber, $email);
    }

    /**
     * A customer files under the account and a guest bound to this order under the order, whatever
     * the command carries. Any other guest files under the command's name and email, and
     * RequestCreator checks that email against the order.
     *
     * @return array{name: string, email: string}
     */
    private function resolveIdentity(SubmitCommand $command, string $orderNumber): array
    {
        $identity = $command->identity;
        if ($identity->customerId !== null) {
            return $this->statementIdentity->forCustomer($identity->customerId);
        }
        if ($identity->boundOrderEntityId !== null && $orderNumber !== '') {
            $order = $this->orderLookup->findByEntityIdInCurrentWebsite($identity->boundOrderEntityId, $orderNumber);
            if ($order !== null) {
                return $this->statementIdentity->forOrder($order);
            }
        }
        return ['name' => trim($command->name), 'email' => trim($command->email)];
    }

    /**
     * The total and currency are the ones the request was created with. The request is already
     * stored, so a summary part that cannot be read is logged and left out rather than failing.
     */
    private function accepted(CreateRequestResult $created, string $orderNumber, string $email): SubmitOutcome
    {
        $requestId = (int) $created->getRequestId();
        $breakdown = $created->getBreakdown();
        if ($breakdown === null) {
            throw new \LogicException('A created withdrawal request carries its refund breakdown.');
        }

        return new SubmitOutcome(
            status: SubmitOutcome::STATUS_ACCEPTED,
            requestId: $requestId,
            incrementId: $this->incrementId($requestId),
            customerEmail: $email,
            totalRefund: $this->amount($breakdown->getTotal()),
            currency: $breakdown->getCurrency(),
            items: $this->lineSummary($requestId, $orderNumber, (int) $created->getOrderEntityId()),
            orderEntityId: $created->getOrderEntityId(),
        );
    }

    /**
     * The stored increment id, or the numeric id when the row cannot be read.
     */
    private function incrementId(int $requestId): string
    {
        try {
            $stored = (string) $this->requestRepository->get($requestId)->getIncrementId();
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal submission summary: request ' . $requestId . ' could not be read: ' . $e->getMessage(),
            );
            return (string) $requestId;
        }
        return $stored !== '' ? $stored : (string) $requestId;
    }

    /**
     * Name, quantity and refund of every stored line; empty when the lines cannot be read.
     *
     * @return list<array{name: string, qty: int, price: string}>
     */
    private function lineSummary(int $requestId, string $orderNumber, int $orderEntityId): array
    {
        try {
            $order = $this->orderLookup->findByEntityId($orderEntityId, $orderNumber);
            $items = [];
            foreach ($this->itemRepository->getByRequest($requestId) as $stored) {
                $orderItem = $order?->getItemById((int) $stored->getOrderItemId());
                $items[] = [
                    'name' => $orderItem !== null ? (string) $orderItem->getName() : (string) __('Item'),
                    'qty' => (int) $stored->getQtyWithdraw(),
                    'price' => $this->amount((float) $stored->getRefundAmount()),
                ];
            }
            return $items;
        } catch (\Throwable $e) {
            $this->logger->warning(
                'EUWithdrawal submission summary: lines of request ' . $requestId . ' could not be read: '
                . $e->getMessage(),
            );
            return [];
        }
    }

    private function amount(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
