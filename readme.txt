=== InfiniHook Relay – Reliable Webhooks for n8n, Make & Zapier ===
Contributors: siam7
Tags: woocommerce, webhooks, n8n, automation, zapier
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

WooCommerce webhook not working? Queued n8n, Make & Zapier automation delivery with retries, dead-letter replay, HMAC signing and a delivery log.

== Description ==

**WooCommerce webhook not working, disabled, or silently dropping orders? InfiniHook Relay fixes the delivery — so your n8n workflow, Make scenario or Zap actually receives every order event.**

Native WooCommerce webhooks make **one** delivery attempt. If your automation endpoint is down, slow, restarting or briefly returning errors, that order event is gone. After a run of failed deliveries WooCommerce disables the webhook entirely — without retrying the deliveries it missed. Your accounting sheet, CRM, shipping tool or Slack alert simply stops updating, and nobody tells you.

**InfiniHook Relay is the reliability layer between WooCommerce and your automation tools.** It is a WooCommerce webhook plugin built for one job: dependable delivery to n8n, Make, Zapier, Pabbly Connect or any HTTPS endpoint you control.

Every event is first written to a delivery ledger in your own database, then delivered. If the endpoint fails, InfiniHook Relay automatically retries the webhook with exponential backoff (1 min → 5 min → 15 min → 1 h → 6 h → 24 h, up to 7 attempts). Deliveries that still fail land in a dead-letter queue you can replay with one click — with the same idempotency key, so your workflow can safely dedupe. Nothing is silently dropped.

= Why store owners switch to InfiniHook Relay =

* **No more lost orders** — events are queued before delivery, so an n8n restart or a Make/Zapier outage no longer eats order events.
* **No more disabled webhooks** — InfiniHook Relay keeps retrying instead of giving up and switching itself off.
* **Proof of delivery** — a clear delivery log shows every attempt, status and last error, so "did the order reach n8n?" has an answer.
* **Safe replay** — resend failed deliveries from the dead-letter queue without creating duplicates, thanks to idempotency keys.
* **Private by design** — no InfiniHook Relay cloud, no telemetry, no licence server. Data goes only to the URLs you configure, with optional PII redaction.

= Features =

**Reliable webhook delivery**

* **Guaranteed queue** — every WooCommerce event is stored in a delivery ledger before it is sent; nothing is lost when an endpoint is down.
* **Automatic webhook retries** with exponential backoff, up to 7 attempts over roughly 31 hours.
* **Dead-letter queue + one-click replay** from the delivery log, reusing the original idempotency key.
* **Redirects count as failures**, not success — a moved or misconfigured endpoint is retried and surfaced, not silently swallowed.
* **Delivery log** with status, attempt count and last error for every delivery.

**Connect WooCommerce to your automation stack**

* **Multiple endpoints** (3 included free) — send the same store events to n8n, Make, Zapier, Pabbly Connect or any HTTPS URL, each endpoint with its own event selection.
* **Self-hosted n8n friendly** — endpoints on nonstandard ports (for example n8n on :5678) are accepted.
* **Field mapping** — rename payload keys per endpoint (for example `total = order_total`) so the payload matches what your workflow expects.
* **Test ping** button to verify an endpoint before you rely on it.

**Events you can automate**

* Orders: created, paid, status changed, refunded.
* Products: created, updated, low stock.
* Customers: created.
* Subscriptions (with WooCommerce Subscriptions): created, status changed, renewal failed.

**Security and privacy**

* **HMAC-SHA256 signing** (`X-InfiniHookRelay-Signature`, with `X-InfiniHookRelay-Timestamp`) so receivers can verify a delivery really came from your store.
* **Idempotency keys** on every delivery (`X-InfiniHookRelay-Idempotency-Key`) for safe deduping and replay.
* **PII redaction option** — mask email, phone and names before sending.
* HPOS and block-checkout compatible. No external service of our own and no telemetry — see "External services" below.

= WooCommerce automation use cases =

* **Accounting without manual entry** — send every paid order to n8n or Make and on to Google Sheets or your accounting tool, even if the workflow is down at checkout time.
* **Instant order alerts** — notify Slack, Telegram or email the moment an order is paid, with a delivery log to prove the alert was sent.
* **CRM and email sync** — push new customers and orders to your CRM or email platform via Zapier or Make, and replay any that failed during an outage.
* **Fulfilment and shipping** — forward paid orders to a warehouse or shipping endpoint; if their system is down, deliveries retry instead of vanishing.
* **Low-stock and refund workflows** — trigger purchasing alerts on low stock, and sync refunds to support or accounting tools.
* **Subscription recovery** — react to failed renewals with a dunning workflow in n8n, Make or Zapier.

= How it works =

1. In n8n, add a Webhook trigger node and copy its production URL. In Make, add a Custom webhook module; in Zapier, use a Catch Hook trigger. Copy the webhook URL.
2. In WordPress, go to **InfiniHook Relay**, add the endpoint, paste the URL, choose the WooCommerce events to send, and save.
3. Click **Send test ping** to verify the connection.
4. Place a test order and watch the delivery log. From then on, every selected event is queued, delivered, retried on failure, and replayable if it ever lands in the dead-letter queue.

= Free version and InfiniHook Relay Pro =

The free version is a complete, working reliability layer — queued delivery, retries, dead-letter replay, HMAC signing, idempotency keys, PII redaction, field mapping, test ping and the delivery log, with **3 endpoints included**. There is no locked or trialware code in this plugin.

[InfiniHook Relay Pro](https://infinisoftech.com/infinihook-relay) is a separate add-on for growing stores and agencies: unlimited endpoints, instant failure alerts by email, Telegram and Slack, delivery analytics, routing rules, bulk replay, CSV export and priority support. Pro is $149/year for 1 site, $299/year for 5 sites and $499/year for 25 sites.

InfiniHook Relay is not affiliated with Automattic, WooCommerce, n8n, Make or Zapier. Those names are used only to describe what InfiniHook Relay connects to.

= External services =

InfiniHook Relay does not contact any external service by itself, and it has no cloud, telemetry or licence server. It sends HTTP POST requests **only** to webhook URLs that a site administrator adds in the InfiniHook Relay settings, and only when an event selected for that endpoint occurs (or when the administrator clicks **Send test ping**).

What is sent: the JSON payload for the selected event — for example order, product, customer or subscription fields, which can include customer name, email, phone and address unless the PII redaction option is enabled for that endpoint — plus the `X-InfiniHookRelay-Signature`, `X-InfiniHookRelay-Timestamp` and `X-InfiniHookRelay-Idempotency-Key` headers.

Typical destinations are the administrator's own n8n, Make or Zapier accounts. Once data is sent to a destination the administrator configured, that service's terms and privacy policy apply to it:

* n8n — Terms: https://n8n.io/legal/terms/ · Privacy: https://n8n.io/legal/privacy/
* Make — Terms: https://www.make.com/en/terms-and-conditions · Privacy: https://www.make.com/en/privacy-notice
* Zapier — Terms: https://zapier.com/legal · Privacy: https://zapier.com/privacy

If you configure a different endpoint (for example Pabbly Connect or your own server), that destination's terms and privacy policy apply instead. Review the destination before sending customer data to it, and enable PII redaction if your workflow does not need personal details.

== Installation ==

1. Install InfiniHook Relay through the WordPress **Plugins → Add New** screen, or upload the plugin folder to `/wp-content/plugins/`.
2. Activate InfiniHook Relay. WooCommerce must be installed and active.
3. Go to **InfiniHook Relay** in wp-admin and add your first endpoint: paste your n8n, Make or Zapier webhook URL and choose the events to send.
4. Click **Send test ping**, confirm your workflow received it, then place a test order and check the delivery log.

== Frequently Asked Questions ==

= My WooCommerce webhook is not working or keeps getting disabled. Does InfiniHook Relay fix that? =
Yes — that is exactly the problem InfiniHook Relay exists for. Built-in WooCommerce webhooks try once, never retry the failed delivery, and are disabled after a run of consecutive failures. InfiniHook Relay queues every event in your database first, retries failures automatically with exponential backoff, treats redirects as failures, logs every attempt, and keeps undeliverable events in a dead-letter queue for one-click replay instead of dropping them or switching off.

= How do I connect WooCommerce to n8n with InfiniHook Relay? =
In n8n, add a Webhook trigger node, set it to POST and copy the production URL. In WordPress, open **InfiniHook Relay**, add an endpoint, paste the n8n webhook URL, select events such as "order paid", save, and click **Send test ping**. Then place a test order — the delivery log shows the queued delivery and its result. The same steps work for a Make custom webhook or a Zapier Catch Hook.

= Is InfiniHook Relay a Zapier or Make alternative for WooCommerce? =
InfiniHook Relay is not a replacement for Zapier or Make — it makes WooCommerce delivery *to* them reliable. If you use Zapier or Make today, keep your Zaps and scenarios and point InfiniHook Relay at their webhook URLs to gain queuing, automatic retries, a delivery log and replay. If per-task pricing is pushing you toward self-hosted n8n, InfiniHook Relay works the same way there, including self-hosted n8n on a nonstandard port such as :5678.

= How do webhook retries work, and how long do they keep trying? =
Each event is written to the delivery ledger before the first attempt. Failed deliveries are retried with exponential backoff — after 1 minute, 5 minutes, 15 minutes, 1 hour, 6 hours and 24 hours — for up to 7 attempts over roughly 31 hours. If your endpoint is down for a day, deliveries keep retrying; anything that still fails waits in the dead-letter queue until you replay it. It is never silently dropped.

= How do I replay a failed WooCommerce webhook delivery? =
Open the InfiniHook Relay delivery log, find the failed or dead-letter delivery, and click replay. InfiniHook Relay resends the original payload with the same idempotency key (`X-InfiniHookRelay-Idempotency-Key`), so a workflow that already processed it can safely ignore the duplicate.

= How do I verify the HMAC signature in n8n, Make or Zapier? =
Compute `HMAC_SHA256(secret, timestamp + "." + raw_body)` using your endpoint secret and compare it with the `X-InfiniHookRelay-Signature` header (`sha256=…`). The timestamp is in `X-InfiniHookRelay-Timestamp`. In n8n, use a Crypto node (or a Code node) over the raw body; in Make and Zapier, use the equivalent hash/encryption step in your scenario or Zap.

= Does InfiniHook Relay send my store data anywhere by default? =
No. There is no InfiniHook Relay cloud, no telemetry and no licence server. Requests go only to webhook URLs an administrator adds, only for the events selected for that endpoint. You can also enable PII redaction per endpoint to mask email, phone and names before anything is sent.

= Will InfiniHook Relay create duplicate orders or duplicate workflow runs? =
Retries and replays can deliver the same event more than once — that is the nature of reliable delivery. Every delivery carries a stable idempotency key, so your n8n workflow, Make scenario or Zap can dedupe on `X-InfiniHookRelay-Idempotency-Key` and process each event exactly once.

= Does it work with self-hosted n8n, HPOS and block checkout? =
Yes. Endpoints on nonstandard ports (for example self-hosted n8n on :5678) are accepted over http/https, and InfiniHook Relay declares HPOS (High-Performance Order Storage) and block-checkout compatibility.

= What does the free version include, and what does Pro add? =
Free includes the full reliability core — queued delivery, automatic retries, dead-letter replay, HMAC signing, idempotency keys, PII redaction, field mapping, test ping and the delivery log — with 3 endpoints. InfiniHook Relay Pro is a separate add-on ($149/year for 1 site, $299/year for 5 sites, $499/year for 25 sites) that adds unlimited endpoints, instant failure alerts by email, Telegram and Slack, delivery analytics, routing rules, bulk replay, CSV export and priority support. See https://infinisoftech.com/infinihook-relay — the free core stays free, with no locked features in this plugin.


== Screenshots ==

1. InfiniHook Relay dashboard — endpoints for n8n and Make with delivery stats: delivered, in queue / retrying, and dead-letter (replayable).
2. Delivery log — every attempt recorded with status, attempt count and last result; failed deliveries retry automatically and dead-letter deliveries can be replayed with one click.
3. Endpoint setup and test ping — choose WooCommerce events, HMAC signing and field mapping, then send a test ping and watch it land in the delivery log as delivered (HTTP 200).

== Changelog ==

= 1.0.4 =
* Security hardening and wordpress.org review-readiness pass (escaping, sanitization, prepared queries, capability/nonce checks).

= 1.0.3 =
* Added: extension hooks for the separate InfiniHook Relay Pro add-on (dispatch rules, failure alerts, retry policy, log retention). Free includes 3 endpoints; existing endpoints above the limit keep working.

= 1.0.2 =
* Added: InfiniHook Relay Pro card on the dashboard and an "Upgrade to Pro" link on the Plugins screen. No locked or trialware code — Pro is a separate add-on.

= 1.0.1 =
* Fix: endpoint URLs with nonstandard ports (e.g. self-hosted n8n on :5678) were rejected on save. http/https endpoints on any valid port are now accepted; other schemes remain blocked.

= 1.0.0 =
* Initial release: queued delivery, retries with backoff, dead-letter replay, HMAC signing, idempotency keys, PII redaction, field mapping, test ping, delivery log.

== Upgrade Notice ==

= 1.0.3 =
Adds Pro extension hooks. Free includes 3 endpoints (existing endpoints keep working).

= 1.0.2 =
Adds Pro information card and link. No functional changes to delivery.

= 1.0.1 =
Fixes saving endpoints on nonstandard ports such as self-hosted n8n (:5678).

= 1.0.0 =
First release.
