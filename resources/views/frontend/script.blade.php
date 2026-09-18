<script>
(function () {
    if (window.botbleSstLoaded) return;
    window.botbleSstLoaded = true;

    var endpoint = '{{ $endpoint }}';
    var sendServerCopy = {{ $sendServerCopy ? 'true' : 'false' }};
    var manageMeta = {{ $manageMeta ? 'true' : 'false' }};
    var addEventId = {{ $addEventId ? 'true' : 'false' }};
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

    function send(name, data) {
        if (name === 'Purchase') return;

        var key = name + ':' + location.href + ':' + JSON.stringify(data || {});
        var now = Date.now();
        if (recent[key] && now - recent[key] < 1500) return;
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
            source_url: location.href,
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
            send('AddToCart', data);
        }, true);
    }
})();
</script>
