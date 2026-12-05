/* Wishlist price-drop alerts: account sync for signed-in shoppers + on-site banner + drawer tags */
(function () {
    'use strict';
    if (window.__dtPriceDropInit) return;
    window.__dtPriceDropInit = true;

    var KEY = 'dtbrands_wishlist';
    var SYNC_KEY = 'dt_wishlist_synced_customer';
    var SEEN_KEY = 'dt_price_drop_dismissed';
    var state = { signedIn: false, applying: false };
    window.dtPriceDrops = window.dtPriceDrops || {};

    function readList() {
        try {
            var l = JSON.parse(localStorage.getItem(KEY) || '[]');
            return Array.isArray(l) ? l : [];
        } catch (e) { return []; }
    }

    function idOf(x) {
        return parseInt(x && typeof x === 'object' ? (x.product_id || x.id) : x, 10) || 0;
    }

    function ids(list) {
        return list.map(idOf).filter(function (id) { return id > 0; });
    }

    function post(body) {
        return fetch('/api/price-drops.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json(); });
    }

    function money(n) {
        return '\u20B9' + Math.round(Number(n) || 0).toLocaleString('en-IN');
    }

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // Every wishlist write on the site (cards, drawer, product page, quick view) goes through localStorage.
    var nativeSet = Storage.prototype.setItem;
    Storage.prototype.setItem = function (k, v) {
        var watch = k === KEY && state.signedIn && !state.applying && this === window.localStorage;
        var before = watch ? ids(readList()) : null;
        nativeSet.apply(this, arguments);
        if (!before) return;
        var after = ids(readList());
        after.forEach(function (id) { if (before.indexOf(id) === -1) post({ action: 'save', id: id }); });
        before.forEach(function (id) { if (after.indexOf(id) === -1) post({ action: 'unsave', id: id }); });
    };

    function applyAccountList(items) {
        var local = {};
        readList().forEach(function (x) { local[idOf(x)] = x; });
        var list = items.map(function (it) {
            var prev = local[it.id] || {};
            return Object.assign({}, prev, {
                id: it.id,
                name: it.name,
                image: it.image || prev.image,
                category: it.category || prev.category || '',
                fabric: it.fabric || prev.fabric || '',
                price: it.price,
                old_price: it.old_price,
                saved_price: it.saved_price
            });
        });
        state.applying = true;
        localStorage.setItem(KEY, JSON.stringify(list));
        state.applying = false;
        window.wishlistState = list;
    }

    function refreshUi() {
        if (typeof window.dtSyncBadges === 'function') window.dtSyncBadges();
        if (typeof window.renderWishlist === 'function') window.renderWishlist();
    }

    function signature(drops) {
        return drops.map(function (d) { return d.id + ':' + d.price; }).join('|');
    }

    function showBanner(drops) {
        var sig = signature(drops);
        if (!drops.length || sessionStorage.getItem(SEEN_KEY) === sig) return;
        var old = document.getElementById('dtPriceDropBanner');
        if (old) old.remove();

        var title = drops.length === 1 ? 'Price dropped on an item you saved' : 'Price dropped on ' + drops.length + ' items you saved';
        var rows = drops.slice(0, 2).map(function (d) {
            return '<a class="dtpd-item" href="' + esc(d.url) + '">' +
                '<img src="' + esc(d.image || '/assets/images/no-image.svg') + '" alt="" onerror="this.onerror=null;this.src=\'/assets/images/no-image.svg\';">' +
                '<span class="dtpd-item-body"><span class="dtpd-item-name">' + esc(d.name) + '</span>' +
                '<span class="dtpd-item-price"><strong>' + money(d.price) + '</strong><s>' + money(d.saved_price) + '</s><em>-' + esc(d.drop_percent) + '%</em></span></span></a>';
        }).join('');
        var more = drops.length > 2 ? '<p class="dtpd-more">+ ' + (drops.length - 2) + ' more in your wishlist</p>' : '';

        var el = document.createElement('aside');
        el.id = 'dtPriceDropBanner';
        el.className = 'dtpd-banner';
        el.setAttribute('role', 'status');
        el.setAttribute('data-testid', 'price-drop-banner');
        el.innerHTML =
            '<button type="button" class="dtpd-close" aria-label="Dismiss" data-testid="price-drop-banner-close">&times;</button>' +
            '<div class="dtpd-head"><span class="dtpd-icon"><svg viewBox="0 0 24 24"><polyline points="23 18 13.5 8.5 8.5 13.5 1 6"/><polyline points="17 18 23 18 23 12"/></svg></span>' +
            '<div><p class="dtpd-kicker">Price drop alert</p><h4 class="dtpd-title" data-testid="price-drop-banner-title">' + esc(title) + '</h4></div></div>' +
            '<div class="dtpd-items">' + rows + '</div>' + more +
            '<button type="button" class="dtpd-cta" data-testid="price-drop-banner-view">View wishlist</button>';
        document.body.appendChild(el);
        requestAnimationFrame(function () { el.classList.add('is-in'); });

        function dismiss() {
            sessionStorage.setItem(SEEN_KEY, sig);
            el.classList.remove('is-in');
            setTimeout(function () { el.remove(); }, 300);
        }
        el.querySelector('.dtpd-close').addEventListener('click', dismiss);
        el.querySelector('.dtpd-cta').addEventListener('click', function () {
            dismiss();
            if (typeof window.openWishlistDrawer === 'function') window.openWishlistDrawer();
            else window.location.href = '/wishlist';
        });
    }

    function check() {
        var items = readList().map(function (x) {
            return { id: idOf(x), price: parseFloat(x.saved_price || x.price || 0) || 0 };
        }).filter(function (x) { return x.id > 0; });
        var firstSync = !localStorage.getItem(SYNC_KEY);

        post({ action: 'check', items: items, first_sync: firstSync }).then(function (res) {
            if (!res || !res.success) return;
            state.signedIn = !!res.signed_in;
            if (res.signed_in) {
                localStorage.setItem(SYNC_KEY, String(res.customer_id));
                applyAccountList(res.items || []);
            } else {
                localStorage.removeItem(SYNC_KEY);
            }
            var map = {};
            (res.drops || []).forEach(function (d) { map[d.id] = d; });
            window.dtPriceDrops = map;
            refreshUi();
            showBanner(res.drops || []);
        }).catch(function () {});
    }

    window.dtCheckPriceDrops = check;
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', check);
    else check();
})();
