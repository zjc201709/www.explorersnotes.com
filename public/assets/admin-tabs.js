/**
 * 后台多标签页（FastAdmin 风格）：切换标签不刷新页面，页面在 iframe 中保持状态。
 * - 任意后台页面都能成为标签
 * - 超出宽度显示「更多」图标，点开列出未显示的标签
 * - 支持关闭当前 / 其他 / 左侧 / 右侧标签
 */
(function () {
  'use strict';

  var isEmbed = false;
  try { isEmbed = window.top !== window.self; } catch (e) { isEmbed = true; }

  /* ================= 内嵌模式（在 iframe 里运行的页面） ================= */
  if (isEmbed) {
    document.documentElement.classList.add('is-embed');

    document.addEventListener('click', function (e) {
      var a = e.target.closest ? e.target.closest('a[href]') : null;
      if (!a) return;
      if (a.target === '_blank' || a.hasAttribute('download') || a.hasAttribute('data-no-tab')) return;
      var abs;
      try { abs = new URL(a.getAttribute('href'), location.href); } catch (err) { return; }
      if (abs.origin !== location.origin) return;
      if (!/^\/admin(\/|$)/.test(abs.pathname)) return;
      e.preventDefault();
      try {
        parent.postMessage({ syrTab: 'open', url: abs.pathname + abs.search, title: (a.textContent || '').trim() }, location.origin);
      } catch (err) {}
    }, true);
    return;
  }

  /* ================= 主框架 ================= */
  var path = location.pathname;
  if (!/^\/admin(\/|$)/.test(path) || /^\/admin\/login/.test(path)) return;

  var homeUrl = path + location.search;
  var KEY = 'syr.admin.tabs.v2';
  var KEY_ACTIVE = 'syr.admin.active.v1';

  // 标签里的 iframe 统一带 __embed=1：服务端只渲染内容片段，不重复输出后台顶栏/侧栏
  function withEmbed(u) {
    return u + (u.indexOf('?') > -1 ? '&' : '?') + '__embed=1';
  }
  function stripEmbed(u) {
    return String(u || '').replace(/([?&])__embed=1(&|$)/, function (m, p1, p2) {
      return p2 ? p1 : '';
    }).replace(/[?&]$/, '');
  }

  var tabs = [];
  try { tabs = JSON.parse(localStorage.getItem(KEY) || '[]') || []; } catch (e) { tabs = []; }
  tabs = tabs.filter(function (t) { return t && t.url; });
  // 版块已并入标签：丢掉历史遗留的「版块管理」标签
  tabs = tabs.filter(function (t) { return !/^\/admin\/boards(\?|#|$)/.test(t.url); });

  var homeTitle = (document.title || '后台').split('·')[0].trim() || '后台';

  // 仪表盘的各种地址（/admin、/admin?clean=1、/admin/ …）都算同一个「首页」标签
  var HOME_RE = /^\/admin\/?(\?|#|$)/;
  var isHomePage = HOME_RE.test(homeUrl);
  var fixedUrl = isHomePage ? homeUrl : '/admin';

  tabs = tabs.filter(function (t) { return !HOME_RE.test(t.url); });

  // 同一后台页面只保留一个标签：清理历史遗留的重复标签（保留第一次出现时的那条）
  (function dedupe() {
    var seen = {}, keep = [];
    tabs.forEach(function (t) {
      var p = t.url.split('?')[0].replace(/\/+$/, '') || '/';
      if (seen[p]) return;
      seen[p] = 1;
      keep.push(t);
    });
    tabs = keep;
  })();

  tabs.unshift({ url: fixedUrl, title: '仪表盘', fixed: true });

  var active = 0;
  if (isHomePage) {
    tabs[0].title = '仪表盘';
    active = 0;
  } else {
    var x0 = -1;
    tabs.forEach(function (t, i) { if (t.url === homeUrl) { x0 = i; } });
    if (x0 === -1) {
      // 同一页面只是查询串变了（如保存后跳 ?tpl=12）：复用原标签，别再造一个
      var p0 = homeUrl.split('?')[0];
      tabs.forEach(function (t, i) {
        if (x0 === -1 && (t.url || '').split('?')[0] === p0) x0 = i;
      });
      if (x0 > -1) tabs[x0].url = homeUrl;
    }
    if (x0 === -1) { tabs.push({ url: homeUrl, title: homeTitle }); x0 = tabs.length - 1; }
    tabs[x0].title = tabs[x0].title || homeTitle;
    active = x0;
  }

  var frameMap = {};
  var cur = homeUrl;
  try { save(); } catch (e) {}

  function save() {
    try { localStorage.setItem(KEY, JSON.stringify(tabs)); } catch (e) {}
  }

  /* ---------- 结构 ---------- */
  var main = document.querySelector('.admin-main');
  if (!main) return;

  var pageEl = document.createElement('div');
  pageEl.className = 'admin-page';
  while (main.firstChild) pageEl.appendChild(main.firstChild);

  var bar = document.createElement('div');
  bar.className = 'admin-tabs';
  var list = document.createElement('div');
  list.className = 'admin-tabs-list';
  var moreBtn = document.createElement('button');
  moreBtn.type = 'button';
  moreBtn.className = 'admin-tabs-more';
  moreBtn.hidden = true;
  moreBtn.title = '还有未显示的标签';
  var cfgBtn = document.createElement('button');
  cfgBtn.type = 'button';
  cfgBtn.className = 'admin-tabs-cfg';
  cfgBtn.textContent = '⋮';
  cfgBtn.title = '标签操作：关闭其他 / 左侧 / 右侧';
  var closeOthersBtn = document.createElement('button');
  closeOthersBtn.type = 'button';
  closeOthersBtn.className = 'admin-tabs-act';
  closeOthersBtn.textContent = '关闭其他';
  closeOthersBtn.title = '只保留首页和当前标签';
  var closeAllBtn = document.createElement('button');
  closeAllBtn.type = 'button';
  closeAllBtn.className = 'admin-tabs-act';
  closeAllBtn.textContent = '关闭全部';
  closeAllBtn.title = '关闭所有标签，只留首页';
  var reloadBtn = document.createElement('button');
  reloadBtn.type = 'button';
  reloadBtn.className = 'admin-tabs-act admin-tabs-reload';
  reloadBtn.textContent = '刷新';
  reloadBtn.title = '刷新当前标签（Alt+R），不影响其它标签';
  bar.appendChild(list);
  bar.appendChild(moreBtn);
  bar.appendChild(reloadBtn);
  bar.appendChild(closeOthersBtn);
  bar.appendChild(closeAllBtn);
  bar.appendChild(cfgBtn);

  var frames = document.createElement('div');
  frames.className = 'admin-frames';

  main.appendChild(bar);
  main.appendChild(pageEl);
  main.appendChild(frames);

  /* ---------- 弹出菜单 ---------- */
  var menu = document.createElement('div');
  menu.className = 'admin-tabs-menu';
  document.body.appendChild(menu);
  function hideMenu() { menu.classList.remove('is-open'); }
  function showMenu(items, anchor) {
    menu.innerHTML = '';
    items.forEach(function (it) {
      var row = document.createElement('div');
      row.className = 'admin-tabs-mi';
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'admin-tabs-mi-open';
      b.textContent = it.text;
      b.addEventListener('click', function () { hideMenu(); it.run(); });
      row.appendChild(b);
      if (it.close) {
        var x = document.createElement('button');
        x.type = 'button';
        x.className = 'admin-tabs-mi-x';
        x.textContent = '×';
        x.title = '关闭该标签';
        x.addEventListener('click', function (e) { e.stopPropagation(); hideMenu(); it.close(); });
        row.appendChild(x);
      }
      menu.appendChild(row);
    });
    var r = anchor.getBoundingClientRect();
    menu.classList.add('is-open');
    menu.style.top = (r.bottom + 4) + 'px';
    menu.style.left = Math.max(6, Math.min(r.left, window.innerWidth - menu.offsetWidth - 8)) + 'px';
  }
  document.addEventListener('click', function (e) { if (!menu.contains(e.target)) hideMenu(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hideMenu(); });

  /* ---------- 标签操作 ---------- */
  function find(url) {
    for (var i = 0; i < tabs.length; i++) if (tabs[i].url === url) return i;
    return -1;
  }

  function pathOf(url) {
    try { return new URL(url, location.origin).pathname.replace(/\/+$/, '') || '/'; } catch (e) { return url; }
  }

  // 同一个后台页面（路径相同）只允许有一个标签，查询串不同也算同一个
  function findByPath(url) {
    var p = pathOf(url);
    for (var i = 0; i < tabs.length; i++) {
      if (tabs[i].fixed) continue;
      if (pathOf(tabs[i].url) === p) return i;
    }
    return -1;
  }

  function ensureFrame(url) {
    if (url === homeUrl || frameMap[url]) return;
    var f = document.createElement('iframe');
    f.src = withEmbed(url);
    f.dataset.url = url;
    f.style.display = 'none';
    f.addEventListener('load', function () {
      var t = '';
      try { t = (f.contentDocument.title || '').split('·')[0].trim(); } catch (e) { t = ''; }
      // 框架内自己跳转过（例如保存后 redirect）：把标签地址和地址栏一起更新
      var cu = '';
      try { cu = f.contentWindow.location.pathname + f.contentWindow.location.search; } catch (e) { cu = ''; }
      cu = stripEmbed(cu);
      if (cu && cu !== f.dataset.url) {
        var old = f.dataset.url;
        var k2 = find(old);
        if (k2 > -1) { tabs[k2].url = cu; save(); }
        delete frameMap[old];
        f.dataset.url = cu;
        frameMap[cu] = f;
        if (old === cur || cu === cur) { cur = cu; }
      }
      var k = find(cu || f.dataset.url);
      if (t && k > -1) { tabs[k].title = t; render(); save(); }
      if ((cu || f.dataset.url) === cur) {
        try { history.replaceState(history.state, '', cur); } catch (e) {}
        window.syrWantNav = cur;
        try { window.dispatchEvent(new CustomEvent('syr:nav', { detail: cur })); } catch (e) {}
      }
    });
    frames.appendChild(f);
    frameMap[url] = f;
  }

  /** 重新加载某个标签的 iframe */
  function reloadTab(url) {
    var f = frameMap[url];
    if (!f) return;
    try { f.contentWindow.location.reload(); } catch (e) { f.src = withEmbed(url); }
  }
  function activate(i) {
    if (i < 0 || i >= tabs.length) return;
    active = i;
    cur = tabs[i].url;
    ensureFrame(cur);
    var useHome = (cur === homeUrl);
    pageEl.style.display = useHome ? '' : 'none';
    frames.style.display = useHome ? 'none' : 'block';
    Object.keys(frameMap).forEach(function (u) {
      frameMap[u].style.display = (!useHome && u === cur) ? 'block' : 'none';
    });
    render();
    save();
    // 地址栏跟着当前标签走：否则地址栏长期停在上一个整页地址（如 /admin/stat），
    // 用户按 F5 刷新就会跳回那个页面
    try { history.replaceState(history.state, '', cur); } catch (e) {}
    try { localStorage.setItem(KEY_ACTIVE, cur); } catch (e) {}
    // 让外壳顶栏 / 侧栏跟着当前标签走
    window.syrWantNav = cur;
    try { window.dispatchEvent(new CustomEvent('syr:nav', { detail: cur })); } catch (e) {}
  }

  function open(url, title) {
    // 任何指向仪表盘的链接都归到固定的首页标签，避免出现两个「仪表盘」
    if (HOME_RE.test(url)) { url = tabs[0].url; title = '仪表盘'; }
    var i = find(url);
    if (i === -1) {
      // 同一页面已有标签：复用该标签，把 iframe 指到新地址，不重复开
      var j = findByPath(url);
      if (j > -1) {
        var old = tabs[j].url;
        tabs[j].url = url;
        if (title) tabs[j].title = title;
        if (frameMap[old]) {
          frameMap[url] = frameMap[old];
          delete frameMap[old];
          frameMap[url].dataset.url = url;
          try { frameMap[url].contentWindow.location.href = withEmbed(url); } catch (err) { frameMap[url].src = withEmbed(url); }
        }
        i = j;
      }
    }
    if (i === -1) {
      tabs.push({ url: url, title: title || '加载中…' });
      i = tabs.length - 1;
    } else if (title && tabs[i].title === '加载中…') {
      tabs[i].title = title;
    }
    activate(i);
  }

  function closeTab(i) {
    if (i < 0 || i >= tabs.length) return;
    if (tabs[i].fixed) return;
    var url = tabs[i].url;
    var wasActive = (i === active);
    tabs.splice(i, 1);
    if (frameMap[url]) { frameMap[url].remove(); delete frameMap[url]; }
    save();
    if (!tabs.length) {
      open('/admin', '仪表盘');
      return;
    }
    if (wasActive) activate(Math.min(i, tabs.length - 1));
    else { if (i < active) active--; render(); }
  }

  function batch(mode, i) {
    if (mode === 'self') { closeTab(i); return; }
    if (mode === 'all') {
      var fixedOnly = tabs.filter(function (t) { return t.fixed; });
      if (!fixedOnly.length) fixedOnly = [{ url: '/admin', title: '仪表盘', fixed: true }];
      Object.keys(frameMap).forEach(function (u) {
        if (!fixedOnly.some(function (t) { return t.url === u; })) { frameMap[u].remove(); delete frameMap[u]; }
      });
      tabs = fixedOnly;
      save();
      if (homeUrl === '/admin') { active = 0; render(); }
      else activate(0);
      return;
    }
    var keep;
    if (mode === 'others') {
      keep = tabs.filter(function (t, n) { return t.fixed || n === i; });
    } else if (mode === 'left') {
      keep = tabs.filter(function (t, n) { return t.fixed || n >= i; });
    } else {
      keep = tabs.filter(function (t, n) { return t.fixed || n <= i; });
    }
    if (!keep.length) { batch('all', 0); return; }

    var keptUrls = keep.map(function (t) { return t.url; });
    Object.keys(frameMap).forEach(function (u) {
      if (keptUrls.indexOf(u) === -1) { frameMap[u].remove(); delete frameMap[u]; }
    });
    tabs = keep;
    save();
    var idx = find(cur);
    if (idx === -1) {
      activate(tabs.length - 1);
    } else {
      active = idx;
      render();
    }
  }

  function tabMenu(i, anchor) {
    var fixedTab = tabs[i] && tabs[i].fixed;
    showMenu([
      { text: '关闭当前标签', run: function () { closeTab(i); } },
      { text: '关闭其他标签', run: function () { batch('others', i); } },
      { text: '关闭左侧标签', run: function () { batch('left', i); } },
      { text: '关闭右侧标签', run: function () { batch('right', i); } },
      { text: '关闭全部标签', run: function () { batch('all', i); } }
    ].filter(function (it) { return !(fixedTab && it.text === '关闭当前标签'); }), anchor);
  }

  /* ---------- 渲染 ---------- */
  function render() {
    list.innerHTML = '';
    tabs.forEach(function (t, i) {
      var tab = document.createElement('div');
      tab.className = 'admin-tab' + (i === active ? ' is-active' : '');
      tab.title = t.title;

      var a = document.createElement('a');
      a.href = t.url;
      a.textContent = t.title;
      a.addEventListener('click', function (e) {
        e.preventDefault();
        // 点已激活的标签＝刷新当前页
        if (i === active) { reloadTab(tabs[i].url); return; }
        activate(i);
      });

      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'admin-tab-x';
      x.textContent = '×';
      x.title = '关闭标签';
      x.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); closeTab(i); });

      tab.appendChild(a);
      if (!t.fixed) {
        tab.classList.add('has-x');
        tab.appendChild(x);
      } else {
        tab.classList.add('is-fixed');
      }
      tab.addEventListener('contextmenu', function (e) { e.preventDefault(); tabMenu(i, tab); });
      tab.addEventListener('auxclick', function (e) { if (e.button === 1) { e.preventDefault(); closeTab(i); } });
      list.appendChild(tab);
    });
    layout();
  }

  var hiddenIdx = [];

  function layout() {
    if (!tabs.length) return;
    moreBtn.hidden = true;

    var activeEl = list.querySelector('.admin-tab.is-active');
    if (activeEl) {
      var l = activeEl.offsetLeft;
      var r = l + activeEl.offsetWidth;
      if (l < list.scrollLeft) list.scrollLeft = Math.max(0, l - 6);
      else if (r > list.scrollLeft + list.clientWidth) list.scrollLeft = r - list.clientWidth + 6;
    }

    if (list.scrollWidth <= list.clientWidth + 1) { hiddenIdx = []; return; }

    moreBtn.hidden = false;
    if (list.scrollWidth <= list.clientWidth + 1) { moreBtn.hidden = true; hiddenIdx = []; return; }

    var viewL = list.scrollLeft;
    var viewR = viewL + list.clientWidth;
    hiddenIdx = [];
    Array.prototype.forEach.call(list.children, function (el, i) {
      if (el.offsetLeft < viewL - 1 || el.offsetLeft + el.offsetWidth > viewR + 1) hiddenIdx.push(i);
    });
    if (!hiddenIdx.length) { moreBtn.hidden = true; return; }
    moreBtn.innerHTML = '<span class="admin-tabs-more-ico">»</span><span class="admin-tabs-more-n">' + hiddenIdx.length + '</span>';
  }

  moreBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    if (!hiddenIdx.length) return;
    showMenu(hiddenIdx.map(function (i) {
      var idx = i;
      return {
        text: tabs[idx] ? tabs[idx].title : '',
        run: function () { activate(idx); },
        close: (tabs[idx] && !tabs[idx].fixed) ? function () { closeTab(idx); } : null
      };
    }), moreBtn);
  });

  closeOthersBtn.addEventListener('click', function (e) { e.stopPropagation(); batch('others', active); });
  closeAllBtn.addEventListener('click', function (e) { e.stopPropagation(); batch('all', active); });

  cfgBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    tabMenu(active, cfgBtn);
  });

  // 刷新当前标签：只重载这一页的 iframe，其它标签保持原样
  function reloadActive() {
    if (cur === homeUrl) { location.reload(); return; }
    var f = frameMap[cur];
    if (!f) { open(cur, tabs[active] ? tabs[active].title : ''); return; }
    try { f.contentWindow.location.reload(); } catch (err) { f.src = withEmbed(cur); }
  }
  reloadBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    reloadActive();
  });
  document.addEventListener('keydown', function (e) {
    if (!e.altKey || e.ctrlKey || e.metaKey) return;
    if (e.key === 'r' || e.key === 'R') {
      e.preventDefault();
      reloadActive();
    }
  });

  /* ---------- 拦截链接：在标签里打开，不刷新外壳 ---------- */
  function intercept(target) {
    target.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;
      var a = e.target.closest ? e.target.closest('a[href]') : null;
      if (!a) return;
      if (a.target === '_blank' || a.hasAttribute('download') || a.hasAttribute('data-no-tab')) return;
      if (a.closest('.admin-tabs')) return;
      var abs;
      try { abs = new URL(a.getAttribute('href'), location.href); } catch (err) { return; }
      if (abs.origin !== location.origin) return;
      if (!/^\/admin(\/|$)/.test(abs.pathname)) return;
      if (abs.pathname.indexOf('/admin/login') === 0) return;
      e.preventDefault();
      open(abs.pathname + abs.search, (a.textContent || '').trim());
    }, true);
  }
  intercept(document);

  window.addEventListener('message', function (e) {
    if (e.origin !== location.origin) return;
    var d = e.data || {};
    if (d.syrTab !== 'open' || !d.url) return;
    open(d.url, d.title);
  });

  window.addEventListener('resize', function () { hideMenu(); layout(); });

  /* ---------- 启动 ---------- */
  pageEl.style.display = 'block';
  frames.style.display = 'none';
  render();
  save();

  /**
   * 预加载所有已保存的标签页：外壳刷新后把这些 iframe 在后台逐个建好，
   * 之后点标签就是已经渲染好的页面，不会再卡一下。
   */
  function preloadTabs() {
    var queue = tabs.filter(function (t) {
      return t && t.url && t.url !== homeUrl && !frameMap[t.url];
    }).map(function (t) { return t.url; });
    (function next() {
      var url = queue.shift();
      if (!url) return;
      try { ensureFrame(url); } catch (e) {}
      setTimeout(next, 180);
    })();
  }

  // 刷新外壳页时留在原来那个标签，不回落到仪表盘
  if (!isHomePage) {
    try { localStorage.setItem(KEY_ACTIVE, cur); } catch (e) {}
  } else {
    var savedActive = '';
    try { savedActive = localStorage.getItem(KEY_ACTIVE) || ''; } catch (e) { savedActive = ''; }
    var si = savedActive ? find(savedActive) : -1;
    if (si > 0) { activate(si); }
  }

  // 首屏渲染完成后，把其余标签页挨个预加载（间隔 180ms，避免一次并发太多把首页拖慢）
  setTimeout(preloadTabs, 400);
})();