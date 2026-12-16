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
})();