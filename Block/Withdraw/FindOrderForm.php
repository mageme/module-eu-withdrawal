<?php
/**
 * Copyright © MageMe. All rights reserved.
 * See LICENSE for license terms, or https://mageme.com/license.
 */
declare(strict_types=1);

namespace MageMe\EUWithdrawal\Block\Withdraw;

use MageMe\EUWithdrawal\Api\Lookup\GuestLookupConfirmationInterface;
use MageMe\EUWithdrawal\Model\Frontend\PeriodDaysConfigReader;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Magento\ReCaptchaUi\Block\ReCaptcha;

class FindOrderForm extends Template
{
    public const LAYOUT_NAME = 'mageme_eu_withdrawal.find_order_form';

    public const LOOKUP_SENT_TEMPLATE = 'MageMe_EUWithdrawal::withdraw/step1a_lookup_sent.phtml';

    /**
     * Constructor.
     *
     * @param Context $context
     * @param PeriodDaysConfigReader $periodDays
     * @param GuestLookupConfirmationInterface $lookupConfirmation
     * @param array $data
     */
    public function __construct(
        Context $context,
        private readonly PeriodDaysConfigReader $periodDays,
        private readonly GuestLookupConfirmationInterface $lookupConfirmation,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Configured withdrawal-period length in days, shown in customer-facing copy.
     *
     * @return int
     */
    public function getWithdrawalPeriodDays(): int
    {
        return $this->periodDays->getDays();
    }

    /**
     * Render the storefront reCAPTCHA widget for the guest lookup form.
     *
     * Active only when an admin has chosen a captcha type for the
     * `mageme_eu_withdrawal_lookup` key under Stores → Configuration →
     * Security → Google reCAPTCHA Storefront. The matching predispatch
     * observer (`Observer\ReCaptchaLookupObserver`) validates the token
     * server-side. Returns an empty string on any layout/render failure
     * so a misconfigured captcha never blocks the lookup form from
     * rendering.
     *
     * @return string
     */
    public function renderReCaptcha(): string
    {
        try {
            $block = $this->getLayout()->createBlock(
                ReCaptcha::class,
                'mageme_eu_withdrawal_recaptcha_lookup',
                [
                    'data' => [
                        'recaptcha_for' => 'mageme_eu_withdrawal_lookup',
                        'jsLayout' => [
                            'components' => [
                                'recaptcha' => [
                                    'component' => 'Magento_ReCaptchaFrontendUi/js/reCaptcha',
                                ],
                            ],
                        ],
                    ],
                ],
            );
            $block->setTemplate('Magento_ReCaptchaFrontendUi::recaptcha.phtml');
            return $block->toHtml();
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Get form action.
     *
     * @return string
     */
    public function getFormAction(): string
    {
        // Step 1a posts to a dedicated lookup endpoint that verifies the
        // email+order_id pair with anti-enumeration timing before letting the
        // guest reach step 2. Raw `/index?order_id=X` would skip the check.
        return $this->getUrl('withdraw-contract/withdraw/lookup');
    }

    /**
     * Is lookup failed.
     *
     * @return bool
     */
    public function isLookupFailed(): bool
    {
        return (string) $this->getRequest()->getParam('lookup', '') === 'fail';
    }

    /**
     * The lookup answered that a confirmation link was mailed, if the number and email match an order, while any
     * website requires the email confirmation (an order of a deleted store view needs it from every website then).
     *
     * @return bool
     */
    public function isConfirmationSent(): bool
    {
        return (string) $this->getRequest()->getParam('lookup', '') === 'sent'
            && $this->lookupConfirmation->isRequiredOnAnyWebsite();
    }

    /**
     * The lookup was refused as over the per-IP attempt limit.
     *
     * @return bool
     */
    public function isLookupThrottled(): bool
    {
        return (string) $this->getRequest()->getParam('lookup', '') === 'throttled';
    }

    /**
     * The Check Your Inbox template after a lookup that mailed a confirmation link, otherwise the configured one.
     *
     * @return string
     */
    public function getTemplate()
    {
        return $this->isConfirmationSent() ? self::LOOKUP_SENT_TEMPLATE : parent::getTemplate();
    }

    /**
     * Hint shown with every failed lookup, whatever the cause, so the answer does not tell an order out of the
     * withdrawal scope from a wrong order number or email. The template turns the text between %1 and %2 into a link
     * to getSupportUrl().
     *
     * @return string
     */
    public function getLookupFailureHint(): string
    {
        return (string) __('If you cannot withdraw from this order online, please %1contact us%2.');
    }

    /**
     * Get support url.
     *
     * @return string
     */
    public function getSupportUrl(): string
    {
        return $this->getUrl('contact');
    }
}
