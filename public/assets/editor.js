/**
 * 轻量可视化编辑器：contenteditable + 工具栏 + 媒体库
 * 用法：
 *   <textarea class="rte-source" name="content" data-rte>初始 HTML</textarea>
 * 脚本会自动把它替换成可视化编辑器，提交时同步回 textarea。
 */
(function () {
  'use strict';

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m) return m.content;
    var i = document.querySelector('input[name="_token"]');
    return i ? i.value : '';
  }

  function el(tag, cls, html) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (html !== undefined) e.innerHTML = html;
    return e;
  }

  /* ---------------- 媒体库弹窗 ---------------- */
  var mediaModal = null;

  function openMedia(cb, tipText) {
    if (!mediaModal) {
      mediaModal = el('div', 'media-modal');
      mediaModal.innerHTML =
        '<div class="media-mask" data-close></div>' +
        '<div class="media-card">' +
        '  <div class="media-head"><b>附件库</b><span class="media-tip">点击图片插入正文，也可以拖进来或粘贴</span>' +
        '    <button type="button" class="media-x" data-close>×</button></div>' +
        '  <div class="media-bar">' +
        '    <label class="btn btn-primary media-upload">上传新图片' +
        '      <input type="file" accept="image/*" multiple hidden data-media-upload></label>' +
        '    <label class="media-scope" hidden><input type="checkbox" data-media-mine> 只看我的</label>' +
        '    <span class="media-status"></span>' +
        '  </div>' +
        '  <div class="media-grid" data-grid></div>' +
        '</div>';
      document.body.appendChild(mediaModal);
      // 触屏设备：改写提示并隐藏用不上的拖拽说明
      if (('ontouchstart' in window) || (navigator.maxTouchPoints > 0)) {
        mediaModal.classList.add('is-touch');
        var tip0 = mediaModal.querySelector('.media-tip');
        if (tip0) tip0.textContent = '点击图片插入正文，也可以点「上传新图片」选相册或拍照';
      }
      mediaModal.addEventListener('click', function (e) {
        if (e.target.hasAttribute('data-close')) mediaModal.classList.remove('is-open');
      });
      mediaModal.querySelector('[data-media-upload]').addEventListener('change', function (e) {
        uploadFiles(mediaModal, mediaModal._cb, e.target.files);
        e.target.value = '';
      });

      // 拖拽上传：整个弹层面板都是投放区
      var card = mediaModal.querySelector('.media-card');
      var hasFiles = function (e) {
        var dt = e.dataTransfer;
        if (!dt) return false;
        if (dt.types) {
          for (var i = 0; i < dt.types.length; i++) {
            if (dt.types[i] === 'Files') return true;
          }
        }
        return false;
      };
      ['dragenter', 'dragover'].forEach(function (ev) {
        card.addEventListener(ev, function (e) {
          if (!hasFiles(e)) return;
          e.preventDefault();
          e.stopPropagation();
          if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
          card.classList.add('is-drop');
        });
      });
      card.addEventListener('dragleave', function (e) {
        if (!card.contains(e.relatedTarget)) card.classList.remove('is-drop');
      });
      card.addEventListener('drop', function (e) {
        if (!hasFiles(e)) return;
        e.preventDefault();
        e.stopPropagation();
        card.classList.remove('is-drop');
        uploadFiles(mediaModal, mediaModal._cb, e.dataTransfer.files);
      });
      // 弹层打开时，别让浏览器把图直接打开
      document.addEventListener('dragover', function (e) {
        if (mediaModal.classList.contains('is-open') && hasFiles(e)) e.preventDefault();
      });
      document.addEventListener('drop', function (e) {
        if (mediaModal.classList.contains('is-open') && hasFiles(e)) e.preventDefault();
      });
      // Ctrl+V / 长按粘贴：剪贴板里的截图直接进附件库
      document.addEventListener('paste', function (e) {
        if (!mediaModal.classList.contains('is-open')) return;
        var cd = e.clipboardData;
        if (!cd || !cd.items) return;
        var files = [];
        for (var i = 0; i < cd.items.length; i++) {
          var it = cd.items[i];
          if (it.kind === 'file' && /^image\//.test(it.type)) {
            var f = it.getAsFile();
            if (f) files.push(f);
          }
        }
        if (!files.length) return;
        e.preventDefault();
        uploadFiles(mediaModal, mediaModal._cb, files);
      });
    }
    mediaModal.dataset.pick = '1';
    mediaModal._cb = cb;
    var tipEl = mediaModal.querySelector('.media-tip');
    if (tipEl) {
      if (!mediaModal.dataset.tipDefault) mediaModal.dataset.tipDefault = tipEl.textContent;
      tipEl.textContent = tipText || mediaModal.dataset.tipDefault;
    }
    mediaModal.classList.add('is-open');
    loadMedia(mediaModal, cb);
  }

  // 供其它页面复用附件库：只取地址，不往正文里插图（如文章特色图）
  window.syrMediaPicker = openMedia;

  /** 逐个上传所选/拖入/粘贴的图片，全部结束后刷新列表 */
  function uploadFiles(modal, cb, files) {
    // 粘贴来的截图可能没有文件名，补一个合法名字，否则服务端识别不了格式
    var named = function (f) {
      if (f.name && /\.[a-z0-9]+$/i.test(f.name)) return f;
      var t = f.type || 'image/png';
      var ext = /jpe?g/.test(t) ? 'jpg' : (t.split('/')[1] || 'png').replace(/[^a-z0-9]/gi, '') || 'png';
      try {
        return new File([f], 'paste-' + Date.now() + '.' + ext, { type: t });
      } catch (err) {
        return f;
      }
    };
    var list = Array.prototype.slice.call(files || []).filter(function (f) {
      // 明确不是图片的才拒绝；没有 MIME 的（部分应用拖出来的文件）交给服务端判断
      var t = f.type || '';
      if (t && !/^image\//.test(t)) return false;
      if (!t && f.name && !/\.(jpe?g|png|gif|webp)$/i.test(f.name)) return false;
      return true;
    }).map(named);
    var status = modal.querySelector('.media-status');
    if (!list.length) {
      if (status) status.textContent = '只支持 jpg / png / gif / webp';
      return;
    }
    // 超过 5MB 的直接跳过，避免白传
    var oversize = 0;
    list = list.filter(function (f) {
      if (f.size && f.size > 5 * 1024 * 1024) {
        oversize++;
        return false;
      }
      return true;
    });
    if (!list.length) {
      if (status) status.textContent = '图片不能超过 5MB';
      return;
    }
    var i = 0, ok = 0, fail = 0, firstMsg = '', needReload = false;
    var step = function () {
      if (i >= list.length) {
        if (status) {
          status.textContent = '已上传 ' + ok + ' 张' +
            (oversize ? '，' + oversize + ' 张超过 5MB 被跳过' : '') +
            (fail ? '，' + fail + ' 张失败' + (firstMsg ? '：' + firstMsg : '') : '');
        }
        if (needReload) {
          if (status) status.textContent = '登录状态已过期，正在刷新页面…';
          setTimeout(function () { location.reload(); }, 1200);
          return;
        }
        loadMedia(modal, cb);
        return;
      }
      var file = list[i++];
      if (status) status.textContent = '上传中 ' + i + ' / ' + list.length + '…';
      var fd = new FormData();
      fd.append('file', file);
      fetch('/upload/image', {
        method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'X-CSRF-Token': csrf(), 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function (r) {
        return r.text().then(function (txt) {
          var res = null;
          try { res = JSON.parse(txt); } catch (err) { res = null; }
          if (!res) {
            // 非 JSON：多半是 500 错误页或登录页
            return { code: -1, msg: '服务器返回异常（HTTP ' + r.status + '），请刷新后重试' };
          }
          if (res.code === 419 || (r.status === 419)) {
            needReload = true;
            return { code: 419, msg: '页面已过期，请刷新后重试' };
          }
          if (r.status === 401 || res.code === 401) {
            needReload = true;
            return { code: 401, msg: '登录已过期，请重新登录' };
          }
          return res;
        });
      }).then(function (res) {
        if (res.code === 0 && res.data && res.data.url) {
          ok++;
        } else {
          fail++;
          if (!firstMsg) firstMsg = res.msg || '上传失败';
        }
        step();
      }).catch(function (e) {
        fail++;
        if (!firstMsg) firstMsg = '网络错误，请检查网络后重试';
        step();
      });
    };
    step();
  }

  function loadMedia(modal, cb) {
    var grid = modal.querySelector('[data-grid]');
    grid.innerHTML = '<div class="media-empty">加载中…</div>';
    var mine = modal.dataset.mine === '1' ? '1' : '0';
    fetch('/media/list?limit=60&mine=' + mine, { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        // 有「查看全部管理员附件」权限时，给一个范围切换
        var scope = modal.querySelector('.media-scope');
        if (scope) {
          var toggle = modal.querySelector('[data-media-mine]');
          if (res.can_all) {
            scope.hidden = false;
            toggle.checked = mine === '1';
            if (!toggle.dataset.bound) {
              toggle.dataset.bound = '1';
              toggle.addEventListener('change', function () {
                modal.dataset.mine = toggle.checked ? '1' : '0';
                loadMedia(modal, modal._cb);
              });
            }
            var tipEl = modal.querySelector('.media-tip');
            if (tipEl) tipEl.textContent = mine === '1' ? '只显示你上传的附件' : '可查看所有管理员上传的附件';
          } else {
            scope.hidden = true;
          }
        }

        var list = (res.data || []);
        if (!list.length) {
          grid.innerHTML = '<div class="media-empty">还没有图片，先上传一张</div>';
          return;
        }
        grid.innerHTML = '';
        list.forEach(function (item) {
          var cell = el('button', 'media-cell');
          cell.type = 'button';
          cell.innerHTML = '<img src="' + item.url + '" alt="" loading="lazy">' +
            (item.owner ? '<span class="media-owner">' + item.owner + '</span>' : '');
          // 文件已不在服务器上（404）时给出明确提示，避免插入坏图
          var img = cell.querySelector('img');
          if (img) {
            img.addEventListener('error', function () {
              cell.classList.add('is-broken');
              cell.title = '这张图片已丢失，请重新上传';
              if (!cell.querySelector('.media-broken')) {
                var b = el('span', 'media-broken');
                b.textContent = '图片已丢失';
                cell.appendChild(b);
              }
            });
          }
          cell.addEventListener('click', function () {
            if (cell.classList.contains('is-broken')) {
              var st = modal.querySelector('.media-status');
              if (st) st.textContent = '这张图片文件已丢失，请重新上传';
              return;
            }
            modal.classList.remove('is-open');
            if (cb) cb(item);
          });
          grid.appendChild(cell);
        });
      })
      .catch(function () { grid.innerHTML = '<div class="media-empty">加载失败</div>'; });
  }

  /* ---------------- 编辑器 ---------------- */
  var FMT_OPTIONS = [
    { v: 'p', t: '正文' },
    { v: 'h2', t: '二级标题' },
    { v: 'h3', t: '三级标题' },
    { v: 'h4', t: '四级标题' },
    { v: 'blockquote', t: '引用' },
    { v: 'pre', t: '代码块' }
  ];

  /** 粘贴内容清洗：兼容 WordPress 区块与 Flarum 标签 */
  function cleanPasted(html) {
    var h = String(html || '');
    // WP 区块注释
    h = h.replace(/<!--\s*\/?wp:[\s\S]*?-->/g, '');
    h = h.replace(/<!--more-->/gi, '');
    // Flarum XML
    h = h.replace(/<\/?r>/gi, '');
    h = h.replace(/<IMG\b([^>]*)>/gi, function (m, a) {
      var src = (a.match(/src="([^"]*)"/i) || [])[1] || '';
      var alt = (a.match(/alt="([^"]*)"/i) || [])[1] || '';
      return src ? '<img src="' + src + '" alt="' + alt + '">' : '';
    });
    h = h.replace(/<URL\b([^>]*)>([\s\S]*?)<\/URL>/gi, function (m, a, txt) {
      var url = (a.match(/url="([^"]*)"/i) || [])[1] || '';
      return url ? '<a href="' + url + '" target="_blank" rel="nofollow noopener">' + txt + '</a>' : txt;
    });
    h = h.replace(/<QUOTE>/gi, '<blockquote>').replace(/<\/QUOTE>/gi, '</blockquote>');
    h = h.replace(/<CODE>/gi, '<pre>').replace(/<\/CODE>/gi, '</pre>');
    h = h.replace(/<LIST>/gi, '<ul>').replace(/<\/LIST>/gi, '</ul>');
    h = h.replace(/<LIST-ITEM>/gi, '<li>').replace(/<\/LIST-ITEM>/gi, '</li>');
    h = h.replace(/<e\b[^>]*>/gi, '<span class="fn-emoji">').replace(/<\/e>/gi, '</span>');
    h = h.replace(/<s\b[^>]*>/gi, '<del>').replace(/<\/s>/gi, '</del>');
    h = h.replace(/<i\b[^>]*>/gi, '<em>').replace(/<\/i>/gi, '</em>');
    h = h.replace(/<b\b[^>]*>/gi, '<strong>').replace(/<\/b>/gi, '</strong>');
    // 去掉脚本与样式
    h = h.replace(/<script[\s\S]*?<\/script>/gi, '');
    h = h.replace(/<style[\s\S]*?<\/style>/gi, '');
    return h;
  }

  function buildEditor(source) {
    var wrap = el('div', 'rte');
    var bar = el('div', 'rte-toolbar');
    var body = el('div', 'rte-body');
    body.contentEditable = 'true';
    body.setAttribute('spellcheck', 'false');

    try { document.execCommand('styleWithCSS', false, true); } catch (e) {}

    // 选区记忆：点工具栏/颜色选择器时焦点会离开编辑区，需要恢复选区
    var savedRange = null;
    document.addEventListener('selectionchange', function () {
      var s = window.getSelection();
      if (s && s.rangeCount && body.contains(s.anchorNode)) savedRange = s.getRangeAt(0).cloneRange();
    });

    function restoreRange() {
      if (!savedRange) return;
      var s = window.getSelection();
      if (!s) return;
      var node = savedRange.commonAncestorContainer;
      if (!node || !body.contains(node)) return;
      s.removeAllRanges();
      s.addRange(savedRange);
    }

    function run(cmd, val) {
      body.focus();
      restoreRange();
      try { document.execCommand('styleWithCSS', false, true); } catch (e) {}
      document.execCommand(cmd, false, val === undefined ? null : val);
      sync();
    }

    function btn(html, title, onClick, cls, cmd) {
      var b = el('button', 'rte-btn rte-ico' + (cls ? ' ' + cls : ''), html);
      b.type = 'button';
      b.title = title;
      if (cmd) b.setAttribute('data-cmd', cmd);
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', onClick);
      bar.appendChild(b);
      return b;
    }

    function tbtn(label, title, onClick, cls, cmd) {
      var b = el('button', 'rte-btn' + (cls ? ' ' + cls : ''), '');
      b.type = 'button';
      b.title = title;
      b.textContent = label;
      if (cmd) b.setAttribute('data-cmd', cmd);
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', onClick);
      bar.appendChild(b);
      return b;
    }

    function sep() { bar.appendChild(el('span', 'rte-sep', '')); }

    // 弹出面板（表情 / 特殊字符）跟着编辑器走，随页面滚动，不悬浮在固定位置
    function showPanel(box, anchor) {
      box.hidden = false;
      box.style.top = '0px';
      box.style.left = '0px';
      wrap.classList.add('is-pop');
      var ar = anchor.getBoundingClientRect();
      var wr = wrap.getBoundingClientRect();
      box.style.maxHeight = '';
      var bh = box.offsetHeight || 320;
      var vh = window.innerHeight;
      var visible = ar.bottom < vh - 8;
      var spaceBelow = vh - ar.bottom - 8;
      var spaceAbove = ar.top - 8;
      var top;
      // 按钮在可视区内且下方放不下时，翻到按钮上方（发帖浮层工具栏贴屏幕底）
      if (visible && spaceBelow < Math.min(bh, 260) && spaceAbove > spaceBelow) {
        top = ar.top - wr.top - bh - 6;
      } else {
        top = ar.bottom - wr.top + 6;
      }
      if (wr.top + top < 8) top = 8 - wr.top;
      box.style.top = Math.round(top) + 'px';
      var bw = box.offsetWidth || 364;
      var maxLeft = wr.width - bw - 6;
      box.style.left = Math.max(6, Math.min(ar.left - wr.left, maxLeft)) + 'px';
      // 面板落在可视区内时按剩余空间限高；在折叠线以下就保持自然高度
      var room = vh - (wr.top + top) - 10;
      box.style.maxHeight = (wr.top + top < vh - 80)
        ? Math.max(160, Math.min(bh, room, 340)) + 'px'
        : bh + 'px';
    }
    function hidePanel(box) {
      box.hidden = true;
      wrap.classList.remove('is-pop');
    }

    /* ---------------- @ 提及 ---------------- */
    var mBox = null, mTimer = null, mItems = [], mIndex = 0, mQuery = null;

    function mentionBox() {
      if (mBox) return mBox;
      mBox = el('div', 'rte-mentions');
      mBox.hidden = true;
      wrap.appendChild(mBox);
      return mBox;
    }

    function caretRect() {
      var s = window.getSelection();
      if (!s || !s.rangeCount) return null;
      var r = s.getRangeAt(0).cloneRange();
      r.collapse(true);
      var rect = r.getBoundingClientRect();
      if (!rect || (!rect.top && !rect.left)) {
        var sp = document.createElement('span');
        sp.textContent = '\u200b';
        r.insertNode(sp);
        rect = sp.getBoundingClientRect();
        var p = sp.parentNode;
        p.removeChild(sp);
        if (p.normalize) p.normalize();
      }
      return rect;
    }

    // 光标前的 @查询词；不是 @ 场景返回 null
    function currentMention() {
      var s = window.getSelection();
      if (!s || !s.rangeCount) return null;
      var r = s.getRangeAt(0);
      if (!body.contains(r.startContainer)) return null;
      var node = r.startContainer;
      if (node.nodeType !== 3) return null;
      var before = node.textContent.slice(0, r.startOffset);
      var m = /(^|[\s\u00a0(（<])@([^\s@]{0,20})$/.exec(before);
      if (!m) return null;
      return {
        query: m[2],
        node: node,
        start: r.startOffset - m[2].length - 1,
        end: r.startOffset
      };
    }

    function renderMentionList(list) {
      var box = mentionBox();
      box.innerHTML = '';
      mItems = list;
      mIndex = 0;
      if (!list.length) {
        box.appendChild(el('div', 'rte-mention-empty', '没有找到用户'));
        box.hidden = false;
        return;
      }
      list.forEach(function (u, i) {
        var row = el('button', 'rte-mention-item' + (i === 0 ? ' is-active' : ''));
        row.type = 'button';
        var img = document.createElement('img');
        img.src = u.avatar;
        img.alt = '';
        row.appendChild(img);
        var wrapTxt = el('span', 'rte-mention-txt');
        wrapTxt.textContent = u.nickname;
        if (u.bio) {
          var bio = el('em', 'rte-mention-bio');
          bio.textContent = u.bio;
          wrapTxt.appendChild(bio);
        }
        row.appendChild(wrapTxt);
        row.addEventListener('mousedown', function (e) { e.preventDefault(); pickMention(i); });
        box.appendChild(row);
      });
      box.hidden = false;
      positionMentionBox();
    }

    function positionMentionBox() {
      var box = mentionBox();
      if (box.hidden) return;
      var r = caretRect();
      var wr = wrap.getBoundingClientRect();
      wrap.classList.add('is-pop');
      var left = r ? r.left - wr.left : 8;
      var top = r ? r.bottom - wr.top + 4 : 40;
      box.style.left = Math.max(6, Math.min(left, wr.width - 226)) + 'px';
      box.style.top = Math.max(4, top) + 'px';
    }

    function loadMentions(q) {
      var url = '/d/mention/search' + (q ? ('?q=' + encodeURIComponent(q)) : '');
      fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
        .then(function (r) { return r.json(); })
        .then(function (d) { renderMentionList((d && d.data) || []); })
        .catch(function () { renderMentionList([]); });
    }

    function closeMentions() {
      if (mBox) mBox.hidden = true;
      mQuery = null;
      wrap.classList.remove('is-pop');
    }

    function pickMention(i) {
      var u = mItems[i];
      var ctx = mQuery;
      if (!u || !ctx) return;
      try {
        var range = document.createRange();
        range.setStart(ctx.node, Math.max(0, ctx.start));
        range.setEnd(ctx.node, ctx.end);
        var sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
        body.focus();
        document.execCommand('insertHTML', false, '<a class="mention" href="/d/u/' + u.id + '">@' + u.nickname + '</a>&nbsp;');
        sync();
      } catch (e) {}
      closeMentions();
      try {
        var recent = JSON.parse(localStorage.getItem('syr.mention.recent.v2') || '[]') || [];
        recent = recent.filter(function (x) { return x.id !== u.id; });
        recent.unshift({ id: u.id, nickname: u.nickname, avatar: u.avatar });
        localStorage.setItem('syr.mention.recent.v2', JSON.stringify(recent.slice(0, 12)));
      } catch (e2) {}
    }

    body.addEventListener('keydown', function (e) {
      if (!mBox || mBox.hidden) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        mIndex = Math.min(mIndex + 1, mItems.length - 1);
        highlightMention();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        mIndex = Math.max(mIndex - 1, 0);
        highlightMention();
      } else if (e.key === 'Enter' || e.key === 'Tab') {
        if (mItems.length) {
          e.preventDefault();
          e.stopPropagation();
          pickMention(mIndex);
        }
      } else if (e.key === 'Escape') {
        e.preventDefault();
        closeMentions();
      }
    }, true);

    function highlightMention() {
      if (!mBox) return;
      Array.prototype.forEach.call(mBox.querySelectorAll('.rte-mention-item'), function (n, i) {
        n.classList.toggle('is-active', i === mIndex);
      });
      var act = mBox.querySelector('.rte-mention-item.is-active');
      if (act && act.scrollIntoView) act.scrollIntoView({ block: 'nearest' });
    }

    body.addEventListener('input', function () {
      var ctx = currentMention();
      if (!ctx) {
        if (mBox && !mBox.hidden) closeMentions();
        return;
      }
      mQuery = ctx;
      clearTimeout(mTimer);
      if (ctx.query === '') {
        // 先给本地最近用过的，再拉服务端的
        var recent = [];
        try { recent = JSON.parse(localStorage.getItem('syr.mention.recent.v2') || '[]') || []; } catch (e) {}
        if (recent.length) {
          renderMentionList(recent.slice(0, 6));
        }
        mTimer = setTimeout(function () { loadMentions(''); }, 80);
      } else {
        mTimer = setTimeout(function () { loadMentions(ctx.query); }, 200);
      }
    });

    document.addEventListener('click', function (e) {
      if (mBox && !mBox.hidden && !mBox.contains(e.target) && !body.contains(e.target)) closeMentions();
    });

    var ICON = {
      ul: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="4.5" cy="6.5" r="1.3" fill="currentColor" stroke="none"/><circle cx="4.5" cy="12" r="1.3" fill="currentColor" stroke="none"/><circle cx="4.5" cy="17.5" r="1.3" fill="currentColor" stroke="none"/><path d="M9 6.5h11M9 12h11M9 17.5h11"/></svg>',
      ol: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M9 6.5h11M9 12h11M9 17.5h11"/><path d="M3.8 4.6h1.4v3.2M3.4 7.8h2.4"/><path d="M3.5 13.4h2l-2 2.8h2.1"/></svg>',
      quote: '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M7.3 6.2C4.9 7.5 3.5 9.6 3.5 12.1v5.4h5.8v-5.4H6.4c0-1.7.6-2.9 2.1-3.7L7.3 6.2zm9.9 0c-2.4 1.3-3.8 3.4-3.8 5.9v5.4H19v-5.4h-2.9c0-1.7.6-2.9 2.1-3.7l-1-2.2z"/></svg>',
      alignLeft: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 10.5h10M4 15h16M4 19.5h10"/></svg>',
      alignCenter: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M7 10.5h10M4 15h16M7 19.5h10"/></svg>',
      alignRight: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M10 10.5h10M4 15h16M10 19.5h10"/></svg>',
      alignFull: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M4 10.5h16M4 15h16M4 19.5h16"/></svg>',
      link: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10.5 13.5a4.5 4.5 0 0 0 6.4 0l2.4-2.4a4.5 4.5 0 0 0-6.4-6.4l-1.2 1.2"/><path d="M13.5 10.5a4.5 4.5 0 0 0-6.4 0l-2.4 2.4a4.5 4.5 0 0 0 6.4 6.4l1.2-1.2"/></svg>',
      unlink: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M10.5 13.5a4.5 4.5 0 0 0 6.4 0l2.4-2.4a4.5 4.5 0 0 0-6.4-6.4l-1.2 1.2"/><path d="M13.5 10.5a4.5 4.5 0 0 0-6.4 0l-2.4 2.4a4.5 4.5 0 0 0 6.4 6.4l1.2-1.2"/><path d="M4 20 20 4"/></svg>',
      image: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><rect x="3.5" y="4.5" width="17" height="15" rx="2"/><circle cx="8.6" cy="9.6" r="1.5"/><path d="m4.5 17 4.8-4.8 3.4 3.4 3-3 4 4"/></svg>',
      hr: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 12h18"/></svg>',
      table: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3.5" y="4.5" width="17" height="15" rx="1.5"/><path d="M3.5 9.5h17M3.5 14.5h17M9.5 9.5v10M15 9.5v10"/></svg>',
      code: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m8.5 8.5-4 3.5 4 3.5M15.5 8.5l4 3.5-4 3.5"/></svg>',
      omega: '<span style="font-size:15px;font-weight:700">Ω</span>',
      outdent: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M10 12h10M4 18h16"/><path d="m6.5 9-3 3 3 3"/></svg>',
      indent: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 6h16M10 12h10M4 18h16"/><path d="m3.5 9 3 3-3 3"/></svg>',
      undo: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14 4 9l5-5"/><path d="M4 9h9a7 7 0 0 1 0 14h-2"/></svg>',
      redo: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 14 5-5-5-5"/><path d="M20 9h-9a7 7 0 0 0 0 14h2"/></svg>',
      eraser: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M8 20h12"/><path d="m5 15.5 8-8 5 5-8 8H7.5L5 18z"/><path d="m10.5 10 5 5"/></svg>',
      pasteText: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><rect x="5" y="4.5" width="14" height="16" rx="1.5"/><path d="M9 4.5V8h6V4.5M8 12h8M8 16.5h5"/></svg>',
      full: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></svg>',
      sup: '<span style="font-size:13px">X<sup style="font-size:9px">2</sup></span>',
      sub: '<span style="font-size:13px">X<sub style="font-size:9px">2</sub></span>'
    };

    // 段落格式
    var fmt = el('select', 'rte-select');
    fmt.title = '段落格式';
    FMT_OPTIONS.forEach(function (o) {
      var op = el('option', null, o.t);
      op.value = o.v;
      fmt.appendChild(op);
    });
    fmt.addEventListener('change', function () { run('formatBlock', fmt.value); });
    // 内联样式兜底：任何主题/表单样式都别把这个下拉撑满一行，固定宽度紧跟“B”左边
    fmt.style.cssText = 'flex:0 0 auto;width:92px;min-width:92px;max-width:92px;';
    bar.appendChild(fmt);
    sep();

    // 基础格式
    tbtn('B', '加粗', function () { run('bold'); }, 'rte-b', 'bold');
    tbtn('I', '斜体', function () { run('italic'); }, 'rte-i', 'italic');
    tbtn('U', '下划线', function () { run('underline'); }, 'rte-u', 'underline');
    tbtn('S', '删除线', function () { run('strikeThrough'); }, 'rte-s', 'strikeThrough');
    sep();

    // 上标 / 下标
    btn(ICON.sup, '上标', function () { run('superscript'); }, '', 'superscript');
    btn(ICON.sub, '下标', function () { run('subscript'); }, '', 'subscript');
    sep();

    // 列表与缩进
    btn(ICON.ul, '无序列表', function () { run('insertUnorderedList'); }, '', 'insertUnorderedList');
    btn(ICON.ol, '有序列表', function () { run('insertOrderedList'); }, '', 'insertOrderedList');
    btn(ICON.outdent, '减少缩进', function () { run('outdent'); });
    btn(ICON.indent, '增加缩进', function () { run('indent'); });
    sep();

    // 对齐
    btn(ICON.alignLeft, '左对齐', function () { run('justifyLeft'); }, '', 'justifyLeft');
    btn(ICON.alignCenter, '居中对齐', function () { run('justifyCenter'); }, '', 'justifyCenter');
    btn(ICON.alignRight, '右对齐', function () { run('justifyRight'); }, '', 'justifyRight');
    btn(ICON.alignFull, '两端对齐', function () { run('justifyFull'); }, '', 'justifyFull');
    sep();

    // 引用 / 代码块 / 分割线
    btn(ICON.quote, '引用', function () { run('formatBlock', 'blockquote'); });
    btn(ICON.code, '代码块', function () { run('formatBlock', 'pre'); });
    btn(ICON.hr, '分割线', function () { run('insertHorizontalRule'); });
    sep();

    // 链接 / 取消链接
    btn(ICON.link, '插入链接', function () {
      var url = prompt('链接地址', 'https://');
      if (!url) return;
      run('createLink', url);
    });
    btn(ICON.unlink, '取消链接', function () { run('unlink'); });
    sep();

    // 颜色
    function colorPick(title, cmd, def) {
      var box = el('label', 'rte-color', 'A');
      var inp = document.createElement('input');
      inp.type = 'color';
      inp.value = def;
      box.title = title;
      box.appendChild(inp);
      // 打开系统取色器时编辑区会失焦，取色过程中会连续触发 input；
      // 每次都恢复之前的选区，并做了轻微节流，避免重复嵌套 span
      var t = null;
      inp.addEventListener('input', function () {
        // 取色器还开着，先不抢焦点，只把选区还原后应用，保持窗口不关闭
        restoreRange();
        try { document.execCommand('styleWithCSS', false, true); } catch (e) {}
        document.execCommand(cmd, false, inp.value);
      });
      inp.addEventListener('change', function () {
        if (t) { clearTimeout(t); t = null; }
        run(cmd, inp.value);
      });
      bar.appendChild(box);
    }
    colorPick('文字颜色', 'foreColor', '#333333');
    colorPick('背景颜色', 'hiliteColor', '#fff3a3');
    sep();

    // 撤销 / 重做
    btn(ICON.undo, '撤销', function () { run('undo'); });
    btn(ICON.redo, '重做', function () { run('redo'); });
    sep();

    // 图片（附件库）
    btn(ICON.image, '从附件库插入图片', function () {
      openMedia(function (item) {
        body.focus();
        document.execCommand('insertHTML', false, '<p><img src="' + item.url + '" alt="" loading="lazy"></p>');
        sync();
      });
    });

    // 表格
    btn(ICON.table, '插入表格', function () {
      var rows = parseInt(prompt('表格行数', '3'), 10) || 3;
      var cols = parseInt(prompt('表格列数', '3'), 10) || 3;
      var h = '<table class="rte-table"><tbody>';
      for (var r = 0; r < rows; r++) {
        h += '<tr>';
        for (var c = 0; c < cols; c++) h += '<td><br></td>';
        h += '</tr>';
      }
      h += '</tbody></table><p><br></p>';
      run('insertHTML', h);
    });

    // 特殊字符
    var charBox = el('div', 'rte-chars', '');
    charBox.hidden = true;
    ['—', '–', '…', '“', '”', '‘', '’', '《', '》', '、', '±', '×', '÷', '≤', '≥', '≠', '°', '€', '£', '¥', '©', '®', '™', '§', '¶', '•', '★', '☆', '→', '←', '↑', '↓'].forEach(function (ch) {
      var b = el('button', '', '');
      b.type = 'button';
      b.textContent = ch;
      b.addEventListener('mousedown', function (e) { e.preventDefault(); });
      b.addEventListener('click', function () { run('insertHTML', ch); });
      charBox.appendChild(b);
    });
    wrap.appendChild(charBox);

    var omegaBtn = btn(ICON.omega, '插入特殊字符', function () {
      if (!charBox.hidden) { hidePanel(charBox); return; }
      showPanel(charBox, omegaBtn);
    });
    document.addEventListener('click', function (e) {
      if (!charBox.hidden && !charBox.contains(e.target) && !omegaBtn.contains(e.target)) hidePanel(charBox);
    });

    /* ---------------- 表情 ---------------- */
    var EMOJI_GROUPS = [
      { name: '常用', list: '😀😃😄😁😆😅😂🤣🥲😊😇🙂🙃😉😌😍🥰😘😗😙😚😋😛😝😜🤪🤨🧐🤓😎🥸🤩🥳' },
      { name: '情绪', list: '😏😒😞😔😟😕🙁☹️😣😖😫😩🥺😢😭😤😠😡🤬🤯😳🥵🥶😱😨😰😥😓🤗🤔🤭🤫🤥😶😐😑😬🙄😯😦😧😮😲🥱😴🤤😪😵🤐🥴🤢🤮🤧😷🤒🤕' },
      { name: '手势', list: '👍👎👌✌️🤞🤟🤘🤙👈👉👆👇☝️✋🤚🖐️🖖👋🤝🙏💪🦾✍️💅👏🙌👐🤲🤜🤛✊👊' },
      { name: '心情', list: '❤️🧡💛💚💙💜🖤🤍🤎💔❣️💕💞💓💗💖💘💝💟💯🔥✨⭐🌟💫⚡💥💦💨🎉🎊' },
      { name: '动物', list: '🐶🐱🐭🐹🐰🦊🐻🐼🐨🐯🦁🐮🐷🐸🐵🐔🐧🐦🐤🦄🐝🦋🐢🐬🐳🐟🦐🦀' },
      { name: '吃喝', list: '🍎🍊🍋🍌🍉🍇🍓🫐🍒🍑🥭🍍🥥🥝🍅🥑🥦🌽🥕🍞🥐🥨🧀🍗🍖🌭🍔🍟🍕🥪🌮🍜🍝🍣🍱🍤🍚🍰🎂🍮🍭🍬🍫🍿☕🍵🧋🍺🍻🍷🥂' },
      { name: '活动', list: '⚽🏀🏈⚾🎾🏐🎱🏓🏸🏒🎯🎳🎮🎲🧩🎨🎤🎧🎼🎹🥁🎷🎺🎸🏆🥇🎁🎈' },
      { name: '符号', list: '✅❌⚠️❗❓‼️💤💬👀📌📎🔗🔔📷📱💻⌛⏰🚀🌙☀️🌈🌊🍀' }
    ];

    var RECENT_KEY = 'syr.emoji.recent';

    function splitEmoji(s) {
      try {
        if (window.Intl && Intl.Segmenter) {
          var seg = new Intl.Segmenter('zh', { granularity: 'grapheme' });
          return Array.from(seg.segment(s), function (x) { return x.segment; });
        }
      } catch (e) {}
      return Array.from(s);
    }

    function emojiGrid(chars) {
      var g = el('div', 'emoji-grid');
      splitEmoji(chars).forEach(function (ch) {
        if (!ch.trim()) return;
        var b = el('button', '', '');
        b.type = 'button';
        b.textContent = ch;
        b.title = ch;
        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
        b.addEventListener('click', function () {
          run('insertHTML', '<span class="emoji">' + ch + '</span>');
          remember(ch);
          hidePanel(emojiBox);
        });
        g.appendChild(b);
      });
      return g;
    }

    function remember(ch) {
      try {
        var list = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]') || [];
        list = list.filter(function (c) { return c !== ch; });
        list.unshift(ch);
        localStorage.setItem(RECENT_KEY, JSON.stringify(list.slice(0, 24)));
      } catch (e) {}
    }

    var emojiBox = el('div', 'rte-emojis', '');
    emojiBox.hidden = true;

    function renderEmojiBox() {
      emojiBox.innerHTML = '';
      var recent = [];
      try { recent = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]') || []; } catch (e) {}
      if (recent.length) {
        emojiBox.appendChild(el('div', 'emoji-title', '最近使用'));
        emojiBox.appendChild(emojiGrid(recent.join('')));
      }
      EMOJI_GROUPS.forEach(function (grp) {
        emojiBox.appendChild(el('div', 'emoji-title', grp.name));
        emojiBox.appendChild(emojiGrid(grp.list));
      });
    }
    wrap.appendChild(emojiBox);

    var emojiBtn = btn('<span style="font-size:15px">😊</span>', '插入表情', function () {
      if (!emojiBox.hidden) { hidePanel(emojiBox); return; }
      renderEmojiBox();
      showPanel(emojiBox, emojiBtn);
    });

    document.addEventListener('click', function (e) {
      if (!emojiBox.hidden && !emojiBox.contains(e.target) && !emojiBtn.contains(e.target)) hidePanel(emojiBox);
    });

    // 粘贴为纯文本
    btn(ICON.pasteText, '粘贴为纯文本', function () {
      if (navigator.clipboard && navigator.clipboard.readText) {
        navigator.clipboard.readText().then(function (t) { run('insertText', t); }).catch(function () { alert('浏览器未授权读取剪贴板，请直接 Ctrl+Shift+V 粘贴'); });
      } else {
        alert('当前浏览器不支持读取剪贴板，请用 Ctrl+Shift+V 粘贴纯文本');
      }
    });

    // 清除格式
    btn(ICON.eraser, '清除格式', function () {
      body.focus();
      document.execCommand('removeFormat');
      document.execCommand('formatBlock', false, 'p');
      sync();
    });

    // 全屏
    btn(ICON.full, '全屏编辑', function () {
      wrap.classList.toggle('is-full');
      this.classList.toggle('is-on');
    });

    // 工具栏状态同步
    function syncStates() {
      ['bold', 'italic', 'underline', 'strikeThrough', 'insertUnorderedList', 'insertOrderedList',
        'justifyLeft', 'justifyCenter', 'justifyRight', 'justifyFull', 'superscript', 'subscript'].forEach(function (c) {
        var b = bar.querySelector('[data-cmd="' + c + '"]');
        if (!b) return;
        var on = false;
        try { on = document.queryCommandState(c); } catch (e) {}
        b.classList.toggle('is-on', on);
      });
      try {
        var blk = (document.queryCommandValue('formatBlock') || 'p').toLowerCase();
        if (blk === 'div' || blk === '') blk = 'p';
        fmt.value = blk;
      } catch (e) {}
    }
    document.addEventListener('selectionchange', syncStates);
    body.addEventListener('keyup', syncStates);
    body.addEventListener('mouseup', syncStates);

    // 可视化 / HTML 切换
    var codeBtn = el('button', 'rte-btn rte-btn-code', 'HTML');
    codeBtn.type = 'button';
    codeBtn.title = '查看/编辑 HTML';
    codeBtn.addEventListener('mousedown', function (e) { e.preventDefault(); });
    var codeMode = false;
    codeBtn.addEventListener('click', function () {
      var area = wrap.querySelector('.rte-code');
      if (!area) {
        area = el('textarea', 'rte-code');
        area.hidden = true;
        area.addEventListener('input', sync);
        wrap.appendChild(area);
      }
      if (!codeMode) {
        // 进入源码模式：把可视化内容同步到文本框
        var current = body.hidden ? area.value : body.innerHTML;
        area.value = current;
        area.hidden = false;
        body.hidden = true;
        codeMode = true;
      } else {
        // 回到可视化模式：把源码回填到编辑区
        body.innerHTML = area.value.trim() || '<p><br></p>';
        area.hidden = true;
        body.hidden = false;
        codeMode = false;
        sync();
      }
      codeBtn.classList.toggle('is-on', codeMode);
    });
    bar.appendChild(codeBtn);

    wrap.appendChild(bar);
    wrap.appendChild(body);

    var initial = (source.value || '').trim();
    body.innerHTML = initial;
    if (!initial) body.innerHTML = '<p><br></p>';

    function sync() {
      var area = wrap.querySelector('.rte-code');
      var html = (area && !area.hidden) ? area.value : body.innerHTML;
      // 去掉空段落
      html = html.replace(/<p>\s*(<br\s*\/?>)?\s*<\/p>/gi, '');
      source.value = html;
    }

    body.addEventListener('input', sync);
    body.addEventListener('blur', sync);
    wrap.addEventListener('keyup', sync);

    // 粘贴：保留 WordPress / Flarum 的富文本结构
    body.addEventListener('paste', function (e) {
      var cd = e.clipboardData || window.clipboardData;
      if (!cd) return;
      var html = cd.getData('text/html');
      if (html) {
        e.preventDefault();
        document.execCommand('insertHTML', false, cleanPasted(html));
        sync();
      }
    });

    source.parentNode.insertBefore(wrap, source);
    source.hidden = true;
    source.style.display = 'none';
    wrap._sync = sync;
    return wrap;
  }

  function init() {
    document.querySelectorAll('textarea[data-rte]').forEach(function (ta) {
      if (ta.dataset.rteReady) return;
      ta.dataset.rteReady = '1';
      buildEditor(ta);
    });

    // 提交前同步
    document.querySelectorAll('form').forEach(function (form) {
      if (form.dataset.rteBound) return;
      if (!form.querySelector('textarea[data-rte]')) return;
      form.dataset.rteBound = '1';
      form.addEventListener('submit', function () {
        form.querySelectorAll('.rte').forEach(function (w) { if (w._sync) w._sync(); });
      });
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  window.SyrEditor = { init: init, openMedia: openMedia };
})();





