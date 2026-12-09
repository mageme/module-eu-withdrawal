<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\Request;

use MageMe\EUWithdrawal\Model\Customer\CustomerIdentity;

/**
 * One withdrawal submission as the caller received it. Items, reasons and seal answers may be raw:
 * WithdrawalSubmissionService normalizes them. Email and name count only for a guest who is not
 * bound to the order; a customer files under the account, a bound guest under the order.
 */
class SubmitCommand
{
    /**
     * @param array<mixed> $items order_item_id => qty
     * @param array<mixed> $itemReasons order_item_id => {code?, text?}
     * @param array<mixed> $sealAnswers subject order_item_id => 1 (opened) | 0 (intact)
     * @param array<string, mixed> $extensionData passed to `request_create_after` as `extension_data`
     * @param int|null $orderEntityId for a signed-in customer: the entity ID of the order the caller already resolved,
     *     so an order number used twice is not resolved again; the customer must still own that order. A guest's
     *     order comes from the identity's binding, never from this field.
     */
    public function __construct(
        public readonly string $orderNumber,
        public readonly string $email,
        public readonly string $name,
        public readonly array $items,
        public readonly array $itemReasons,
        public readonly array $sealAnswers,
        public readonly CustomerIdentity $identity,
        public readonly string $ip,
        public readonly ?string $userAgent,
        public readonly string $locale,
        public readonly ?string $referrerHost,
        public readonly array $extensionData = [],
        public readonly ?int $orderEntityId = null,
    ) {
    }
}
