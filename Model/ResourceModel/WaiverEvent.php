<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class WaiverEvent extends AbstractDb
{
    /**
     * Construct.
     *
     * @return void
     */
    protected function _construct(): void
    {
        $this->_init('mm_eu_withdrawal_waiver_event', 'event_id');
    }

    /**
     * Lock the cart line's row until the current transaction ends.
     *
     * Waiver records of one cart line are written under this lock, so a transaction that takes it sees every record
     * an earlier holder committed.
     *
     * @param int $quoteItemId
     * @return void
     */
    public function lockCartLine(int $quoteItemId): void
    {
        $connection = $this->getConnection();
        $connection->fetchOne(
            $connection->select()
                ->from($this->getTable('quote_item'), ['item_id'])
                ->where('item_id = ?', $quoteItemId)
                ->forUpdate(true)
        );
    }
}
