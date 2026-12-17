/**
 * 后台通用 UI（layui 版）
 * - 统一暴露 SyrAdmin：提示 / 确认 / 加载 / 表格
 * - 服务端 flash 消息自动转成 layui 的轻提示
 * - layer 弹层默认样式（标题栏、关闭按钮）与后台一致
 */
(function () {
  'use strict';

  var readyCbs = [];
  var isReady = false;

  function onReady(cb) {
    if (isReady) { cb(window.SyrAdmin); return; }
    readyCbs.push(cb);
  }

  layui.use(['layer', 'form', 'table', 'dropdown', 'element'], function () {
    var layer = layui.layer;

    layer.config({ anim: 2, shadeClose: false, maxWidth: 900 });

    var UI = {
      layer: layer,
      form: layui.form,
      table: layui.table,
      dropdown: layui.dropdown,
      element: layui.element,

      /** 轻提示 */
      toast: function (msg, icon) {
        return layer.msg(msg || '', { icon: icon === undefined ? 1 : icon, time: 1800, offset: 't' });
      },
      ok: function (msg) { return UI.toast(msg || '操作成功', 1); },
      err: function (msg) { return layer.msg(msg || '操作失败', { icon: 2, time: 2600, offset: 't' }); },
      info: function (msg) { return layer.msg(msg || '', { icon: 0, time: 2200, offset: 't' }); },

      /** 加载遮罩 */
      loading: function (msg) {
        return layer.load(1, { shade: [0.15, '#000'], content: '', success: function (el) {
          el[0].insertAdjacentHTML('afterbegin', '<span class="syr-loading-text">' + (msg || '处理中…') + '</span>');
        } });
      },
      closeLoading: function (idx) { if (idx !== undefined) layer.close(idx); },

      /** 二次确认：确认返回 true */
      confirm: function (msg, cb, title) {
        layer.confirm(msg || '确定执行该操作？', {
          title: title || '请确认',
          icon: 3,
          btn: ['确定', '取消'],
          btnAlign: 'r'
        }, function (i) { layer.close(i); cb && cb(); });
      },

      /** 打开一个表单弹层，返回 index */
      open: function (opt) { return layer.open(opt); },

      /**
       * 通用表单提交（AJAX）
       * url, data(FormData 或对象), onOk(res)
       */
      post: function (url, data, onOk, onFail) {
        var csrf = '';
        var m = document.querySelector('meta[name="csrf-token"]');
        if (m) csrf = m.getAttribute('content');
        var body;
        if (data instanceof FormData) { body = data; body.append('_ajax', '1'); }
        else {
          body = new FormData();
          body.append('_ajax', '1');
          Object.keys(data || {}).forEach(function (k) { body.append(k, data[k]); });
        }
        var idx = UI.loading('提交中…');
        return fetch(url, {
          method: 'POST', body: body, credentials: 'same-origin',
          headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (r) {
          return r.text().then(function (t) {
            layer.close(idx);
            var res = null;
            try { res = JSON.parse(t); } catch (e) { res = null; }
            if (!res) {
              var msg = '服务器返回异常（HTTP ' + r.status + '）';
              onFail ? onFail({ code: -1, msg: msg }) : UI.err(msg);
              return;
            }
            if (res.code === 0) { onOk ? onOk(res) : UI.ok(res.msg || '已保存'); }
            else if (res.code === 419 || res.code === 401) {
              layer.msg('登录状态已过期，正在刷新…', { icon: 2, time: 1500, offset: 't' });
              setTimeout(function () { location.reload(); }, 1200);
            } else {
              onFail ? onFail(res) : UI.err(res.msg || '操作失败');
            }
          });
        }).catch(function () {
          layer.close(idx);
          var msg = '网络错误，请稍后重试';
          onFail ? onFail({ code: -1, msg: msg }) : UI.err(msg);
        });
      }
    };

    window.SyrAdmin = UI;
    isReady = true;
    readyCbs.forEach(function (cb) { try { cb(UI); } catch (e) {} });
    readyCbs = [];
    document.dispatchEvent(new CustomEvent('syr:ready', { detail: UI }));

    /* 服务端 flash → 轻提示 */
    var flashes = document.querySelectorAll('.flash');
    Array.prototype.forEach.call(flashes, function (el) {
      var text = (el.textContent || '').trim();
      if (!text) { el.parentNode && el.parentNode.removeChild(el); return; }
      var bad = el.classList.contains('is-error');
      layer.msg(text, { icon: bad ? 2 : 1, time: bad ? 3200 : 2000, offset: 't' });
      el.parentNode && el.parentNode.removeChild(el);
    });
  });

  window.syrOnReady = onReady;
})();