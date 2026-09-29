# Meta browser + server deduplication

Goal: **one real user event -> one `event_id` -> a browser event (GTM Meta tag) and a server event (Conversions API) with the
same `event_name` and the same `event_id`**, so Meta counts the pair once.

This plugin owns the server half and the event IDs. Google Tag Manager owns the browser Meta Pixel.

## Where every event ID comes from

| Event | Minted by | Browser half | Server half |
|---|---|---|---|
| PageView | storefront script, at page load | dataLayer `page_view` -> GTM `SST Meta - PageView` | beacon -> CAPI |
| ViewContent | PHP (`PageEvents`), on Botble's product-page render action only | core's `view_item` push gets the id -> GTM `SST Meta - ViewContent` | beacon -> CAPI |
| AddToCart | storefront script, the moment the server confirms the add | `add_to_cart` push (id + `content_ids`) -> existing GTM Meta AddToCart tag | beacon -> CAPI |
| InitiateCheckout | PHP (`PageEvents`), checkout page only, once per cart | core's `begin_checkout` push gets the id -> GTM `SST Meta - InitiateCheckout` | beacon -> CAPI |
| Purchase | the order code (stable, unique) | core's `purchase` push gets it as `event_id` -> GTM `SST Meta - Purchase` | order observers -> CAPI (`event_id` = order code) |

The dataLayer events carry these additive keys (nothing GA4 reads is changed): `event_id`, `content_ids`, `contents`,
`content_type`, `content_name`, `num_items`, `order_id` and `meta_value`.

`meta_value` is the value Meta receives, on both halves, so the two can never disagree:

| Event | `meta_value` |
|---|---|
| ViewContent | the price the customer sees (`front_sale_price`, else `price`) |
| AddToCart | unit price x quantity actually added |
| InitiateCheckout | sum of the cart lines |
| Purchase | the order **amount** (items + shipping + tax - discounts): the semantics this plugin's server Purchase always used. Botble core's own `value` (which is `sub_total`) is untouched and stays what GA4 reads. |

`content_ids` are catalog ids: the numeric product id, and for a product *variation* its parent product's id (the Meta catalog
lists parents unless your feed exports variations). One mapping (`PayloadBuilder::catalogIds()`) serves every event: AddToCart reads it
from the add-to-cart response (`extra_data.sst_catalog_id`, added server-side and removed before `items[]` is pushed, so GA4 is unchanged).

## Rules that keep it to one pair

* AddToCart: the id is created when Botble confirms the add (`ecommerce.cart.added`) or, for Buy Now, from the queued response
  after the redirect. A failed add creates nothing. Every add gets its own id; there is no shared slot to overwrite.
* ViewContent fires only where Botble renders a product detail page. Home, listing, category, search and cart never do.
* InitiateCheckout fires only on the checkout route. The same cart on the same checkout never produces a second one (session
  guard); a changed cart is a new initiation. The thank-you page is never an initiation.
* Purchase is handed to the browser only when Purchase Protection approves the order (payment confirmed, see the Purchase Protection
  section) and at most once per order, ever (a database claim), so reloading the thank-you page repeats nothing. It is **off by default**
  (*Browser Purchase* stays OFF): an install only starts sending a browser Purchase when an administrator turns that switch ON.
  Stores that already saved the settings page hold an explicit `1`, so the switch must be changed by hand.
* `_fbp` / `_fbc` / `_ga` are excluded from Laravel's cookie encryption (they are written in the clear by Meta / Google
  JavaScript, and were previously dropped, so no server event carried them). The storefront script also posts the values it read,
  and the server only accepts values shaped like a Meta id. `fbc` is derived from an `fbclid` in the landing URL only when the
  cookie is missing.
* `_fbp` timing: on a first visit Meta's script creates `_fbp` shortly after load, later than the first server copies are ready.
  Server copies wait for it, **at most 1.5 seconds of real elapsed time**, polling every 100 ms; they go out immediately when
  the cookie is already there, when no pixel/GTM is on the page, when the tab is hidden, or when the page is being left
  (`pagehide` / `visibilitychange`). Browser events never wait.

## Extra PageViews from URL changes (Meta's automatic history PageView)

Meta's pixel watches `history.pushState` and, on its own, sends a **new PageView with its own generated event ID** every time it is
called. Botble's storefront calls `pushState` without loading a page: product swatches and options and listing filters. Each call
therefore produced an additional browser PageView that carries no `page_view` ID from this plugin, so it could never be paired
with the server copy (and Meta counted it as an extra PageView). The load of a page itself is unaffected.

`MetaPixelHistoryGuard` prints a tiny script at the very top of `<head>` (before GTM and any Pixel code) that sets Meta's documented
`fbq.disablePushState = true` on the `fbq` function the moment anything creates it. It has to be that early: setting the flag after
the pixel has started is ignored (verified against the live pixel). It never creates, wraps or replaces `fbq` and fires nothing.
Setting: *Prevent extra Meta PageViews on URL changes* (on by default; it needs the plugin and its Meta side enabled).

### Back / Forward (bfcache restore) -- a second, separate Meta mechanism

`fbq.disablePushState` is not the only automatic PageView. In `fbevents.js` (`signalsFBEventsSPANavigationUtil.setupSPANavigation`) the
`pushState` / `replaceState` / `popstate` handlers sit inside the `disablePushState` check, but a second handler does not:

```js
window.addEventListener('pageshow', function (e) { e.persisted && (t.automaticPageView.trigger(), t.onPageChange()); });
```

`e.persisted` is true when Back / Forward shows a page restored from the browser's back/forward cache. Meta then sends a PageView with a
generated id (`eid=ob3_plugin-set_<hash>`). Observed on the live shop: two Back presses to a thank-you page = two extra browser-only PageViews.
A restored page runs none of this plugin's script, so no `page_view` is pushed and no server copy is sent: nothing could ever pair with it.
Meta has no switch for it. The same head script therefore wraps that one listener as it is registered (recognised by the
`automaticPageView` call in its source) so it ignores `persisted` restores; every other `pageshow` listener, every other event and every `fbq`
call is untouched. It fails open: if Meta renames the listener the snippet stops matching and the extra PageView comes back, nothing breaks.
Verified against the real `fbevents.js` v2.9.403 source (see `tests/js/pixel-history-guard.test.js`, which runs the verbatim minified listener).

## Owner-side setup (in this order)

1. **Deploy the plugin first.** It only *adds* dataLayer keys and events; nothing changes for GTM until you publish.
2. **One GTM workspace, one published version** (never publish the two halves separately, or PageView is briefly sent twice):
   * **Admin -> Import Container -> `docs/gtm/meta-dedup-container.json` -> Merge -> Rename conflicting tags, triggers and
     variables.** It adds four Custom HTML tags (`SST Meta - PageView / ViewContent / InitiateCheckout / Purchase`), four Custom Event
     triggers (each also requires a non-empty `event_id`) and nine Data Layer Variables.
   * **Edit the existing `Meta Pixel Base` tag** and remove `fbq("track","PageView");`, leaving only the init:
     `fbq("init","<your pixel id>");`. Otherwise PageView is sent twice, once without an event ID.
   * **Keep the existing Meta AddToCart tag** (it already sends `eventID`). Do not import a second AddToCart tag.
   * Do **not** create a GA4 event tag on `page_view`: it would double GA4's own page_view.
   * **Preview**, then publish.
3. **Plugin settings (SST > Settings):**
   * *Google Tag Manager owns the browser Meta Pixel* -> ON (removes Botble's native Facebook Pixel base code, which otherwise sends
     an un-paired `PageView`). Or clear the Pixel ID under Ecommerce > Settings > Marketing. Leave it OFF for stores whose only
     browser Pixel is the native one.
   * *Let plugin manage Meta Pixel events* -> OFF, and *Inject Meta Pixel base script* -> OFF (GTM owns the browser Pixel).
   * *Browser Purchase* -> ON to enable the browser Purchase that pairs with the server one (leave OFF to keep Purchase
     server-only). It is under *Browser Purchase Protection*; the browser Purchase is only ever sent for an order whose payment is
     confirmed.
4. Verify in Meta Events Manager > Test Events: each event should show one Browser and one Server row with the same Event ID
   (deduplicated).

## Deliberate differences between the Meta value and the value GA4 reads

Meta receives `meta_value`; GA4 keeps reading core's untouched `value`. They differ on purpose:

| Event | GA4-facing `value` (core, unchanged) | `meta_value` (Meta, browser + server) |
|---|---|---|
| ViewContent | `price` (list price) | `front_sale_price`, else `price` (the price the customer sees) |
| AddToCart | unit price x quantity added | the same |
| InitiateCheckout | order amount incl. shipping | sum of the cart lines |
| Purchase | `sub_total` | order `amount` (what the customer is charged) |

Server GA4 Purchase (`PurchaseSender`) is unchanged and still sends the order `amount`.

Attribution side effect: because `_ga` is now readable, the server GA4 Purchase uses the visitor's real GA client id instead of a
freshly generated one, so server purchases attribute to the visitor's session rather than to a new user.

The Purchase pair fires on the thank-you page only when Botble itself renders its `purchase` dataLayer push (it requires the
checkout session flag `tracked_start_checkout`). Botble's `google-ads-conversion` partial pushes a second, GA4-style `purchase`
without an `event_id`. The Meta tag's trigger does require an `event_id`, but see the next section: on its own that is not enough.

## GTM's persistent data model (why the Meta keys are blanked after every push)

Google Tag Manager does not evaluate a push in isolation. Every key of every `dataLayer.push` stays in GTM's data model until a later
push overwrites it, and a Data Layer Variable (and therefore a trigger condition such as "`event_id` matches `.+`") reads that
merged state. A push that simply *omits* `event_id` is read back as the last `event_id` anything left behind.

On the thank-you page the browser runs, in this order: (1) core's inline `purchase` push (`event_id` = order code, Purchase tag fires),
(2) this plugin's `page_view` push at DOMContentLoaded (`event_id` = the PageView id), (3) Botble's `google-ads-conversion` partial, which
pushes a second, id-less `purchase` on window load. Without a reset, (3) saw the PageView id and the Purchase's `content_ids`, passed the
trigger, and a second browser Purchase went to Meta carrying an `sst_PageView_...` event ID.

The fix is at the source, so it needs no GTM change and covers any theme or plugin that pushes a bare `view_item`, `begin_checkout` or
`purchase`:

* the storefront script pushes a **release** right after every push that carries one of its ids: `page_view`, the Buy Now `add_to_cart`
  and, for a normal add, the `add_to_cart` the gtm-script override pushes synchronously as soon as `trackAddToCart` returns (the release
  is scheduled with `setTimeout(..., 0)`, so it always lands after that push). The release has no `event` key
  (so it triggers nothing) and `event_id`, `content_ids`, `contents`, `content_type`, `content_name`, `num_items`, `meta_value` and
  `order_id` set to `''`. `''` is used rather than `null` because it can never match the trigger's `.+`, whatever GTM does with `null`;
* the dataLayer pushes this plugin marks as repeats (reloaded thank-you page, second visit to the same checkout) carry the same keys blank
  instead of omitting them.

`tests/js/gtm-tags.test.js` replays whole pages against a GTM emulator that keeps the persistent model, including a control run without the
release that must reproduce the bug. The fix was also checked against the real published container in a sandbox page (real `gtm.js`, `fbq`
stubbed, outbound requests blocked by CSP).

## Per-event audit

| Event | Canonical `event_id` | Browser | Server | Replay by reload / back-forward | `history.pushState` |
|---|---|---|---|---|---|
| PageView | storefront script, `sst_PageView_<ms>_<rand>`, per page load | `page_view` -> GTM `SST Meta - PageView` | beacon -> CAPI, same id | a real reload is a real new page view (new id, one pair); a bfcache restore runs none of this plugin's script (Meta's own restore PageView is stopped by the guard) | Meta's auto history PageView is disabled by `MetaPixelHistoryGuard`; the script only boots on load |
| ViewContent | PHP `PageEvents`, `sst_ViewContent_...`, product detail render only | core `view_item` + id -> `SST Meta - ViewContent` | beacon -> CAPI, same id | a real reload is a real new view; a repeat push without an id fires nothing | none |
| AddToCart | storefront script, one per confirmed add | `add_to_cart` + id -> the existing Meta AddToCart tag | beacon -> CAPI, same id | a queued Buy Now is consumed once (sessionStorage), never replayed | none |
| InitiateCheckout | PHP `PageEvents`, once per cart signature per checkout token | core `begin_checkout` + id -> `SST Meta - InitiateCheckout` | beacon -> CAPI, same id | session guard: same cart = no second event | none |
| Purchase | the order code (`$order->code`) | only if Purchase Protection approves the order (payment confirmed): core `purchase` + id, or the script's own push on a revisit -> `SST Meta - Purchase`, once per order (database claim) | order observers -> CAPI, `event_id` = order code, logged duplicates skipped | guarded: reload / back-forward push blank keys, nothing fires | none |

Browser sources per event: GTM tags only (the plugin fires `fbq` itself only when *Let plugin manage Meta Pixel events* is ON, and Botble's
native Facebook Pixel base code is removed when *Google Tag Manager owns the browser Meta Pixel* is ON). *Google Tag Manager owns the browser
Meta Pixel* wins: while it is ON the plugin never injects the Pixel base and never calls `fbq`, whatever the two plugin switches say, so a
store cannot end up with a GTM copy and a plugin copy of the same browser event.

AddToCart without GTM: core renders no gtm-script, so the storefront script handles `ecommerce.cart.added` itself. On a GTM page the
override sets `window.botbleSstCartBridge` and that fallback stays silent: one confirmed add is one AddToCart either way. Server sources per event: the
browser-event endpoint for the four page events, the order observers for Purchase.

## Purchase Protection (browser and server)

**The rule: no Purchase is ever sent before payment is confirmed** -- not by the server, not by the browser. Payment confirmed means the
order's `Payment` record has status `completed` (an admin's *Confirm payment*, the courier "delivered" automation, or an instant gateway that
confirms the charge itself). "Order created", "thank-you page loaded" and order status `processing` / `completed` are not payment.

One decision makes it: `PurchaseEligibility::decide(order, channel, context)`. The four server triggers (through `PurchaseSender`), the admin
retry and the browser Purchase on the order-success page all ask it, so browser and server can have separate switches but cannot drift apart
on payment. Steps, in order:

1. plugin enabled and license active (both channels);
2. browser only: the master switch *Browser Purchase* must be ON (stored as `disable_browser_purchase`, which is the inverse: OFF = disabled);
3. **denied states** -- payment failed / canceled / refunded / refunding / fraud, order canceled / returned -- never send automatically;
4. **free order** (final amount 0): there is no payment to confirm, so the channel's *Track free orders* switch alone decides. It is the one
   explicit exception to the payment rule; with it OFF a free order sends nothing on that channel, whatever its payment record says;
5. otherwise **the payment must be `completed`**. This cannot be configured away: *order status processing* / *completed* are ADDITIONAL
   conditions (step 7), never a substitute -- with a pending payment they send nothing;
6. *Manual ... only* on the channel: server = automatic sends are blocked; browser = only an order an admin *armed* (arming needs steps 1-5,
   so an unpaid order can never be armed into a real Purchase);
7. at least one enabled trigger of the channel is satisfied: payment completed, or order processing, or order completed;
8. browser only: see the deduplication window below.

| | Server (Meta + GA4) | Browser (Meta, through GTM) |
|---|---|---|
| Master switch | -- | *Browser Purchase* ON/OFF (stored as `disable_browser_purchase` = the inverse; OFF = no browser Purchase, no browser claim) |
| Payment completed | `purchase_on_payment_completed` | `browser_purchase_on_payment_completed` |
| Order processing | `purchase_on_order_processing` | `browser_purchase_on_order_processing` |
| Order completed | `purchase_on_order_completed` | `browser_purchase_on_order_completed` |
| Manual only | `purchase_manual_only` | `browser_purchase_manual_only` |
| Free orders | `purchase_track_free_orders` | `browser_purchase_track_free_orders` |
| Prevent duplicates | always on, per platform | always on, one browser Purchase per order |

Defaults: payment completed ON for both channels, everything else OFF. Stores that already run the browser Purchase (Browser Purchase ON) get the
payment-completed default automatically: a pending COD order no longer sends a browser Purchase.

### What happens in each case

* **COD.** Order placed, payment pending: no browser Purchase and no server Purchase, whatever the thank-you page does. The admin later
  confirms the payment: the server Purchase (Meta and GA4) is sent then. The customer's browser may be gone, so **no browser event is
  invented at that moment**. If the customer later opens their order-success link again (any session) and the payment is confirmed, the
  browser Purchase is sent once.
* **Instant payment.** The payment is already completed when the success page renders: browser and server both send, with the same event id.
  If the gateway confirms a moment after the redirect, the first render sends nothing (payment still pending) and a later render, once it is
  confirmed, does.
* **Free orders.** Only through the *Track free orders* switch of each channel (see step 4).
* **Manual.** *Send test Purchase* (Settings > Testing Tools) is a TEST and never a production Purchase: it works only while Meta Test Mode is
  ON, sends to Meta Test Events only (nothing to GA4, which has no test mode), uses the event id `test_<order code>` and carries no order code,
  so it can neither count as nor block the real Purchase. *Retry* (Logs) re-sends a FAILED Purchase log for a real order: it needs the same
  approval as an automatic Purchase except the trigger switches and *Manual only* (it is what those exist to override), so it can never turn an
  unpaid order into a Purchase. *Arm browser Purchase* (Settings > Testing Tools) is the browser side of *Manual browser Purchase only*.

### One Purchase, two copies

For one logical purchase the browser and the server use the **same event id, the order code**, and the same `custom_data` (one function builds
both), so Meta deduplicates the pair. GA4's `transaction_id` is the same order code. The id-bearing browser copy is pushed into the dataLayer by the storefront script
ONLY (from the page descriptor); core's own `purchase` push (rendered in the session that placed the order) carries blank Meta keys, because it is
inline HTML that a Back / Forward history restore would run again.

**Once per order per tab.** The database claim (`browser_purchase_at`) decides what a *server response* may carry, but it cannot reach HTML the
browser already holds: Back / Forward can restore an earlier same-URL page from the browser cache with the descriptor still inlined. The script
therefore sets a `sessionStorage` key `botble_sst_purchase_<order code>` BEFORE it emits (dataLayer push or `fbq`), and a page that finds the key
emits nothing. Storage that is unavailable fails open (the first Purchase is never suppressed). Meta deduplication is not relied on for this.

An order that is not approved gets a **blank** Purchase, never an omitted one (the Meta keys are set to `''`): GTM keeps a key until it is
overwritten, so an omitted `event_id` would be read back as the PageView's. That is the phantom-Purchase bug fixed in 6a05313, and it stays
fixed: the Meta Purchase tag also requires a non-empty `event_id`.

### Duplicate protection

Claims are stored in the database (columns on `botble_sst_payloads`), decided by an atomic `UPDATE ... WHERE <column> IS NULL`, so nothing
depends on the cache driver and a cache clear cannot forget them.

* **Browser: one Purchase per order, ever** (`browser_purchase_at`). The claim is taken only AFTER the order was approved, so a pending or denied
  render never uses it up. Reload, back / forward, a new session and a cache clear cannot repeat it.
* **Server: one claim per order per destination** (`meta_purchase_claimed_at`, `ga4_purchase_claimed_at`) plus the successful-log check. Meta and
  GA4 are tracked separately: if Meta succeeds and GA4 fails, a retry sends GA4 only. A send that fails gives its claim back; two racing
  triggers cannot both send (the loser stands down; a claim older than two minutes is taken over). A successful send also sets a
  durable sent marker per destination (`meta_purchase_sent_at`, `ga4_purchase_sent_at`) that is never cleared and is checked first, so
  deleting logs can never re-open an order (a repeated courier Delivered / payment completed after a log cleanup sends nothing). Payment completion is the moment every
  order is re-evaluated, so an order moved to `processing` while pending is still sent once its payment is confirmed.
* The two are independent: neither blocks the other.

### Meta deduplication window

Meta deduplicates a browser and a server event with the same event name and event id only when both arrive within **48 hours** of each other
(Meta's Conversions API documentation, "Handling duplicate events"). A browser Purchase that arrives later would be counted as a second purchase.
So when a server Meta Purchase already exists for the order, the browser copy is sent only while that server Purchase is younger than
**48 hours minus a 12-hour safety margin** (36 hours; `PurchaseEligibility::META_DEDUP_WINDOW_HOURS` and `META_DEDUP_SAFETY_MARGIN_HOURS`); a later
revisit sends no browser Purchase. If no server Purchase exists there is nothing to double-count and the browser copy stays eligible.

### GA4

GA4 Purchase stays server-only (see the GA4 section) and uses the same eligibility decision as the server Meta Purchase, with
`transaction_id` = the order code: it can never be sent for an unpaid order.

## GA4

Browser GA4 stays **GTM-owned**: the plugin never fires GA4 from the browser. Core already pushes complete GA4 ecommerce events into the
dataLayer (`view_item`, `begin_checkout`, `purchase`: `currency`, `value`, `items[]` with `item_id` / `price` / `quantity`), and the plugin
only *adds* the Meta keys to them (`tests/Feature/Ga4CheckoutContractTest.php` proves every core key is byte-identical after enrichment). What
was missing on the live shop is GA4 *tags* in the container: it had only the Google tag (automatic `page_view`) and one GA4 `add_to_cart` tag.

### GA4 view_item and begin_checkout: `docs/gtm/ga4-ecommerce-container.json`

An import fragment (Admin -> Import Container -> **Merge**), separate from the Meta fragment so the two never overwrite each other (distinct ids
and names, proven by `tests/js/ga4-container.test.js`). It adds two GA4 event tags, two triggers and five variables:

| Tag | Trigger | Fires |
|---|---|---|
| `SST GA4 - view_item` | Custom Event `view_item` | once per product page render (a reload is a new product view) |
| `SST GA4 - begin_checkout` | Custom Event `begin_checkout` **and** `event_id` not empty | once per checkout initiation |

After importing, set the constant variable **`SST GA4 - Measurement ID`** to your `G-...` id (it ships as a placeholder). The tags send
`currency`, `value` and `items` exactly as the existing GA4 `add_to_cart` tag does. Do **not** add a GA4 `page_view` tag (the Google tag
already sends it) and do **not** add a GA4 `purchase` tag (see below).

**Why `begin_checkout` is gated on `event_id`.** Core's `PublicCheckoutController::getCheckout` pushes `begin_checkout` on *every* GET of the
checkout page. It cannot be stopped without editing core, so the plugin does not try: it decides per cart whether a render is the first one
(a session signature of the cart lines and total, per checkout token) and only that render carries an `event_id`; every repeat render carries
`event_id = ''`, blank rather than omitted because GTM keeps a key until it is overwritten. The GA4 trigger requires a non-empty id, so a
reload (or navigating away and back to the same checkout) sends nothing, while a changed cart is a new initiation and sends again. This is the
same one-shot mechanism Meta's InitiateCheckout already uses, not a second flag.

Limits, stated plainly: the gate depends on *Add eventID to browser events* (`browser_add_event_id`) being ON (the default); and an install
that sends GA4 through a direct `gtag.js` (no GTM container) cannot be gated, because core's `render()` then also calls `gtag('event', ...)` for
every push regardless of what the plugin puts in the data.

### GA4 purchase: server-only, on purpose

* **A. How it is produced.** `PurchaseSender::send()` (the single choke point for the observers, the instant-payment / free-order listeners and
  the admin retry) builds the payload in `PayloadBuilder::fromOrder()` and posts it to the Measurement Protocol (`Ga4Client`), one `purchase` event
  per order, when *Enable GA4* and *Send Purchase to GA4* are on.
* **B. Browser vs server.** Server-only is the intended design and is documented since 1.0. The shipped GA4 fragment deliberately contains **no** purchase tag.
* **C. Would a browser purchase tag duplicate it? Yes, twice over.** It would add a second GA4 purchase next to the Measurement Protocol one, and it
  would fire on every reload: core's `google-ads-conversion` partial pushes `{ecommerce: null}` and then `{event: 'purchase', ecommerce: {transaction_id, value,
  items...}}` on **every** `window` load of the thank-you page, with no once-per-order guard and no `event_id`. The plugin's Meta gate (one browser Purchase
  per order) does not apply to a GA4 tag reading that push. GA4 removes some duplicate `transaction_id`s in reports, but that is not a guarantee this plugin
  should depend on.
* **D. `transaction_id`.** Already canonical: the order code, the same string as Meta's Purchase `event_id` (asserted in the tests).
* **E. Reload.** The server send is idempotent per order (a stored payload marked `sent`, plus a successful-log check; repeats are logged as
  duplicates and skipped). Nothing in the browser sends GA4 purchase.

`ga4_send_non_purchase_server_events` is still read by no code (it is declared and shown on the settings page but sends nothing): no server GA4 for
view_item / begin_checkout exists. Removing the checkbox is a user-visible settings change and is left for the owner to decide.

### Known behaviours that are not this plugin's to change

* **Meta InitiateCheckout / AddToCart order on Buy Now.** The browser order is AddToCart then InitiateCheckout: the queued Buy Now AddToCart is pushed when
  the storefront script runs, ahead of core's footer `begin_checkout` push (asserted). The *ids* look inverted only because the InitiateCheckout id is
  minted by PHP while the page renders and the replayed AddToCart id is minted later by the browser script: an id's timestamp is a name, not the time Meta
  orders by. Server copies are separate beacons handled by parallel workers with `event_time` = the second the request was handled, so two events sent
  together can share a second and reach the log in either order.
* **A GA4 `value` that is not the cart total (core 3.11.10).** `GoogleTagManager::beginCheckout` builds a quantity map keyed by *product id*
  (`Cart::content()->pluck('qty', 'id')`), assigns it to items that are one per cart *line*, and derives the event `value` from those items. A cart that
  holds the same product on more than one line therefore reports `lines x price x quantity`. It showed once on the live shop as `value 5600 / items x8 twice`
  for a cart the page itself rendered as one line of 8 (`2,800`; a reload showed `2,800`), which is what a cart that still held two lines of the product when
  `products()` was built would produce (inferred from the code: the cart could not be inspected at that moment, and the live core, 3.11.10, is newer than the 3.11.8
  used for local tests). The plugin's own numbers are unaffected by construction: the Meta
  browser `meta_value` is the server copy's value, and both are built from the cart lines (asserted for a clean cart, a cart that already holds the product, and
  two lines of the same product). Only the GA4-facing core `value` / `items` are affected, and only where a GA4 tag reads them. This is core behaviour: it is not
  patched here and is not reproducible on a normal cart.

## Tests

* `tests/Feature/MetaDeduplicationTest.php` -- real pages through the HTTP kernel (ViewContent, checkout, thank-you), the CAPI
  payload, cookies, native pixel suppression and the GTM-tag cross-check.
* `tests/Feature/FrontendScriptBehaviourTest.php` + `tests/js/frontend-script.test.js` -- the real storefront script in Node
  (needs `node`; skipped without it).
* `tests/Feature/Ga4CheckoutContractTest.php` + `tests/js/ga4-container.test.js` -- what GA4 and Meta read from the product and checkout dataLayer, the
  begin_checkout one-shot gate, GA4 purchase being server-only, the Buy Now order, and the cart-state invariants; the JS half replays the real pushes through
  `docs/gtm/ga4-ecommerce-container.json` (a GTM emulator, like the test below).
* `tests/js/pixel-history-guard.test.js` -- the head snippet in Node, including Meta's own bfcache `pageshow` listener copied verbatim from `fbevents.js`.
* `tests/js/gtm-tags.test.js` -- executes the fragment's tag code against the plugin's real output. It **emulates** GTM's trigger
  evaluation; always Preview the container in GTM before publishing.
