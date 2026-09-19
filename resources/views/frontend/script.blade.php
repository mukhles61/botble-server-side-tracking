<script>
(function () {
    if (window.botbleSstLoaded) return;
    window.botbleSstLoaded = true;

    var endpoint = '{{ $endpoint }}';
    var sendServerCopy = {{ $sendServerCopy ? 'true' : 'false' }};
    var manageMeta = {{ $manageMeta ? 'true' : 'false' }};
    var addEventId = {{ $addEventId ? 'true' : 'false' }};
    var storeCurrency = @json($currency);
    var pendingKey = 'botble_sst_pending_add_to_cart';
    var pendingMaxAge = 600000;
    var cartAddedCount = 0;
    var clickTracked = false;
    var recent = {};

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

    function money(value) {
        var parsed = parseFloat(String(value || '').replace(/[^\d.]/g, ''));
        return isNaN(parsed) ? undefined : parsed;
    }

    function currency() {
        return document.querySelector('meta[property="product:price:currency"]')?.content || 'BDT';
    }

    function pageData() {
        var productId = document.querySelector('[data-product-id]')?.getAttribute('data-product-id')
            || document.querySelector('[name="id"], [name="product_id"]')?.value;
        var title = document.querySelector('meta[property="og:title"]')?.content || document.title;
        var price = document.querySelector('meta[property="product:price:amount"]')?.content
            || document.querySelector('[data-product-price]')?.getAttribute('data-product-price');

        return {
            content_ids: productId ? [String(productId)] : [],
            content_name: title,
            content_type: 'product',
            contents: productId ? [{ id: String(productId), quantity: 1, item_price: money(price) }] : [],
            currency: currency(),
            value: money(price)
        };
    }

    function send(name, data, sourceUrl, distinct) {
        if (name === 'Purchase') return;

        var key = name + ':' + location.href + ':' + JSON.stringify(data || {});
        var now = Date.now();
        if (!distinct && recent[key] && now - recent[key] < 1500) return;
        recent[key] = now;

        var eventId = addEventId ? id(name) : undefined;
        var pixelOptions = eventId ? { eventID: eventId } : undefined;

        if (eventId) {
            window.botbleSstEventIds = window.botbleSstEventIds || {};
            window.botbleSstEventIds[name] = {
                id: eventId,
                at: now,
                content_ids: data && data.content_ids ? data.content_ids.slice() : [],
                contents: data && data.contents ? JSON.parse(JSON.stringify(data.contents)) : []
            };
        }

        if (manageMeta && typeof fbq === 'function') {
            fbq('track', name, data || {}, pixelOptions);
        }

        if (!sendServerCopy || !eventId) return;

        var payload = JSON.stringify({
            event_name: name,
            event_id: eventId,
            source_url: sourceUrl || location.href,
            custom_data: data || {}
        });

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
        var data = { content_type: 'product', content_ids: [], contents: [], currency: storeCurrency, value: value };

        if (pending.contentId) {
            data.content_ids = [pending.contentId];
            data.contents = [{ id: pending.contentId, quantity: quantity }];
        }

        var before = window.botbleSstEventIds && window.botbleSstEventIds.AddToCart;
        send('AddToCart', data, pending.sourceUrl, true);
        var after = window.botbleSstEventIds && window.botbleSstEventIds.AddToCart;

        var push = { event: 'add_to_cart', currency: storeCurrency, value: value, items: [pending.item] };

        if (after && after !== before) {
            push.event_id = after.id;

            if (after.content_ids.length) {
                push.content_ids = after.content_ids;
                push.contents = after.contents;
            }
        }

        window.dataLayer = window.dataLayer || [];
        window.dataLayer.push(push);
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

    function watchBuyNow() {
        var jq = window.jQuery;

        if (!jq) return;

        document.addEventListener('ecommerce.cart.added', function () {
            cartAddedCount++;
        });

        jq(document).ajaxSend(function (event, xhr) {
            xhr.sstCartAddedCount = cartAddedCount;
            xhr.sstClickTracked = clickTracked;
        });

        jq(document).ajaxSuccess(function (event, xhr, settings) {
            var response = xhr.responseJSON;

            if (!/cart\/add-to-cart/.test(settings.url || '') || xhr.sstCartAddedCount !== cartAddedCount || xhr.sstClickTracked) return;

            if (response && !response.error && response.data && response.data.next_url && isCartItem(response.data.extra_data)) {
                rememberBuyNow(settings, response);
            }
        });
    }

    trackRememberedBuyNows();

    function isProductPage() {
        return !!document.querySelector('[data-product-id], form.cart-form, form[action*="cart"] [name="id"], meta[property="product:price:amount"]');
    }

    function isCheckoutPage() {
        return /checkout/i.test(location.pathname) || !!document.querySelector('form.checkout-form');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }

    function boot() {
        if (window.jQuery) {
            watchBuyNow();
        } else {
            window.addEventListener('load', watchBuyNow);
        }

        send('PageView', {});

        if (isProductPage()) {
            send('ViewContent', pageData());
        }

        if (isCheckoutPage()) {
            var checkoutData = pageData();
            checkoutData.num_items = document.querySelectorAll('.cart-item, [data-cart-item], .checkout-product').length || undefined;
            send('InitiateCheckout', checkoutData);
        }

        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-bb-toggle="add-to-cart"], [data-add-to-cart], .add-to-cart, button[name="add-to-cart"], a[href*="cart/add"]');
            if (!button) return;

            var data = pageData();
            var form = button.closest('form');
            var clickedId = button.getAttribute('data-id') || form?.querySelector('[name="id"]')?.value;

            var otherProduct = !!clickedId && String(clickedId) !== (data.content_ids || [])[0];

            if (otherProduct) {
                data.content_ids = [String(clickedId)];
                data.contents = [{ id: String(clickedId), quantity: 1 }];
                delete data.content_name;
                delete data.value;
            }

            var qtyInput = (form || button.closest('tr'))?.querySelector('[name="qty"], [name="quantity"]')
                || (otherProduct ? null : document.querySelector('[name="qty"], [name="quantity"]'));
            var qty = qtyInput?.value || 1;
            if (data.contents && data.contents[0]) data.contents[0].quantity = parseInt(qty, 10) || 1;
            clickTracked = true;
            setTimeout(function () { clickTracked = false; }, 0);
            send('AddToCart', data);
        }, true);
    }
})();
</script>
