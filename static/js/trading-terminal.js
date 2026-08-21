(function () {
  'use strict';

  var cache = null;
  var activeTab = 'Positions';

  function esc(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }

  function money(value) {
    var n = Number(value);
    return Number.isFinite(n) ? n.toLocaleString(undefined, { maximumFractionDigits: 2 }) : '—';
  }

  function render() {
    if (location.pathname.indexOf('/dashboard/trades') !== 0) return;
    var empty = document.querySelector('.bn-bottom-empty');
    var tabs = document.querySelectorAll('.bn-bottom-tab');
    if (!empty || !tabs.length || !cache) return;

    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        activeTab = (tab.textContent || '').replace(/\(\d+\)/, '').trim();
        setTimeout(render, 0);
      }, { once: true });
    });

    var rows = [];
    if (activeTab === 'Positions') {
      rows = cache.positions.map(function (p) {
        var closed = p.status !== 'Open';
        var action = closed ? '<span>' + esc(p.status) + ' · Realized P&L ' +
          esc(p.realized_pnl_minor || 0) + '</span>' :
          '<button data-close-position="' + esc(p.id) + '" class="bn-terminal-action">Close</button>';
        return '<div class="bn-terminal-row"><b>' + esc(p.symbol) + '</b><span>' +
          esc(p.side) + ' · Qty ' + esc(p.quantity_minor) + '</span><span>' +
          (closed ? 'Close $' + money(p.current_price_usd) + ' · Realized ' +
            money(p.realized_pnl_minor) : 'Entry $' + money(p.entry_price_usd) +
            ' · P&L $' + money(p.unrealized_pnl_usd)) + '</span>' +
          action + '</div>';
      });
    } else if (activeTab === 'Open Orders') {
      rows = cache.orders.filter(function (o) { return o.status === 'Open'; }).map(function (o) {
        return '<div class="bn-terminal-row"><b>' + esc(o.side) + ' ' + esc(o.asset) + '</b><span>' +
          esc(o.order_type) + ' · Qty ' + esc(o.quantity_minor) + '</span><span>$' +
          money(o.limit_price_usd) + '</span><button data-cancel-order="' + esc(o.id) +
          '" class="bn-terminal-action">Cancel</button></div>';
      });
    } else if (activeTab === 'Order History') {
      rows = cache.orders.map(function (o) {
        return '<div class="bn-terminal-row"><b>' + esc(o.side) + ' ' + esc(o.asset) +
          '</b><span>' + esc(o.status) + ' · ' + esc(o.order_type) + '</span><span>' +
          esc(o.created_at) + '</span></div>';
      });
    } else if (activeTab === 'Trade History') {
      rows = cache.trades.map(function (t) {
        var result = t.execution_result || 'market';
        var bps = Number(t.pnl_bps || 0);
        return '<div class="bn-terminal-row"><b>' + esc(t.from_asset) + ' → ' +
          esc(t.to_asset) + '</b><span>' + esc(result) + ' ' + (bps > 0 ? '+' : '') +
          bps + ' bps · ' + esc(t.trade_kind || 'open') + '</span><span>' +
          esc(t.created_at) + '</span></div>';
      });
    } else if (activeTab === 'Transaction History') {
      rows = cache.transactions.map(function (t) {
        return '<div class="bn-terminal-row"><b>' + esc(t.type) + ' ' + esc(t.asset) +
          '</b><span>' + esc(t.amount_minor) + '</span><span>' + esc(t.status) +
          ' · ' + esc(t.created_at) + '</span></div>';
      });
    } else if (activeTab === 'Assets') {
      rows = Object.keys(cache.assets).filter(function (key) {
        return key !== 'fiat_currency' && Number(cache.assets[key]) !== 0;
      }).map(function (key) {
        return '<div class="bn-terminal-row"><b>' + esc(key) + '</b><span>' +
          esc(cache.assets[key]) + '</span><span>Available</span></div>';
      });
    }

    empty.className = 'bn-terminal-list';
    empty.innerHTML = rows.length ? rows.join('') :
      '<div class="bn-terminal-none">No ' + esc(activeTab.toLowerCase()) + ' to display</div>';

    empty.querySelectorAll('[data-close-position]').forEach(function (button) {
      button.onclick = function () {
        fetch('/api/client/positions/' + encodeURIComponent(button.dataset.closePosition) + '/close',
          { method: 'POST' })
          .then(function () { return load(); });
      };
    });
    empty.querySelectorAll('[data-cancel-order]').forEach(function (button) {
      button.onclick = function () {
        fetch('/api/client/orders/' + encodeURIComponent(button.dataset.cancelOrder) + '/cancel',
          { method: 'POST' }).then(function () { return load(); });
      };
    });
  }

  function load() {
    if (location.pathname.indexOf('/dashboard/trades') !== 0) return Promise.resolve();
    return fetch('/api/client/trading-terminal').then(function (response) {
      if (!response.ok) throw new Error('terminal unavailable');
      return response.json();
    }).then(function (data) {
      cache = data;
      render();
    }).catch(function () {});
  }

  var style = document.createElement('style');
  style.textContent = '.bn-terminal-list{padding:12px;max-height:240px;overflow:auto}.bn-terminal-row{display:grid;grid-template-columns:1.1fr 1.4fr 1.4fr auto;gap:12px;align-items:center;padding:10px 4px;border-bottom:1px solid rgba(132,142,156,.15);font-size:12px;color:#B7BDC8}.bn-terminal-row b{color:#EAECEF}.bn-terminal-action{border:1px solid #3A3F4B;background:#181A20;color:#F0B90B;border-radius:4px;padding:4px 8px;cursor:pointer}.bn-terminal-none{padding:26px;text-align:center;color:#848E9C}';
  document.head.appendChild(style);
  setInterval(function () { if (location.pathname.indexOf('/dashboard/trades') === 0) load(); }, 10000);
  new MutationObserver(render).observe(document.documentElement, { childList: true, subtree: true });
  load();
})();