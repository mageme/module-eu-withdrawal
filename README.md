# MageMe EU Withdrawal for Magento 2

> EU withdrawal button for Magento 2 — the consumer right-of-withdrawal flow
> required under Article 11a of the
> [Consumer Rights Directive (2011/83/EU)](https://eur-lex.europa.eu/eli/dir/2011/83/oj) as amended
> by [Directive (EU) 2023/2673](https://eur-lex.europa.eu/eli/dir/2023/2673/oj).

[![Latest Version](https://img.shields.io/packagist/v/mageme/module-eu-withdrawal.svg?style=flat-square)](https://packagist.org/packages/mageme/module-eu-withdrawal)
[![Downloads](https://img.shields.io/packagist/dt/mageme/module-eu-withdrawal.svg?style=flat-square)](https://packagist.org/packages/mageme/module-eu-withdrawal)
[![Magento](https://img.shields.io/badge/Magento-2.4.4%20–%202.4.9-EE672F.svg?style=flat-square)](https://magento.com)
[![PHP](https://img.shields.io/badge/PHP-8.1%20%7C%208.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777BB4.svg?style=flat-square)](https://php.net)
[![License](https://img.shields.io/badge/license-MageMe%20EULA-blue.svg?style=flat-square)](https://mageme.com/license/)

The Magento 2 withdrawal button your EU storefront needs — a storefront-ready, guided flow (find order → select items → review & confirm) with durable-medium receipt emails and Annex I content in 22 EU locales. It runs on Luma and Breeze out of the box, with companion modules for Hyvä and Hyvä Checkout.

It adds only the legal withdrawal step required under Art. 11a, and works alongside your existing RMA / refund process rather than replacing it.

**[Live demo — try the guest flow](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/guest?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=hero)** · **[Documentation](https://eu-withdrawal.docs.mageme.com)** · **[Get Pro features](https://mageme.com/magento-2-withdrawal-button-extension.html?utm_source=github&utm_medium=readme&utm_campaign=euw-pro&utm_content=hero)**

![Withdrawal button on the order page — shown automatically once the order is delivered](https://mageme.com/media/extensions/eu-withdrawal/euw-130-order-view.png)

[![Watch on YouTube — how EU Withdrawal for Magento 2 works](https://mageme.com/media/extensions/eu-withdrawal/euw-130-video-poster.png)](https://www.youtube.com/watch?v=BbWvd9qr9rM)

**[Watch the 1.5-minute video on YouTube](https://www.youtube.com/watch?v=BbWvd9qr9rM)** — the customer finds the order with the order number and email, picks the items, confirms and gets an email receipt; your team approves the request and refunds it with a standard credit memo.

---

## What it does

- **Guided storefront flow** — find order → select items → review & confirm at `/withdraw-contract/`, for registered customers and guests (lookup by order number and the email on the order), with per-item or full-order selection
- **Article 16 exclusions** — presets for custom-made, perishable, sealed-hygiene, sealed audio/video, and digital-content goods, flag the product, then switch the matching rule on in the settings
- **Digital-content waiver at checkout (Art. 16(m))** — express-consent and right-loss acknowledgment step, with matching enforcement on REST/GraphQL and headless orders
- **Eligibility controls** — configurable withdrawal window, handling for orders with no recorded delivery date, merchant-excluded order statuses, and automatic exclusion of canceled orders
- **Scope controls** — limit the self-service flow by country and by customer group (for example, hide it from B2B / wholesale groups while guests and consumers keep it)
- **Durable-medium receipt** — confirmation email with a frozen snapshot of the legal text shown to the consumer
- **Annex I in 22 EU locales** — pre-contractual notice and model withdrawal form, verbatim EUR-Lex translations where available, theme-overridable per locale
- **Pro-rata refund calculation** — Art. 13(2)/14(2) totals (with order-level adjustments) shown in the admin and added to the order timeline; calculation only — it does not replace Magento's credit-memo / refund processing
- **Reimbursement tracking** — each approved request tracks its 14-day refund deadline (Art. 13(1)) with a due / withheld / overdue / refunded state and a credit-memo link, a daily overdue digest emailed to admins, the option to withhold a refund until the goods come back and resume it later, and a "mark refund as paid" action for refunds issued outside Magento (bank transfer or elsewhere) — after which no second refund can be raised
- **Headless-ready** — Headless Storefront settings send the links in customer emails to your own storefront; the REST and GraphQL API for the whole withdrawal comes in two [Pro add-ons](#headless-storefronts--rest-and-graphql-api-pro)
- **Admin grid and workflow** — filterable request list, status changes (approve / deny / cancel), order-timeline notes, column controls, and CSV export

## Live demo

Start with the [guest withdrawal flow](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/guest?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=demo-intro): find an order by order number and email, select items, and submit the request.

**Storefront**

- [Registered-customer flow](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/withdrawable?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-customer) — opens a demo account and starts from the customer's order page
- [Sealed-item exception](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/try-seal?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-seal) — answer the Art. 16(e) seal question and attach photos (Pro)
- [Bundle withdrawal](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/try-bundle?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-bundle) — item selection and eligibility for a product bundle
- [Email magic-link access](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/magic?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-magic) — open the flow from an emailed one-time link, without signing in (Pro)
- [Completed request, customer view](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/account?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-completed) — an approved and refunded withdrawal as the consumer sees it

**Admin** — opens signed in, no credentials needed

- [Request card](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/admin-r2?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-admin-request) — the same request from the merchant side: refund totals, evidence, and status actions
- [All withdrawal requests](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/admin-grid?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-admin) — filterable grid with the status workflow and CSV export
- [Auto-Approval rules](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/admin-rules?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-autoapprove) and [decision history](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/admin-decisions?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-decisions) — which rule fired on which request (Pro)
- [Audit Log](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/admin-raudit?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-audit) — the tamper-evident hash-chain log of one request (Pro)

**Proof**

- [Verify a submission receipt](https://eu-withdrawal.demo.mageme.com/demo/open/go/alias/verify?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=scenario-verify) — re-check a receipt's SHA-256 hash against the stored snapshot (Pro)
- [Demo mailbox](https://euw-mail.demo.mageme.com/) — durable-medium receipts and magic links exactly as customers receive them

[Browse all demo scenarios](https://eu-withdrawal.demo.mageme.com/?utm_source=github&utm_medium=readme&utm_campaign=euw-demo&utm_content=browse-all) using the demo menu on the right.

## Screenshots

**Storefront — guided withdrawal flow** (find order → select items → review & confirm):

![Storefront withdrawal flow — select items to withdraw with per-item quantity](https://mageme.com/media/extensions/eu-withdrawal/euw-130-select-items.png)

**Admin — manage withdrawal requests** (status workflow, jurisdictions, refund totals, CSV export):

![Admin withdrawal requests grid](https://mageme.com/media/extensions/eu-withdrawal/euw-130-admin-grid.png)

**Durable-medium receipt email** — the confirmation sent to the consumer with a frozen snapshot of the legal text they accepted. *(The **Verify this receipt** button shown here — one-click SHA-256 verification — is a [Pro](https://mageme.com/magento-2-withdrawal-button-extension.html?utm_source=github&utm_medium=readme&utm_campaign=euw-pro&utm_content=receipt-note) add-on.)*

![Durable-medium withdrawal receipt email; the Verify this receipt button shown is a Pro add-on](https://mageme.com/media/extensions/eu-withdrawal/euw-130-receipt-email.png)

## Free vs Pro

| Feature                                                    | Free | [Pro](https://mageme.com/magento-2-withdrawal-button-extension.html?utm_source=github&utm_medium=readme&utm_campaign=euw-pro&utm_content=table-header) |
|------------------------------------------------------------|:----:|:-------------------------------------------:|
| Storefront withdrawal flow                                 | Yes  |                     Yes                     |
| Annex I — 22 EU locales                                    | Yes  |                     Yes                     |
| Durable-medium receipt email                               | Yes  |                     Yes                     |
| Admin grid + status workflow                               | Yes  |                     Yes                     |
| Article 16 exclusion presets                               | Yes  |                     Yes                     |
| Per-item or full-order selection                           | Yes  |                     Yes                     |
| Country & customer-group scope                             | Yes  |                     Yes                     |
| Digital-content waiver (Art. 16(m))                        | Yes  |                     Yes                     |
| Eligibility controls (window, statuses, delivery)          | Yes  |                     Yes                     |
| API / headless waiver enforcement                          | Yes  |                     Yes                     |
| Pro-rata refund calculation                                | Yes  |                     Yes                     |
| Reimbursement deadline tracking & withhold                 | Yes  |                     Yes                     |
| **Receipt Verify** — SHA-256 integrity check of the receipt |  —   |                     Yes                     |
| **Pre-Contract Proof** — immutable per-request Annex I copy |  —   |                     Yes                     |
| **Audit Log** — hash-chain, DB-backed, tamper-evident      |  —   |                     Yes                     |
| **Evidence Pack** — signed, offline-verifiable case export |  —   |                     Yes                     |
| **Magic Link** — email links, lookup confirmed by email   |  —   |                     Yes                     |
| **Seal Photos** — optional intact-seal photos              |  —   |                     Yes                     |
| **Auto-Approval** — rules, optional offline credit memo    |  —   |                     Yes                     |
| **REST + GraphQL API** — the whole withdrawal, headless    |  —   |                     Yes                     |

→ **[Compare tiers and pricing](https://mageme.com/magento-2-withdrawal-button-extension.html?utm_source=github&utm_medium=readme&utm_campaign=euw-pro&utm_content=pricing-cta)**

## Install

```bash
composer require mageme/module-eu-withdrawal
bin/magento module:enable MageMe_EUWithdrawal
bin/magento setup:upgrade
bin/magento cache:flush
```

After installation, enable the module at **Stores → Configuration → MageMe Extensions → EU Withdrawal**.

→ **[Full installation guide and configuration reference](https://eu-withdrawal.docs.mageme.com/get-started/installation)**

On **Luma** and **Breeze** (Swissup) storefronts the base module works out of the box — no extra package required. Only **Hyvä** themes need the companion module below.

### Hyvä storefront

If your storefront runs on a Hyvä theme, install the theme companion alongside this module — it ports the
customer-facing withdrawal flow and order-view integrations to Tailwind + Alpine.js:

```bash
composer require mageme/module-eu-withdrawal-hyva
bin/magento module:enable Hyva_MageMeEUWithdrawal
bin/magento setup:upgrade
```

If you also run **Hyvä Checkout**, add the checkout companion as well — it re-implements the pre-contract Annex I block
and the digital-content waiver step (Art. 16(m)) for Hyvä Checkout's Magewire runtime:

```bash
composer require mageme/module-eu-withdrawal-hyva-checkout
bin/magento module:enable Hyva_MageMeEUWithdrawalCheckout
bin/magento setup:upgrade
```

→ **[Hyvä theme companion](https://github.com/mageme/module-eu-withdrawal-hyva)** · **[Hyvä Checkout companion](https://github.com/mageme/module-eu-withdrawal-hyva-checkout)**

**Updating:** update MageMe Core to 2.2.3 and every EU Withdrawal Pro add-on together with this module; on Hyvä, the theme
companion to 1.2.0 or later, and with Hyvä Checkout the checkout companion to 1.1.2 or later. If a proxy on the same
server (Varnish, a load balancer) sits in front of Magento, set **Stores → Configuration → MageMe Extensions → EU
Withdrawal → Developer → Network → Proxy Provider** and **Trusted Proxies** so the module sees the visitor's address. If your theme overrides `withdraw/step1a_find_order.phtml`, add the too-many-attempts banner from the module's template (`isLookupThrottled()`); the Check Your Inbox screen comes from its own template and needs no change.

## Headless storefronts — REST and GraphQL API (Pro)

A headless storefront (PWA, custom frontend, mobile app) runs the whole withdrawal through two Pro add-ons, with the
same rules and limits as the Magento storefront:

- **EU Withdrawal API** (`mageme/module-eu-withdrawal-api`) — REST: guest order lookup and magic links, a signed-in
  customer's orders, items and eligibility, refund preview, seal photos, filing and cancelling a request, receipt
  check, the checkout pre-contract information and digital-content waiver, and the start-of-performance report.
- **EU Withdrawal GraphQL** (`mageme/module-eu-withdrawal-graph-ql`) — the same operations over GraphQL, except the
  start-of-performance report. Needs the API add-on.

In the base module, **Headless Storefront** settings point the links in customer emails at your storefront instead of
the Magento one.

→ **[EU Withdrawal API reference](https://eu-withdrawal.docs.mageme.com/pro/api)** · **[Headless Storefront settings](https://eu-withdrawal.docs.mageme.com/reference/settings/headless-storefront)**

## Requirements

- **Magento 2.4.4 – 2.4.9** (Open Source / Commerce)
- **PHP 8.1, 8.2, 8.3, 8.4, or 8.5** — match your Magento version's PHP support matrix
- MySQL 8.0+ / MariaDB 10.6+
- **MageMe Core 2.2.3+** — installed by Composer

## Legal disclaimer

This module is provided **AS-IS, without warranty**. It is a **technical implementation** of the workflow described in
[Article 11a of Directive 2011/83/EU](https://eur-lex.europa.eu/eli/dir/2011/83/oj); it is **not legal advice** and has
not been reviewed by EU consumer-law counsel.

The merchant is solely responsible for verifying that this implementation satisfies their jurisdiction's specific
consumer-protection requirements, reviewing bundled translations for accuracy in their target markets, and adapting
Article 16 exclusion presets to their actual catalogue.

### Streaming and SaaS subscriptions — out of scope

This module's Art. 16(m) waiver flow is for **one-time digital content** — extensions, ebooks, courses, software
licences, downloadable templates. It is **not** for ongoing **digital services** (streaming, SaaS subscriptions),
where the waiver may not remove the withdrawal right — a digital-content vs digital-service distinction now before the
CJEU in [Case C-234/25](https://curia.europa.eu/juris/liste.jsf?num=C-234/25). For subscription cancellations and
pro-rata refunds, use your billing platform's own cancellation flow.

→ **[Full disclaimer and merchant compliance checklist](https://eu-withdrawal.docs.mageme.com/legal/disclaimer)**

### Digital-content waiver on API / headless orders

By default, digital-content orders placed through the REST or GraphQL API are **refused** until the customer has
accepted the Art. 16(m) waiver for each digital item, on the storefront waiver step. The waiver API for headless
checkouts (PWA, mobile apps) is part of **EU Withdrawal Pro**: REST in `mageme/module-eu-withdrawal-api`, GraphQL in
`mageme/module-eu-withdrawal-graph-ql`.

**Stores → Configuration → MageMe Extensions → EU Withdrawal → Digital Waiver → Enforce Waiver on API / Headless
Orders = No** turns the check off for all API orders. The Luma checkout places its orders through the REST API too,
so this also removes the check there.

### Start of performance reported by your integration

The Art. 16(m) exclusion needs a recorded start of performance. Downloadable products record it themselves on the
first download after the waiver confirmation email. For other digital products (activation codes, online courses,
virtual products) set **Start of Performance Reported by Integration (Art. 16(m))** to Yes on the product: only
then does the checkout ask for the waiver, and your system reports the start when the customer gets access:

- PHP: `MageMe\EUWithdrawal\Api\PerformanceReportInterface::reportStarted($orderItemId)` from your own module.
  Returns the recorded start time (UTC). The REST route for it is in the EU Withdrawal API add-on (Pro).

The server sets the time; a repeated call keeps the first start. The call is refused when the product is not
flagged, the customer gave no waiver, the confirmation email has not been sent yet, or a withdrawal request already
covers the line. Until a start is recorded the item can be withdrawn, and the request page tells your staff so.

## Custom Magento development

Need a feature an extension doesn't cover, or a bespoke Magento build? MageMe takes on custom extension development and integration work.

→ **[Custom Magento development](https://mageme.com/magento-services/custom-development)**

## Support

- Documentation: [eu-withdrawal.docs.mageme.com](https://eu-withdrawal.docs.mageme.com)
- Bug reports and feature requests: [GitHub Issues](https://github.com/mageme/module-eu-withdrawal/issues)

> **Note:** This GitHub Issues tracker is for **free tier** bug reports and feature requests only.

## Changelog

See [`CHANGELOG.md`](CHANGELOG.md). This module follows [Semantic Versioning](https://semver.org).

## License

All tiers are governed by the **MageMe End User License Agreement** ([mageme.com/license](https://mageme.com/license/)).
The base module is distributed free of charge; Pro requires a paid commercial licence.

---

**MageMe** builds Magento 2 and Adobe Commerce extensions for B2B merchants — form building, quoting, catalog control, and EU compliance.