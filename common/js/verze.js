/* Účel: Zobrazí novinky nad responzivní PP a obslouží řádkovou editaci i viditelnost ve společném přehledu a správě. */
(function () {
  'use strict';
  var dialog = document.getElementById('cb-verze-dialog');
  if (!(dialog instanceof HTMLDialogElement)) return;
  var opener = null;
  var content = dialog.querySelector('[data-verze-content]');
  var more = dialog.querySelector('[data-verze-more]');
  var page = 0;
  var generation = 0;
  var workspace = null;
  var workspaceScroll = null;
  var layoutFrame = 0;
  var sizeObserver = new ResizeObserver(scheduleLayout);

  // Všechny akce míří do stejného vstupu; POST nese společný bezpečnostní token.
  function request(action, fields) {
    var url = new URL(dialog.getAttribute('data-verze-url'), window.location.href);
    url.searchParams.set('cb_verze', action);
    var options = {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}};
    if (fields instanceof FormData) {
      options.method = 'POST';
      options.body = fields;
      options.headers['X-Comeback-Crf'] = dialog.getAttribute('data-verze-crf');
    } else url.searchParams.set('id', fields);
    return fetch(url.toString(), options).then(function (response) {
      return response.json().then(function (data) {
        if (!response.ok || !data.ok) throw new Error(data.err || 'Požadavek se nepodařilo dokončit.');
        return data;
      });
    });
  }

  // Stav chyby patří přímo k novince a při selhání nesmí zahodit rozepsaný text.
  function rowError(row, message) {
    var error = row.querySelector('[data-verze-error]');
    if (!error) {
      error = document.createElement('p');
      error.className = 'cb_verze_chyba';
      error.setAttribute('data-verze-error', '');
      error.setAttribute('role', 'status');
      row.appendChild(error);
    }
    error.textContent = message;
  }

  // Blokace celého řádku brání dvojkliku i přepnutí viditelnosti během ukládání editace.
  function rowBusy(row, busy) {
    row.dataset.verzeBusy = busy ? '1' : '0';
    row.querySelectorAll('button, input, select, textarea').forEach(function (element) { element.disabled = busy; });
  }

  // Po zavření editoru vrátíme fokus na tužku téže novinky.
  function cancelEditor(row) {
    var form = row.querySelector('[data-verze-form]');
    if (form) form.remove();
    row.querySelector('[data-verze-edit]').focus({preventScroll: true});
  }

  // Viditelnost se mění až po potvrzení serverem; neúspěch ponechá původní ikonu.
  function toggleRow(row) {
    var fields = new FormData();
    fields.set('id', row.dataset.verzeId);
    fields.set('revize', row.dataset.verzeRevize);
    fields.set('zobrazit', row.dataset.verzeZobrazit === '1' ? '0' : '1');
    rowBusy(row, true);
    rowError(row, '');
    request('viditelnost', fields).then(function (data) {
      if (!row.isConnected) return;
      row.dataset.verzeZobrazit = String(data.zobrazit);
      row.dataset.verzeRevize = data.revize;
      row.classList.toggle('cb_verze_skryta', data.zobrazit === 0);
      var button = row.querySelector('[data-verze-toggle]');
      var label = data.zobrazit === 1 ? 'Zveřejněno – skrýt novinku' : 'Skryto – zveřejnit novinku';
      button.setAttribute('aria-label', label);
      button.setAttribute('title', label);
      rowError(row, data.zobrazit === 1 ? 'Zveřejněno.' : 'Skryto uživatelům.');
    }).catch(function (error) {
      if (row.isConnected) rowError(row, error.message || 'Stav se nepodařilo ověřit. Obnovte přehled.');
    }).finally(function () { rowBusy(row, false); });
  }

  // Editor se načte až na vyžádání; detail znovu ověřuje právo a aktuální hodnoty na serveru.
  function editRow(row) {
    if (row.querySelector('[data-verze-form]')) { row.querySelector('textarea').focus(); return; }
    if (document.querySelector('[data-verze-form], [data-verze-opening]')) { rowError(row, 'Nejprve dokončete otevřenou úpravu jiné novinky.'); return; }
    row.setAttribute('data-verze-opening', '');
    rowBusy(row, true);
    rowError(row, '');
    request('detail', row.dataset.verzeId).then(function (data) {
      if (!row.isConnected) return;
      row.insertAdjacentHTML('beforeend', data.html);
      row.querySelector('textarea').focus();
    }).catch(function (error) {
      if (row.isConnected) rowError(row, error.message || 'Editor se nepodařilo načíst.');
    }).finally(function () { row.removeAttribute('data-verze-opening'); rowBusy(row, false); });
  }

  // Delegování funguje také v Administraci po načtení klientskou navigací.
  document.addEventListener('click', function (event) {
    if (!(event.target instanceof Element)) return;
    var button = event.target.closest('[data-verze-toggle], [data-verze-edit], [data-verze-cancel]');
    if (!button) return;
    var row = button.closest('[data-verze-id]');
    if (!row || row.dataset.verzeBusy === '1') return;
    if (button.hasAttribute('data-verze-cancel')) cancelEditor(row);
    else if (button.hasAttribute('data-verze-toggle')) {
      if (row.querySelector('[data-verze-form]')) { rowError(row, 'Nejprve uložte nebo zrušte rozepsanou úpravu.'); return; }
      toggleRow(row);
    } else editRow(row);
  });

  // Běžná editace nahradí jen svůj řádek. Změna dne znovu načte správné pořadí a stránkování.
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-verze-form')) return;
    event.preventDefault();
    var row = form.closest('[data-verze-id]');
    if (row.dataset.verzeBusy === '1') return;
    var fields = new FormData(form);
    rowBusy(row, true);
    rowError(row, '');
    request('upravit', fields).then(function (data) {
      if (!row.isConnected) return;
      if (row.closest('[data-verze-datum]').dataset.verzeDatum !== data.datum) {
        if (dialog.contains(row)) load(true);
        else window.location.reload();
        return;
      }
      var fragment = document.createElement('template');
      fragment.innerHTML = data.html;
      var replacement = fragment.content.querySelector('[data-verze-id]');
      if (!replacement) throw new Error('Změna byla uložena. Obnovte přehled.');
      row.replaceWith(replacement);
      rowError(replacement, 'Uloženo.');
      replacement.querySelector('[data-verze-edit]').focus({preventScroll: true});
    }).catch(function (error) {
      if (row.isConnected) rowError(row, error.message || 'Uložení se nepodařilo ověřit. Obnovte přehled a zkontrolujte stav.');
    }).finally(function () { rowBusy(row, false); });
  });

  // Dialog je mimo kostru modulu; jeho poloha proto vychází ze skutečné viditelné PP.
  function alignWorkspace() {
    layoutFrame = 0;
    if (!workspace || !workspace.isConnected) return;
    var rect = workspace.getBoundingClientRect();
    dialog.style.left = rect.left + 'px';
    dialog.style.top = rect.top + 'px';
    dialog.style.width = rect.width + 'px';
    dialog.style.height = rect.height + 'px';
  }

  // Změna šířky, orientace či mobilní klávesnice musí překryv přizpůsobit bez přenačtení PP.
  function scheduleLayout() {
    if (dialog.open && !layoutFrame) layoutFrame = window.requestAnimationFrame(alignWorkspace);
  }
  window.addEventListener('resize', scheduleLayout);
  document.addEventListener('scroll', function (event) {
    if (!dialog.contains(event.target)) scheduleLayout();
  }, true);
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', scheduleLayout);
    window.visualViewport.addEventListener('scroll', scheduleLayout);
  }

  // Nové otevření načte aktuální stav; stará odpověď nesmí přepsat novější přehled.
  function load(reset) {
    if (reset) { generation++; page = 0; content.textContent = 'Načítám změny…'; more.hidden = true; }
    var requestGeneration = generation;
    more.disabled = true;
    var url = new URL(dialog.getAttribute('data-verze-url'), window.location.href);
    url.searchParams.set('strana', String(page));
    fetch(url.toString(), {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'application/json'}})
      .then(function (response) {
        return response.json().then(function (data) {
          if (!response.ok || !data.ok || typeof data.html !== 'string') throw new Error(data.err || 'Přehled změn se nepodařilo načíst.');
          return data;
        });
      }).then(function (data) {
        if (requestGeneration !== generation) return;
        if (reset) content.innerHTML = data.html;
        else {
          // Hranice padesáti záznamů může rozdělit den; jeho další řádky patří pod původní datum.
          var fragment = document.createElement('template');
          fragment.innerHTML = data.html;
          var previous = content.querySelector('.cb_verze_den:last-of-type');
          var next = fragment.content.querySelector('.cb_verze_den');
          if (previous && next && previous.dataset.verzeDatum === next.dataset.verzeDatum) {
            previous.querySelector('.cb_verze_radky').append.apply(previous.querySelector('.cb_verze_radky'), Array.from(next.querySelector('.cb_verze_radky').children));
            next.remove();
          }
          content.appendChild(fragment.content);
        }
        page++;
        more.hidden = !data.dalsi;
      }).catch(function (error) {
        if (requestGeneration !== generation) return;
        if (reset) content.textContent = error.message || 'Přehled změn se nepodařilo načíst.';
        else {
          var notice = document.createElement('p');
          notice.textContent = 'Starší změny se nepodařilo načíst. Zkuste to znovu.';
          content.appendChild(notice);
        }
      }).finally(function () { if (requestGeneration === generation) more.disabled = false; });
  }

  // Delegování zachová ovládání pro všechna menu vložená klientskou navigací.
  document.addEventListener('click', function (event) {
    if (!(event.target instanceof Element)) return;
    var button = event.target.closest('[data-cb-verze-open]');
    if (button instanceof HTMLButtonElement) {
      opener = button;
      if (!dialog.open) {
        workspace = Array.from(document.querySelectorAll('.pp')).find(function (element) {
          var rect = element.getBoundingClientRect();
          return rect.width > 0 && rect.height > 0;
        });
        if (!workspace) return;
        workspaceScroll = {top: workspace.scrollTop, left: workspace.scrollLeft};
        alignWorkspace();
        dialog.showModal();
        dialog.querySelector('.cb_verze_body').scrollTop = 0;
        sizeObserver.observe(workspace);
        scheduleLayout();
        load(true);
      }
    }
    if (event.target.closest('[data-cb-verze-close]')) dialog.close();
    if (event.target.closest('[data-verze-more]') && !more.disabled) load(false);
  });

  // Kliknutí na skutečné pozadí zavře okno; kliknutí do prázdného místa uvnitř ne.
  dialog.addEventListener('click', function (event) {
    if (event.target !== dialog) return;
    var rect = dialog.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
  });

  // Escape obslouží nativní dialog; zastavení zabrání současnému zavření mobilního menu.
  dialog.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') event.stopPropagation();
  });
  dialog.addEventListener('close', function () {
    // Ani opožděná odpověď, ani návrat fokusu nesmějí změnit původní obsah a posunutí PP.
    generation++;
    // Zavřený editor nesmí blokovat správu v Administraci ani přijímat opožděný výsledek.
    content.replaceChildren();
    sizeObserver.disconnect();
    if (layoutFrame) window.cancelAnimationFrame(layoutFrame);
    layoutFrame = 0;
    if (workspace && workspace.isConnected && workspaceScroll) {
      workspace.scrollTop = workspaceScroll.top;
      workspace.scrollLeft = workspaceScroll.left;
    }
    if (opener && opener.isConnected) opener.focus({preventScroll: true});
    workspace = null;
    workspaceScroll = null;
  });
})();
