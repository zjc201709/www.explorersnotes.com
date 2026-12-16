/* 「加载更多」按钮：博客与论坛共用 */
(function () {
    function init(box) {
        var boxSel = box.getAttribute('data-more-box');
        var target = boxSel ? document.querySelector(boxSel) : null;
        var url = box.getAttribute('data-more-url') || '';
        var btn = box.querySelector('.lm-btn');
        var end = box.querySelector('.lm-end');
        if (!btn || !url) return;

        function nextPage(u) {
            return u.replace(/([?&])page=(\d+)/, function (m, p, n) { return p + 'page=' + (parseInt(n, 10) + 1); });
        }

        btn.addEventListener('click', function () {
            if (box.getAttribute('data-busy') === '1') return;
            box.setAttribute('data-busy', '1');
            btn.textContent = '加载中…';
            var glue = url.indexOf('?') > -1 ? '&' : '?';
            fetch(url + glue + '_partial=1', { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res && res.html) {
                        if (target) target.insertAdjacentHTML('beforeend', res.html);
                    }
                    if (res && res.hasMore) {
                        url = nextPage(url);
                        box.setAttribute('data-more-url', url);
                        btn.textContent = '加载更多';
                    } else {
                        btn.hidden = true;
                        if (end) end.hidden = false;
                    }
                })
                .catch(function () { btn.textContent = '加载更多'; })
                .finally(function () { box.removeAttribute('data-busy'); });
        });
    }

    document.querySelectorAll('.load-more').forEach(init);
})();