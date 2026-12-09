define([
    'jquery',
    'ko',
    'uiComponent',
    'Magento_Checkout/js/model/step-navigator',
    'Magento_Ui/js/modal/alert',
    'mage/translate',
], function ($, ko, Component, stepNavigator, alert, $t) {
    'use strict';

    /**
     * Digital-content waiver checkout step (Art. 16(m) Directive 2011/83/EU).
     *
     * Registers itself with `step-navigator` only when the cart actually
     * contains digital items, so non-digital carts never see the step in
     * the progress bar. When registered, sits between Shipping (sortOrder
     * 10) and Review-Payments (sortOrder 30).
     *
     * Each cart item rendered in the step carries a `waiver_text_hash`
     * fetched from the `Controller\Withdraw\Waiver\Context` endpoint —
     * `saveAndProceed` posts it back to `Save` so the merchant has a
     * tamper-evident audit trail of exactly which legal text the customer
     * consented to.
     */
    return Component.extend({
        defaults: {
            template: 'MageMe_EUWithdrawal/checkout/waiver',
            contextUrl: null,
            saveUrl: null,
            revokeUrl: null,
            hasDigitalContent: false,
            stepCode: 'eu-withdrawal-waiver-step',
            stepTitle: 'Digital content waiver',
            stepSortOrder: 15,
        },

        initialize: function () {
            this._super();
            this.items = ko.observableArray([]);
            this.consentExpress = ko.observable(false);
            this.lossAck = ko.observable(false);
            this.consentText = ko.observable('');
            this.acknowledgmentText = ko.observable('');
            this.loaded = ko.observable(false);
            this.isVisible = ko.observable(false);
            this.registered = false;
            this.requests = $.Deferred().resolve().promise();
            this.revokeOwed = false;
            this.revokeRetries = 0;
            this.contextQueued = false;

            // Unticking either box withdraws a consent the customer may have given
            // already; the server records the revoke only where a consent exists.
            this.consentExpress.subscribe((checked) => {
                if (!checked) {
                    this.revokeConsent();
                } else {
                    this.retryRevoke();
                }
            });
            this.lossAck.subscribe((checked) => {
                if (!checked) {
                    this.revokeConsent();
                } else {
                    this.retryRevoke();
                }
            });
            // A new page load shows both boxes unticked: what the customer sees is what
            // counts, so the step shown with a box unticked withdraws an earlier consent.
            this.isVisible.subscribe((visible) => {
                if (visible && !(this.consentExpress() && this.lossAck())) {
                    this.revokeConsent();
                } else if (visible) {
                    this.retryRevoke();
                }
                if (visible) {
                    this.refreshContext();
                }
            });

            // The words for the cart follow the billing country unless the cart holds a waiver: once the address
            // is saved, or Place Order is refused, the step is shown again when the cart holds no waiver.
            $(document).on('ajaxComplete', (event, xhr, settings) => this.afterCheckoutRequest(xhr, settings));

            var self = this;
            this.canProceed = ko.computed(function () {
                return self.loaded()
                    && self.consentText() !== ''
                    && self.acknowledgmentText() !== ''
                    && self.consentExpress()
                    && self.lossAck()
                    && self.items().length > 0;
            });

            // Register before the progress bar picks the first step, using the
            // server-computed flag. `loadContext` still runs to populate the
            // consent texts/hashes (and registers as a fallback if the flag is
            // absent but the cart does carry digital items).
            if (this.hasDigitalContent) {
                this.registerStep();
            }
            this.loadContext();
            return this;
        },

        registerStep: function () {
            if (this.registered) { return; }
            stepNavigator.registerStep(
                this.stepCode,
                null,
                $t(this.stepTitle),
                this.isVisible,
                $.proxy(this.navigate, this),
                this.stepSortOrder
            );
            this.registered = true;
        },

        loadContext: function () {
            var self = this;
            $.getJSON(this.contextUrl)
                .done(function (resp) {
                    self.applyContext(resp);
                    self.loaded(true);
                    if (self.items().length > 0 && !self.registered) {
                        self.registerStep();
                    }
                });
        },

        /**
         * Shows the step when the customer reaches it through the browser history; the step fetches the words for
         * the cart whenever it is shown.
         */
        navigate: function () {
            this.isVisible(true);
        },

        /**
         * Shows the consent and acknowledgment texts Save records and hashes:
         * every item carries the same pair for the store locale and billing
         * country, so the step must not word them itself. The ticks belong to
         * the words beside them: other words clear both boxes, which withdraws
         * the waiver, and the same words keep them.
         */
        applyContext: function (resp) {
            const items = resp.items || [];
            const [first = {}] = items;
            const consentText = first.consent_text || '';
            const acknowledgmentText = first.acknowledgment_text || '';
            if (consentText !== this.consentText() || acknowledgmentText !== this.acknowledgmentText()) {
                this.consentExpress(false);
                this.lossAck(false);
            }
            this.items(items);
            this.consentText(consentText);
            this.acknowledgmentText(acknowledgmentText);
        },

        /**
         * After the billing address was saved, or Place Order was refused, asks the server whether the cart still
         * holds a waiver. When it does not, both boxes are cleared, which withdraws it, and the customer is brought
         * back to this step: told that the text changed when the words for the cart did, else shown the refusal of
         * the server.
         */
        afterCheckoutRequest: function (xhr, settings) {
            const url = (settings && settings.url) || '';
            const addressSaved = /\/billing-address(\?|$)/.test(url) && xhr.status < 400;
            const orderRefused = /\/payment-information(\?|$)/.test(url) && xhr.status >= 400;
            if (!this.registered || this.isVisible() || !(addressSaved || orderRefused)) {
                return;
            }
            const { message = '', parameters = [] } = (orderRefused && xhr.responseJSON) || {};
            const refusal = message.replace(/%(\d+)/g, (placeholder, n) => parameters[n - 1] ?? placeholder);
            $.getJSON(this.contextUrl).done((resp) => {
                if ((resp.items || []).length === 0 || resp.accepted !== false) {
                    return;
                }
                const [fresh] = resp.items;
                const wordsChanged = fresh.consent_text !== this.consentText()
                    || fresh.acknowledgment_text !== this.acknowledgmentText();
                this.applyContext(resp);
                this.consentExpress(false);
                this.lossAck(false);
                stepNavigator.navigateTo(this.stepCode);
                if (wordsChanged) {
                    alert({ content: $t('The consent text has changed for your billing country. Please read it and confirm again.') });
                } else if (refusal !== '') {
                    alert({ content: $('<div>').text(refusal).html() });
                }
            });
        },

        saveAndProceed: function () {
            if (!this.canProceed()) { return; }
            var self = this;
            // The hash is jurisdiction-bound and the address commit races with
            // step entry — fetch the freshest context and post its hashes in
            // one go instead of trusting the copy cached at navigation time.
            // When the texts changed meanwhile, the customer has not seen the
            // new ones: show them and ask for both confirmations again. The
            // texts are compared, not the hash: the hash also covers the billing
            // country, which is often set only after the step was shown.
            const shownConsent = self.consentText();
            const shownAcknowledgment = self.acknowledgmentText();
            $.getJSON(this.contextUrl)
                .done(function (resp) {
                    const [fresh = {}] = resp.items || [];
                    self.applyContext(resp);
                    if (fresh.consent_text !== shownConsent || fresh.acknowledgment_text !== shownAcknowledgment) {
                        self.consentExpress(false);
                        self.lossAck(false);
                        alert({ content: $t('The consent text has changed for your billing country. Please read it and confirm again.') });
                        return;
                    }
                    self.postConsent();
                })
                .fail(function () {
                    alert({ content: $t('Waiver could not be saved. Please retry.') });
                });
        },

        /**
         * Sends a request once every request sent before it has finished, so the
         * server receives the customer's actions in the order they were made.
         */
        enqueue: function (send) {
            const result = $.Deferred();
            this.requests.always(() => {
                send().done(result.resolve).fail(result.reject);
            });
            this.requests = result.promise();
            return this.requests;
        },

        /**
         * Withdraws the waiver; on the step shown, the words for the cart are fetched once the revoke is done, so the
         * customer ticks again beside the words a new waiver records.
         */
        revokeConsent: function () {
            this.enqueue(() => this.postRevoke());
            if (this.isVisible()) {
                this.refreshContext();
            }
        },

        /**
         * Shows the words for the cart once every request sent before has finished. Boxes the new words clear do not
         * queue another fetch.
         */
        refreshContext: function () {
            if (this.contextQueued) {
                return;
            }
            this.contextQueued = true;
            this.enqueue(() => $.getJSON(this.contextUrl)
                .done((resp) => this.applyContext(resp))
                .always(() => {
                    this.contextQueued = false;
                }));
        },

        /**
         * A revoke that failed is not something the customer did, so it is
         * retried quietly: twice after a short wait, then whenever the step is
         * shown or a box changes again, until it succeeds or a consent is saved.
         */
        retryRevoke: function () {
            if (this.revokeOwed) {
                this.enqueue(() => (this.revokeOwed ? this.postRevoke() : $.when()));
            }
        },

        postRevoke: function () {
            return $.ajax({
                url: this.revokeUrl,
                method: 'POST',
                contentType: 'application/json',
                data: '{}',
            })
                .done(() => {
                    this.revokeOwed = false;
                    this.revokeRetries = 0;
                })
                .fail(() => {
                    this.revokeOwed = true;
                    if (this.revokeRetries < 2) {
                        this.revokeRetries += 1;
                        setTimeout(() => this.retryRevoke(), 1000 * 3 ** (this.revokeRetries - 1));
                    }
                });
        },

        postConsent: function () {
            const payload = {
                consent_express: this.consentExpress(),
                loss_ack: this.lossAck(),
                items: this.items().map(({ quote_item_id, waiver_text_hash }) => ({ quote_item_id, waiver_text_hash })),
            };
            this.enqueue(() => {
                this.revokeOwed = false;
                return $.ajax({
                    url: this.saveUrl,
                    method: 'POST',
                    contentType: 'application/json',
                    data: JSON.stringify(payload),
                })
                    .done(() => {
                        // stepNavigator.next() handles isVisible toggling for us:
                        // it hides every currently-visible step and shows the next.
                        if (this.canProceed()) {
                            stepNavigator.next();
                        }
                    })
                    .fail(() => {
                        alert({ content: $t('Waiver could not be saved. Please retry.') });
                    });
            });
        },
    });
});
