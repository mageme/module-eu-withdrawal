## 1.3.1

+ New: Signed-in customers can find an order they placed as a guest by its order number and email, in a form below the order list on the storefront withdrawal page
- Fix: The "Your withdrawal request has been submitted" email to the customer showing only the date of the request, without the time
- Fix: The separate withdrawal receipt email and the digital content waiver confirmation email to the customer showing the date and time in UTC and in English format instead of the store's time zone and language
- Fix: Quantity fields on the storefront withdrawal form having no name for screen readers, on Luma

## 1.3.0

+ New: Headless Storefront settings point the links in customer emails to the withdrawal, receipt and order pages of your own frontend
+ New: Proxy Provider and Trusted Proxies under EU Withdrawal → Developer → Network; behind Varnish, a CDN or a load balancer, set them or all visitors share one hourly request limit
+ New: Product setting Start of Performance Reported by Integration (Art. 16(m)) adds the checkout waiver step to digital products that are not downloadable
+ New: With Magic Link's Confirm Guest Order Lookup by Email on, a guest's withdrawal deadline counts from the link request, shown as Link Requested At on the admin request page
- Fix: Security hardening of the storefront withdrawal pages, Find Your Order and the hourly request limits
- Fix: Storefront withdrawal form showing a confirmation for a request blocked by the hourly request limit
- Fix: Cancel and Try Again buttons hard to see on the Luma withdrawal pages
- Fix: Links in customer emails sent by cron opening http instead of https, on some stores
- Fix: Customer emails ignoring the Mail Sending Settings of the order's store view, on some stores
- Fix: One refused address in Recipient Email(s) stopping the New Request Alert and Reimbursement Overdue Digest for all other recipients
- Fix: Storefront withdrawal form excluding or allowing the wrong downloadable, configurable and bundle items
- Fix: Art. 16(e) Sealed Hygiene / Health and Art. 16(i) Sealed Audio / Video / Software set to No still asking customers about the seal and excluding opened items
- Fix: Waiver confirmation email sent for admin-created orders without a waiver, sent twice for some orders, and BCC Merchant with several addresses not giving each one the merchant copy
- Fix: Checkout refusing to place the order when the customer changed the billing country after the waiver step
- Fix: Withdrawal receipt email missing for denied and cancelled requests; after the update, unsent receipts of the last 14 days go out and older ones show Not Sent on the admin request page
- Fix: An error shown to the customer or in the admin although the withdrawal request or status change was saved, on some stores
- Fix: Withdrawal form, customer emails and receipt links using another store view's settings or language, on some stores
- Fix: Withdrawal requests of a deleted store view missing from the admin Withdrawal Requests grid
- Fix: Storefront Refund Summary differing from Magento's credit memo on discounted or partly refunded orders
- Fix: Saving the settings with Restrict by Country off emptying Offer Withdrawal For Countries
- Fix: Staff alert emails, Receipt Status and the confirmation prompts of the admin request page buttons shown in English on stores in other languages
- Fix: Storefront and admin pages slowing down in a regional language such as Austrian German or Belgian French, on some stores
- Fix: Confirmation time of withdrawal requests lost after the update from 1.0.0–1.0.7
* Change: Find Your Order on the storefront searches only the current website, and every failed search links to your contact page
* Change: The checkout waiver step appears only for downloadable products and products with Start of Performance Reported by Integration set to Yes; virtual products and bundles no longer get it
* Change: Checkout waiver step: unticking a box after the step withdraws the waiver; waivers already given stay valid
* Change: Digital Waiver (Art. 16(m)): Mark Virtual-Only Items as Performance-Started on Confirmation and the Confirmation Email Enabled switch removed; the email is always sent at order placement
* Change: Storefront withdrawal pages, the order card and customer emails speak of a withdrawal instead of a return; an approved request's badge reads Approved instead of Refund issued
* Other: Requires MageMe Core 2.2.3; update EU Withdrawal Pro together with this release

## 1.2.0

+ New: Customers see the name and email their withdrawal is filed under
+ New: Receipts list the name of each returned product
+ New: Recovery from a half-finished automatic credit memo
+ New: Turning off a Pro capability keeps its data
- Fix: No double refunds; unknown refund outcomes block refunds until checked
- Fix: Withdrawal period now correct on orders without a delivery record
- Fix: Return and refund deadlines follow the law; no prepaid label promise
- Fix: Summary after submitting matches the review step
- Fix: Luma checkout consent text matches the text saved with the order
- Fix: Customers who changed their email can withdraw from older orders
- Fix: Security hardening of order access for signed-in customers
- Fix: Orders are no longer repeated in the withdrawal list
- Fix: Forms left open for a long time no longer fail with "Invalid form key"
* Change: All confirmation pages show the same return and refund texts
* Change: Return Shipping Notice is empty by default; yours is kept
* Change: Checkout withdrawal information links to your withdrawal page, no fax
* Change: German button reads "Vertrag widerrufen"; your labels are kept
* Other: Requires MageMe Core 2.2; update EU Withdrawal for Hyvä and Auto-Approval
* Other: Unused exception class removed

## 1.1.6

+ New: Latest MageMe announcement on the Withdrawal Requests grid
+ New: Auto-approved status changes name the decision behind them
- Fix: Disabled module no longer shows in checkout or order and shipment emails
- Fix: No waiver confirmation email while the module or waiver step is off
- Fix: Credit memo from a request keeps the amounts entered on the form

## 1.1.5

- Fix: Admin withdrawal request page opens with HTML minification on

## 1.1.4

+ New: Options That Make It Custom-Made for products with custom options
+ New: Custom-made and sealed-item exclusions on variants and bundle parts
- Fix: Nothing-left-to-withdraw note now names the real reason

## 1.1.3

+ New: Completed progress steps are clickable to go back and show a tick
+ New: Contact Page URL, Returns Page URL and FAQ Page URL for email links
+ New: New Request Alert shows customer, store, time and requested refund
+ New: Withdrawal receipt shows the withdrawal number
- Fix: Column headings and refund total line display correctly
- Fix: Translations: item labels, Return Shipping Notice, German wording
- Fix: Email buttons and links lead guests to Find Your Order or support
- Fix: Approval and refund-initiated emails fully in the store's language
- Fix: Merchant copy of the waiver confirmation lists the products
* Change: Waiver confirmation shows the full fingerprint of the accepted text
* Change: Easier-to-read email small print and European address order

## 1.1.2

- Fix: Receipt and waiver confirmation emails in the customer's language

## 1.1.1

+ New: Bundles returned whole list their parts with quantities to send back
+ New: Confirmation page repeats the requested items, quantities and refund
+ New: Download or service bundle parts marked "Nothing to send back"
- Fix: Security hardening of the confirmation page
- Fix: Item count and quantity in the return summary are translated
- Fix: Links to a request's tabs in the admin open the right tab
* Change: Heading reads "Items to return" when there is nothing to pick
* Change: Parts of bundles returned whole show no price, also in the admin

## 1.1.0

+ New: Refund deadline per request, with a daily overdue digest to admins
+ New: Withhold a refund until the goods are returned, resume it later
+ New: Refund status and Mark as Refunded on the request page
- Fix: Switching language in checkout no longer skips the consent step
- Fix: Bundles returned whole ask the seal question once
- Fix: Refund summary correct when the only item's seal was opened
- Fix: Order, Total, Items and Refund Total grid filters now work
- Fix: Approval email no longer implies the refund was already paid
* Change: Issue Credit Memo warns when no single invoice covers all items
* Change: Settings moved to the bottom of the Withdrawals menu
* Change: The person who filed a withdrawal is labelled "Customer"

## 1.0.10

+ New: Bundle parts grouped under their bundle with their share of the price
- Fix: Correct refund amounts with discount codes, taxes and fixed product tax
- Fix: Delivery refunds now correct on partial, repeated and full withdrawals
- Fix: Pre-filled credit memo now holds the withdrawn items and bundle parts
- Fix: Issue Credit Memo is available only for approved requests
- Fix: Seal question and opened seals now handled in configurables and bundles
- Fix: Product names with symbols such as ™ or & display correctly
- Fix: Units still held after a cancellation or refund can be withdrawn
- Fix: Form explains why items can no longer be withdrawn
- Fix: Withdrawal page and messages translated in every supported language
* Change: Refund summary VAT line is included in the amounts above it
* Change: Item table quantity columns read "Purchased" and "Returned"
* Other: Update EU Withdrawal for Hyvä to 1.0.7 or newer

## 1.0.9

+ New: Bundle Item Selection: return a bundle whole or part by part
+ New: Refund summary shows VAT according to your tax display settings
- Fix: Review button no longer stays disabled in "Full order" mode
- Fix: Texts show your withdrawal period instead of a fixed 14 days
- Fix: Refund summary and submission work when JS is moved to the page bottom
- Fix: Units refunded or cancelled earlier can't be refunded again
- Fix: Security hardening of the self-cancellation return link
- Fix: Receipt and waiver confirmation emails are no longer sent twice
- Fix: Status changes no longer overwrite a request's receipt data

## 1.0.8

+ New: Withdrawal Requests grid links to the order and shipment
- Fix: Four admin settings that had no effect now apply
- Fix: Security hardening of guest order lookup
- Fix: Withdrawal is no longer offered for canceled orders
- Fix: Long reasons on non-Latin-script storefronts are shortened cleanly
- Fix: Translations of item selection texts and a German warning

## 1.0.7

+ New: Restrict by Customer Group hides withdrawal from selected groups
+ New: If Delivery Is Never Confirmed setting, "Treat as not eligible" by default
+ New: Statuses Excluded From Withdrawal setting
+ New: Submitted requests add the requested refund to the order history
- Fix: Order notes and receipt show the full refund, not just shipping
* Change: Checkout withdrawal information follows Restrict by Country and Customer Group

## 1.0.6

+ New: Withdrawal-link order and shipment emails selectable in Sales Emails
+ New: Approving, denying or cancelling a request adds an order note
+ New: "Withdraw from contract" link block for custom themes
+ New: Submission email variables listed in the admin template editor
- Fix: Status emails send guests to the withdrawal page, not a login page
- Fix: Show Footer Link set to No now hides the footer link
- Fix: Withdrawal form no longer fails on themes without the photo step

## 1.0.5

+ New: Item Selection setting with a "Full order" mode
+ New: Support for the Seal Photos step
+ New: Restrict by Country limits withdrawal to selected countries
- Fix: Final button reads "Confirm withdrawal" in the customer's language
- Fix: Request creation no longer fails with some third-party extensions
- Fix: Withdrawal link now shows in resent and background-sent order emails
- Fix: Orders stay withdrawable through the whole final day
- Fix: Security hardening of withdrawal links for signed-in customers
* Change: Eligibility column removed from the admin request items table

## 1.0.4

- Fix: Waiver step saves when the billing address is set in checkout
* Change: Privacy & Retention settings group removed
* Change: Permissions moved under Sales in Role Resources (thanks, Ole Schäfer)
* Other: Internal cleanup and a sturdier order lookup rate limit

## 1.0.3

- Fix: Orders with gift cards or order discounts can be withdrawn, correct total
- Fix: Refund total right after submitting includes the shipping refund
- Fix: German translation of the "Withdraw from contract" label

## 1.0.2

+ New: Digital content detection inside bundle products
- Fix: Security hardening of storefront app requests
- Fix: Submission emails for requests made through the storefront app
- Fix: Withdrawal emails show the store logo and icons, in the store's language

## 1.0.1

+ New: Show More Orders in the order picker
- Fix: Order picker: newest first, withdrawal periods over 14 days
- Fix: Same delivered date in the order list and the order details
- Fix: Admin request view in the free edition

## 1.0.0

+ New: First public release
+ New: Guided withdrawal: find order, pick items, review, submit
+ New: Eligibility rules and automatic refund calculation
+ New: Receipt emails on a durable medium
+ New: Withdrawal request grid and screen with approve and deny
+ New: Withdrawal period and return address settings
+ New: Pre-contract information at checkout and a model withdrawal form
+ New: Digital content waiver step with express consent
+ New: New Request Alert and withdrawal link in order and shipment emails
+ New: Translations for 22 EU locales
