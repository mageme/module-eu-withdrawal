<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Queue;

use MageMe\EUWithdrawal\Api\Data\RequestInterface;
use MageMe\EUWithdrawal\Api\Receipt\ContentHasherInterface;
use MageMe\EUWithdrawal\Exception\ReceiptBuilderException;
use MageMe\EUWithdrawal\Model\Frontend\HeadlessUrlBuilder;
use MageMe\EUWithdrawal\Model\Frontend\RouteResolver;
use MageMe\EUWithdrawal\Model\Mail\EmailConfig;
use MageMe\EUWithdrawal\Model\Mail\MailScope;
use MageMe\EUWithdrawal\Model\Mail\ReceiptTransport;
use MageMe\EUWithdrawal\Model\Notification\DlqAlerter;
use MageMe\EUWithdrawal\Model\Receipt\ReceiptAutoSendWindow;
use MageMe\EUWithdrawal\Model\Receipt\ReceiptBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

class ReceiptSendConsumer
{
    public const TABLE_REQUEST = 'mm_eu_withdrawal_request';

    private const XML_RETRY_ATTEMPTS = 'mageme_eu_withdrawal/notifications/receipt/retry_attempts';

    private const TERMINAL_STATUSES = ['sent', 'failed_permanent'];

    /**
     * Receipt statuses a worker may claim for sending. `sending` is deliberately
     * excluded: a row already in flight (or stuck under a live lease) must not be
     * re-claimed, which is what makes the send idempotent under MQ redelivery.
     */
    private const CLAIMABLE_STATUSES = ['pending', 'failed_retry'];

    /**
     * Lease pushed onto `receipt_next_send_at` when a row is claimed, so a worker
     * that dies mid-send releases the row to the retry cron after this window.
     */
    private const CLAIM_LEASE_SECONDS = 300;

    /**
     * Constructor.
     *
     * @param ResourceConnection $resource
     * @param ReceiptBuilder $builder
     * @param ?ContentHasherInterface $hasher The base module ships unbound; Pro
     *        `MageMe_EUWithdrawalReceiptVerify` provides a `<preference>`.
     *        When null, the consumer does not validate hash and does not
     *        emit a verify URL into the receipt email.
     * @param ReceiptTransport $transport
     * @param DlqAlerter $alerter
     * @param RetryScheduler $scheduler
     * @param ScopeConfigInterface $scopeConfig
     * @param ManagerInterface $eventManager
     * @param MailScope $mailScope
     * @param UrlInterface $url
     * @param EmailConfig $emailConfig
     * @param RouteResolver $routeResolver
     * @param HeadlessUrlBuilder $headlessUrl
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ReceiptBuilder $builder,
        private readonly ReceiptTransport $transport,
        private readonly DlqAlerter $alerter,
        private readonly RetryScheduler $scheduler,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ManagerInterface $eventManager,
        private readonly MailScope $mailScope,
        private readonly UrlInterface $url,
        private readonly EmailConfig $emailConfig,
        private readonly RouteResolver $routeResolver,
        private readonly HeadlessUrlBuilder $headlessUrl,
        private readonly StoreManagerInterface $storeManager,
        private readonly ?ContentHasherInterface $hasher = null,
    ) {
    }

    /**
     * Process.
     *
     * @param int $requestId
     * @return void
     */
    public function process(int $requestId): void
    {
        $row = $this->loadRow($requestId);
        if ($row === null) {
            return;
        }
        if (in_array((string) $row['receipt_status'], self::TERMINAL_STATUSES, true)) {
            return;
        }
        // The receipt acknowledges that the withdrawal was received, so it goes out also after a denial or a
        // cancellation; it is built from the snapshot frozen at submission. An anonymised request has no address.
        if ((string) $row['status'] === RequestInterface::STATUS_ANONYMISED) {
            return;
        }

        // Every automatic send stops at the window; only a message staff queued with Resend Receipt goes out for an
        // older request.
        if (!$this->isStaffResend($row) && $this->isOutsideAutoSendWindow($row)) {
            return;
        }

        $attempts = (int) $row['receipt_send_attempts'] + 1;

        // Atomically claim the row into a leased `sending` state before the
        // actual email goes out. A concurrent worker or a redelivered MQ message
        // finds 0 affected rows and skips, so the Art. 11a(4) durable-medium
        // email is not sent twice.
        $lease = $this->claim($requestId, $attempts, $row['receipt_next_send_at'] ?? null);
        if ($lease === null) {
            return;
        }

        $storeId = (int) $row['store_id'];
        $locale  = (string) $row['locale'];

        // Every claim counts as an attempt before the send starts, so a send that stops the worker each time (killed,
        // out of memory) still uses up the attempts the retry schedule allows.
        if ($this->isBeyondTheLastAttempt($attempts)) {
            $this->markPermanent(
                $requestId,
                $attempts,
                $lease,
                new \RuntimeException('The receipt send stopped before it finished on every allowed attempt.'),
                $storeId,
            );
            return;
        }

        try {
            // The email transport resolves a frontend-area template. Consumers run
            // in a neutral/CLI area by default — emulate the order's store in the
            // frontend area so the template resolver finds the right asset, and so
            // the request's own locale drives the translations.
            $this->mailScope->run($storeId, $locale, function () use ($row, $requestId, $attempts, $lease, $storeId, $locale): void {
                $dto = $this->builder->build($requestId);
                $computed = null;
                $verifyUrl = '';

                // Hash validation is Pro-only (forensic tamper-evidence). When
                // ContentHasherInterface is unbound (module-only install) or the row
                // has no stored hash, skip both the equality check and the verify
                // URL — the email's integrity-hash card is hidden via {{depend}}.
                if ($this->hasher !== null && (string) $row['content_hash'] !== '') {
                    $computed = $this->hasher->hash($dto);
                    if (!hash_equals((string) $row['content_hash'], $computed)) {
                        throw new ReceiptBuilderException(
                            new Phrase('Receipt hash mismatch for request %1', [$requestId]),
                        );
                    }
                    $verifyUrl = $this->headlessUrl->receiptVerify($storeId, $requestId, $computed)
                        ?? $this->verifyPageUrl($storeId, $requestId, $computed);
                }

                if (!$this->emailConfig->isEnabled(EmailConfig::TYPE_RECEIPT, $storeId)) {
                    // Receipt is still generated and stored — only the email send is gated.
                    $this->markSent($requestId, $attempts, $lease, (string) $row['customer_email']);
                    return;
                }
                $bcc = $this->emailConfig->getBccCsv(EmailConfig::TYPE_RECEIPT, $storeId);

                $this->transport->send(
                    toEmail: (string) $row['customer_email'],
                    bccCsv: $bcc,
                    vars: [
                        'request_increment_id' => (string) ($row['increment_id'] ?? ''),
                        'order_increment_id' => (string) $dto->order['increment_id'],
                        'consumer_name'      => (string) $dto->consumer['name'],
                        'refund_total'       => (string) $dto->refund['total'],
                        'verify_url'         => $verifyUrl,
                        'content_hash'       => $computed ?? '',
                    ],
                    locale: $locale,
                    storeId: $storeId,
                    requestId: $requestId,
                );

                $this->markSent($requestId, $attempts, $lease, (string) $row['customer_email']);
            });
        } catch (ReceiptBuilderException $e) {
            $this->markPermanent($requestId, $attempts, $lease, $e, $storeId);
        } catch (MailException | \RuntimeException $e) {
            $this->scheduleRetryOrPermanent($requestId, $attempts, $lease, $e, $storeId);
        } catch (\Throwable $e) {
            $this->scheduleRetryOrPermanent($requestId, $attempts, $lease, $e, $storeId);
        }
    }

    /**
     * Link to the Magento verify page of the request's store view, or of the default store view when the request
     * carries no store view (store id 0, an order of a deleted store view). The link names that store view also
     * where store views share one base URL without store codes in URLs (`___store`), and takes that store view's
     * vanity front name.
     *
     * @param int $storeId
     * @param int $requestId
     * @param string $hash
     * @return string
     */
    private function verifyPageUrl(int $storeId, int $requestId, string $hash): string
    {
        $store = $storeId > 0
            ? $this->storeManager->getStore($storeId)
            : ($this->storeManager->getDefaultStoreView() ?? $this->storeManager->getStore($storeId));
        $params = [
            'request_id' => $requestId,
            'hash' => $hash,
            '_scope' => $store,
            '_scope_to_url' => true,
        ];
        if ($store->isFrontUrlSecure()) {
            $params['_secure'] = true;
        }
        return $this->routeResolver->rewriteCanonical(
            $this->url->getUrl(RouteResolver::CANONICAL_FRONT_NAME . '/verify/index', $params),
            (int) $store->getId(),
        );
    }

    /**
     * Whether staff queued this send with Resend Receipt.
     *
     * @param array $row
     * @return bool
     */
    private function isStaffResend(array $row): bool
    {
        return (int) ($row[RequestInterface::RECEIPT_RESEND_REQUESTED] ?? 0) === 1;
    }

    /**
     * Whether the request was submitted before the window in which receipts are sent automatically.
     *
     * @param array $row
     * @return bool
     */
    private function isOutsideAutoSendWindow(array $row): bool
    {
        return (string) $row['submitted_at'] < ReceiptAutoSendWindow::oldestSubmittedAt(time());
    }

    /**
     * Load row.
     *
     * @param int $requestId
     * @return ?array
     */
    private function loadRow(int $requestId): ?array
    {
        $conn = $this->resource->getConnection();
        $select = $conn->select()
            ->from($this->resource->getTableName(self::TABLE_REQUEST))
            ->where('request_id = ?', $requestId);
        $row = $conn->fetchRow($select);
        return $row ?: null;
    }

    /**
     * Claim.
     *
     * Atomically move a claimable row into the leased `sending` state. Returns
     * the lease only to the single worker whose conditional UPDATE matched; every
     * other concurrent or redelivered attempt gets 0 affected rows and null.
     *
     * The lease also identifies this claim: it is later than the due time the row
     * carries when it is claimed, and the claim applies only while the row still
     * carries the due time this worker read. Resend Receipt never moves the due
     * time back, so a claim after a Resend never repeats the lease of a send that
     * is still running.
     *
     * @param int $requestId
     * @param int $attempts
     * @param string|null $dueAt the row's `receipt_next_send_at` as read
     * @return string|null the lease written, or null when another worker has the row
     */
    private function claim(int $requestId, int $attempts, ?string $dueAt): ?string
    {
        $leaseUntil = gmdate('Y-m-d H:i:s', max(
            time() + self::CLAIM_LEASE_SECONDS,
            $dueAt === null ? 0 : (int) strtotime($dueAt . ' UTC') + 1,
        ));
        $affected = $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE_REQUEST),
            [
                'receipt_status'        => 'sending',
                'receipt_send_attempts' => $attempts,
                'receipt_next_send_at'  => $leaseUntil,
            ],
            [
                'request_id = ?'        => $requestId,
                'receipt_status IN (?)' => self::CLAIMABLE_STATUSES,
            ] + ($dueAt === null ? ['receipt_next_send_at IS NULL'] : ['receipt_next_send_at = ?' => $dueAt]),
        );
        return (int) $affected === 1 ? $leaseUntil : null;
    }

    /**
     * Whether the previous attempt was the last one the retry schedule allows.
     *
     * @param int $attempts this attempt
     * @return bool
     */
    private function isBeyondTheLastAttempt(int $attempts): bool
    {
        return $attempts > 1 && $this->scheduler->next(
            $attempts - 1,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $this->maxRetryAttempts(),
        ) === null;
    }

    /**
     * The condition of an update that applies only while the row is still the one this worker claimed: staff may
     * have reset it with Resend Receipt meanwhile, and then the queued Resend owns it, under a lease of its own.
     *
     * @param int $requestId
     * @param int $attempts
     * @param string $lease the lease this worker's claim wrote
     * @return array<string, mixed>
     */
    private function claimedRow(int $requestId, int $attempts, string $lease): array
    {
        return [
            'request_id = ?'            => $requestId,
            'receipt_status = ?'        => 'sending',
            'receipt_send_attempts = ?' => $attempts,
            'receipt_next_send_at = ?'  => $lease,
        ];
    }

    /**
     * Mark sent. The sent event is recorded also when staff reset the row meanwhile: this email did go out.
     *
     * @param int $requestId
     * @param int $attempts
     * @param string $lease
     * @param string $toEmail
     * @return void
     */
    private function markSent(int $requestId, int $attempts, string $lease, string $toEmail): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE_REQUEST),
            [
                'receipt_status'        => 'sent',
                'receipt_send_attempts' => $attempts,
                'receipt_next_send_at'  => null,
                'receipt_last_error'    => null,
                RequestInterface::RECEIPT_RESEND_REQUESTED => 0,
                'acknowledged_at'       => gmdate('Y-m-d H:i:s'),
            ],
            $this->claimedRow($requestId, $attempts, $lease),
        );
        $this->eventManager->dispatch('mageme_eu_withdrawal_audit_receipt_sent', [
            'request_id' => $requestId,
            'email'      => $toEmail,
            'attempts'   => $attempts,
        ]);
    }

    /**
     * Mark permanent. Nothing is alerted or recorded when staff reset the row meanwhile. The failure is recorded
     * before the alert, which may throw.
     *
     * @param int $requestId
     * @param int $attempts
     * @param string $lease
     * @param \Throwable $e
     * @param int $storeId
     * @return void
     */
    private function markPermanent(int $requestId, int $attempts, string $lease, \Throwable $e, int $storeId): void
    {
        $affected = $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE_REQUEST),
            [
                'receipt_status'        => 'failed_permanent',
                'receipt_send_attempts' => $attempts,
                'receipt_next_send_at'  => null,
                'receipt_last_error'    => substr($e->getMessage(), 0, 500),
                RequestInterface::RECEIPT_RESEND_REQUESTED => 0,
            ],
            $this->claimedRow($requestId, $attempts, $lease),
        );
        if ((int) $affected === 0) {
            return;
        }
        $this->eventManager->dispatch('mageme_eu_withdrawal_audit_receipt_failed', [
            'request_id'   => $requestId,
            'error_class'  => get_class($e),
            'attempts'     => $attempts,
            'is_permanent' => true,
        ]);
        $this->alerter->alert($requestId, $storeId);
    }

    /**
     * Configured maximum delivery attempts (1-10, default 3).
     *
     * @return int
     */
    private function maxRetryAttempts(): int
    {
        $value = (int) $this->scopeConfig->getValue(self::XML_RETRY_ATTEMPTS);
        return $value > 0 ? min(10, $value) : 3;
    }

    /**
     * Schedule retry or permanent.
     *
     * @param int $requestId
     * @param int $attempts
     * @param string $lease
     * @param \Throwable $e
     * @param int $storeId
     * @return void
     */
    private function scheduleRetryOrPermanent(int $requestId, int $attempts, string $lease, \Throwable $e, int $storeId): void
    {
        $next = $this->scheduler->next(
            $attempts,
            new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            $this->maxRetryAttempts(),
        );
        if ($next === null) {
            $this->markPermanent($requestId, $attempts, $lease, $e, $storeId);
            return;
        }
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE_REQUEST),
            [
                'receipt_status'        => 'failed_retry',
                'receipt_send_attempts' => $attempts,
                'receipt_next_send_at'  => $next->format('Y-m-d H:i:s'),
                'receipt_last_error'    => substr($e->getMessage(), 0, 500),
            ],
            $this->claimedRow($requestId, $attempts, $lease),
        );
    }
}
