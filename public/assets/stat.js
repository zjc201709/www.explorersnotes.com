/**
 * 站内统计采集脚本
 * - 页面加载上报 PV（sendBeacon，失败自动降级 XHR）
 * - 离开页面 / 切后台时上报停留时长
 * - 自定义事件：syrStat.track('名称', {键: 值})
 */
(function () {
    if (window.__syrStatLoaded) return;
    window.__syrStatLoaded = true;

    var EP = '/stat/collect';
    var path = location.pathname || '/';
    // 后台、接口、预览类页面不统计
    if (/^\/(admin|stat\/collect|api)(\/|$)/.test(path)) return;

    // 排除标识：地址带 ?notrack=1 或浏览器已有 syr_notrack=1 cookie 时，整站不再上报
    try {
        var qs = new URLSearchParams(location.search);
        if (qs.get('notrack') === '1') {
            document.cookie = 'syr_notrack=1;path=/;max-age=315360000;samesite=lax';
            return;
        }
    } catch (e) {}
    if (/(^|;\s*)syr_notrack=1(;|$)/.test(document.cookie || '')) return;

    var startAt = Date.now();
    var staySent = false;

    function url() {
        return path + (location.search || '');
    }

    function utm() {
        try {
            var p = new URLSearchParams(location.search);
            return p.get('utm_source') || p.get('from') || '';
        } catch (e) {
            return '';
        }
    }

    function screenSize() {
        try {
            return (window.screen.width || 0) + 'x' + (window.screen.height || 0);
        } catch (e) {
            return '';
        }
    }

    function encode(data) {
        var parts = [];
        for (var k in data) {
            if (!Object.prototype.hasOwnProperty.call(data, k)) continue;
            var v = data[k] == null ? '' : String(data[k]);
            parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v.slice(0, 500)));
        }
        return parts.join('&');
    }

    function send(data) {
        var body = encode(data);
        try {
            if (navigator.sendBeacon) {
                var blob = new Blob([body], { type: 'application/x-www-form-urlencoded;charset=UTF-8' });
                if (navigator.sendBeacon(EP, blob)) return;
            }
        } catch (e) {}
        try {
            var x = new XMLHttpRequest();
            x.open('POST', EP, true);
            x.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded;charset=UTF-8');
            x.send(body);
        } catch (e) {}
    }

    // 首页 PV
    send({
        t: 'pv',
        url: url(),
        title: document.title || '',
        ref: document.referrer || '',
        screen: screenSize(),
        utm: utm()
    });

    function reportStay() {
        if (staySent) return;
        var sec = Math.round((Date.now() - startAt) / 1000);
        if (sec < 2) return;
        staySent = true;
        send({ t: 'stay', dur: sec });
    }

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            reportStay();
        }
    });
    window.addEventListener('pagehide', reportStay);
    window.addEventListener('beforeunload', reportStay);

    // 自定义事件
    window.syrStat = {
        track: function (name, params) {
            if (!name) return;
            var p = '';
            try {
                p = params ? JSON.stringify(params) : '';
            } catch (e) {
                p = '';
            }
            send({ t: 'event', name: String(name).slice(0, 60), params: p.slice(0, 480), url: url() });
        }
    };

    /* ================= 自动埋点：不改模板也能收到常用事件 ================= */
    function ev(name, params) {
        try { window.syrStat.track(name, params); } catch (e) {}
    }

    // 主题/回复/举报等按钮（后台统计里按事件名看趋势）
    document.addEventListener('click', function (e) {
        var el = e.target && e.target.closest
            ? e.target.closest('[data-track],[data-act],[data-r-act],[data-report],[data-copy-link]')
            : null;
        if (!el) return;
        if (el.hasAttribute('data-track')) {
            ev(el.getAttribute('data-track'));
            return;
        }
        if (el.hasAttribute('data-copy-link')) {
            ev('share_copy');
            return;
        }
        if (el.hasAttribute('data-act')) {
            ev('topic_' + el.getAttribute('data-act'));
            return;
        }
        if (el.hasAttribute('data-r-act')) {
            ev('reply_' + el.getAttribute('data-r-act'));
            return;
        }
        if (el.hasAttribute('data-report')) {
            ev('report_' + el.getAttribute('data-report'));
        }
    }, true);

    // 表单提交：搜索、登录、注册、发帖、回复
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || !f.getAttribute) return;
        var p = '';
        try { p = new URL(f.getAttribute('action') || location.href, location.href).pathname; } catch (err) { return; }
        if (p === '/search' || p === '/d/search') {
            var inp = f.querySelector('[name="q"]');
            ev('search', { kw: String((inp && inp.value) || '').slice(0, 40) });
            return;
        }
        var map = { '/login': 'login_submit', '/register': 'register_submit', '/report': 'report_submit' };
        if (map[p]) { ev(map[p]); return; }
        if (/^\/d\/d\/\d+\/reply/.test(p) || /reply/i.test(p)) { ev('reply_submit'); return; }
        if (/^\/(posts?|articles?|d\/new|d\/create)/.test(p)) { ev('post_submit'); }
    }, true);

    // 阅读完成：正文滚动到八成
    var readSent = false;
    window.addEventListener('scroll', function () {
        if (readSent) return;
        var h = document.documentElement;
        if (!h.scrollHeight) return;
        var pct = (h.scrollTop + window.innerHeight) / h.scrollHeight;
        if (pct >= 0.8) {
            readSent = true;
            ev('read_complete', { pct: 80 });
        }
    }, { passive: true });
})();