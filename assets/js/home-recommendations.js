/* Home — "Recommended For You": real picks ranked by /api/recommendations.php */
(function () {
    'use strict';

    var section = document.getElementById('section-recommended');
    var track = document.getElementById('recommendedGrid');
    if (!section || !track) return;

    var pillsEl = document.getElementById('dtrPills');
    var prevBtn = document.getElementById('dtrPrev');
    var nextBtn = document.getElementById('dtrNext');
    var progress = document.getElementById('dtrProgress');
    var thumb = document.getElementById('dtrProgressThumb');

    var state = { data: window.DT_REC_INITIAL || null, filter: 'all' };

    var ICON = {
        heart: '<svg viewBox="0 0 24 24"><path d="M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z"/></svg>',
        eye: '<svg viewBox="0 0 24 24"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>',
        bag: '<svg viewBox="0 0 24 24"><path d="M6 2L3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4z"/><line x1="3" y1="6" x2="21" y2="6"/><path d="M16 10a4 4 0 0 1-8 0"/></svg>',
        check: '<svg viewBox="0 0 24 24"><polyline points="20 6 9 17 4 12"/></svg>',
        star: '<svg viewBox="0 0 24 24"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>',
        spark: '<svg viewBox="0 0 24 24"><path d="M12 3v3M12 18v3M3 12h3M18 12h3M5.6 5.6l2.1 2.1M16.3 16.3l2.1 2.1M5.6 18.4l2.1-2.1M16.3 7.7l2.1-2.1"/></svg>',
        trend: '<svg viewBox="0 0 24 24"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></svg>',
        clock: '<svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>'
    };

    function esc(v) {
        return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function money(n) {
        return '\u20B9' + Math.round(Number(n) || 0).toLocaleString('en-IN');
    }

    function readIds(key) {
        try {
            var list = JSON.parse(localStorage.getItem(key) || '[]');
            if (!Array.isArray(list)) return [];
            return list.map(function (x) {
                return parseInt(x && typeof x === 'object' ? (x.product_id || x.id) : x, 10);
            }).filter(function (id) { return id > 0; });
        } catch (e) {
            return [];
        }
    }

    function readSignals() {
        return {
            viewed: readIds('dtbrands_recently_viewed'),
            wishlist: readIds('dtbrands_wishlist'),
            cart: readIds('dtbrands_cart')
        };
    }

    function inWishlist(id) {
        return readIds('dtbrands_wishlist').indexOf(Number(id)) !== -1;
    }

    function ring(match) {
        var c = 2 * Math.PI * 7;
        var filled = (Math.max(0, Math.min(100, match)) / 100) * c;
        return '<svg class="dtr-ring" viewBox="0 0 18 18" aria-hidden="true">' +
            '<circle class="dtr-ring-bg" cx="9" cy="9" r="7"></circle>' +
            '<circle class="dtr-ring-fg" cx="9" cy="9" r="7" stroke-dasharray="' + filled.toFixed(2) + ' ' + c.toFixed(2) + '"></circle></svg>';
    }

    function reasonIcon(type) {
        if (type === 'bestseller' || type === 'rated') return ICON.trend;
        if (type === 'revisit') return ICON.clock;
        if (type === 'saved') return ICON.heart;
        return ICON.spark;
    }

    function cardHtml(p, index) {
        var saved = inWishlist(p.id);
        var flags = '';
        if (p.match) {
            flags += '<span class="dtr-flag dtr-flag-match" title="How closely this matches what you browse, save and buy">' + ring(p.match) + esc(p.match) + '% match</span>';
        } else if (p.badge) {
            flags += '<span class="dtr-flag dtr-flag-trend">' + esc(p.badge) + '</span>';
        }
        if (p.discount > 0) {
            flags += '<span class="dtr-flag dtr-flag-off">' + esc(p.discount) + '% OFF</span>';
        }

        var stock = (p.stock_qty > 0 && p.stock_qty <= 5)
            ? '<span class="dtr-stock">Only ' + esc(p.stock_qty) + ' left</span>' : '';

        var rating = (p.reviews_count > 0)
            ? '<div class="dtr-rating">' + ICON.star + Number(p.rating).toFixed(1) + '<span>(' + esc(p.reviews_count) + ' review' + (p.reviews_count === 1 ? '' : 's') + ')</span></div>' : '';

        var mrp = p.old_price > 0
            ? '<span class="dtr-price-mrp">' + money(p.old_price) + '</span><span class="dtr-price-off">' + esc(p.discount) + '% off</span>' : '';

        var reason = p.reason && p.reason.text
            ? '<p class="dtr-reason">' + reasonIcon(p.reason.type) + '<span class="dtr-reason-text">' + esc(p.reason.text) + '</span></p>' : '';

        return '<article class="dtr-card" data-product-id="' + esc(p.id) + '" style="animation-delay:' + Math.min(index, 8) * 45 + 'ms">' +
            '<div class="dtr-media">' +
                '<a class="dtr-media-link" href="' + esc(p.url) + '" aria-label="' + esc(p.name) + '">' +
                    '<img class="dtr-img" src="' + esc(p.image || '/assets/images/no-image.svg') + '" alt="' + esc(p.name) + '" loading="lazy" onerror="this.onerror=null;this.src=\'/assets/images/no-image.svg\';">' +
                '</a>' +
                '<div class="dtr-flags">' + flags + '</div>' +
                '<div class="dtr-tools">' +
                    '<button type="button" class="dtr-tool wish-btn' + (saved ? ' active' : '') + '" data-id="' + esc(p.id) + '" data-rec-action="wish" aria-pressed="' + saved + '" aria-label="' + (saved ? 'Remove from wishlist' : 'Save to wishlist') + '">' +
                        ICON.heart.replace('<path ', '<path fill="' + (saved ? '#DC2626' : 'none') + '" stroke="' + (saved ? '#DC2626' : 'currentColor') + '" ') +
                    '</button>' +
                    '<button type="button" class="dtr-tool dtr-quick" data-id="' + esc(p.id) + '" data-rec-action="quick" aria-label="Quick view">' + ICON.eye + '</button>' +
                '</div>' +
                stock +
            '</div>' +
            '<div class="dtr-body">' +
                '<span class="dtr-cat">' + esc(p.category || 'Ethnic Wear') + '</span>' +
                '<h3 class="dtr-name"><a href="' + esc(p.url) + '">' + esc(p.name) + '</a></h3>' +
                rating +
                '<div class="dtr-price"><span class="dtr-price-now">' + money(p.price) + '</span>' + mrp + '</div>' +
                reason +
                '<button type="button" class="dtr-add" data-id="' + esc(p.id) + '" data-rec-action="cart">' + ICON.bag + '<span>Add to Bag</span></button>' +
            '</div>' +
        '</article>';
    }

    function describeSignals(s) {
        var parts = [];
        if (s.viewed) parts.push(s.viewed + ' viewed');
        if (s.wishlist) parts.push(s.wishlist + ' saved');
        if (s.cart) parts.push(s.cart + ' in bag');
        if (s.purchased) parts.push(s.purchased + ' bought');
        return parts.length ? 'Based on ' + parts.join(' \u00B7 ') : 'Ranked by ratings & bestsellers';
    }

    function renderHeader(data) {
        var personal = data.mode === 'personal';
        section.classList.toggle('is-personal', personal);
        document.getElementById('dtrModeLabel').textContent = personal ? 'Picked For You' : 'Trending Picks';
        document.getElementById('dtrContextText').textContent = personal ? describeSignals(data.signals || {}) : 'Ranked by ratings & bestsellers';
        document.getElementById('dtrSubtitle').textContent = personal
            ? 'Matched to the categories, fabrics and price range you have been exploring. Every visit sharpens these picks.'
            : 'Browse, save or add pieces to your bag \u2014 these picks re-rank around the categories, fabrics and price range you love.';
    }

    function renderPills(data) {
        var cats = data.categories || [];
        if (cats.length < 2) {
            pillsEl.innerHTML = '';
            return;
        }
        var total = (data.products || []).length;
        var html = '<button type="button" class="dtr-pill' + (state.filter === 'all' ? ' is-active' : '') + '" data-filter="all" role="tab" aria-selected="' + (state.filter === 'all') + '">All picks<span class="dtr-pill-count">' + total + '</span></button>';
        cats.forEach(function (c) {
            var key = String(c.name).toLowerCase();
            var active = state.filter === key;
            html += '<button type="button" class="dtr-pill' + (active ? ' is-active' : '') + '" data-filter="' + esc(key) + '" role="tab" aria-selected="' + active + '">' + esc(c.name) + '<span class="dtr-pill-count">' + esc(c.count) + '</span></button>';
        });
        pillsEl.innerHTML = html;
    }

    function render() {
        var data = state.data;
        if (!data || !Array.isArray(data.products) || !data.products.length) {
            section.style.display = 'none';
            return;
        }
        section.style.display = '';
        var known = (data.categories || []).some(function (c) { return String(c.name).toLowerCase() === state.filter; });
        if (!known) state.filter = 'all';

        renderHeader(data);
        renderPills(data);

        var list = data.products.filter(function (p) {
            return state.filter === 'all' || String(p.category).toLowerCase() === state.filter;
        });
        track.innerHTML = list.length
            ? list.map(cardHtml).join('')
            : '<div class="dtr-empty">No picks in this category yet.</div>';
        track.scrollLeft = 0;
        requestAnimationFrame(syncScroll);
    }

    function load() {
        var signals = readSignals();
        var hasSignals = signals.viewed.length || signals.wishlist.length || signals.cart.length;
        if (!hasSignals && state.data) {
            render();
            return;
        }
        fetch('/api/recommendations.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({ viewed: signals.viewed, wishlist: signals.wishlist, cart: signals.cart, limit: 12 })
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success) state.data = res;
                render();
            })
            .catch(render);
    }

    function syncScroll() {
        var max = track.scrollWidth - track.clientWidth;
        var scrollable = max > 4;
        if (progress) progress.hidden = !scrollable;
        if (prevBtn) prevBtn.disabled = !scrollable || track.scrollLeft <= 4;
        if (nextBtn) nextBtn.disabled = !scrollable || track.scrollLeft >= max - 4;
        if (scrollable && thumb && progress) {
            var w = Math.max(32, (track.clientWidth / track.scrollWidth) * progress.clientWidth);
            thumb.style.width = w + 'px';
            thumb.style.transform = 'translateX(' + (track.scrollLeft / max) * (progress.clientWidth - w) + 'px)';
        }
    }

    function slide(dir) {
        track.scrollBy({ left: dir * track.clientWidth * 0.85, behavior: 'smooth' });
    }

    function countCategories(products) {
        var counts = {};
        products.forEach(function (p) { counts[p.category] = (counts[p.category] || 0) + 1; });
        return Object.keys(counts).sort(function (a, b) { return counts[b] - counts[a]; })
            .map(function (name) { return { name: name, count: counts[name] }; });
    }

    // Items in the bag are no longer recommended: retire the card once added.
    function retireCard(id) {
        var card = track.querySelector('.dtr-card[data-product-id="' + id + '"]');
        if (card) card.classList.add('is-leaving');
        setTimeout(function () {
            var data = state.data;
            data.products = data.products.filter(function (p) { return Number(p.id) !== id; });
            data.categories = countCategories(data.products);
            var keep = track.scrollLeft;
            render();
            track.scrollLeft = keep;
            syncScroll();
        }, 300);
    }

    function flashAdded(btn, id) {
        btn.classList.add('is-added');
        btn.innerHTML = ICON.check + '<span>Added to Bag</span>';
        setTimeout(function () { retireCard(id); }, 1300);
    }

    track.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-rec-action]');
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        var id = parseInt(btn.getAttribute('data-id'), 10);
        var action = btn.getAttribute('data-rec-action');
        if (action === 'cart') {
            if (typeof window.dtAddToCart === 'function') window.dtAddToCart(id);
            else if (typeof window.addToCart === 'function') window.addToCart(id, 1);
            if (btn.classList.contains('is-added')) return;
            flashAdded(btn, id);
        } else if (action === 'wish') {
            if (typeof window.dtToggleWishlist === 'function') window.dtToggleWishlist(id);
            else if (typeof window.toggleWishlistProduct === 'function') window.toggleWishlistProduct(id);
            var saved = inWishlist(id);
            btn.classList.toggle('active', saved);
            btn.setAttribute('aria-pressed', String(saved));
            btn.setAttribute('aria-label', saved ? 'Remove from wishlist' : 'Save to wishlist');
        } else if (action === 'quick') {
            if (typeof window.openQuickView === 'function') window.openQuickView(id);
            else window.location.href = '/product.php?id=' + id;
        }
    });

    pillsEl.addEventListener('click', function (e) {
        var pill = e.target.closest('[data-filter]');
        if (!pill) return;
        state.filter = pill.getAttribute('data-filter');
        render();
    });

    if (prevBtn) prevBtn.addEventListener('click', function () { slide(-1); });
    if (nextBtn) nextBtn.addEventListener('click', function () { slide(1); });
    track.addEventListener('scroll', syncScroll, { passive: true });
    window.addEventListener('resize', syncScroll, { passive: true });
    window.addEventListener('pageshow', function (e) { if (e.persisted) load(); });

    load();
})();
