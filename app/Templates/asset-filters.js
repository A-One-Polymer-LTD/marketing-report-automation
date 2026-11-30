/*
 * Assets and OOH pages: date filters, period chips, wider search and more filters.
 *
 * header.php writes this into the Assets page and the OOH page (whose sign
 * list is the asset register). It adds its fields to the
 * page's own filter form (<form id="filters">), so everything that already
 * reads that form -- the register, the summary strip, the totals, the Excel
 * export -- receives them with no change of its own. The server side is
 * app/Domain/Asset/AssetFilterExtra.php, called from AssetService::filters().
 *
 * Field names it adds (all optional):
 *   date_from, date_to, date_basis, territory, partner, vendor, condition,
 *   contract, cost_min, cost_max, size_min, size_max, no_expiry, no_cost, no_size,
 *   installed, gps, rented, check
 *
 * Every filter is on screen: there is no "More filters" toggle to find.
 */
(function () {
  'use strict';

  var CHIPS = [
    ['this-month', 'This month'], ['last-month', 'Last month'], ['quarter', 'This quarter'],
    ['ytd', 'This year'], ['last-year', 'Last year'], ['all', 'All time']
  ];
  var BASIS = {
    '':        'install date (planned date if not installed yet)',
    install:   'install date',
    planned:   'planned date',
    expiry:    'expiry date',
    renewal:   'renewal date',
    created:   'date added to the register'
  };

  function ymd(d) { return d.toISOString().slice(0, 10); }

  function range(key) {
    var now = new Date(), y = now.getFullYear(), m = now.getMonth(), q;
    switch (key) {
      case 'this-month': return [new Date(Date.UTC(y, m, 1)), new Date(Date.UTC(y, m + 1, 0))];
      case 'last-month': return [new Date(Date.UTC(y, m - 1, 1)), new Date(Date.UTC(y, m, 0))];
      case 'quarter':    q = Math.floor(m / 3) * 3; return [new Date(Date.UTC(y, q, 1)), new Date(Date.UTC(y, q + 3, 0))];
      case 'ytd':        return [new Date(Date.UTC(y, 0, 1)), new Date(Date.UTC(y, 11, 31))];
      case 'last-year':  return [new Date(Date.UTC(y - 1, 0, 1)), new Date(Date.UTC(y - 1, 11, 31))];
      default:           return [null, null];
    }
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
    });
  }

  function init() {
    var form = document.getElementById('filters');
    if (!form || form.getAttribute('data-xf') === '1') return;
    form.setAttribute('data-xf', '1');

    /* ---- the stylesheet, kept with the script ---- */
    var css = document.createElement('style');
    css.textContent =
      '.xf-row{flex:0 0 100%;display:flex;flex-wrap:wrap;align-items:center;gap:8px}' +
      '.xf-more{display:flex;flex:0 0 100%;flex-wrap:wrap;gap:12px;align-items:flex-end;' +
        'padding-top:12px;border-top:1px dashed var(--line)}' +
      '.xf-toggle{border:0;background:none;color:#2563EB;font-weight:700;font-size:.8rem;padding:0}' +
      '.xf-active{display:flex;flex-wrap:wrap;gap:6px}' +
      '.xf-chip{display:inline-flex;align-items:center;gap:6px;background:var(--blue-wash,#E8F0FE);' +
        'color:var(--blue,#2563EB);border-radius:999px;padding:3px 6px 3px 11px;font-size:.76rem;font-weight:600}' +
      '.xf-chip button{border:0;background:none;color:inherit;line-height:1;padding:0 4px;font-size:1rem}' +
      '.xf-warn{flex:0 0 100%;margin:0}' +
      '#xf-chips{flex-wrap:wrap}' +
      '.xf-rng{display:flex;gap:6px;align-items:center}';
    document.head.appendChild(css);

    /* ---- the search box says what it looks in ---- */
    var q = form.querySelector('[name="q"]');
    if (q) {
      q.placeholder = 'Code, name, address, dealer, vendor…';
      q.title = 'Type several words: each one must match something on the asset ' +
        '(code, name, address, owner, contract, type, division, territory, dealer, vendor, status).';
      q.style.width = '270px';
    }

    /* ---- From / To / Date is, before the Apply button ---- */
    var apply = form.querySelector('button.btn-primary') || form.lastElementChild;
    var dates = document.createElement('div');
    dates.style.display = 'contents';
    dates.innerHTML =
      '<div class="fld"><label>Date from</label><input type="date" name="date_from" class="form-control" style="width:150px"></div>' +
      '<div class="fld"><label>Date to</label><input type="date" name="date_to" class="form-control" style="width:150px"></div>' +
      '<div class="fld"><label>Date is</label><select name="date_basis" class="form-select" style="width:215px">' +
        '<option value="">Install date (else planned)</option>' +
        '<option value="install">Install date only</option>' +
        '<option value="planned">Planned date</option>' +
        '<option value="expiry">Expiry date</option>' +
        '<option value="renewal">Renewal date</option>' +
        '<option value="created">Date added to the register</option>' +
      '</select></div>';
    form.insertBefore(dates, apply);

    /* ---- the period chips, the toggle, the active filters, the extra panel ---- */
    var row = document.createElement('div');
    row.className = 'xf-row';
    row.innerHTML =
      '<span class="sub">Period:</span>' +
      '<div class="btn-group btn-group-sm" role="group" id="xf-chips">' +
        CHIPS.map(function (c) {
          return '<button type="button" class="btn btn-outline-secondary" data-period="' + c[0] + '">' + c[1] + '</button>';
        }).join('') +
      '</div>' +
      '<span class="sub" id="xf-note"></span>';
    form.appendChild(row);

    var active = document.createElement('div');
    active.className = 'xf-row xf-active';
    active.id = 'xf-active';
    form.appendChild(active);

    var more = document.createElement('div');
    more.className = 'xf-more';
    more.id = 'xf-more';
    more.innerHTML =
      '<div class="fld"><label>Territory</label><input name="territory" list="xf-territories" class="form-control" placeholder="Any territory" style="width:180px"></div>' +
      '<div class="fld"><label>Dealer / site owner</label><input name="partner" list="xf-partners" class="form-control" placeholder="Any dealer" style="width:190px"></div>' +
      '<div class="fld"><label>Vendor</label><input name="vendor" list="xf-vendors" class="form-control" placeholder="Any vendor" style="width:180px"></div>' +
      '<div class="fld"><label>Condition</label><select name="condition" class="form-select" style="width:130px">' +
        '<option value="">Any</option><option value="GOOD">Good</option><option value="FAIR">Fair</option>' +
        '<option value="POOR">Poor</option><option value="DAMAGED">Damaged</option></select></div>' +
      '<div class="fld"><label>Contract no.</label><input name="contract" class="form-control" placeholder="Any" style="width:140px"></div>' +
      '<div class="fld"><label>Total cost (Tk)</label><div class="xf-rng">' +
        '<input type="number" min="0" step="any" name="cost_min" class="form-control" placeholder="Cost from" style="width:120px">' +
        '<span class="sub">to</span>' +
        '<input type="number" min="0" step="any" name="cost_max" class="form-control" placeholder="Cost to" style="width:120px"></div></div>' +
      '<div class="fld"><label>Size (sq ft)</label><div class="xf-rng">' +
        '<input type="number" min="0" step="any" name="size_min" class="form-control" placeholder="Size from" style="width:105px">' +
        '<span class="sub">to</span>' +
        '<input type="number" min="0" step="any" name="size_max" class="form-control" placeholder="Size to" style="width:105px"></div></div>' +
      '<div class="fld"><label>Installed</label><select name="installed" class="form-select" style="width:150px">' +
        '<option value="">Any</option><option value="yes">Installed</option><option value="no">Not installed yet</option></select></div>' +
      '<div class="fld"><label>Map location</label><select name="gps" class="form-select" style="width:150px">' +
        '<option value="">Any</option><option value="yes">On the map</option><option value="no">No map location</option></select></div>' +
      '<div class="fld"><label>Rent</label><select name="rented" class="form-select" style="width:140px">' +
        '<option value="">Any</option><option value="yes">Rented site</option><option value="no">No rent</option></select></div>' +
      '<div class="fld"><label>Needs attention</label><select name="check" class="form-select" style="width:190px">' +
        '<option value="">Any</option><option value="overdue">Install overdue</option><option value="expired">Expired</option>' +
        '<option value="expiring30">Expiring in 30 days</option><option value="renewal30">Renewal due in 30 days</option></select></div>' +
      '<div class="d-flex flex-column gap-1 sub">' +
        '<label class="form-check-label"><input type="checkbox" name="no_expiry" value="1" class="form-check-input"> No expiry date</label>' +
        '<label class="form-check-label"><input type="checkbox" name="no_cost" value="1" class="form-check-input"> No cost recorded</label>' +
        '<label class="form-check-label"><input type="checkbox" name="no_size" value="1" class="form-check-input"> No size recorded</label>' +
      '</div>' +
      '<datalist id="xf-territories"></datalist><datalist id="xf-partners"></datalist><datalist id="xf-vendors"></datalist>';
    form.appendChild(more);

    function field(name) { return form.querySelector('[name="' + name + '"]'); }
    function val(name) { var f = field(name); return f ? (f.type === 'checkbox' ? (f.checked ? '1' : '') : f.value.trim()) : ''; }
    function submit() {
      if (form.requestSubmit) form.requestSubmit();
      else form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
    }

    /* ---- what is on, drawn as removable chips; chip highlight; the note ---- */
    var LABELS = [
      ['territory', 'Territory'], ['partner', 'Dealer'], ['vendor', 'Vendor'], ['condition', 'Condition'],
      ['contract', 'Contract'], ['cost_min', 'Cost from Tk'], ['cost_max', 'Cost to Tk'],
      ['size_min', 'Size from'], ['size_max', 'Size to'],
      ['installed', 'Installed'], ['gps', 'Map location'], ['rented', 'Rent'], ['check', 'Needs attention'],
      ['no_expiry', 'No expiry date'], ['no_cost', 'No cost recorded'], ['no_size', 'No size recorded']
    ];
    var lastKey = null;

    function mark() {
      var f = val('date_from'), t = val('date_to');
      CHIPS.forEach(function (c) {
        var b = row.querySelector('[data-period="' + c[0] + '"]');
        var r = range(c[0]);
        var on = (r[0] ? ymd(r[0]) : '') === f && (r[1] ? ymd(r[1]) : '') === t;
        b.classList.toggle('active', on);
        b.classList.toggle('btn-secondary', on);
        b.classList.toggle('btn-outline-secondary', !on);
      });

      document.getElementById('xf-note').textContent = (f || t)
        ? 'Dates are read on the ' + (BASIS[val('date_basis')] || BASIS['']) + '.'
        : 'No date limit: the whole register.';

      var key = LABELS.map(function (l) { return val(l[0]); }).join('|');
      if (key === lastKey) return;
      lastKey = key;

      var chips = LABELS.filter(function (l) { return val(l[0]) !== ''; }).map(function (l) {
        var f = field(l[0]);
        var text = f.type === 'checkbox' ? l[1] : l[1] + ': ' + (f.tagName === 'SELECT' ? f.selectedOptions[0].textContent : f.value.trim());
        return '<span class="xf-chip">' + esc(text) + '<button type="button" data-clear="' + l[0] + '" aria-label="Remove">&times;</button></span>';
      });
      active.innerHTML = chips.join('');
      active.style.display = chips.length ? 'flex' : 'none';
      if (chips.length) more.classList.add('open');
    }

    active.addEventListener('click', function (e) {
      var b = e.target.closest('[data-clear]');
      if (!b) return;
      var f = field(b.getAttribute('data-clear'));
      if (f.type === 'checkbox') f.checked = false; else f.value = '';
      mark(); submit();
    });

    row.querySelectorAll('[data-period]').forEach(function (b) {
      b.addEventListener('click', function () {
        var r = range(b.getAttribute('data-period'));
        field('date_from').value = r[0] ? ymd(r[0]) : '';
        field('date_to').value = r[1] ? ymd(r[1]) : '';
        mark(); submit();
      });
    });

    ['date_from', 'date_to', 'date_basis', 'condition', 'no_expiry', 'no_cost', 'no_size',
     'cost_min', 'cost_max', 'size_min', 'size_max', 'territory', 'partner', 'vendor', 'contract',
     'installed', 'gps', 'rented', 'check'
    ].forEach(function (n) {
      var f = field(n);
      if (f) f.addEventListener('change', function () { mark(); submit(); });
    });

    form.addEventListener('submit', function () { setTimeout(mark, 0); });
    var reset = document.getElementById('reset-btn');
    if (reset) reset.addEventListener('click', function () { setTimeout(mark, 0); });
    /* The summary strip and the quick views set fields without an event. */
    setInterval(mark, 1200);
    mark();

    /* ---- the lists behind the type-ahead fields; and a check that the server has the new filters ---- */
    function start(tries) {
      var A = window.SeminarApp;
      if (!A) { if (tries < 40) setTimeout(function () { start(tries + 1); }, 100); return; }

      A.api('meta/form').then(function (r) {
        var m = r.meta || {};
        function fill(id, rows) {
          var seen = {};
          document.getElementById(id).innerHTML = (rows || []).filter(function (x) {
            var k = String(x.name || '').toLowerCase();
            if (!k || seen[k]) return false;
            seen[k] = 1; return true;
          }).map(function (x) { return '<option value="' + esc(x.name) + '">'; }).join('');
        }
        fill('xf-territories', m.territories);
        fill('xf-partners', m.trade_partners);
        fill('xf-vendors', m.vendors);
      }).catch(function () { /* the fields still work as plain text */ });

      /* If a probe for the year 2999 still returns assets, AssetService.php
         has not been given the one-block change yet: say so, once. */
      A.api('assets?per_page=10&date_from=2999-01-01&date_to=2999-12-31').then(function (r) {
        if (Number(r.total) > 0) {
          var w = document.createElement('div');
          w.className = 'alert alert-warning xf-warn';
          w.innerHTML = '<b>One step is missing on the server.</b> The date, territory, vendor, cost and size filters ' +
            'are on the page, but <code>app/Domain/Asset/AssetService.php</code> has not been updated to use them yet, ' +
            'so they will not change the list. Open that file, find <code>filters()</code>, and make the one change ' +
            'in the delivery notes.';
          form.appendChild(w);
        }
      }).catch(function () { /* the probe is a courtesy */ });
    }
    start(0);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
