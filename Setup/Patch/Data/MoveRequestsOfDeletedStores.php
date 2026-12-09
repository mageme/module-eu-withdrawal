<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Setup\Patch\Data;

use MageMe\EUWithdrawal\Model\Store\DeletedStoreRequestMover;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Requests of store views deleted before this version move to the default store view of the shop; the
 * website they belonged to is no longer known.
 */
class MoveRequestsOfDeletedStores implements DataPatchInterface
{
    /**
     * Constructor.
     *
     * @param DeletedStoreRequestMover $mover
     */
    public function __construct(private readonly DeletedStoreRequestMover $mover)
    {
    }

    /**
     * Get dependencies.
     *
     * @return array
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * Get aliases.
     *
     * @return array
     */
    public function getAliases(): array
    {
        return [];
    }

    /**
     * Apply.
     *
     * @return self
     */
    public function apply(): self
    {
        $this->mover->moveMissing(null);

        return $this;
    }
}
