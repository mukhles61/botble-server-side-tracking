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
lists parents unless your feed exports variations).

## Rules that keep it to one pair

* AddToCart: the id is created when Botble confirms the add (`ecommerce.cart.added`) or, for Buy Now, from the queued response
  after the redirect. A failed add creates nothing. Every add gets its own id; there is no shared slot to overwrite.
* ViewContent fires only where Botble renders a product detail page. Home, listing, category, search and cart never do.
* InitiateCheckout fires only on the checkout route. The same cart on the same checkout never produces a second one (session
  guard); a changed cart is a new initiation. The thank-you page is never an initiation.
* Purchase is handed to the browser once per order (30-day cache guard), so reloading the thank-you page repeats nothing. It is
  **off by default** (*Server-only Purchase* stays ON, exactly as before): an install only starts sending a browser Purchase
  when an administrator turns that setting OFF. Stores that already saved the settings page hold an explicit `1`, so the switch
  must be changed by hand.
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
   * *Server-only Purchase* -> OFF to enable the browser Purchase that pairs with the server one (leave ON to keep Purchase
     server-only).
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
| PageView | storefront script, `sst_PageView_<ms>_<rand>`, per page load | `page_view` -> GTM `SST Meta - PageView` | beacon -> CAPI, same id | a real reload is a real new page view (new id, one pair); bfcache restore runs nothing | Meta's auto history PageView is disabled by `MetaPixelHistoryGuard`; the script only boots on load |
| ViewContent | PHP `PageEvents`, `sst_ViewContent_...`, product detail render only | core `view_item` + id -> `SST Meta - ViewContent` | beacon -> CAPI, same id | a real reload is a real new view; a repeat push without an id fires nothing | none |
| AddToCart | storefront script, one per confirmed add | `add_to_cart` + id -> the existing Meta AddToCart tag | beacon -> CAPI, same id | a queued Buy Now is consumed once (sessionStorage), never replayed | none |
| InitiateCheckout | PHP `PageEvents`, once per cart signature per checkout token | core `begin_checkout` + id -> `SST Meta - InitiateCheckout` | beacon -> CAPI, same id | session guard: same cart = no second event | none |
| Purchase | the order code (`$order->code`) | core `purchase` + id -> `SST Meta - Purchase`, once per order (30-day cache guard) | order observers -> CAPI, `event_id` = order code, logged duplicates skipped | guarded: reload / back-forward push blank keys, nothing fires | none |

Browser sources per event: GTM tags only (the plugin fires `fbq` itself only when *Let plugin manage Meta Pixel events* is ON, and Botble's
native Facebook Pixel base code is removed when *Google Tag Manager owns the browser Meta Pixel* is ON). Server sources per event: the
browser-event endpoint for the four page events, the order observers for Purchase.

## GA4

Unchanged. Browser GA4 stays GTM-owned. Server GA4 sends only Purchase. The `ga4_send_non_purchase_server_events` setting is not
read by any code: it is declared and shown in the settings page but never sends anything.

## Tests

* `tests/Feature/MetaDeduplicationTest.php` -- real pages through the HTTP kernel (ViewContent, checkout, thank-you), the CAPI
  payload, cookies, native pixel suppression and the GTM-tag cross-check.
* `tests/Feature/FrontendScriptBehaviourTest.php` + `tests/js/frontend-script.test.js` -- the real storefront script in Node
  (needs `node`; skipped without it).
* `tests/js/gtm-tags.test.js` -- executes the fragment's tag code against the plugin's real output. It **emulates** GTM's trigger
  evaluation; always Preview the container in GTM before publishing.
