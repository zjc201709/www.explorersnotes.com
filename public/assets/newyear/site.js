(function () {
  'use strict';

  var state = window.__NY_STATE__;
  if (!state || !state.config) return;
  var cfg = state.config;
  if (!cfg.enabled) return;

  var banner = document.getElementById('ny-banner');
  var bannerText = document.getElementById('ny-banner-text');
  var replayBtn = document.getElementById('ny-replay');
  var pending = document.getElementById('ny-pending');
  var pendingTitle = document.getElementById('ny-pending-title');
  var pendingDesc = document.getElementById('ny-pending-desc');
  var receiveBtn = document.getElementById('ny-receive');
  var stage = document.getElementById('ny-stage');
  var frame = document.getElementById('ny-frame');
  var closeBtn = document.getElementById('ny-stage-close');

  var serverOffset = (state.server_ts || Math.floor(Date.now() / 1000)) * 1000 - Date.now();
  function now() { return Date.now() + serverOffset; }
  var target = (state.target_ts || 0) * 1000;
  var autoOpened = false;

  function pad(n) { return n < 10 ? '0' + n : '' + n; }

  function formatRemain(ms) {
    if (ms <= 0) return '00:00:00';
    var total = Math.floor(ms / 1000);
    var days = Math.floor(total / 86400);
    var hours = Math.floor((total % 86400) / 3600);
    var minutes = Math.floor((total % 3600) / 60);
    var seconds = total % 60;
    var hmss = pad(hours) + ':' + pad(minutes) + ':' + pad(seconds);
    return days > 0 ? days + ' 天 ' + hmss : hmss;
  }

  function renderBanner() {
    if (!banner || !bannerText) return;
    var text = '';
    if (target && now() < target) {
      text = String(cfg.banner_text || '').replace(/\{year\}/g, String(state.year || '')).replace(/\{time\}/g, formatRemain(target - now()));
    } else {
      text = String(cfg.after_text || '');
    }
    bannerText.textContent = text;
    var hasReplay = replayBtn && !replayBtn.hidden;
    banner.hidden = !text && !hasReplay;
    document.body.classList.toggle('ny-banner-on', !banner.hidden);
    syncBannerHeight();
  }

  function syncBannerHeight() {
    if (!banner) return;
    var height = banner.hidden ? 0 : banner.offsetHeight;
    document.documentElement.style.setProperty('--ny-banner-h', height + 'px');
  }

  function setReplayVisible(visible) {
    if (!replayBtn) return;
    if (visible) {
      replayBtn.textContent = cfg.replay_text || '复看祝福';
    }
    replayBtn.hidden = !visible;
    renderBanner();
  }

  function syncHeaderOffset() {
    var header = document.querySelector('.site-header,.forum-header');
    if (!header) return;
    var position = window.getComputedStyle(header).position;
    var fixed = position === 'sticky' || position === 'fixed';
    document.documentElement.style.setProperty('--ny-header-h', fixed ? header.offsetHeight + 'px' : '0px');
  }

  function lockBody(on) {
    document.body.classList.toggle('ny-lock', !!on);
  }

  function openBlessing() {
    if (!stage || !frame) return;
    var query = '';
    try {
      var separator = (state.asset_url || '').indexOf('?') === -1 ? '?' : '&';
      query = separator + 'cfg=' + encodeURIComponent(JSON.stringify(cfg));
    } catch (e) {
      query = '';
    }
    frame.src = (state.asset_url || '/assets/newyear/greeting.html') + query;
    stage.hidden = false;
    lockBody(true);
  }

  function closeBlessing() {
    if (!stage) return;
    stage.hidden = true;
    if (frame) frame.src = 'about:blank';
    lockBody(false);
    setReplayVisible(true);
  }

  function showPending() {
    if (!pending || !cfg.popup_enabled || state.received) return;
    if (pendingTitle) pendingTitle.textContent = cfg.pending_title || '您有一条新年祝福待接收';
    if (pendingDesc) {
      pendingDesc.textContent = cfg.pending_desc || '';
      pendingDesc.hidden = !cfg.pending_desc;
    }
    if (receiveBtn) receiveBtn.textContent = cfg.receive_text || '点击接收';
    pending.hidden = false;
    lockBody(true);
  }

  function receive() {
    if (!receiveBtn || receiveBtn.disabled) return;
    receiveBtn.disabled = true;
    var original = receiveBtn.textContent;
    receiveBtn.textContent = '接收中…';

    var token = '';
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) token = meta.getAttribute('content') || '';

    fetch(state.receive_url || '/newyear/receive', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-TOKEN': token
      }
    }).then(function (res) {
      if (!res.ok) throw new Error('receive failed');
      return res.json().catch(function () { return { code: 0 }; });
    }).then(function () {
      state.received = true;
      if (pending) pending.hidden = true;
      openBlessing();
    }).catch(function () {
      receiveBtn.disabled = false;
      receiveBtn.textContent = original;
      // CSRF 或网络异常时，仍允许进入祝福页；接收状态下次访问再同步。
      if (pending) pending.hidden = true;
      openBlessing();
    });
  }

  if (receiveBtn) receiveBtn.addEventListener('click', receive);
  if (closeBtn) closeBtn.addEventListener('click', closeBlessing);
  if (replayBtn) replayBtn.addEventListener('click', openBlessing);
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && stage && !stage.hidden) closeBlessing();
  });

  syncHeaderOffset();
  syncBannerHeight();
  window.addEventListener('resize', function () {
    syncHeaderOffset();
    syncBannerHeight();
  }, { passive: true });
  window.addEventListener('load', function () {
    syncHeaderOffset();
    syncBannerHeight();
  });
  if ('ResizeObserver' in window) {
    var headerObserver = new ResizeObserver(syncHeaderOffset);
    var headerEl = document.querySelector('.site-header,.forum-header');
    if (headerEl) headerObserver.observe(headerEl);
    if (banner) {
      var bannerObserver = new ResizeObserver(syncBannerHeight);
      bannerObserver.observe(banner);
    }
  }
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(function () {
      syncHeaderOffset();
      syncBannerHeight();
    }).catch(function () {});
  }

  renderBanner();
  setInterval(renderBanner, 1000);

  if (cfg.popup_enabled) {
    if (target && now() >= target) {
      showPending();
    } else if (cfg.auto_open && target) {
      var timer = setInterval(function () {
        if (now() >= target) {
          clearInterval(timer);
          if (!autoOpened && !state.received) {
            autoOpened = true;
            openBlessing();
          }
        }
      }, 500);
    }
  }
})();
