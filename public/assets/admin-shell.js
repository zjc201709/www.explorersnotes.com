/**
 * 后台外壳：顶部一级菜单 + 左侧二级菜单（FreeAdmin side_top 布局）
 * - 点顶部分组切换左侧菜单（不刷新，记忆上次分组）
 * - 侧栏可收起，白天 / 夜间切换
 */
(function () {
  'use strict';
  if (window.top !== window.self) return; // iframe 内不做

  var shell = document.getElementById('admin-shell');
  var side = document.getElementById('fa-side');
  var topnav = document.getElementById('fa-topnav');
  if (!shell || !side || !topnav) return;

  var NAV_KEY = 'syr.admin.nav';

  function groupsOf(name) {
    return Array.prototype.slice.call(side.querySelectorAll('.fa-side-group[data-group="' + name + '"]'));
  }

  function apply(name) {
    var panels = Array.prototype.slice.call(side.querySelectorAll('.fa-side-group'));
    Array.prototype.slice.call(topnav.children).forEach(function (el) {
      var key = el.getAttribute('data-nav');
      var on = name ? key === name : key === 'dashboard';
      el.classList.toggle('is-active', on);
      el.classList.toggle('layui-this', on);
    });
    if (!name) { panels.forEach(function (p) { p.hidden = false; }); side.scrollTop = 0; return; }
    var hit = groupsOf(name).length > 0;
    panels.forEach(function (p) {
      p.hidden = hit ? p.getAttribute('data-group') !== name : false;
    });
    side.scrollTop = 0;
  }

  var initial = side.getAttribute('data-active') || '';
  if (!initial) {
    // 仪表盘 / 无归属页：左侧展示全部菜单
    apply('');
  } else {
    apply(initial);
    try { localStorage.setItem(NAV_KEY, initial); } catch (e) {}
  }

  topnav.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-nav]');
    if (!btn) return;
    if (btn.tagName === 'A') return; // 仪表盘直接走链接
    var name = btn.getAttribute('data-nav');
    apply(name);
    try { localStorage.setItem(NAV_KEY, name); } catch (err) {}
  });

  /* ---------- 按当前标签的页面地址同步顶栏 / 侧栏（标签切换、刷新时用） ---------- */
  var URL_GROUPS = [
    [/^\/admin\/(ads|ad)(\/|$)/, 'ads'],
    [/^\/admin\/newyear(\/|$)/, 'newyear'],
    [/^\/admin\/(articles|article|categories|category|comments|comment)(\/|$)/, 'content'],
    [/^\/admin\/(topics|topic|replies|reply|reports|report|boards|board|tags|tag)(\/|$)/, 'community'],
    [/^\/admin\/(users|user|roles|role|identities|identity|audits|audit)(\/|$)/, 'people'],
    [/^\/admin\/(widgets|widget|navs|nav)(\/|$)/, 'appearance'],
    [/^\/admin\/(settings|mail|mail_send|stat)(\/|$)/, 'system']
  ];

  /** 按地址精确高亮左侧菜单项（切标签时主框架的 HTML 不会重绘，必须自己改） */
  function markActive(path) {
    var links = side.querySelectorAll('a[href^="/admin"]');
    var activeGroup = '';
    for (var i = 0; i < links.length; i++) {
      var h = (links[i].getAttribute('href') || '').split('?')[0].replace(/\/+$/, '') || '/admin';
      var on = h === path;
      links[i].classList.toggle('is-active', on);
      if (on) {
        var group = links[i].closest('.fa-side-group');
        activeGroup = group ? group.getAttribute('data-group') || '' : '';
      }
    }
    return activeGroup;
  }

  function applyByUrl(url) {
    var path = '/admin';
    try { path = new URL(url, location.origin).pathname.replace(/\/+$/, '') || '/admin'; } catch (e) { path = '/admin'; }
    path = path.replace(/^\/admin\/+/, '/admin/');
    var exactGroup = markActive(path);
    if (/^\/admin$/.test(path)) {
      apply('');
      try { localStorage.setItem(NAV_KEY, ''); } catch (e) {}
      return;
    }
    if (exactGroup) {
      apply(exactGroup);
      try { localStorage.setItem(NAV_KEY, exactGroup); } catch (e) {}
      return;
    }
    for (var i = 0; i < URL_GROUPS.length; i++) {
      if (URL_GROUPS[i][0].test(path)) {
        var name = URL_GROUPS[i][1];
        apply(name);
        try { localStorage.setItem(NAV_KEY, name); } catch (e) {}
        return;
      }
    }
    // 没有归属的页面：左侧显示全部菜单，但顶部不要误点亮「仪表盘」
    apply('__none__');
  }

  window.syrApplyNav = applyByUrl;
  window.addEventListener('syr:nav', function (e) { if (e.detail) applyByUrl(e.detail); });
  // 启动阶段以服务端渲染的 data-active 为准，只有它为空时才用当前标签地址兜底
  if (!initial && window.syrWantNav) applyByUrl(window.syrWantNav);

  /* 侧栏收起（窄屏时改成抽屉开合） */
  var collapseBtn = document.getElementById('fa-collapse');
  if (collapseBtn) {
    collapseBtn.addEventListener('click', function () {
      if (window.innerWidth <= 900) {
        document.documentElement.classList.toggle('nav-open');
        return;
      }
      var on = document.documentElement.classList.toggle('shell-collapsed');
      try { localStorage.setItem('syr.admin.collapsed', on ? '1' : '0'); } catch (e) {}
      window.dispatchEvent(new Event('resize'));
    });
  }
  // 窄屏抽屉：点遮罩或菜单项后收起
  document.addEventListener('click', function (e) {
    if (window.innerWidth > 900) return;
    var html = document.documentElement;
    if (!html.classList.contains('nav-open')) return;
    if (e.target.closest('.syr-side') && !e.target.closest('a[href]')) return;
    html.classList.remove('nav-open');
  });

  /* 白天 / 夜间 */
  var themeBtn = document.getElementById('fa-theme');

  function paintFrames() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    var frames = document.querySelectorAll('.admin-frames iframe');
    Array.prototype.forEach.call(frames, function (f) {
      try {
        if (dark) f.contentDocument.documentElement.setAttribute('data-theme', 'dark');
        else f.contentDocument.documentElement.removeAttribute('data-theme');
      } catch (e) {}
    });
  }

  var framesBox = document.querySelector('.admin-frames');
  if (framesBox) framesBox.addEventListener('load', paintFrames, true);

  function syncThemeBtn() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (themeBtn) { themeBtn.textContent = dark ? '☀' : '☾'; themeBtn.title = dark ? '切换为白天' : '切换为夜间'; }
    paintFrames();
  }
  syncThemeBtn();
  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var dark = document.documentElement.getAttribute('data-theme') === 'dark';
      if (dark) { document.documentElement.removeAttribute('data-theme'); }
      else { document.documentElement.setAttribute('data-theme', 'dark'); }
      try { localStorage.setItem('syr.admin.theme', dark ? 'light' : 'dark'); } catch (e) {}
      syncThemeBtn();
    });
  }
})();