{{--
    Supersedes plugins/ecommerce's themes/includes/gtm-script.blade.php (see
    BotbleServerSideTrackingServiceProvider::registerGtmScriptOverride()).

    RULES FOR EDITING THIS FILE -- read before touching the JS below:
      1. NO `//` line comments inside <script>. Botble's optimize package
         (optimize_collapse_white_space) deletes every newline from the page, so the
         first `//` would comment out the rest of the script and the whole block
         would fail with "SyntaxError: Unexpected end of input". That is exactly what
         broke every client-side GTM event (add_to_cart included) on ecommerce 3.11.10.
         Comment in Blade (like this block) instead -- it never reaches the browser.
      2. End EVERY statement with a semicolon -- no reliance on automatic semicolon
         insertion, for the same reason (there are no newlines to insert them at).
      3. After any change, render a page and run `node --check` on the inline block.

    Behaviour notes:
      - Client-side events always push a flat {event: ..., ...data} object -- the same
        shape GoogleTagManager::render() uses for the server-rendered view_item /
        begin_checkout / purchase events -- so existing GTM Custom Event triggers match.
        gtag() is used only for the direct GA4 "id" setup, where there is no GTM container.
      - add_to_cart quantity/value come from the quantity that was actually submitted. Core's
        extra_data carries the cart LINE total (which over-reports on repeat adds), so
        CorrectAddToCartTrackingQuantity rewrites extra_data.quantity in the add-to-cart
        response; this script only has to read it. Do not try to recover the quantity from a
        click or from the form here: the sticky button re-triggers a jQuery click on the main
        form's button (no native event), and the theme resets the qty input to 1 before it
        dispatches ecommerce.cart.added.
      - There is no pre-AJAX add_to_cart push: an event is only pushed once the server has
        confirmed the add (ecommerce.cart.added), so failed adds push nothing.
      - Each confirmed add is handed to the SST frontend script (window.botbleSst.trackAddToCart),
        which mints one event_id for it, sends the server copy with that id and returns it. The push
        then also carries event_id, content_ids, contents, content_type and meta_value -- exactly
        the values SST sent to its server copy. event_id lets a GTM Meta Pixel tag reuse it as the
        eventID so Meta can de-duplicate. content_ids / contents are the Meta CATALOG identifier
        (numeric ec_products.id, the feed's <g:id>) for the Meta tag to use. They are separate,
        additive keys: items[] (and its item_id, which core sets to SKU or id) is untouched,
        so GA4 keeps receiving exactly what it did before. The id belongs to this response alone,
        so two adds in quick succession can never share or overwrite one; an add the server rejected
        never reaches this code, so it never produces an id or a server copy.
      - window.botbleSstCartBridge = true tells the SST script that THIS script owns confirmed adds on the page, so the SST
        script's own GTM-less ecommerce.cart.added fallback stays silent: one confirmed add = one AddToCart.
        The bridge is set while this script is parsed, so the add_to_cart listener must exist from that same moment: it is
        registered at parse time, NOT in boot() (which waits for window.load). A shopper can add to cart long before load
        fires on a heavy page; with the listener inside boot() that add found the bridge set and no listener, and was lost.
        It is registered once here only; boot() never registers it again.
      - extra_data.sst_catalog_id (added by CorrectAddToCartTrackingQuantity) is the Meta catalog id of the added line. SST
        reads it for content_ids; it is deleted from productData before the push, so items[] (GA4) never carries it.
--}}
@php
    $gtmType = setting('google_tag_manager_type');

    if (! $gtmType) {
        if (setting('gtm_container_id')) {
            $gtmType = 'gtm';
        } elseif (setting('google_tag_manager_code')) {
            $gtmType = 'code';
        } elseif (setting('custom_tracking_header_js') || setting('custom_tracking_body_html')) {
            $gtmType = 'custom';
        } else {
            $gtmType = 'id';
        }
    }
@endphp
<script>
(function () {
    window.botbleSstCartBridge = true;
    var useGtag = {{ $gtmType === 'id' ? 'true' : 'false' }};
    var currency = @json(get_application_currency()->title);
    var trackedEvents = window.gtmTrackedEvents = window.gtmTrackedEvents || {};

    function isEventTracked(eventName, productId) {
        var key = eventName + '_' + (productId || 'global');
        var now = Date.now();

        if (trackedEvents[key] && (now - trackedEvents[key]) < 1000) {
            return true;
        }

        trackedEvents[key] = now;

        return false;
    }

    function pushEvent(eventName, eventData) {
        if (useGtag && typeof gtag === 'function') {
            gtag('event', eventName, eventData);

            return;
        }

        window.dataLayer = window.dataLayer || [];

        var dataLayerEvent = { event: eventName };

        for (var key in eventData) {
            if (Object.prototype.hasOwnProperty.call(eventData, key)) {
                dataLayerEvent[key] = eventData[key];
            }
        }

        window.dataLayer.push(dataLayerEvent);
    }

    function formatItemCategories(categories) {
        var formattedCategories = {};

        if (!categories) {
            return formattedCategories;
        }

        String(categories).split(',').forEach(function (name, index) {
            formattedCategories[index === 0 ? 'item_category' : 'item_category' + index] = name;
        });

        return formattedCategories;
    }

    function getProductDataFromElement($element) {
        var $productElement = $element.data('product-id') ? $element : $element.closest('[data-product-id]');

        if (!$productElement.length || !$productElement.data('product-id')) {
            return null;
        }

        var data = {
            item_id: $productElement.data('product-id'),
            item_name: $productElement.data('product-name') || '',
            price: parseFloat($productElement.data('product-price')) || 0,
            item_brand: $productElement.data('product-brand') || ''
        };
        var categories = formatItemCategories($productElement.data('product-categories'));

        for (var key in categories) {
            data[key] = categories[key];
        }

        return data;
    }

    function resolveProductData(detail, fallbackQuantity) {
        var productData = null;

        if (detail.extraData) {
            productData = Object.assign({}, detail.extraData);
        } else {
            productData = getProductDataFromElement($(detail.element));

            if (!productData) {
                return null;
            }

            productData.quantity = fallbackQuantity;
        }

        return productData;
    }

    function trackCartEvent(eventName, detail, quantityOverride) {
        var productData = resolveProductData(detail, quantityOverride || 1);

        if (!productData) {
            return;
        }

        if (quantityOverride) {
            productData.quantity = quantityOverride;
        }

        productData.quantity = parseInt(productData.quantity, 10) || 1;

        if (isEventTracked(eventName, productData.item_id)) {
            return;
        }

        var payload = {
            currency: currency,
            value: (parseFloat(productData.price) || 0) * productData.quantity,
            items: [productData]
        };

        if (eventName === 'add_to_cart') {
            var sst = window.botbleSst ? window.botbleSst.trackAddToCart(detail.element, productData) : null;

            delete productData.sst_catalog_id;

            if (sst) {
                for (var sstKey in sst) {
                    payload[sstKey] = sst[sstKey];
                }
            }
        }

        pushEvent(eventName, payload);
    }

    function trackWishlistOrCompareEvent(eventName, detail) {
        var productData = resolveProductData(detail, 1);

        if (!productData) {
            return;
        }

        productData.quantity = 1;

        if (isEventTracked(eventName, productData.item_id)) {
            return;
        }

        pushEvent(eventName, {
            currency: currency,
            value: parseFloat(productData.price) || 0,
            items: [productData]
        });
    }

    document.addEventListener('ecommerce.cart.added', function (e) {
        trackCartEvent('add_to_cart', e.detail, null);
    });

    function boot() {
        document.addEventListener('ecommerce.cart.removed', function (e) {
            var element = $(e.detail.element);
            var quantity = e.detail.extraData ? null : (parseInt(element.data('product-quantity'), 10) || 1);

            trackCartEvent('remove_from_cart', e.detail, quantity);
        });

        document.addEventListener('ecommerce.wishlist.added', function (e) {
            trackWishlistOrCompareEvent('add_to_wishlist', e.detail);
        });

        document.addEventListener('ecommerce.wishlist.removed', function (e) {
            trackWishlistOrCompareEvent('remove_from_wishlist', e.detail);
        });

        document.addEventListener('ecommerce.compare.added', function (e) {
            trackWishlistOrCompareEvent('add_to_compare', e.detail);
        });

        document.addEventListener('ecommerce.compare.removed', function (e) {
            trackWishlistOrCompareEvent('remove_from_compare', e.detail);
        });

        $(document).on('click', '[data-bb-toggle="product-link"], .product-item a, .product-card a', function (e) {
            var currentTarget = $(e.currentTarget);
            var productElement = currentTarget.closest('[data-product-id]').length
                ? currentTarget.closest('[data-product-id]')
                : currentTarget;

            if (!productElement.data('product-id')) {
                return;
            }

            var listName = productElement.data('product-list-name') || 'Product List';
            var item = {
                item_id: productElement.data('product-id'),
                item_name: productElement.data('product-name'),
                price: productElement.data('product-price'),
                index: productElement.data('product-list-index') || 0,
                item_brand: productElement.data('product-brand')
            };
            var categories = formatItemCategories(productElement.data('product-categories'));

            for (var key in categories) {
                item[key] = categories[key];
            }

            pushEvent('select_item', {
                item_list_id: String(listName).toLowerCase().replace(/\s+/g, '_'),
                item_list_name: listName,
                items: [item]
            });
        });

        $(document).on('bb-promotion-view', function (e, promotionData) {
            if (!promotionData || !promotionData.items) {
                return;
            }

            pushEvent('view_promotion', {
                promotion_id: promotionData.id || '',
                promotion_name: promotionData.name || '',
                creative_name: promotionData.creative || '',
                creative_slot: promotionData.slot || '',
                location_id: promotionData.location || '',
                items: promotionData.items
            });
        });

        $(document).on('click', '[data-bb-toggle="promotion-link"]', function (e) {
            var currentTarget = $(e.currentTarget);

            pushEvent('select_promotion', {
                promotion_id: currentTarget.data('promotion-id') || '',
                promotion_name: currentTarget.data('promotion-name') || '',
                creative_name: currentTarget.data('promotion-creative') || '',
                creative_slot: currentTarget.data('promotion-slot') || '',
                location_id: currentTarget.data('promotion-location') || ''
            });
        });

        var scrollDepths = [25, 50, 75, 90];
        var scrolledDepths = [];

        $(window).on('scroll', function () {
            var scrollPercent = Math.round(($(window).scrollTop() / ($(document).height() - $(window).height())) * 100);

            scrollDepths.forEach(function (depth) {
                if (scrollPercent >= depth && scrolledDepths.indexOf(depth) === -1) {
                    scrolledDepths.push(depth);

                    pushEvent('scroll', { percent_scrolled: depth });
                }
            });
        });

        var startTime = Date.now();
        var timeEngagementThresholds = [10, 30, 60, 120, 180];
        var firedThresholds = [];

        setInterval(function () {
            var timeOnPage = Math.round((Date.now() - startTime) / 1000);

            timeEngagementThresholds.forEach(function (threshold) {
                if (timeOnPage >= threshold && firedThresholds.indexOf(threshold) === -1) {
                    firedThresholds.push(threshold);

                    pushEvent('user_engagement', { engagement_time_msec: threshold * 1000 });
                }
            });
        }, 5000);

        @if(session('ecommerce_customer_registered'))
        pushEvent('sign_up', { method: 'email' });
        @endif

        $(document).on('ajaxComplete', function (event, xhr, settings) {
            if (!settings.url || settings.url.indexOf('ajax/search') === -1) {
                return;
            }

            var searchTerm = $('.bb-form-quick-search input[name="q"]').val();

            if (searchTerm) {
                setTimeout(function () {
                    pushEvent('search', {
                        search_term: searchTerm,
                        result_count: $('.bb-quick-search-results .bb-quick-search-item').length
                    });
                }, 100);
            }
        });

        @if(request()->routeIs('public.products') && request('q'))
        pushEvent('search', {
            search_term: @json(BaseHelper::stringify(request('q'))),
            result_count: document.querySelectorAll('.product-item, .product-card, [data-product-id]').length
        });
        @endif
    }

    if (document.readyState === 'complete') {
        boot();
    } else {
        window.addEventListener('load', boot);
    }
})();
</script>
