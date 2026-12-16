/**
 * 通用弹窗组件：替代原生 alert / confirm / prompt
 * SyrUI.alert(msg) / SyrUI.confirm(msg, onOk) / SyrUI.prompt(opts, onOk)
 * SyrUI.editor(opts, onOk) / SyrUI.toast(msg)
 */
(function () {
  'use strict';

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m) return m.content;
    var i = document.querySelector('input[name="_token"]');
    return i ? i.value : '';
  }

  var old = document.querySelector('.ui-modal');
  if (old) old.remove();

  function shell(opts) {
    var wrap = document.createElement('div');
    wrap.className = 'ui-modal';
    wrap.innerHTML =
      '<div class="ui-mask" data-ui-close></div>' +
      '<div class="ui-card" role="dialog" aria-modal="true">' +
      '  <div class="ui-head"><h3>' + (opts.title || '提示') + '</h3>' +
      '    <button type="button" class="ui-x" data-ui-close aria-label="关闭">×</button></div>' +
      '  <div class="ui-body"></div>' +
      '  <div class="ui-foot"></div>' +
      '</div>';
    document.body.appendChild(wrap);
    requestAnimationFrame(function () { wrap.classList.add('is-in'); });
    return wrap;
  }

  function close(wrap) {
    wrap.classList.remove('is-in');
    setTimeout(function () { wrap.remove(); }, 160);
  }

  function btn(text, cls) {
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'ui-btn ' + (cls || '');
    b.textContent = text;
    return b;
  }

  function bindClose(wrap) {
    wrap.querySelectorAll('[data-ui-close]').forEach(function (el) {
      el.addEventListener('click', function () { close(wrap); });
    });
    document.addEventListener('keydown', function esc(e) {
      if (e.key === 'Escape') { close(wrap); document.removeEventListener('keydown', esc); }
    });
  }

  var SyrUI = {
    alert: function (msg, title) {
      var w = shell({ title: title || '提示' });
      w.querySelector('.ui-body').innerHTML = '<p class="ui-text">' + msg + '</p>';
      var ok = btn('知道了', 'ui-btn-primary');
      ok.addEventListener('click', function () { close(w); });
      w.querySelector('.ui-foot').appendChild(ok);
      bindClose(w);
      setTimeout(function () { ok.focus(); }, 60);
    },

    confirm: function (msg, onOk, opts) {
      opts = opts || {};
      var w = shell({ title: opts.title || '请确认' });
      w.querySelector('.ui-body').innerHTML = '<p class="ui-text">' + msg + '</p>';
      var cancel = btn('取消');
      var ok = btn(opts.okText || '确定', opts.danger ? 'ui-btn-danger' : 'ui-btn-primary');
      cancel.addEventListener('click', function () { close(w); });
      ok.addEventListener('click', function () { close(w); onOk && onOk(); });
      w.querySelector('.ui-foot').append(cancel, ok);
      bindClose(w);
      setTimeout(function () { ok.focus(); }, 60);
    },

    prompt: function (opts, onOk) {
      var w = shell({ title: opts.title || '编辑' });
      var body = w.querySelector('.ui-body');
      var tip = opts.tip ? '<p class="ui-tip">' + opts.tip + '</p>' : '';
      if (opts.multiline) {
        body.innerHTML = tip + '<textarea class="ui-input ui-textarea"></textarea>';
      } else {
        body.innerHTML = tip + '<input class="ui-input" type="text">';
      }
      var input = body.querySelector('.ui-input');
      input.value = opts.value || '';
      if (opts.placeholder) input.placeholder = opts.placeholder;

      var cancel = btn('取消');
      var ok = btn('保存', 'ui-btn-primary');
      cancel.addEventListener('click', function () { close(w); });
      ok.addEventListener('click', function () {
        var v = input.value.trim();
        if (opts.required && !v) { input.classList.add('is-err'); input.focus(); return; }
        close(w);
        onOk && onOk(v);
      });
      input.addEventListener('input', function () { input.classList.remove('is-err'); });
      input.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !opts.multiline) { e.preventDefault(); ok.click(); }
      });
      w.querySelector('.ui-foot').append(cancel, ok);
      bindClose(w);
      setTimeout(function () { input.focus(); input.select && input.select(); }, 80);
    },

    /** 富文本编辑弹窗 */
    editor: function (opts, onOk) {
      var w = shell({ title: opts.title || '编辑内容' });
      w.querySelector('.ui-card').classList.add('ui-card-wide');
      var body = w.querySelector('.ui-body');
      body.innerHTML =
        '<p class="ui-tip">' + (opts.tip || '支持标题、列表、引用与图片（从附件库选择）') + '</p>' +
        '<textarea class="ui-input ui-rte-source" data-rte></textarea>' +
        '<div class="ui-check"><label><input type="checkbox" class="ui-need-login"> 仅登录可见（未登录只显示提示）</label></div>';

      var ta = body.querySelector('.ui-rte-source');
      ta.value = opts.value || '';
      var needLogin = body.querySelector('.ui-need-login');
      needLogin.checked = !!opts.needLogin;

      if (window.SyrEditor) window.SyrEditor.init();

      var cancel = btn('取消');
      var ok = btn('保存', 'ui-btn-primary');
      ok.innerHTML = '保存';
      cancel.addEventListener('click', function () { close(w); });
      ok.addEventListener('click', function () {
        var rte = ta.previousElementSibling;
        if (rte && rte._sync) rte._sync();
        var html = ta.value.trim();
        var text = html.replace(/<[^>]+>/g, '').replace(/&nbsp;/g, ' ').trim();
        if (text.length < 5) {
          ok.textContent = '正文太短了';
          setTimeout(function () { ok.textContent = '保存'; }, 1500);
          return;
        }
        close(w);
        onOk && onOk(html, needLogin.checked ? 1 : 0);
      });
      w.querySelector('.ui-foot').append(cancel, ok);
      bindClose(w);
    },

    /** 举报弹窗：选择原因 + 补充说明 */
    report: function (opts, onOk) {
      var reasons = opts.reasons || ['广告 / 垃圾信息', '色情或不当内容', '人身攻击 / 辱骂', '违法违规', '侵权 / 抄袭', '与主题无关', '其他'];
      var w = shell({ title: opts.title || '举报内容' });
      var body = w.querySelector('.ui-body');
      var options = reasons.map(function (r) {
        return '<option value="' + r + '">' + r + '</option>';
      }).join('');
      body.innerHTML =
        (opts.tip ? '<p class="ui-tip">' + opts.tip + '</p>' : '') +
        '<label class="ui-label">举报原因</label>' +
        '<select class="ui-input ui-select">' + options + '</select>' +
        '<label class="ui-label" style="margin-top:12px;">补充说明（选填）</label>' +
        '<textarea class="ui-input ui-textarea" maxlength="500" placeholder="可以描述一下具体问题，方便管理员判断"></textarea>' +
        '<p class="ui-tip ui-tip-sm">提交后管理员会在后台收到这条举报。</p>';

      var sel = body.querySelector('.ui-select');
      var txt = body.querySelector('.ui-textarea');

      var cancel = btn('取消');
      var ok = btn('提交举报', 'ui-btn-primary');
      cancel.addEventListener('click', function () { close(w); });
      ok.addEventListener('click', function () {
        ok.disabled = true;
        ok.textContent = '提交中…';
        onOk && onOk(sel.value, txt.value.trim(), function (success) {
          if (success) {
            close(w);
          } else {
            ok.disabled = false;
            ok.textContent = '提交举报';
          }
        });
      });
      w.querySelector('.ui-foot').append(cancel, ok);
      bindClose(w);
    },

    toast: function (msg, isErr) {
      var t = document.createElement('div');
      t.className = 'ui-toast' + (isErr ? ' is-err' : '');
      t.textContent = msg;
      document.body.appendChild(t);
      requestAnimationFrame(function () { t.classList.add('is-in'); });
      setTimeout(function () {
        t.classList.remove('is-in');
        setTimeout(function () { t.remove(); }, 200);
      }, 2200);
    },

    csrf: csrf
  };

  window.SyrUI = SyrUI;
})();