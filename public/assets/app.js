document.addEventListener('DOMContentLoaded', function () {
  // 白天 / 夜间
  var themeBtn = document.getElementById('site-theme');
  function paintTheme() {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    if (themeBtn) {
      themeBtn.textContent = dark ? '☀' : '☾';
      themeBtn.title = dark ? '白天模式' : '夜间模式';
    }
  }
  paintTheme();
  if (themeBtn) {
    themeBtn.addEventListener('click', function () {
      var dark = document.documentElement.getAttribute('data-theme') === 'dark';
      if (dark) { document.documentElement.removeAttribute('data-theme'); }
      else { document.documentElement.setAttribute('data-theme', 'dark'); }
      try { localStorage.setItem('syr.theme', dark ? 'light' : 'dark'); } catch (e) {}
      paintTheme();
    });
  }

  // 用户菜单
  var menu = document.querySelector('.user-menu');
  if (menu) {
    var trigger = menu.querySelector('button');
    trigger && trigger.addEventListener('click', function (e) {
      e.stopPropagation();
      menu.classList.toggle('open');
    });
    document.addEventListener('click', function () {
      menu.classList.remove('open');
    });
  }

  // 提示自动消失
  var flash = document.querySelector('.flash');
  if (flash) {
    setTimeout(function () {
      flash.style.transition = 'opacity .4s';
      flash.style.opacity = '0';
      setTimeout(function () { flash.remove(); }, 420);
    }, 2600);
  }

  // 侧栏 tab
  document.querySelectorAll('.tabs-head').forEach(function (head) {
    head.querySelectorAll('button').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var name = btn.dataset.tab;
        var card = head.closest('.tabs-card');
        head.querySelectorAll('button').forEach(function (b) { b.classList.toggle('is-active', b === btn); });
        card.querySelectorAll('.tabs-panel').forEach(function (p) {
          p.classList.toggle('is-active', p.dataset.panel === name);
        });
      });
    });
  });

  // 删除确认
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      if (form.dataset.confirmed === '1') return;
      e.preventDefault();
      var msg = form.dataset.confirm || '确定执行该操作？';
      if (window.SyrUI) {
        window.SyrUI.confirm(msg, function () {
          form.dataset.confirmed = '1';
          form.submit();
        }, { title: '请确认', okText: '确定', danger: true });
      } else if (confirm(msg)) {
        form.dataset.confirmed = '1';
        form.submit();
      }
    });
  });

  // 图片上传（帖子 / 文章编辑器）
  document.querySelectorAll('[data-upload]').forEach(function (input) {
    input.addEventListener('change', function () {
      var file = input.files && input.files[0];
      if (!file) return;

      var targetSel = input.dataset.target;
      var target = targetSel ? document.querySelector(targetSel) : null;
      var preview = input.closest('.editor-tools') ? input.closest('.editor-tools').parentNode.querySelector('.img-preview') : null;

      var fd = new FormData();
      fd.append('file', file);

      var token = document.querySelector('input[name="_token"]');
      var xhr = new XMLHttpRequest();
      xhr.open('POST', '/upload/image');
      if (token) xhr.setRequestHeader('X-CSRF-Token', token.value);
      xhr.onload = function () {
        var res = {};
        try { res = JSON.parse(xhr.responseText); } catch (e) {}
        if (res.code === 0 && res.data && res.data.url) {
          if (target) {
            target.value += (target.value ? '\n\n' : '') + '![](' + res.data.url + ')';
          }
          if (preview) {
            var img = document.createElement('img');
            img.src = res.data.url;
            preview.appendChild(img);
          }
        } else {
          if (window.SyrUI) window.SyrUI.alert(res.msg || '上传失败', '上传失败'); else alert(res.msg || '上传失败');
        }
        input.value = '';
      };
      xhr.onerror = function () {
        if (window.SyrUI) window.SyrUI.alert('上传失败，请重试', '上传失败'); else alert('上传失败，请重试');
        input.value = '';
      };
      xhr.send(fd);
    });
  });

  // 登录弹窗
  var modal = document.getElementById('login-modal');
  if (modal) {
    var form = document.getElementById('login-form');
    var errBox = document.getElementById('login-error');
    var redirectInput = form.querySelector('input[name=redirect]');
    var submitBtn = form.querySelector('button[type=submit]');
    var lastFocus = null;

    var setError = function (msg) {
      if (!errBox) return;
      if (msg) {
        errBox.textContent = msg;
        errBox.hidden = false;
      } else {
        errBox.hidden = true;
        errBox.textContent = '';
      }
    };

    var open = function (e) {
      if (e) e.preventDefault();
      lastFocus = document.activeElement;
      setError('');
      if (redirectInput) {
        redirectInput.value = location.pathname + location.search;
      }
      modal.hidden = false;
      document.body.classList.add('modal-open');
      var acc = form.querySelector('input[name=account]');
      if (acc) setTimeout(function () { acc.focus(); }, 40);
    };

    var close = function () {
      modal.hidden = true;
      document.body.classList.remove('modal-open');
      if (lastFocus && lastFocus.focus) lastFocus.focus();
    };

    document.querySelectorAll('[data-login-open]').forEach(function (el) {
      el.addEventListener('click', open);
    });
    modal.querySelectorAll('[data-login-close]').forEach(function (el) {
      el.addEventListener('click', close);
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && !modal.hidden) close();
    });

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      setError('');
      submitBtn.disabled = true;
      submitBtn.textContent = '登录中…';

      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin'
      }).then(function (r) {
        return r.text().then(function (txt) {
          try { return JSON.parse(txt); } catch (err) { return { code: 1, msg: r.status === 419 ? '页面已过期，请刷新后重试' : '登录失败，请重试' }; }
        });
      }).then(function (res) {
        if (res && res.code === 0) {
          location.href = res.redirect || '/';
          return;
        }
        setError((res && res.msg) || '登录失败，请重试');
        var resetTip = document.getElementById('login-reset');
        if (resetTip) resetTip.hidden = !(res && res.fails >= 3);
        submitBtn.disabled = false;
        submitBtn.textContent = '登录';
      }).catch(function () {
        setError('网络异常，请稍后重试');
        submitBtn.disabled = false;
        submitBtn.textContent = '登录';
      });
    });

    // 需要登录才能做的操作，会被服务端带回 ?login=1
    if (new URLSearchParams(location.search).get('login') === '1') {
      open();
      var url = new URL(location.href);
      url.searchParams.delete('login');
      history.replaceState(null, '', url.pathname + (url.search || '') + url.hash);
    }
  }

  // 回复某人：记录父楼层（树状缩进）与旧版 quote_id
  document.querySelectorAll('.js-quote').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.dataset.id;
      var name = btn.dataset.name;
      var floor = btn.dataset.floor;
      var quoteInput = document.getElementById('quote_id');
      var parentInput = document.getElementById('parent_id');
      var box = document.getElementById('reply-content');
      if (quoteInput) quoteInput.value = id;
      if (parentInput) parentInput.value = id;
      if (box) {
        var rte = box.previousElementSibling;
        var body = (rte && rte.classList.contains('rte')) ? rte.querySelector('.rte-body') : box;
        if (window.__openReplySheet) { window.__openReplySheet(); }
        setTimeout(function () { try { body.focus(); } catch (e) {} }, 220);
      }
      var hint = document.getElementById('quote-hint');
      if (hint) {
        hint.innerHTML = '正在回复 <b>' + name + '</b>' + (floor ? ' <span style="color:#8c96a3">#' + floor + '</span>' : '') + ' <a href="#" id="cancel-quote">取消</a>';
        var cancel = document.getElementById('cancel-quote');
        cancel && cancel.addEventListener('click', function (e) {
          e.preventDefault();
          quoteInput.value = 0;
          if (parentInput) parentInput.value = 0;
          hint.innerHTML = '';
        });
      }
    });
  });
});
  // ---------------- 主题快捷操作 ----------------
  function csrfToken() {
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) return meta.content;
    var inp = document.querySelector('input[name="_token"]');
    return inp ? inp.value : '';
  }

  function topicAction(id, act, value, onDone) {
    var fd = new FormData();
    fd.append('_token', csrfToken());
    fd.append('id', id);
    fd.append('act', act);
    if (value !== undefined && value !== null) fd.append('value', value);
    if (arguments.length > 4 && arguments[4]) fd.append('need_login', arguments[4]);
    return fetch('/d/' + id + '/action', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() }
    }).then(function (r) { return r.json().catch(function () { return { code: 1, msg: '请求失败' }; }); })
      .then(function (res) {
        if (res.msg) {
          if (window.SyrUI) { window.SyrUI.toast(res.msg, res.code !== 0); }
          else if (window.toast) { toast(res.msg); }
        }
        if (res.code !== 0) {
          if (window.SyrUI) window.SyrUI.alert(res.msg || '操作失败');
          else alert(res.msg || '操作失败');
          return res;
        }
        if (onDone) onDone(res);
        return res;
      });
  }

  // 帖子右侧栏：点赞 / 收藏 / 不喜欢
  document.querySelectorAll('[data-react]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var id = btn.getAttribute('data-id');
      var fd = new FormData();
      fd.append('_token', csrfToken());
      fd.append('kind', btn.getAttribute('data-react'));
      fetch('/d/' + id + '/react', {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() }
      }).then(function (r) { return r.json().catch(function () { return { code: 1, msg: '请求失败' }; }); })
        .then(function (res) {
          if (res.code !== 0) {
            if (window.SyrUI) window.SyrUI.alert(res.msg || '操作失败');
            else alert(res.msg || '操作失败');
            return;
          }
          var st = res.stats || {};
          document.querySelectorAll('[data-react]').forEach(function (b) {
            var k = b.getAttribute('data-react');
            var num = k === 'like' ? st.like : (k === 'fav' ? st.fav : st.dislike);
            var n = b.querySelector('b');
            if (n && typeof num !== 'undefined') n.textContent = num;
            b.classList.toggle('is-on', k === 'fav' ? !!st.my_fav : st.my === k);
          });
          if (res.msg) {
            if (window.SyrUI) window.SyrUI.toast(res.msg);
            else if (window.toast) toast(res.msg);
          }
        });
    });
  });

  // 更多菜单开合
  document.querySelectorAll('[data-more]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var box = btn.closest('.topic-more');
      document.querySelectorAll('.topic-more.is-open').forEach(function (m) { if (m !== box) m.classList.remove('is-open'); });
      box.classList.toggle('is-open');
    });
  });
  document.addEventListener('click', function () {
    document.querySelectorAll('.topic-more.is-open').forEach(function (m) { m.classList.remove('is-open'); });
  });

  // 菜单项动作
  document.querySelectorAll('[data-act]').forEach(function (item) {
    item.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var id = item.dataset.id;
      var act = item.dataset.act;

      if (act === 'follow') {
        topicAction(id, 'follow', null, function () { location.reload(); });
        return;
      }
      if (act === 'edit') {
        fetch('/d/' + id + '/raw', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            if (res.code !== 0) {
              if (window.SyrUI) window.SyrUI.alert(res.msg || '读取失败'); else alert(res.msg || '读取失败');
              return;
            }
            var d = res.data || {};
            var open = function () {
              window.SyrUI.editor({
                title: '编辑主题内容',
                value: d.content || '',
                needLogin: !!d.need_login,
                tip: '标题：' + (d.title || '') + '　（正文支持富文本与附件库图片）'
              }, function (html, needLogin) {
                topicAction(id, 'edit', html, function () { location.reload(); }, needLogin);
              });
            };
            if (window.SyrUI && window.SyrEditor) open();
            else alert('编辑器未加载，请刷新页面');
          });
        return;
      }
      if (act === 'rename') {
        window.SyrUI.prompt({
          title: '重命名主题',
          tip: '4–90 个字，标题改了更方便别人搜到。',
          value: item.dataset.cur || '',
          required: true,
          placeholder: '新的标题'
        }, function (v) {
          topicAction(id, 'rename', v, function () { location.reload(); });
        });
        return;
      }
      if (act === 'tags') {
        window.SyrUI.prompt({
          title: '编辑标签',
          tip: '用逗号或空格分隔，最多 5 个。',
          value: item.dataset.tags || '',
          placeholder: '例如：新人, 装备, 安全'
        }, function (t) {
          topicAction(id, 'tags', t, function () { location.reload(); });
        });
        return;
      }
      if (act === 'move') {
        var sel = document.querySelector('.move-target-' + id);
        var open = function () {
          window.SyrUI.prompt({
            title: '移动标签',
            tip: '输入目标标签 ID' + (item.dataset.tags2 ? '（可选：' + item.dataset.tags2 + '）' : ''),
            required: true,
            placeholder: '目标标签 ID'
          }, function (bid) {
            topicAction(id, 'move', bid, function () { location.reload(); });
          });
        };
        if (window.SyrUI) open(); else {
          var bid = prompt('输入目标标签 ID', '');
          if (bid === null || bid === '') return;
          topicAction(id, 'move', bid, function () { location.reload(); });
        }
        return;
      }
      if (act === 'pin') {
        var scope = item.dataset.scope;
        var tip = scope === '0'
          ? '取消置顶后，这条主题会回到正常的时间排序里。'
          : (scope === '1'
              ? '仅在这个主题所属的版块 / 标签页里置顶，首页与全站其它列表不显示在置顶区。'
              : '全站置顶：论坛首页、各版块与标签页的顶部都会显示这条主题。');
        window.SyrUI.confirm(tip, function () {
          topicAction(id, 'pin', scope, function () { location.reload(); });
        }, { title: scope === '0' ? '取消置顶' : '设置置顶范围', okText: '确认' });
        return;
      }
      if (act === 'delete') {
        var hard = item.dataset.hard === '1';
        var tip = hard
          ? '这条内容当前处于「已被处理」的隐藏状态，继续操作会彻底删除主题及其全部回复，无法恢复。确定继续？'
          : '删除后普通用户将看不到该主题及其回复，管理员仍可在列表中查看并恢复。确定继续？';
        window.SyrUI.confirm(tip, function () {
          topicAction(id, 'delete', null, function (res) {
            location.href = res.redirect || '/d';
          });
        }, { title: hard ? '彻底删除主题' : '处理主题', okText: hard ? '彻底删除' : '确认处理', danger: true });
        return;
      }
      topicAction(id, act, null, function () { location.reload(); });
    });
  });

  // ---------------- 回复快捷管理 ----------------
  function replyAction(id, act, value, onDone) {
    var fd = new FormData();
    fd.append('_token', csrfToken());
    fd.append('id', id);
    fd.append('act', act);
    if (value !== undefined && value !== null) fd.append('value', value);
    return fetch('/d/r/action', {
      method: 'POST',
      body: fd,
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() }
    }).then(function (r) { return r.json().catch(function () { return { code: 1, msg: '请求失败' }; }); })
      .then(function (res) {
        if (res.msg) {
          if (window.SyrUI) window.SyrUI.toast(res.msg, res.code !== 0);
        }
        if (res.code !== 0) {
          if (window.SyrUI) window.SyrUI.alert(res.msg || '操作失败');
          return res;
        }
        if (onDone) onDone(res);
        return res;
      });
  }

  document.querySelectorAll('[data-r-act]').forEach(function (item) {
    item.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      var id = item.dataset.id;
      var act = item.dataset.rAct;
      document.querySelectorAll('.topic-more.is-open').forEach(function (m) { m.classList.remove('is-open'); });

      if (act === 'edit') {
        fetch('/d/r/' + id + '/raw', { credentials: 'same-origin' })
          .then(function (r) { return r.json(); })
          .then(function (res) {
            if (res.code !== 0) {
              if (window.SyrUI) window.SyrUI.alert(res.msg || '读取失败');
              return;
            }
            if (!(window.SyrUI && window.SyrEditor)) {
              if (window.SyrUI) window.SyrUI.alert('编辑器未加载，请刷新页面');
              return;
            }
            window.SyrUI.editor({
              title: '编辑回复内容',
              value: (res.data && res.data.content) || '',
              tip: '支持富文本与附件库图片，保存后立即生效。'
            }, function (html) {
              replyAction(id, 'edit', html, function () { location.reload(); });
            });
          });
        return;
      }

      if (act === 'hide') {
        if (window.SyrUI) {
          window.SyrUI.confirm('隐藏后其他用户将看不到这条回复，确定继续？', function () {
            replyAction(id, 'hide', null, function () { location.reload(); });
          }, { title: '隐藏回复', okText: '隐藏' });
        }
        return;
      }

      if (act === 'delete') {
        if (window.SyrUI) {
          window.SyrUI.confirm('删除后不可恢复，主题的回复数会同步更新。确定继续？', function () {
            replyAction(id, 'delete', null, function () { location.reload(); });
          }, { title: '删除回复', okText: '确认删除', danger: true });
        }
        return;
      }
    });
  });

  // ---------------- 内容举报 ----------------
  var REPORT_LABEL = { topic: '举报该主题', reply: '举报该回复', article: '举报该文章', comment: '举报该评论' };

  document.querySelectorAll('[data-report]').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.preventDefault();
      e.stopPropagation();
      document.querySelectorAll('.topic-more.is-open').forEach(function (m) { m.classList.remove('is-open'); });

      var type = btn.dataset.type;
      var id = btn.dataset.id;
      if (!window.SyrUI || !window.SyrUI.report) {
        location.href = '/login?redirect=' + encodeURIComponent(location.pathname + location.search);
        return;
      }

      window.SyrUI.report({
        title: REPORT_LABEL[type] || '举报内容',
        tip: '请选择举报原因，管理员会在后台收到并处理。恶意举报可能影响账号。'
      }, function (reason, detail, done) {
        var fd = new FormData();
        fd.append('_token', csrfToken());
        fd.append('target_type', type);
        fd.append('target_id', id);
        fd.append('reason', reason);
        fd.append('detail', detail);
        fetch('/report', {
          method: 'POST',
          body: fd,
          credentials: 'same-origin',
          headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() }
        }).then(function (r) {
          return r.json().catch(function () { return { code: 1, msg: r.status === 419 ? '页面已过期，请刷新后重试' : '提交失败' }; });
        }).then(function (res) {
          if (res.code === 0) {
            window.SyrUI.toast(res.msg || '举报已提交');
            done && done(true);
          } else {
            window.SyrUI.toast(res.msg || '提交失败', true);
            done && done(false);
          }
        }).catch(function () {
          window.SyrUI.toast('网络异常，请稍后重试', true);
          done && done(false);
        });
      });
    });
  });

  (function () {
    var box = document.getElementById('notice-bar');
    if (!box) return;
    var KEY = 'syr_notice_closed_at';
    var freq = box.dataset.freq || 'day';
    var saved = localStorage.getItem(KEY);
    if (saved) {
      var d = new Date(parseInt(saved, 10));
      var now = new Date();
      var show = false;
      if (freq === 'once') {
        show = false;
      } else if (freq === 'day') {
        show = d.toDateString() !== now.toDateString();
      } else if (freq === 'month') {
        show = d.getFullYear() !== now.getFullYear() || d.getMonth() !== now.getMonth();
      } else if (freq === 'year') {
        show = d.getFullYear() !== now.getFullYear();
      }
      if (!show) return;
    }
    box.hidden = false;
    box.classList.add('is-in');

    document.querySelectorAll('[data-notice-close]').forEach(function (el) {
      el.addEventListener('click', function () {
        localStorage.setItem(KEY, String(Date.now()));
        box.classList.remove('is-in');
        setTimeout(function () { box.hidden = true; }, 160);
      });
    });
  })();

/* 帖子页右侧栏：回复按钮下拉 */
(function () {
  var splits = document.querySelectorAll('[data-split]');
  if (!splits.length) return;
  function closeAll(except) {
    splits.forEach(function (s) { if (s !== except) s.classList.remove('is-open'); });
  }
  splits.forEach(function (box) {
    var btn = box.querySelector('[data-split-btn]');
    if (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var on = box.classList.contains('is-open');
        closeAll(box);
        box.classList.toggle('is-open', !on);
      });
    }
    box.querySelectorAll('.side-drop a, .side-drop button').forEach(function (it) {
      it.addEventListener('click', function () { box.classList.remove('is-open'); });
    });
    var copy = box.querySelector('[data-copy-link]');
    if (copy) {
      copy.addEventListener('click', function () {
        var url = location.href.split('#')[0];
        var done = function () {
          if (window.toast) window.toast('链接已复制');
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(url).then(done, done);
        } else {
          var ta = document.createElement('textarea');
          ta.value = url; document.body.appendChild(ta); ta.select();
          try { document.execCommand('copy'); } catch (err) {}
          document.body.removeChild(ta); done();
        }
      });
    }
  });
  document.addEventListener('click', function () { closeAll(null); });
})();

/* 帖子页时间轴：根据阅读位置滚动进度 */
(function () {
  var box = document.getElementById('side-tl');
  if (!box) return;
  var fill = box.querySelector('.tl-fill');
  var numEl = box.querySelector('[data-tl-num]');
  var dateEl = box.querySelector('[data-tl-date]');
  var posts = [].concat(
    [].slice.call(document.querySelectorAll('.topic-content')),
    [].slice.call(document.querySelectorAll('.reply-list .reply'))
  ).filter(function (el) { return el && el.getBoundingClientRect().height > 0; });
  if (!posts.length || !fill) return;
  var total = Math.max(posts.length, parseInt(box.getAttribute('data-total'), 10) || posts.length);
  var lastIdx = -1;

  function calib() {
    posts.forEach(function (el) { el.__top = el.getBoundingClientRect().top + window.pageYOffset; });
  }
  function update() {
    var focus = window.pageYOffset + window.innerHeight * 0.42;
    var idx = 0;
    for (var i = 0; i < posts.length; i++) {
      if (posts[i].__top <= focus) idx = i; else break;
    }
    var pct = posts.length > 1 ? (idx / (posts.length - 1)) * 100 : 100;
    fill.style.height = Math.max(4, pct) + '%';
    if (idx !== lastIdx) {
      lastIdx = idx;
      if (numEl) numEl.textContent = (idx + 1) + ' / ' + total + ' 条';
      if (dateEl) dateEl.textContent = posts[idx].getAttribute('data-ym') || '';
    }
  }
  calib();
  update();
  var timer = null;
  window.addEventListener('scroll', function () {
    if (timer) return;
    timer = setTimeout(function () { timer = null; update(); }, 90);
  }, { passive: true });
  window.addEventListener('resize', function () { calib(); update(); });
  setTimeout(function () { calib(); update(); }, 600);

  box.querySelectorAll('[data-tl-jump]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var toFirst = btn.getAttribute('data-tl-jump') === 'first';
      var target = toFirst ? posts[0] : document.getElementById('reply-form') || posts[posts.length - 1];
      if (!target) return;
      window.scrollTo({ top: target.getBoundingClientRect().top + window.pageYOffset - 80, behavior: 'smooth' });
    });
  });
})();
