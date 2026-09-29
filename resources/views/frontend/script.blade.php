{{--
    Storefront half of the Meta browser + server pairing.

    ONE user action -> ONE event_id -> the same event_name on both halves:
      browser -- a dataLayer event carrying event_id (GTM's Meta tag passes it as fbq's eventID), or fbq directly
                 when "Let plugin manage Meta Pixel events" is on;
      server  -- a beacon to the browser-event endpoint, which forwards it to the Conversions API unchanged.

    Where each id comes from:
      PageView              minted here (page_view dataLayer event).
      AddToCart             minted here, at the moment the server CONFIRMS the add: ecommerce.cart.added for a normal
                            add (via window.botbleSst.trackAddToCart, called by the gtm-script override) or the
                            queued response of a Buy Now (see rememberBuyNow). A failed add produces nothing, and
                            every confirmed add gets its own id -- there is no shared slot to overwrite.
                            Without Google Tag Manager core renders no gtm-script, so nothing would call trackAddToCart: the
                            script then handles ecommerce.cart.added itself. The gtm-script override sets
                            window.botbleSstCartBridge, so on a GTM page the fallback stays silent (never two AddToCarts).
                            content_ids: the catalog id the add-to-cart response carries (extra_data.sst_catalog_id, a
                            variation maps to its parent -- the id ViewContent / InitiateCheckout / Purchase use), else
                            the posted product id. The key is removed from the item so items[] (GA4) is unchanged.
      ViewContent,          minted by PageEvents (PHP) and handed to this script in pageEvents; core's own view_item /
      InitiateCheckout,     begin_checkout / purchase dataLayer events carry the same id.
      Purchase              A Purchase descriptor exists ONLY when Purchase Protection approved it (payment confirmed...) and its
                            one-per-order claim was taken. This script is the only place the id-bearing `purchase` is pushed (core's own
                            push carries blank Meta keys). The database claim cannot stop HTML that was already delivered from running
                            again (Back / Forward restore it from the browser cache, descriptor inlined), so the script also keeps
                            a once-per-order guard in sessionStorage: it is set BEFORE the emit, and a page that finds it emits nothing.

    GTM keeps every dataLayer key until something overwrites it, so an event_id left behind by one event would satisfy the
    "event_id is not empty" trigger of a LATER push that carries none (Botble's google-ads-conversion partial pushes a second,
    id-less `purchase` on window load, after this script's page_view). releaseMetaFields() blanks the Meta keys right after
    each push this script makes, so an id can only ever be read by the push that carries it. A normal AddToCart is pushed by the
    gtm-script override right after trackAddToCart returns (synchronously), so its release is scheduled with setTimeout 0.

    RULES FOR EDITING THE JS BELOW (Botble's optimize package deletes every newline from the page):
      1. No `//` line comments inside <script> -- the first one would comment out the rest of the script.
      2. End every statement with a semicolon.
      3. After any change render the script and run `node --check` on it.
--}}
<script>
(function () {
    if (window.botbleSstLoaded) return;
    window.botbleSstLoaded = true;

    var endpoint = '{{ $endpoint }}';
    var sendServerCopy = {{ $sendServerCopy ? 'true' : 'false' }};
    var manageMeta = {{ $manageMeta ? 'true' : 'false' }};
    var addEventId = {{ $addEventId ? 'true' : 'false' }};
    var storeCurrency = @json($currency);
    var pageEvents = @json($pageEvents);
    var pendingKey = 'botble_sst_pending_add_to_cart';
    var purchaseKeyPrefix = 'botble_sst_purchase_';
    var catalogIdKey = 'sst_catalog_id';
    var metaFieldKeys = ['event_id', 'content_ids', 'contents', 'content_type', 'content_name', 'num_items', 'meta_value', 'order_id'];
    var pendingMaxAge = 600000;
    var metaCookieMaxWait = 1500;
    var metaCookiePoll = 100;
    var cartAddedCount = 0;
    var fallbackTracked = {};
    var serverQueue = [];
    var serverQueueTimer = null;
    var serverQueueSince = 0;

    @if ($injectPixel)
    if (!window.fbq) {
        !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
        n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;
        n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;
        t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}
        (window, document,'script','https://connect.facebook.net/en_US/fbevents.js');
        fbq('init', '{{ $pixelId }}');
    }
    @endif

    function id(name) {
        return 'sst_' + name + '_' + Date.now() + '_' + Math.random().toString(36).slice(2, 10);
    }

    function cookie(name) {
        try {
            var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));

            return match ? decodeURIComponent(match[1]) : '';
        } catch (error) {
            return '';
        }
    }

    function gtmPresent() {
        var layer = window.dataLayer;

        if (!layer || !layer.length) return false;

        for (var index = 0; index < layer.length; index++) {
            if (layer[index] && layer[index].event === 'gtm.js') return true;
        }

        return false;
    }

    function waitingForMetaCookies() {
        var hasClickId = /[?&]fbclid=/.test(location.search);

        if (cookie('_fbp')) {
            return hasClickId && !cookie('_fbc');
        }

        return manageMeta || typeof window.fbq === 'function' || gtmPresent();
    }

    function postServerCopy(item) {
        var body = { event_name: item.name, event_id: item.id, source_url: item.sourceUrl || location.href, custom_data: item.data || {} };
        var fbp = cookie('_fbp');
        var fbc = cookie('_fbc');

        if (fbp) body.fbp = fbp;
        if (fbc) body.fbc = fbc;

        var payload = JSON.stringify(body);

        if (navigator.sendBeacon) {
            var blob = new Blob([payload], { type: 'application/json' });
            if (navigator.sendBeacon(endpoint, blob)) return;
        }

        fetch(endpoint, {
            method: 'POST',
            body: payload,
            keepalive: true,
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }
        }).catch(function () {});
    }

    function flushServerQueue() {
        if (serverQueueTimer) {
            clearTimeout(serverQueueTimer);
            serverQueueTimer = null;
        }

        serverQueue.splice(0).forEach(postServerCopy);
    }

    function waitForMetaCookies() {
        if (!waitingForMetaCookies() || Date.now() - serverQueueSince >= metaCookieMaxWait) {
            flushServerQueue();

            return;
        }

        serverQueueTimer = setTimeout(waitForMetaCookies, metaCookiePoll);
    }

    function queueServerCopy(item) {
        serverQueue.push(item);

        if (serverQueueTimer) return;

        if (document.visibilityState === 'hidden') {
            flushServerQueue();

            return;
        }

        serverQueueSince = Date.now();
        waitForMetaCookies();
    }

    function emit(name, eventId, data, sourceUrl, serverCopy) {
        if (manageMeta && typeof fbq === 'function') {
            fbq('track', name, data || {}, eventId ? { eventID: eventId } : undefined);
        }

        if (!eventId) return null;

        if (serverCopy && sendServerCopy) {
            queueServerCopy({ name: name, id: eventId, sourceUrl: sourceUrl, data: data });
        }

        return { id: eventId, content_ids: data && data.content_ids ? data.content_ids : [], contents: data && data.contents ? data.contents : [], value: data ? data.value : undefined };
    }

    function record(name, data, sourceUrl) {
        return emit(name, addEventId ? id(name) : undefined, data, sourceUrl, true);
    }

    function metaFields(recorded) {
        return { event_id: recorded.id, content_ids: recorded.content_ids, contents: recorded.contents, content_type: 'product', meta_value: recorded.value };
    }

    function releaseMetaFields() {
        var release = {};

        metaFieldKeys.forEach(function (key) {
            release[key] = '';
        });

        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push(release);
    }

    function requestedProductId(element) {
        var node = element && element.jquery ? element[0] : element;

        if (!node || !node.getAttribute) return '';

        var form = node.closest ? node.closest('form') : null;
        var field = form ? form.querySelector('[name="id"]') : null;
        var value = node.getAttribute('data-id') || (field ? field.value : '');

        return value ? String(value) : '';
    }

    function catalogId(item, fallback) {
        var value = item ? item[catalogIdKey] : '';

        if (item) delete item[catalogIdKey];

        return value ? String(value) : fallback;
    }

    function trackAddedItem(contentId, item, sourceUrl) {
        contentId = catalogId(item, contentId);

        var quantity = parseInt(item.quantity, 10) || 1;
        var value = (parseFloat(item.price) || 0) * quantity;
        var data = { content_type: 'product', content_ids: [], contents: [], currency: storeCurrency, value: value };

        if (contentId) {
            data.content_ids = [contentId];
            data.contents = [{ id: contentId, quantity: quantity }];
        }

        var recorded = record('AddToCart', data, sourceUrl);

        return recorded ? metaFields(recorded) : null;
    }

    window.botbleSst = {
        trackAddToCart: function (element, item) {
            var fields = trackAddedItem(requestedProductId(element), item);

            if (fields) {
                setTimeout(releaseMetaFields, 0);
            }

            return fields;
        }
    };

    function addedItemFromEvent(detail) {
        var source = detail.extraData;

        if (source && typeof source === 'object') {
            var copy = {};

            for (var key in source) {
                if (Object.prototype.hasOwnProperty.call(source, key)) copy[key] = source[key];
            }

            return copy;
        }

        var node = detail.element && detail.element.jquery ? detail.element[0] : detail.element;
        var holder = node && node.closest ? node.closest('[data-product-id]') : null;

        return holder ? { quantity: 1, price: holder.getAttribute('data-product-price') || 0 } : null;
    }

    function trackCartAddedWithoutGtm(event) {
        if (window.botbleSstCartBridge) return;

        var detail = event && event.detail ? event.detail : {};
        var item = addedItemFromEvent(detail);
        var contentId = requestedProductId(detail.element);

        if (!item) return;

        var guardKey = contentId || 'global';
        var now = Date.now();

        if (fallbackTracked[guardKey] && now - fallbackTracked[guardKey] < 1000) return;

        fallbackTracked[guardKey] = now;
        trackAddedItem(contentId, item);
    }

    document.addEventListener('ecommerce.cart.added', trackCartAddedWithoutGtm);

    function readPendingBuyNows() {
        try {
            var list = JSON.parse(sessionStorage.getItem(pendingKey) || '[]');

            return Array.isArray(list) ? list : [];
        } catch (error) {
            return [];
        }
    }

    function isCartItem(item) {
        return !!item && typeof item === 'object' && !Array.isArray(item) && parseInt(item.quantity, 10) > 0;
    }

    function isFreshBuyNow(pending) {
        return !!pending && isCartItem(pending.item) && Date.now() - pending.at <= pendingMaxAge;
    }

    function rememberBuyNow(settings, response) {
        var contentId = new URLSearchParams(String(settings.data || '')).get('id');
        var list = readPendingBuyNows().filter(isFreshBuyNow);

        list.push({
            at: Date.now(),
            contentId: contentId ? String(contentId) : '',
            sourceUrl: location.href,
            item: response.data.extra_data
        });

        try {
            sessionStorage.setItem(pendingKey, JSON.stringify(list));
        } catch (error) {}
    }

    function trackBuyNow(pending) {
        var quantity = parseInt(pending.item.quantity, 10) || 1;
        var value = (parseFloat(pending.item.price) || 0) * quantity;
        var push = { event: 'add_to_cart', currency: storeCurrency, value: value, items: [pending.item] };
        var fields = trackAddedItem(pending.contentId, pending.item, pending.sourceUrl);

        if (fields) {
            for (var key in fields) {
                push[key] = fields[key];
            }
        }

        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push(push);
        releaseMetaFields();
    }

    function trackRememberedBuyNows() {
        var list = readPendingBuyNows();

        try {
            sessionStorage.removeItem(pendingKey);
        } catch (error) {
            return;
        }

        list.filter(isFreshBuyNow).forEach(trackBuyNow);
    }

    function purchaseAlreadyEmitted(eventId) {
        var key = purchaseKeyPrefix + eventId;

        try {
            if (sessionStorage.getItem(key)) return true;

            sessionStorage.setItem(key, '1');
        } catch (error) {}

        return false;
    }

    function pushPurchase(pageEvent) {
        var data = pageEvent.custom_data || {};

        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push({ event: 'purchase', event_id: pageEvent.event_id, transaction_id: data.order_id, order_id: data.order_id, currency: data.currency, meta_value: data.value, content_ids: data.content_ids, contents: data.contents, content_type: data.content_type });
        releaseMetaFields();
    }

    function watchBuyNow() {
        var jq = window.jQuery;

        if (!jq) return;

        document.addEventListener('ecommerce.cart.added', function () {
            cartAddedCount++;
        });

        jq(document).ajaxSend(function (event, xhr) {
            xhr.sstCartAddedCount = cartAddedCount;
        });

        jq(document).ajaxSuccess(function (event, xhr, settings) {
            var response = xhr.responseJSON;

            if (!/cart\/add-to-cart/.test(settings.url || '') || xhr.sstCartAddedCount !== cartAddedCount) return;

            if (response && !response.error && response.data && response.data.next_url && isCartItem(response.data.extra_data)) {
                rememberBuyNow(settings, response);
            }
        });
    }

    trackRememberedBuyNows();

    function boot() {
        if (window.jQuery) {
            watchBuyNow();
        } else {
            window.addEventListener('load', watchBuyNow);
        }

        var view = record('PageView', {});

        if (view) {
            window.dataLayer = window.dataLayer || [];
            window.dataLayer.push({ event: 'page_view', event_id: view.id, currency: storeCurrency });
            releaseMetaFields();
        }

        pageEvents.forEach(function (pageEvent) {
            var purchase = pageEvent.event_name === 'Purchase';

            if (purchase && purchaseAlreadyEmitted(pageEvent.event_id)) return;

            emit(pageEvent.event_name, pageEvent.event_id, pageEvent.custom_data, undefined, pageEvent.server_copy);

            if (purchase && !manageMeta) {
                pushPurchase(pageEvent);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    window.addEventListener('pagehide', flushServerQueue);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') flushServerQueue();
    });
})();
</script>
