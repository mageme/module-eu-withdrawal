<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Block\Withdraw;

use MageMe\EUWithdrawal\Model\Frontend\SelectionModeConfig;
use Magento\Framework\View\Element\Template;

class ProgressStepper extends Template
{
    private const STEPS = [
        1 => ['title' => 'Find Order',         'subtitle' => 'Enter your order number and email'],
        2 => ['title' => 'Select Items',       'subtitle' => 'Choose the items you want to withdraw'],
        3 => ['title' => 'Review & Confirm',   'subtitle' => 'Review your withdrawal details and confirm'],
        4 => ['title' => 'Request Submitted',  'subtitle' => "We'll confirm your request by email"],
    ];

    private const STEP2_SUBTITLE_FULL_ORDER = 'Review the items in your withdrawal';

    private const STEP_SUBMITTED = 4;

    /**
     * Constructor.
     *
     * @param Template\Context $context
     * @param SelectionModeConfig $selectionMode
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly SelectionModeConfig $selectionMode,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Get active step.
     *
     * @return int
     */
    public function getActiveStep(): int
    {
        $raw = (int) $this->getData('active_step');
        if ($raw < 1 || $raw > 4) {
            return 1;
        }
        return $raw;
    }

    /**
     * Get the order-search page URL — the destination behind step 1.
     *
     * @return string
     */
    public function getOrderSearchUrl(): string
    {
        return $this->getUrl('withdraw-contract');
    }

    /**
     * @return array<int, array{number:int, title:string, subtitle:string, status:string, navigable:bool}>
     */
    public function getSteps(): array
    {
        $active = $this->getActiveStep();
        $fullOrder = $this->selectionMode->isFullOrderMode($this->orderStoreId());
        $out = [];
        foreach (self::STEPS as $n => $meta) {
            $status = match (true) {
                $n < $active  => 'done',
                $n === $active => 'active',
                default        => 'upcoming',
            };
            $subtitle = $n === 2 && $fullOrder ? self::STEP2_SUBTITLE_FULL_ORDER : $meta['subtitle'];
            $out[] = [
                'number' => $n,
                'title' => $meta['title'],
                'subtitle' => $subtitle,
                'status' => $status,
                'navigable' => $this->isNavigable($n, $active),
            ];
        }
        return $out;
    }

    /**
     * No steps on the Check Your Inbox page: the withdrawal continues from the emailed link, not on that page.
     *
     * @return string
     */
    protected function _toHtml(): string
    {
        $lookupForm = $this->getLayout()->getBlock(FindOrderForm::LAYOUT_NAME);
        if ($lookupForm instanceof FindOrderForm && $lookupForm->isConfirmationSent()) {
            return '';
        }
        return parent::_toHtml();
    }

    /**
     * Store of the order the page's item selector shows; null on pages without one.
     *
     * @return ?int
     */
    private function orderStoreId(): ?int
    {
        $selector = $this->getLayout()->getBlock(ItemSelector::LAYOUT_NAME);
        return $selector instanceof ItemSelector ? $selector->getOrderStoreId() : null;
    }

    /**
     * A step can be revisited once it is behind the customer, and never after the request is submitted.
     *
     * @param int $number
     * @param int $active
     * @return bool
     */
    private function isNavigable(int $number, int $active): bool
    {
        return $number < $active && $active < self::STEP_SUBMITTED;
    }
}
