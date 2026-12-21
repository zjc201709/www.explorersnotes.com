/* 发帖二级标签：跟随主标签联动，只能勾选、不能手写；没有二级标签时整块隐藏 */
(function () {
  var dataEl = document.getElementById('subtag-data');
  if (!dataEl) return;
  var map = {};
  try { map = JSON.parse(dataEl.textContent || '{}') || {}; } catch (e) { map = {}; }

  function childrenOf(pid) {
    var list = map[String(pid)] || map[pid];
    if (Array.isArray(list)) return list;
    if (list && typeof list === 'object') {
      return Object.keys(list).map(function (k) { return list[k]; });
    }
    return [];
  }

  function render(box, pid) {
    var row = box.closest('.js-subtags-row') || box.closest('.c-subwrap') || box;
    var kids = childrenOf(pid);
    box.innerHTML = '';
    if (!kids.length) {
      if (row && row !== box) row.hidden = true;
      else box.hidden = true;
      return;
    }
    kids.forEach(function (t) {
      var id = 'st-' + box.id + '-' + t.id;
      var label = document.createElement('label');
      label.className = 'subtag';
      label.innerHTML = '<input type="checkbox" name="sub_tags[]" value="' + t.id + '" id="' + id + '"><span></span>';
      label.querySelector('span').textContent = t.name;
      box.appendChild(label);
    });
    if (row && row !== box) { row.hidden = false; }
    box.hidden = false;
    // 最多 5 个
    box.onchange = function () {
      var checked = box.querySelectorAll('input:checked');
      if (checked.length > 5) {
        checked[checked.length - 1].checked = false;
      }
    };
  }

  // 发帖整页：主标签下拉
  document.querySelectorAll('.js-subtags').forEach(function (box) {
    var form = box.closest('form') || document;
    var sel = form.querySelector('.js-primary-tag') || form.querySelector('select[name="primary_tag"]');
    if (!sel) { return; }
    render(box, sel.value);
    sel.addEventListener('change', function () { render(box, sel.value); });
  });

  // 发帖浮层：标签弹层里的单选 radio
  var cBox = document.getElementById('c-subtags');
  if (cBox) {
    document.querySelectorAll('input[name="composer_board"]').forEach(function (r) {
      r.addEventListener('change', function () { render(cBox, r.value); });
    });
  }
})();