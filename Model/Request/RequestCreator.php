<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use MageMe\EUWithdrawal\Api\Data\ItemInterface;
use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Api\EligibilityEngineInterface;
use MageMe\EUWithdrawal\Api\Receipt\ContentHasherInterface;
use MageMe\EUWithdrawal\Exception\ItemCapacityExceededException;
use MageMe\EUWithdrawal\Exception\NoEligibleItemsException;
use MageMe\EUWithdrawal\Model\Eligibility\DeadlineReferenceTime;
use MageMe\EUWithdrawal\Model\EligibilityEngine;
use MageMe\EUWithdrawal\Model\EligibilityRequestBuilder;
use MageMe\EUWithdrawal\Model\EligibilitySnapshot;
use MageMe\EUWithdrawal\Model\Frontend\ReasonsConfigReader;
use MageMe\EUWithdrawal\Model\Lookup\OrderLookupByIncrementId;
use MageMe\EUWithdrawal\Model\Receipt\ReceiptBuilder;
use MageMe\EUWithdrawal\Model\Refund\RefundCalculator;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

class RequestCreator
{
    public const TABLE_REQUEST = 'mm_eu_withdrawal_request';
    public const TABLE_ITEM = 'mm_eu_withdrawal_item';

    /**
     * Constructor.
     *
     * @param OrderLookupByIncrementId $orderLookup
     * @param EligibilityEngineInterface $eligibilityEngine
     * @param ResourceConnection $resource
     * @param DateTime $dateTime
     * @param EligibilityRequestBuilder $requestBuilder
     * @param MultiplePartialGuard $guard
     * @param RefundCalculator $calculator
     * @param EventManagerInterface $eventManager
     * @param ScopeConfigInterface $scopeConfig
     * @param ReasonsConfigReader $reasonsConfig
     * @param ReceiptBuilder $receiptBuilder
     * @param SelectionFilter $selectionFilter
     * @param LoggerInterface $logger
     * @param DeadlineReferenceTime $deadlineReferenceTime
     * @param ?ContentHasherInterface $contentHasher The base module ships with no binding;
     *        Pro `MageMe_EUWithdrawalReceiptVerify` registers a `<preference>`
     *        in its `etc/di.xml` to satisfy this argument.
     */
    public function __construct(
        private readonly OrderLookupByIncrementId $orderLookup,
        private readonly EligibilityEngineInterface $eligibilityEngine,
        private readonly ResourceConnection $resource,
        private readonly DateTime $dateTime,
        private readonly EligibilityRequestBuilder $requestBuilder,
        private readonly MultiplePartialGuard $guard,
        private readonly RefundCalculator $calculator,
        private readonly EventManagerInterface $eventManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ReasonsConfigReader $reasonsConfig,
        private readonly ReceiptBuilder $receiptBuilder,
        private readonly SelectionFilter $selectionFilter,
        private readonly LoggerInterface $logger,
        private readonly DeadlineReferenceTime $deadlineReferenceTime,
        private readonly ?ContentHasherInterface $contentHasher = null,
    ) {
    }

    /**
     * Create a withdrawal request directly in the `pending` state: the row,
     * its items, the frozen receipt snapshot and content hash all land in one
     * transaction. Withdrawal must be as easy as purchase (Art. 2 Directive
     * (EU) 2023/2673), so there is no separate confirmation step.
     *
     * The commit files the request: a failure in the events dispatched after it
     * is logged with the request ID and the result stays a success.
     *
     * @throws ItemCapacityExceededException
     * @throws NoEligibleItemsException
     */
    public function create(CreateRequestInput $input): CreateRequestResult
    {
        $order = $this->loadOrder($input);
        if ($order === null) {
            return CreateRequestResult::silentFailure();
        }
        if (!$this->isOwnedBy($order, $input)) {
            return CreateRequestResult::silentFailure();
        }

        $storeId = (int) $order->getStoreId();
        $itemReasons = $this->offeredReasons($input->itemReasons, $storeId);
        $eligibilityRequest = $this->requestBuilder->build($order, $storeId);
        $result = $this->eligibilityEngine->evaluate($eligibilityRequest);
        $orderDecision = $result->getOrderDecision();
        if ($orderDecision->isFinal() && !$orderDecision->isEligible()) {
            return CreateRequestResult::silentFailure();
        }

        $items = $this->selectionFilter->apply($order, $input->items, $input->sealAnswers, $result);
        if ($items === []) {
            throw new NoEligibleItemsException();
        }

        $ts = time();
        $now = $this->dateTime->gmtDate(null, $ts);
        $linkRequestedAt = $this->deadlineReferenceTime->forOrder((int) $order->getEntityId())
            ?->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s');

        $connection = $this->resource->getConnection();
        $connection->beginTransaction();
        try {
            $this->guard->assertCapacity($order, $items, null);

            // Decide again under the order lock: a start of performance reported
            // while the request was being prepared can exclude a digital line.
            $lockedDecisions = $this->eligibilityEngine
                ->evaluate($this->requestBuilder->build($order, $storeId))
                ->getItemDecisions();
            foreach (array_keys($items) as $oid) {
                $decision = $lockedDecisions[(int) $oid] ?? null;
                if ($decision !== null && !$decision->isEligible()) {
                    throw new NoEligibleItemsException();
                }
            }

            // Units already spoken for by other active requests, read under the
            // same lock assertCapacity took. The refund calculator needs them to
            // judge a full contract withdrawal — this request taking every unit
            // not already held — the way the storefront form does.
            $heldByOid = $this->guard->getActiveHolds($order, null);

            $breakdown = $this->calculator->calculate($order, $items, $result, $heldByOid);

            $packedIp = null;
            if ($input->ip !== null) {
                $packed = (filter_var($input->ip, FILTER_VALIDATE_IP) !== false ? inet_pton($input->ip) : false);
                if ($packed !== false) {
                    $packedIp = $packed;
                }
            }

            // The calculator already decided this, with cancellations, prior
            // credit memos and other active requests all accounted for — reuse it
            // rather than re-derive fullness from qty_ordered a second time.
            $isPartial = $breakdown->isFullReturn() ? 0 : 1;

            // Aggregate per-item reasons into a single request-level summary so receipt
            // (PDF/email) keeps working without per-item awareness. Free text without a
            // reason code is never stored, so the input's request-level reasonText is not read.
            $aggregatedReason = $this->aggregateReasons($itemReasons, $storeId);

            // Rome I Art. 6: consumer's habitual residence at contract time — derive
            // from the order's billing address, not the browsing store code.
            $resolvedJurisdiction = $this->resolveJurisdiction($order, $input->jurisdiction);

            // Combined VAT (item + shipping) and the canonical frozen total —
            // read-once figures so no consumer recomputes the refund sum.
            $combinedTaxRefund = $breakdown->getTaxRefund() + $breakdown->getShippingTaxRefund();

            $connection->insert($this->resource->getTableName(self::TABLE_REQUEST), [
                RequestInterface::ORDER_ID => (int) $order->getEntityId(),
                RequestInterface::STORE_ID => $storeId,
                RequestInterface::JURISDICTION => $resolvedJurisdiction,
                RequestInterface::CUSTOMER_ID => $input->customerId,
                RequestInterface::CUSTOMER_EMAIL => $input->customerEmail,
                RequestInterface::CUSTOMER_NAME => $input->customerName,
                RequestInterface::CONTRACT_IDENTIFIER => $input->orderIncrementId,
                RequestInterface::STATUS => RequestInterface::STATUS_PENDING,
                RequestInterface::REASON_TEXT => $aggregatedReason,
                RequestInterface::IS_PARTIAL => $isPartial,
                // Use the BCP-47 locale configured on the order's store view, not the
                // browsing store's code (which for Magento's default store is "default").
                RequestInterface::LOCALE => $resolvedLocale = $this->resolveLocale($order, $input->locale),
                RequestInterface::IP => $packedIp,
                RequestInterface::USER_AGENT => mb_substr((string) $input->userAgent, 0, 512),
                RequestInterface::CONTENT_HASH => '',
                // Freeze Art. 13(2) delivery refund at consent time — subsequent order edits
                // must not silently change the already-agreed amount.
                RequestInterface::SHIPPING_REFUND => $breakdown->getShippingRefund() > 0 ? $breakdown->getShippingRefund() : null,
                // Order-level refund component (gross, signed) — frozen here so
                // ReceiptBuilder reconciles the total to grand_total from the row.
                RequestInterface::ORDER_ADJUSTMENT_REFUND => $breakdown->getOrderAdjustmentRefund() !== 0.0
                    ? $breakdown->getOrderAdjustmentRefund()
                    : null,
                RequestInterface::ITEMS_SUBTOTAL => $breakdown->getItemsSubtotal() > 0 ? $breakdown->getItemsSubtotal() : null,
                RequestInterface::TAX_REFUND => $combinedTaxRefund > 0 ? $combinedTaxRefund : null,
                RequestInterface::TOTAL_REFUND => $breakdown->getTotal(),
                RequestInterface::SUBMITTED_AT => $now,
                RequestInterface::LINK_REQUESTED_AT => $linkRequestedAt,
                // The end of the withdrawal period as it stood at submission, from the decision that admitted
                // the request; NULL when the period has not started or does not apply.
                RequestInterface::PERIOD_END_AT => $orderDecision->getPeriodEnd()
                    ?->setTimezone(new \DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s'),
            ]);

            $requestId = (int) $connection->lastInsertId(
                $this->resource->getTableName(self::TABLE_REQUEST),
            );

            // Human-facing identifier — 9-digit zero-padded request_id with an
            // optional merchant-configured prefix (general/increment_prefix).
            // Persisted to the row so every downstream surface (success page,
            // email template, admin grid) renders the same string without
            // concatenation at the edges.
            $prefix = trim((string) $this->scopeConfig->getValue(
                'mageme_eu_withdrawal/general/increment_prefix',
                ScopeInterface::SCOPE_STORE,
                $storeId,
            ));
            $connection->update(
                $this->resource->getTableName(self::TABLE_REQUEST),
                [RequestInterface::INCREMENT_ID => $prefix . sprintf('%09d', $requestId)],
                ['request_id = ?' => $requestId],
            );

            $itemIds = [];
            $requestItemMap = [];
            foreach ($breakdown->getItems() as $line) {
                $decision = $result->getItemDecisions()[$line->orderItemId] ?? null;
                $eligibility = EligibilitySnapshot::eligibilityFor($decision);
                $exclusionBasis = $decision !== null && !$decision->isEligible()
                    ? $decision->getExclusionBasis()
                    : null;
                $reason = $itemReasons[$line->orderItemId] ?? null;
                $connection->insert($this->resource->getTableName(self::TABLE_ITEM), [
                    ItemInterface::REQUEST_ID => $requestId,
                    ItemInterface::ORDER_ITEM_ID => $line->orderItemId,
                    ItemInterface::SKU => $line->sku,
                    ItemInterface::QTY_WITHDRAW => $line->qty,
                    ItemInterface::REFUND_AMOUNT => $line->lineSubtotal + $line->lineTax,
                    ItemInterface::ELIGIBILITY => $eligibility,
                    ItemInterface::EXCLUSION_BASIS => $exclusionBasis,
                    ItemInterface::REASON_CODE => $reason['code'] ?? null,
                    ItemInterface::REASON_TEXT => $reason['text'] ?? null,
                ]);
                $requestItemId = (int) $connection->lastInsertId(
                    $this->resource->getTableName(self::TABLE_ITEM),
                );
                $itemIds[] = $requestItemId;
                $requestItemMap[(int) $line->orderItemId] = $requestItemId;
            }

            // Freeze the canonical receipt: ReceiptBuilder reads the just-written
            // row + items to build the DTO whose JSON snapshot is persisted, so a
            // later store-config or order edit can't drift the content hash;
            // ReceiptBuilder reads the snapshot back on every later build. Free
            // (no ReceiptVerify Pro) writes NULL into content_hash and the receipt
            // email's integrity-hash card is hidden via {{depend}}.
            $dto = $this->receiptBuilder->build($requestId);
            $hash = $this->contentHasher !== null ? $this->contentHasher->hash($dto) : null;
            $snapshot = json_encode(
                $dto->toArray(),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            );
            $connection->update(
                $this->resource->getTableName(self::TABLE_REQUEST),
                [
                    RequestInterface::CONTENT_HASH     => $hash,
                    RequestInterface::RECEIPT_SNAPSHOT => $snapshot,
                    RequestInterface::RECEIPT_STATUS   => 'pending',
                ],
                ['request_id = ?' => $requestId],
            );

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->dispatchAfterCommit($requestId, 'mageme_eu_withdrawal_audit_eligibility_evaluated', [
            'request_id'  => $requestId,
            'decision'    => EligibilityEngine::summarizeDecision(
                $result->getOrderDecision(),
                $result->getItemDecisions(),
            ),
            'rules_fired' => EligibilityEngine::collectFiredRules(
                $result->getOrderDecision(),
                $result->getItemDecisions(),
            ),
        ]);

        $this->dispatchAfterCommit($requestId, 'mageme_eu_withdrawal_audit_request_submitted', [
            'request_id'    => $requestId,
            'order_id'      => (int) $order->getEntityId(),
            'item_count'    => count($items),
            // Use the BCP-47 locale resolved from the order's store view (same
            // value persisted to mm_eu_withdrawal_request.locale above), not the
            // raw browsing store-view code which can be "default".
            'locale'        => $resolvedLocale,
            'jurisdiction'  => $resolvedJurisdiction,
            'referrer_host' => $input->referrerHost,
            'customer_hash' => hash('sha256', strtolower(trim($input->customerEmail))),
            'ip'            => $input->ip,
            'user_agent'    => $input->userAgent,
            'link_requested_at' => $linkRequestedAt,
        ]);

        // Drives the receipt-send queue, eligibility-snapshot persistence and
        // the merchant new-request alert (see etc/events.xml observers).
        $this->dispatchAfterCommit($requestId, 'mageme_eu_withdrawal_request_create_after', [
            'eligibility_result' => $result,
            'request_id'         => $requestId,
            'content_hash'       => $hash,
            'order_id'           => (int) $order->getEntityId(),
            'order_increment_id' => (string) $order->getIncrementId(),
            'order_items'        => $order->getItems() ?? [],
            'request_item_map'   => $requestItemMap,
            'submitted_at'       => new \DateTimeImmutable('@' . $ts),
            'extension_data'     => $input->extensionData,
        ]);

        return CreateRequestResult::success(
            requestId: $requestId,
            itemIds: $itemIds,
            breakdown: $breakdown,
            storeId: $storeId,
            orderEntityId: (int) $order->getEntityId(),
            locale: $resolvedLocale,
        );
    }

    /**
     * Dispatch an event after the request is committed; a failure is logged with the request ID and goes no further.
     *
     * @param int $requestId
     * @param string $eventName
     * @param array<string, mixed> $data
     * @return void
     */
    private function dispatchAfterCommit(int $requestId, string $eventName, array $data): void
    {
        try {
            $this->eventManager->dispatch($eventName, $data);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('EUWithdrawal: %s failed after request %d was filed: %s', $eventName, $requestId, $e->getMessage()),
                ['exception' => $e],
            );
        }
    }

    /**
     * A signed-in customer owns the orders placed under their account, whatever email the order
     * carries: Magento keeps the email an order was placed with when the account email changes. By
     * email alone a signed-in customer owns only guest orders: an order of another account is never
     * theirs, even when the two accounts share an email. A guest requester owns an order by its email.
     *
     * @param OrderInterface $order
     * @param CreateRequestInput $input
     * @return bool
     */
    private function isOwnedBy(OrderInterface $order, CreateRequestInput $input): bool
    {
        $orderCustomerId = (int) $order->getCustomerId();
        if ($input->customerId !== null && $input->customerId > 0) {
            if ($orderCustomerId === $input->customerId) {
                return true;
            }
            if ($orderCustomerId > 0) {
                return false;
            }
        }

        return strcasecmp((string) $order->getCustomerEmail(), $input->customerEmail) === 0;
    }

    /**
     * Load the order the request is for. The same increment ID can belong to several orders (store views of one
     * website, or of several websites), so the order is chosen by who asks, among the orders of the current website:
     * - a guest bound to an order, or a customer whose caller resolved the order, by its entity ID gets that order,
     *   when the number fits (create() still checks that the requester owns it);
     * - any other guest gets the order placed with the given email, when there is exactly one;
     * - any other signed-in customer gets their own order of that number, when they own exactly one.
     * Several candidates are never told apart: the answer is no order.
     *
     * @param CreateRequestInput $input
     * @return ?OrderInterface
     */
    private function loadOrder(CreateRequestInput $input): ?OrderInterface
    {
        $incrementId = $input->orderIncrementId;
        $isCustomer = $input->customerId !== null && $input->customerId > 0;
        if ($input->orderEntityId !== null) {
            try {
                return $this->orderLookup->findByEntityIdInCurrentWebsite($input->orderEntityId, $incrementId);
            } catch (NoSuchEntityException) {
                return null;
            }
        }

        $own = array_values(array_filter(
            $this->orderLookup->findAllInCurrentWebsite(
                $incrementId,
                OrderLookupByIncrementId::MAX_MATCHES,
                $isCustomer ? $input->customerId : null,
            ),
            fn (OrderInterface $order): bool => $this->isOwnedBy($order, $input),
        ));
        return count($own) === 1 ? $own[0] : null;
    }

    /**
     * Resolve jurisdiction.
     *
     * @param OrderInterface $order
     * @param string $fallback
     * @return string
     */
    private function resolveJurisdiction(OrderInterface $order, string $fallback): string
    {
        $billing = $order->getBillingAddress();
        if ($billing !== null) {
            $country = (string) $billing->getCountryId();
            if ($country !== '') {
                return $country;
            }
        }
        $default = (string) $this->scopeConfig->getValue(
            'general/country/default',
            ScopeInterface::SCOPE_STORE,
            (int) $order->getStoreId(),
        );
        if ($default !== '') {
            return $default;
        }
        return $fallback !== '' && $fallback !== 'default' ? $fallback : 'EU';
    }

    /**
     * Resolve locale.
     *
     * @param OrderInterface $order
     * @param string $fallback
     * @return string
     */
    private function resolveLocale(OrderInterface $order, string $fallback): string
    {
        // `general/locale/code` is the BCP-47 tag (e.g. "de_DE") configured per store view,
        // distinct from the store's admin slug / "code" (e.g. "default").
        $locale = (string) $this->scopeConfig->getValue(
            'general/locale/code',
            ScopeInterface::SCOPE_STORE,
            (int) $order->getStoreId(),
        );
        if ($locale !== '' && $locale !== 'default') {
            return $locale;
        }
        return $fallback !== '' && $fallback !== 'default' ? $fallback : 'en_EU';
    }

    /**
     * Keeps the reason codes the order's store offers. Free text is kept only with "Other", which
     * the order's store offers only when it is enabled there; a line left without a code is dropped.
     *
     * @param array<int, array{code: ?string, text: ?string}> $itemReasons
     * @return array<int, array{code: ?string, text: ?string}>
     */
    private function offeredReasons(array $itemReasons, int $storeId): array
    {
        $allowed = $this->reasonsConfig->getAllowedCodes($storeId);
        $out = [];
        foreach ($itemReasons as $orderItemId => $reason) {
            $code = $reason['code'] ?? null;
            if ($code === null || !isset($allowed[$code])) {
                continue;
            }
            $text = $code === ReasonsConfigReader::RESERVED_CODE_OTHER ? ($reason['text'] ?? null) : null;
            $out[$orderItemId] = ['code' => $code, 'text' => $text];
        }
        return $out;
    }

    /**
     * Aggregate distinct per-item reasons into a single request.reason_text line so the
     * receipt template (which reads request-level reason) keeps showing something useful.
     * Returns null when no item carries a reason.
     *
     * @param array<int, array{code: ?string, text: ?string}> $itemReasons as filtered by offeredReasons()
     */
    private function aggregateReasons(array $itemReasons, int $storeId): ?string
    {
        $parts = [];
        foreach ($itemReasons as $r) {
            $label = null;
            $code = $r['code'] ?? null;
            $text = $r['text'] ?? null;
            if ($code !== null && $code !== ReasonsConfigReader::RESERVED_CODE_OTHER) {
                $label = $this->reasonsConfig->resolveLabel($code, $storeId);
            } elseif ($code === ReasonsConfigReader::RESERVED_CODE_OTHER) {
                // Free text wins for "Other"; falls back to the configured "Other" label.
                $label = ($text !== null && trim($text) !== '')
                    ? trim($text)
                    : $this->reasonsConfig->resolveLabel(ReasonsConfigReader::RESERVED_CODE_OTHER, $storeId);
            }
            if ($label !== null && !in_array($label, $parts, true)) {
                $parts[] = $label;
            }
        }
        return $parts === [] ? null : implode('; ', $parts);
    }

}
