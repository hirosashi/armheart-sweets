// メニュー以外を押したら「マスタ・設定」を閉じる
document.addEventListener('click', function (e) {
  document.querySelectorAll('details.mainmenu-drop[open]').forEach(function (d) {
    if (!d.contains(e.target)) { d.removeAttribute('open'); }
  });
});

// 検索つきプルダウン（<select class="select-search"> を、文字で絞り込める入力欄に置き換える）
(function () {
  function normalize(s) {
    return (s || '').toString().toLowerCase()
      .replace(/[\u30a1-\u30f6]/g, function (c) { return String.fromCharCode(c.charCodeAt(0) - 0x60); }) // カナ→かな
      .replace(/[\uff01-\uff5e]/g, function (c) { return String.fromCharCode(c.charCodeAt(0) - 0xfee0); }) // 全角英数→半角
      .replace(/\s+/g, '');
  }

  function enhance(select) {
    var options = Array.prototype.slice.call(select.options);
    var placeholderOpt = options.length && options[0].value === '' ? options[0] : null;
    var items = options.filter(function (o) { return o.value !== ''; });

    var wrap = document.createElement('div');
    wrap.className = 'ss-wrap';
    if (select.classList.contains('w-400')) { wrap.classList.add('w-400'); }
    if (select.classList.contains('w-300')) { wrap.classList.add('w-300'); }

    var input = document.createElement('input');
    input.type = 'text';
    input.className = 'ss-input';
    input.autocomplete = 'off';
    input.placeholder = (placeholderOpt ? placeholderOpt.text.replace(/^-+\s*|\s*-+$/g, '') : '選ぶ') + '（文字で絞り込み）';
    input.setAttribute('aria-label', input.placeholder);

    var clear = document.createElement('button');
    clear.type = 'button';
    clear.className = 'ss-clear';
    clear.title = '選択を解除';
    clear.textContent = '×';

    var list = document.createElement('ul');
    list.className = 'ss-list';
    list.hidden = true;

    select.hidden = true;
    select.tabIndex = -1;
    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(input);
    wrap.appendChild(clear);
    wrap.appendChild(list);
    wrap.appendChild(select);

    var active = -1;
    var shown = [];

    function syncFromSelect() {
      var o = select.options[select.selectedIndex];
      input.value = (o && o.value !== '') ? o.text : '';
      wrap.classList.toggle('ss-selected', !!(o && o.value !== ''));
    }

    function choose(o) {
      select.value = o.value;
      select.dispatchEvent(new Event('change', { bubbles: true }));
      syncFromSelect();
      close();
    }

    function close() { list.hidden = true; active = -1; }

    function render(keyword) {
      var kw = normalize(keyword);
      shown = items.filter(function (o) { return kw === '' || normalize(o.text).indexOf(kw) !== -1; });
      list.innerHTML = '';
      if (shown.length === 0) {
        var li = document.createElement('li');
        li.className = 'ss-empty';
        li.textContent = '該当がありません';
        list.appendChild(li);
      }
      shown.slice(0, 200).forEach(function (o, i) {
        var li = document.createElement('li');
        li.textContent = o.text;
        li.dataset.index = i;
        if (o.value === select.value) { li.classList.add('ss-current'); }
        li.addEventListener('mousedown', function (e) { e.preventDefault(); choose(o); });
        list.appendChild(li);
      });
      if (shown.length > 200) {
        var more = document.createElement('li');
        more.className = 'ss-empty';
        more.textContent = 'ほか ' + (shown.length - 200) + ' 件（さらに文字を入れて絞り込んでください）';
        list.appendChild(more);
      }
      active = -1;
      list.hidden = false;
    }

    function highlight(n) {
      var lis = list.querySelectorAll('li:not(.ss-empty)');
      if (!lis.length) { return; }
      active = (n + lis.length) % lis.length;
      lis.forEach(function (li, i) { li.classList.toggle('ss-active', i === active); });
      lis[active].scrollIntoView({ block: 'nearest' });
    }

    input.addEventListener('focus', function () { input.select(); render(''); });
    input.addEventListener('input', function () { render(input.value); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); if (list.hidden) { render(input.value); } highlight(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); highlight(active - 1); }
      else if (e.key === 'Enter') {
        if (!list.hidden) {
          e.preventDefault();
          if (active >= 0 && shown[active]) { choose(shown[active]); }
          else if (shown.length === 1) { choose(shown[0]); }
        }
      }
      else if (e.key === 'Escape') { close(); syncFromSelect(); }
    });
    input.addEventListener('blur', function () {
      setTimeout(function () {
        close();
        // 入力途中で離れたら、選択中の値に表示を戻す
        syncFromSelect();
      }, 150);
    });
    clear.addEventListener('click', function () {
      select.value = '';
      select.dispatchEvent(new Event('change', { bubbles: true }));
      syncFromSelect();
      input.focus();
    });

    // required の select は、値が空のまま送信できないようにする
    if (select.required) {
      select.form && select.form.addEventListener('submit', function (e) {
        if (select.value === '') {
          e.preventDefault();
          input.focus();
          input.classList.add('ss-error');
          setTimeout(function () { input.classList.remove('ss-error'); }, 1500);
        }
      });
    }

    syncFromSelect();
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('select.select-search').forEach(enhance);
  });
})();

// 原材料発注一覧：「＋分けて発注」で発注の行を1つ足す
(function () {
  var seq = 0;
  document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('.js-split') : null;
    if (!btn) { return; }
    var key = btn.getAttribute('data-key');
    var rows = Array.prototype.filter.call(document.querySelectorAll('tr[data-key]'), function (r) { return r.getAttribute('data-key') === key; });
    if (!rows.length) { return; }
    var main = rows[0], last = rows[rows.length - 1];
    var cells = Array.prototype.slice.call(main.cells);
    var lead = -1;
    cells.forEach(function (td, i) {
      var inp = td.querySelector('input[name$="[qty]"]');
      if (lead < 0 && inp && /^(new_)?order\[/.test(inp.name)) { lead = i; }
    });
    if (lead < 0) { return; }
    seq++;
    var base = 'new_order[' + key + '][s' + seq + ']';
    var tr = document.createElement('tr');
    tr.className = 'row-split';
    tr.setAttribute('data-key', key);
    var html = '';
    for (var i = 0; i < lead; i++) { html += i === lead - 1 && lead > 1 ? '<td class="small">（分けて発注）</td>' : '<td></td>'; }
    html += '<td class="in num"><input type="number" step="any" min="0" name="' + base + '[qty]" class="w-qty"></td>';
    html += '<td class="auto"></td>';
    html += '<td class="in"><input type="date" name="' + base + '[order_date]"></td>';
    html += '<td class="in"><input type="date" name="' + base + '[desired_date]"></td>';
    html += '<td class="in text-center"><label><input type="checkbox" name="' + base + '[done]" value="1"> 済</label></td>';
    for (var j = lead + 5; j < cells.length; j++) { html += '<td></td>'; }
    tr.innerHTML = html;
    last.parentNode.insertBefore(tr, last.nextSibling);
    tr.querySelector('input').focus();
  });
})();

// 原材料発注一覧：表自体をドラッグして横スライドできるようにする
(function () {
  var INTERACTIVE = 'input, select, textarea, button, a, label';

  function updateHints(wrap) {
    wrap.classList.toggle('is-scrollable', wrap.scrollWidth > wrap.clientWidth + 1);
  }

  function bindDragScroll(wrap) {
    var down = false;
    var dragging = false;
    var startX = 0;
    var startScroll = 0;

    wrap.addEventListener('mousedown', function (e) {
      if (e.button !== 0) { return; }
      if (e.target.closest && e.target.closest(INTERACTIVE)) { return; }
      if (wrap.scrollWidth <= wrap.clientWidth + 1) { return; }
      down = true;
      dragging = false;
      startX = e.clientX;
      startScroll = wrap.scrollLeft;
    });

    window.addEventListener('mousemove', function (e) {
      if (!down) { return; }
      var dx = e.clientX - startX;
      if (!dragging && Math.abs(dx) > 4) {
        dragging = true;
        wrap.classList.add('is-dragging');
      }
      if (dragging) {
        e.preventDefault();
        wrap.scrollLeft = startScroll - dx;
        updateHints(wrap);
      }
    });

    function endDrag() {
      if (!down) { return; }
      down = false;
      if (dragging) {
        dragging = false;
        wrap.classList.remove('is-dragging');
      }
    }

    window.addEventListener('mouseup', endDrag);
    window.addEventListener('blur', endDrag);
    wrap.addEventListener('scroll', function () { updateHints(wrap); }, { passive: true });
    updateHints(wrap);
  }

  document.addEventListener('DOMContentLoaded', function () {
    var wraps = document.querySelectorAll('.sheet-wrap');
    if (wraps.length) {
      wraps.forEach(bindDragScroll);
      window.addEventListener('resize', function () {
        wraps.forEach(updateHints);
      });
    }

    // 発注の管理：アコーディオン一括開閉＆見出し内ボタンの誤開閉防止
    document.querySelectorAll('.order-group-actions').forEach(function (el) {
      el.addEventListener('click', function (e) { e.stopPropagation(); });
    });
    var openAll = document.querySelector('.js-acc-open');
    var closeAll = document.querySelector('.js-acc-close');
    if (openAll) {
      openAll.addEventListener('click', function () {
        document.querySelectorAll('details.order-group').forEach(function (d) { d.open = true; });
      });
    }
    if (closeAll) {
      closeAll.addEventListener('click', function () {
        document.querySelectorAll('details.order-group').forEach(function (d) { d.open = false; });
      });
    }

    // 原材料発注一覧：未登録の商品名で新規作成するときのみ確認ダイアログ
    document.querySelectorAll('.js-sheet-create-form').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        var input = form.querySelector('input[name="product_name"]');
        var list = document.getElementById('sheet-product-list');
        if (!input || !list) { return; }
        var name = input.value.trim();
        if (!name) { return; }
        var exists = false;
        list.querySelectorAll('option').forEach(function (opt) {
          if ((opt.value || '').trim() === name) { exists = true; }
        });
        if (!exists && !window.confirm('「' + name + '」は未登録の商品です。新しい商品として登録して原材料発注一覧を作りますか？')) {
          e.preventDefault();
        }
      });
    });

    // 受注一覧：左テーブルと右カレンダーの行高同期・今週位置スクロール・受注日の即時保存＆マーク反映
    var board = document.querySelector('.order-board');
    if (board) {
      var syncHeights = function () {
        var leftHead = board.querySelector('.order-board-left thead');
        var calHead = board.querySelector('.order-board-cal thead');
        if (leftHead && calHead) {
          leftHead.style.height = '';
          var h = calHead.getBoundingClientRect().height;
          if (h > 0) { leftHead.style.height = h + 'px'; }
        }
        var lRows = board.querySelectorAll('.order-board-left tbody tr');
        var rRows = board.querySelectorAll('.order-board-cal tbody tr');
        for (var i = 0; i < lRows.length && i < rRows.length; i++) {
          lRows[i].style.height = '';
          rRows[i].style.height = '';
          var rh = Math.max(lRows[i].getBoundingClientRect().height, rRows[i].getBoundingClientRect().height);
          if (rh > 0) {
            lRows[i].style.height = rh + 'px';
            rRows[i].style.height = rh + 'px';
          }
        }
      };
      syncHeights();
      window.addEventListener('resize', syncHeights);

      var calWrap = board.querySelector('.order-board-cal');
      var curTh = calWrap ? calWrap.querySelector('th.is-current') : null;
      if (calWrap && curTh) {
        calWrap.scrollLeft = Math.max(0, curTh.offsetLeft - 60);
      }

      var updateUrl = board.getAttribute('data-order-date-url') || '';
      var csrfToken = board.getAttribute('data-csrf') || '';
      var formatShort = function (ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd || '');
        return m ? (parseInt(m[2], 10) + '/' + parseInt(m[3], 10)) : '';
      };

      board.querySelectorAll('input.js-order-date').forEach(function (input) {
        input.dataset.savedValue = input.value.trim();
        input.addEventListener('change', function () {
          // 年だけ消す等の部分入力途中は badInput になるため、保存済みの受注日を消さないよう送信しない
          if (input.validity && input.validity.badInput) {
            return;
          }
          var sid = input.getAttribute('data-sheet-id');
          var val = input.value.trim();
          if (val === (input.dataset.savedValue || '')) {
            return;
          }
          var body = new URLSearchParams();
          body.append('_token', csrfToken);
          body.append('id', sid);
          body.append('order_date', val);

          input.classList.add('is-saving');
          input.classList.remove('is-saved');

          fetch(updateUrl, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
              'X-Requested-With': 'XMLHttpRequest',
              'Accept': 'application/json'
            },
            body: body.toString(),
            credentials: 'same-origin'
          }).then(function (res) {
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
          }).then(function (data) {
            input.classList.remove('is-saving');
            if (!data || !data.ok) {
              window.alert((data && data.error) || '受注日の保存に失敗しました。');
              return;
            }
            input.dataset.savedValue = val;
            input.classList.add('is-saved');
            var calRow = board.querySelector('.order-board-cal tbody tr[data-sheet-id="' + sid + '"]');
            if (!calRow) { return; }
            var matchedCell = null;
            calRow.querySelectorAll('td.cal-cell').forEach(function (td) {
              td.classList.remove('has-mark');
              td.innerHTML = '';
              var s = td.getAttribute('data-week-start');
              var e = td.getAttribute('data-week-end');
              if (val && s && e && val >= s && val <= e) {
                td.classList.add('has-mark');
                var span = document.createElement('span');
                span.className = 'cal-mark';
                span.textContent = formatShort(val);
                span.title = '受注日：' + val.replace(/-/g, '/');
                td.appendChild(span);
                matchedCell = td;
              }
            });
            if (val && !matchedCell) {
              // カレンダー表示範囲外の日付が入力された場合は再読み込みして範囲を広げる
              window.location.reload();
              return;
            }
            if (matchedCell && calWrap) {
              var left = matchedCell.offsetLeft - Math.floor(calWrap.clientWidth / 2) + Math.floor(matchedCell.offsetWidth / 2);
              calWrap.scrollTo({ left: Math.max(0, left), behavior: 'smooth' });
            }
            syncHeights();
          }).catch(function () {
            input.classList.remove('is-saving');
            window.alert('受注日の保存に失敗しました。画面を再読み込みしてお試しください。');
          });
        });
      });
    }
  });
})();
