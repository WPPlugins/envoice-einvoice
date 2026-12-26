=== envoice e-Invoice for WooCommerce ===
Contributors: envoicemy
Tags: e-invoice, lhdn, myinvois, malaysia, woocommerce
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

File LHDN MyInvois e-invoices from your WooCommerce orders: auto-submit, consolidated B2C, credit notes, buyer TIN, and the validation QR.

== Description ==

envoice connects your WooCommerce store to your envoice.my account and files LHDN MyInvois e-invoices straight from your orders. No copy-paste into the MyInvois portal, no spreadsheet exports.

envoice is an independent service. It is not affiliated with or endorsed by LHDN (Lembaga Hasil Dalam Negeri) or WooCommerce.

**What it does**

* **File e-invoices from orders.** Submit any order as an individual LHDN e-invoice in one click, or in bulk from the orders list.
* **Auto-submit on payment.** Turn on auto-submit and every paid order is filed automatically. You control the conditions: a minimum order total, whether to skip foreign-currency orders, and whether to file individually or record for consolidation.
* **Consolidated monthly B2C filing.** Pool your walk-in and online consumer sales and file ONE consolidated e-invoice per month from the envoice portal. Orders that carry a buyer TIN, exceed RM10,000, or use a foreign currency are routed to individual filing automatically, as LHDN requires.
* **Credit notes for refunds.** When you refund an order, envoice files an LHDN credit note against the original invoice. Partial refunds each get their own credit note, so multiple refunds on one order are handled correctly. A refund of an order in the monthly consolidated e-invoice is taken off it before filing, or credited against it after.
* **72-hour cancellation.** Cancel a validated e-invoice (or a credit note) within LHDN's cancellation window, with a proper unwind on the envoice side. The plugin blocks cancelling an invoice while it still has an active credit note.
* **Buyer TIN capture and verification.** Show optional TIN and registration-number fields at checkout (block and classic checkout supported), or add buyer details from the order screen. Verify a TIN against LHDN before you file.
* **Foreign currency.** Non-MYR orders are supported and filed with Bank Negara Malaysia (BNM) exchange rates on the envoice side.
* **Validation QR in emails and receipt PDF.** Once an e-invoice is validated, add the LHDN validation link to your customer's order email, and optionally attach the receipt PDF to the completed-order email.
* **Submission history.** Every submission, credit note, and status change is visible in your envoice dashboard.

**Third-party service disclosure**

This plugin is a client for the envoice.my service and requires an envoice account (a free tier is available). To file e-invoices, the plugin sends order data to envoice.my, which validates and submits it to the LHDN MyInvois system on your behalf.

* envoice.my service: https://envoice.my
* envoice Privacy Policy: https://envoice.my/en/privacy
* envoice Terms of Service: https://envoice.my/en/terms
* LHDN MyInvois portal: https://myinvois.hasil.gov.my

**What data is transmitted.** When you submit an order (manually, in bulk, or via auto-submit), the plugin sends to envoice.my: your order number, dates, currency and totals, the order line items (name, quantity, unit price, tax rate), shipping and fees, the buyer's billing details (name, address, email, phone), and the buyer's TIN and registration number when you have provided them. For refunds it sends the refund amount, date, and reason. envoice.my then transmits the e-invoice to LHDN MyInvois. No data is sent to any other third party by this plugin.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin to your `/wp-content/plugins/` directory, or install it from the Plugins screen, then activate it.
3. Go to **WooCommerce > envoice e-Invoice**.
4. Click **Connect to envoice**. A popup opens: sign in to (or create) your envoice account and pick the shop this store should file under. The popup finishes the pairing by itself and the settings page shows a green "Connected" badge.
5. Set your automation preferences: auto-submit on payment, individual or consolidated mode, minimum total, non-MYR handling, auto credit notes, and the checkout and email options.
6. Save settings. You can now submit e-invoices from any order, or let auto-submit handle paid orders.

== Frequently Asked Questions ==

= Do I need an envoice account? =

Yes. The plugin files through the envoice.my service, so you need an envoice account. A free tier is available, and you connect the store from the settings page in a single popup flow. No API keys to copy: the pairing mints a per-store token for you.

= Does it work if I am not SST registered? =

Yes. LHDN e-invoicing applies whether or not you charge SST. If your products have no tax, the e-invoice is filed with a zero tax rate. You do not need SST registration to use the plugin.

= What about B2C sales where the customer has no TIN? =

Use consolidated mode. Consumer sales without a buyer TIN can be pooled and filed as ONE consolidated e-invoice each month from the envoice portal, which is what LHDN expects for B2C. Orders that carry a TIN, exceed RM10,000, or use a foreign currency are filed individually instead, automatically.

= Is the buyer TIN required? =

No. The TIN is optional. If a customer provides one (at checkout, or you add it on the order), the order is filed as an individual B2B e-invoice with the buyer's details. If there is no TIN, the order can still be filed individually or recorded for the monthly consolidated e-invoice.

= Does it support HPOS (High-Performance Order Storage)? =

Yes. The plugin is compatible with WooCommerce's custom order tables (HPOS) and works on both the legacy and HPOS orders screens.

== Screenshots ==

1. Settings: the connected envoice shop, plan usage, auto-submit, individual or consolidated mode, credit notes, and the checkout and email options.
2. A validated order: LHDN UUID, validation QR link, WhatsApp share, receipt PDF, and cancel within 72 hours.
3. The e-Invoice status of every order in the WooCommerce orders list: validated, awaiting consolidation, consolidated, cancelled, and credit notes.
4. Add a buyer TIN on the order screen and verify it with LHDN before filing a B2B e-invoice.
5. Optional TIN and business or IC number fields at checkout for buyers who want their own e-invoice.

== Changelog ==

= 1.2.4 =
* An order that LHDN rejected or that failed shows the reason in the order box.
* The buyer TIN, ID and name can be corrected on a rejected, failed or cancelled order before it is sent again.
* Refresh picks up an e-invoice that was corrected and filed in envoice.

= 1.2.3 =
* Orders and refunds that cannot be filed right away, because a Bank Negara exchange rate is not out yet, LHDN is still validating or envoice could not be reached, are sent again every half hour by themselves.
* A refund made before its order was filed gets its credit note once the order is filed.
* An order that was refunded or cancelled while it waited to be sent again is checked at envoice first, so an e-invoice that was filed after all gets its credit note.
* A refund gets its credit note also when the order still shows as Pending here.
* Cancelling an order that waits for the monthly consolidated e-invoice takes it off that e-invoice.
* Discounts added as a negative fee come off the e-invoice.
* When envoice refuses an order or a refund that was sent by itself, the reason is added to the order notes.
* Connect to envoice can be clicked again when the popup was closed before the connection was finished.

= 1.2.2 =
* Connect requests can be approved here. When envoice asks for approval, after you pick an envoice shop in the connect popup, this settings page shows which shop asked and who asked, with Approve and Decline. Only someone who can manage WooCommerce on this site can approve, so a forwarded connect link cannot pair your store.
* If envoice needs a newer plugin before it connects new stores, the settings page says so.
* Deleting the plugin unpairs the store on the envoice server set by ENVOICE_API_BASE or the envoice_api_base filter, not always envoice.my.

= 1.2.1 =
* Renamed to "envoice e-Invoice for WooCommerce". envoice is an independent service, not affiliated with LHDN or WooCommerce.
* The "WooCommerce required" notice shows only on the Plugins screen, to administrators.
* The bulk filing summary shows only on the orders screens.

= 1.2.0 =
* Refunds of orders recorded for the monthly consolidated e-invoice get the "File credit note" button and the auto credit note too. Before the month is filed, envoice takes the refund off the consolidated e-invoice and nothing separate goes to LHDN; after, it files a credit note against the consolidated e-invoice.
* A refund taken off the consolidated e-invoice shows as "Applied to monthly e-invoice" in the order's credit notes.

= 1.1.0 =
* Settings show consolidated sales this month against your plan's consolidated sales allowance.
* Orders over the plan's consolidated sales limit show a "Not filed" status with what to do, and are not resubmitted.

= 1.0.0 =
* Initial release: order submission (individual and consolidated), bulk actions, auto-submit on payment, auto credit notes on refund, 72-hour cancellation, buyer TIN capture and verification, block and classic checkout fields, validation QR in emails, receipt PDF attachment, and the order meta box with live status. HPOS compatible.

== Upgrade Notice ==

= 1.2.4 =
Rejected orders show the reason and can be corrected on the order.

= 1.2.3 =
Orders and refunds that could not be filed at first are sent again by themselves.

= 1.2.2 =
Connecting a store now needs your approval on the plugin settings page.

= 1.2.0 =
Credit notes for refunds of orders in the monthly consolidated e-invoice.

= 1.1.0 =
Shows consolidated sales against your plan allowance and a "Not filed" status for orders over the limit.
