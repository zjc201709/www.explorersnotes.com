/* 论坛发帖浮层（Flarum 风格 composer）：只在发帖时使用 */
(function () {
  var box = document.getElementById('composer');
  if (!box) return;

  var titleEl = document.getElementById('c-title');
  var contentEl = document.getElementById('c-content');
  var tagBtn = document.getElementById('c-tag-btn');
  var tagView = document.getElementById('c-tag-view');
  var tagPop = document.getElementById('c-tag-pop');
  var subBox = document.getElementById('c-subtags');
  var identityEl = document.getElementById('c-identity');
  var needLoginEl = document.getElementById('c-need-login');
  var errEl = document.getElementById('c-err');
  var board = null;

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.content : '';
  }

  function open() {
    box.hidden = false;
    box.classList.remove('is-min');
    document.body.classList.add('composer-open');
    setTimeout(function () { titleEl.focus(); }, 30);
  }

  function close() {
    if (titleEl.value.trim() || (contentEl && contentEl.value.trim())) {
      if (!confirm('内容还没发布，确定关闭吗？')) return;
    }
    box.hidden = true;
    document.body.classList.remove('composer-open');
  }

  // 所有「发帖」入口（顶部铅笔、菜单、我的主题页等）统一走浮层，不跳页面
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var trigger = t.closest('[data-composer-open]') || t.closest('a[href="/d/new"]');
    if (!trigger) return;
    if (trigger.hasAttribute('data-login-open')) return;
    e.preventDefault();
    open();
  }, true);

  document.getElementById('c-close').addEventListener('click', close);
  document.getElementById('c-min').addEventListener('click', function () {
    box.classList.toggle('is-min');
  });
  document.getElementById('c-full').addEventListener('click', function () {
    box.classList.toggle('is-full');
  });

  tagBtn.addEventListener('click', function (e) {
    e.stopPropagation();
    tagPop.hidden = !tagPop.hidden;
  });
  tagPop.addEventListener('click', function (e) { e.stopPropagation(); });
  document.addEventListener('click', function () { tagPop.hidden = true; });

  document.querySelectorAll('input[name="composer_board"]').forEach(function (r) {
    r.addEventListener('change', function () {
      board = { id: r.value, name: r.getAttribute('data-name') };
    });
  });

  document.getElementById('c-tag-ok').addEventListener('click', function () {
    tagPop.hidden = true;
    renderTagView();
  });

  function renderTagView() {
    var bits = [];
    if (board) bits.push('<b>' + board.name + '</b>');
    var subs = checkedSubs();
    if (subs.length) bits.push(subs.join('、'));
    tagView.innerHTML = bits.join(' · ');
  }

  function checkedSubs() {
    if (!subBox) return [];
    return Array.prototype.slice.call(subBox.querySelectorAll('input[name="sub_tags[]"]:checked'))
      .map(function (i) { return i.parentNode.textContent.trim(); });
  }

  // 发布按钮放到编辑器工具栏最前面
  function mountPublish() {
    var bar = box.querySelector('.rte-toolbar');
    if (!bar || bar.querySelector('.c-publish')) return;
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'c-publish';
    b.textContent = '发布';
    b.addEventListener('click', submit);
    bar.insertBefore(b, bar.firstChild);
  }
  mountPublish();
  setTimeout(mountPublish, 200);

  function showErr(msg) {
    errEl.textContent = msg || '';
    errEl.hidden = !msg;
  }

  function submit() {
    var fd = new FormData();
    fd.append('_token', csrf());
    fd.append('primary_tag', board ? board.id : '');
    fd.append('title', titleEl.value.trim());
    fd.append('content', (contentEl.value || '').trim());
    fd.append('tags', '');
    fd.append('need_login', needLoginEl && needLoginEl.checked ? '1' : '0');
    if (subBox) {
      subBox.querySelectorAll('input[name="sub_tags[]"]:checked').forEach(function (i) {
        fd.append('sub_tags[]', i.value);
      });
    }
    if (identityEl) fd.append('as_user_id', identityEl.value || '0');

    if (!board) { showErr('请先选择标签'); tagPop.hidden = false; return; }
    if (titleEl.value.trim().length < 4) { showErr('标题至少 4 个字'); titleEl.focus(); return; }
    if ((contentEl.value || '').replace(/<[^>]+>/g, '').trim().length < 10) { showErr('正文至少 10 个字'); return; }

    var btn = box.querySelector('.c-publish');
    if (btn) { btn.disabled = true; btn.textContent = '发布中…'; }
    showErr('');

    fetch('/d/new', {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
      body: fd
    }).then(function (r) { return r.json().catch(function () { return { code: 1, msg: '提交失败，请重试' }; }); })
      .then(function (d) {
        if (d && d.code === 0 && d.redirect) {
          location.href = d.redirect;
          return;
        }
        showErr((d && d.msg) || '发布失败');
        if (btn) { btn.disabled = false; btn.textContent = '发布'; }
      })
      .catch(function () {
        showErr('网络异常，请重试');
        if (btn) { btn.disabled = false; btn.textContent = '发布'; }
      });
  }

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && !box.hidden && !tagPop.hidden) tagPop.hidden = true;
  });
})();
