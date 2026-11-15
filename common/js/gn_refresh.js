// Obnovuje jednotlivé bloky a online data; místní období i výběr poboček Top reportu zůstávají v jejich vlastním bloku.
(function () {
  'use strict';

  function currentModule(block) {
    var pp = block && block.closest ? block.closest('.pp[data-module]') : null;
    if (pp instanceof HTMLElement) {
      return String(pp.getAttribute('data-module') || 'provoz');
    }
    return String(window.CB_ACTIVE_MAIN_MODULE || new URL(window.location.href).searchParams.get('m') || 'provoz');
  }

  function currentPage(block) {
    var pp = block && block.closest ? block.closest('.pp[data-page]') : null;
    if (pp instanceof HTMLElement) {
      return String(pp.getAttribute('data-page') || 'prehled');
    }
    return String(new URL(window.location.href).searchParams.get('page') || 'prehled');
  }

  function refreshBlock(block, changeSource) {
    if (!(block instanceof HTMLElement)) {
      return Promise.resolve();
    }

    var blockName = String(block.getAttribute('data-pp-block') || '').trim();
    if (blockName === '') {
      return Promise.resolve();
    }
    // Filtr poboček neposíláme souběžně, aby starší odpověď nepřepsala novější výběr.
    if (blockName === 'top_report' && block.classList.contains('is-loading')) return Promise.resolve();

    block.classList.add('is-loading');

    var body = new URLSearchParams();
    body.set('module', currentModule(block));
    body.set('page', currentPage(block));
    body.set('block', blockName);
    body.set('source', String(changeSource || ''));
    // Každá obnova Top reportu nese jeho současný filtr, včetně obnovy po změně období.
    if (blockName === 'top_report') {
      var topForm = block.querySelector('[data-top-branches]');
      if (topForm) new FormData(topForm).forEach(function (value, key) { body.append(key, String(value)); });
      var topPanel = topForm && topForm.querySelector('details');
      if (topPanel && topPanel.open) body.set('top_panel_open', '1');
      if (topForm) topForm.querySelectorAll('input,select').forEach(function (field) { field.disabled = true; });
    }
    // Změna období zachová vyplněné místní filtry a řazení Objednávek.
    if (blockName === 'objednavky_prehled') {
      var form = block.querySelector('#provoz_objednavky_form');
      if (form) new FormData(form).forEach(function (value, key) {
        if (/^obj_(f\[|sort$|dir$|per$|p$)/.test(key)) body.append(key, String(value));
      });
    }
    if (block.getAttribute('data-google-compare') === '1') {
      body.set('zr_google_compare', '1');
    }

    return fetch(window.CB_ENDPOINT || 'index.php', {
      method: 'POST',
      headers: {
        'X-Comeback-Gn-Block': '1',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
      },
      body: body.toString(),
      credentials: 'same-origin'
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error(window.CB_CHYBY.responseMessage(response, {}, 'Aktualizace části stránky se nepodařila.'));
        }
        return response.text();
      })
      .then(function (html) {
        var wrap = document.createElement('div');
        wrap.innerHTML = String(html || '').trim();
        var nextBlock = wrap.firstElementChild;
        if (!(nextBlock instanceof HTMLElement)) {
          throw new Error('Prázdná odpověď bloku.');
        }
        block.replaceWith(nextBlock);
        document.dispatchEvent(new CustomEvent('cb:gn-block-refreshed', {
          detail: { block: nextBlock }
        }));
      })
      .catch(function (err) {
        block.classList.remove('is-loading');
        if (blockName === 'top_report') {
          var topForm = block.querySelector('[data-top-branches]');
          if (topForm) topForm.querySelectorAll('input,select').forEach(function (field) { field.disabled = false; });
          window.alert('Výběr poboček se nepodařilo načíst. Zkus to znovu.');
        }
        if (changeSource === 'obdobi_stranky') {
          window.alert('Období je uložené, ale data se nepodařilo obnovit. Obnovte stránku.');
        }
        if (window.console && window.console.warn) {
          window.console.warn(err);
        }
      });
  }

  function refreshGnBlocks(changeSource) {
    var blocks = Array.prototype.slice.call(document.querySelectorAll('[data-gn="1"][data-pp-block]'));
    if (blocks.length === 0) {
      return Promise.resolve();
    }
    return Promise.all(blocks.map(function (block) {
      return refreshBlock(block, changeSource);
    }));
  }

  function refreshNamedBlock(blockName, changeSource) {
    var selector = '[data-gn="1"][data-pp-block="' + String(blockName || '') + '"]';
    return refreshBlock(document.querySelector(selector), changeSource);
  }

  window.CB_GN_REFRESH = {
    refresh: refreshGnBlocks,
    refreshBlock: refreshNamedBlock
  };

  document.addEventListener('cb:period-changed', function (event) {
    var root = event.detail && event.detail.root;
    var block = root && root.closest('[data-pp-block]');
    // Panel v titulku ovlada jen pojmenovany blok ve stejne pracovni plose.
    var target = root && root.closest('[data-period-block-target]');
    var page = root && root.closest('.pp');
    if (!block && target && page) {
      block = page.querySelector('[data-pp-block="' + target.getAttribute('data-period-block-target') + '"]');
    }
    if (block && block.isConnected) event.detail.refreshPromise = refreshBlock(block, 'obdobi_stranky');
  });

  var periodicBlocks = {
    // Reporty kontrolujeme po 30 sekundách pouze v nočním okně jejich zadávání.
    denni_report_prehled: { interval: 30 * 1000, lastRefresh: Date.now(), running: false },
    uzivatele_online: { interval: 30 * 1000, lastRefresh: Date.now(), running: false },
    objednavky_online: { interval: 10 * 60 * 1000, lastRefresh: Date.now(), running: false }
  };

  // Časové okno patří provozu v Praze, nezávisí na časovém pásmu počítače uživatele.
  var reportRefreshClock = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Europe/Prague', hourCycle: 'h23', hour: '2-digit', minute: '2-digit'
  });

  // Automatická obnova reportů běží od 23:00 včetně celé minuty 03:45; ruční obnova používá vlastní vstup.
  function refreshPeriodicBlock(blockName, force) {
    var state = periodicBlocks[blockName];
    var block = document.querySelector('[data-gn="1"][data-pp-block="' + blockName + '"]');
    var now = Date.now();
    if (!state || !(block instanceof HTMLElement) || state.running) {
      return;
    }
    if (blockName === 'denni_report_prehled') {
      var pragueTime = reportRefreshClock.format(now);
      if (pragueTime > '03:45' && pragueTime < '23:00') return;
    }
    if (!force && (now - state.lastRefresh) < state.interval) {
      return;
    }

    state.running = true;
    state.lastRefresh = now;
    refreshBlock(block, 'auto_' + blockName).finally(function () {
      state.running = false;
    });
  }

  window.setInterval(function () {
    if (document.visibilityState !== 'hidden') {
      Object.keys(periodicBlocks).forEach(function (blockName) {
        refreshPeriodicBlock(blockName, false);
      });
    }
  }, 5000);

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
      Object.keys(periodicBlocks).forEach(function (blockName) {
        refreshPeriodicBlock(blockName, false);
      });
    }
  });
}());
