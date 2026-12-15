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
      if (!name) { el.classList.toggle('is-active', key === 'dashboard'); return; }
      el.classList.toggle('is-active', key === name);
    });
    if (!name) { panels.forEach(function (p) { p.hidden = false; }); return; }
    var hit = groupsOf(name).length > 0;
    panels.forEach(function (p) {
      p.hidden = hit ? p.getAttribute('data-group') !== name : false;
    });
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

  /* 侧栏收起 */
  var collapseBtn = document.getElementById('fa-collapse');
  if (collapseBtn) {
    collapseBtn.addEventListener('click', function () {
      var on = document.documentElement.classList.toggle('shell-collapsed');
      try { localStorage.setItem('syr.admin.collapsed', on ? '1' : '0'); } catch (e) {}
      window.dispatchEvent(new Event('resize'));
    });
  }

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