<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Setup\Patch\Data;

use MageMe\EUWithdrawal\Model\Waiver\WaiverEventWriter;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

/**
 * Packs the client IP of waiver events that still hold it as text.
 *
 * A packed address is 4 or 16 bytes long, and some packed values read as valid
 * address text (the bytes of 49.58.58.49 spell "1::1"), so values of those two
 * lengths are never converted. A 16-character text may also be an IPv6 address
 * cut to the column width, which cannot be told from a complete one, so it is
 * kept as stored. Anything that is not an address is kept as well.
 */
class PackWaiverEventIps implements DataPatchInterface
{
    private const BATCH_SIZE = 1000;

    private const PACKED_LENGTHS = [4, 16];

    /**
     * Constructor.
     *
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(private readonly ModuleDataSetupInterface $moduleDataSetup)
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
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable(WaiverEventWriter::TABLE);
        $lastId = 0;

        do {
            $rows = $connection->fetchPairs(
                $connection->select()
                    ->from($table, ['event_id', 'ip'])
                    ->where('event_id > ?', $lastId)
                    ->where('ip IS NOT NULL')
                    ->order('event_id ASC')
                    ->limit(self::BATCH_SIZE),
            );
            foreach ($rows as $eventId => $ip) {
                $lastId = (int) $eventId;
                $packed = $this->packText((string) $ip);
                if ($packed !== null) {
                    $connection->update($table, ['ip' => $packed], ['event_id = ?' => $lastId, 'ip = ?' => $ip]);
                }
            }
        } while (count($rows) === self::BATCH_SIZE);

        return $this;
    }

    /**
     * The packed form of a stored text address, or null when the value is to be kept.
     *
     * @param string $stored
     * @return string|null
     */
    private function packText(string $stored): ?string
    {
        if (in_array(strlen($stored), self::PACKED_LENGTHS, true)
            || filter_var($stored, FILTER_VALIDATE_IP) === false
        ) {
            return null;
        }
        $packed = inet_pton($stored);
        return $packed === false ? null : $packed;
    }
}
