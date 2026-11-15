/* Účel: Obnovuje zámek osoby podle skutečné aktivity. Při výpadku dočasně pozastaví zápis a ověření zopakuje; odpovědi opuštěného plánovače ignoruje. Ztráta zámku a 20 minut nečinnosti editaci ukončí. */
(function () {
  'use strict';
  var current = null;
  var limit = 20 * 60 * 1000;
  var retryDelay = 5000;
  var requestTimeout = 10000;

  // Odpověď smí ovlivnit jen aktuální a stále připojenou stránku plánování.
  function active(state) {
    return current === state && !state.finished && state.page.isConnected;
  }

  // Vrátíme původní stav ovladačů; již zakázaná tlačítka nikdy sami nepovolíme.
  function unlockControls(state) {
    if (state.controls) state.controls.forEach(function (item) { item.control.disabled = item.disabled; });
    state.controls = null;
    state.paused = false;
    if (state.notice) state.notice.remove();
    state.notice = null;
  }

  // Zápis počká na ověření, ale zobrazený rozpis i pozice na stránce zůstanou zachované.
  function pause(state, message) {
    if (!active(state)) return;
    if (!state.paused) {
      state.controls = Array.from(state.page.querySelectorAll('button,input,select,textarea')).map(function (control) {
        var item = {control:control, disabled:control.disabled};
        control.disabled = true;
        return item;
      });
      state.paused = true;
      state.notice = document.createElement('p');
      state.notice.className = 'smeny_notice';
      state.notice.setAttribute('role', 'status');
      state.page.prepend(state.notice);
    }
    state.notice.textContent = message;
  }

  // Odchod ukončí pouze klientskou kontrolu; společný zámek osoby na serveru nemění.
  function dispose(state) {
    state.finished = true;
    clearInterval(state.timer);
    if (state.controller) state.controller.abort();
    unlockControls(state);
    if (current === state) current = null;
  }

  // Token označuje aktuální získání zámku osoby, nikoliv konkrétní kartu nebo relaci.
  function body(state, action) {
    var values = new URLSearchParams(state.fields);
    values.set('action', action);
    values.set('necinost_ms', String(Math.max(0, Date.now() - state.lastActivity)));
    return values;
  }

  // Zablokování před přesměrováním znemožní odeslání staré směny i při pomalé navigaci.
  function leave(state, reason) {
    if (!active(state)) return;
    state.finished = true;
    // Historie rozlišuje nečinnost a neúspěšné ověření; bezpečné ukončení proběhne nezávisle na loggeru.
    document.dispatchEvent(new CustomEvent('cb:smeny-planning-ended',{detail:{reason:reason || 'zamek_nedostupny'}}));
    state.page.querySelectorAll('button,input,select,textarea').forEach(function (control) { control.disabled = true; });
    window.location.replace(state.page.dataset.lockOverview);
  }

  // Kontrola času vždy předchází uznání nové aktivity, zejména po probuzení počítače.
  function expired(state) {
    if (!active(state)) return true;
    if (Date.now() - state.lastActivity >= limit) { leave(state,'necinost'); return true; }
    return false;
  }

  // Technická chyba není důkazem ztráty zámku. Serverem odmítnutý zámek či přístup naopak editaci ukončí.
  function check(state, renew) {
    if (expired(state)) return Promise.resolve(false);
    if (state.checking) return state.checking;
    var activityAt = state.lastActivity;
    var controller = new AbortController();
    state.controller = controller;
    state.lastRequest = Date.now();
    var timeout = setTimeout(function () { controller.abort(); }, requestTimeout);
    state.checking = fetch(state.form.action, {method:'POST', body:body(state, renew ? 'smeny_plan_zamek_aktivita' : 'smeny_plan_zamek_stav'), credentials:'same-origin', cache:'no-store', signal:controller.signal})
      .then(function (response) {
        if (!active(state)) return null;
        if ([401,403,409].includes(response.status)) { leave(state); return null; }
        if (!response.ok) throw new Error('Kontrola plánování není dostupná.');
        return response.json();
      })
      .then(function (result) {
        if (!active(state)) return false;
        if (!result || typeof result.ok !== 'boolean') throw new Error('Neplatná odpověď kontroly plánování.');
        if (!result.ok) { leave(state); return false; }
        if (expired(state)) return false;
        // Aktivitu označíme za odeslanou až po úspěchu; při výpadku se neztratí poslední skutečná akce.
        if (renew) state.lastSent = Math.max(state.lastSent, activityAt);
        state.retryAt = 0;
        unlockControls(state);
        return true;
      })
      .catch(function () {
        if (!active(state) || expired(state)) return false;
        pause(state, 'Spojení se nepodařilo ověřit. Zápis je pozastavený, kontrolu automaticky zopakuji.');
        state.retryAt = Date.now() + retryDelay;
        return false;
      })
      .finally(function () {
        clearTimeout(timeout);
        state.controller = null;
        state.checking = null;
      });
    return state.checking;
  }

  // Inicializace po výměně obsahu uklidí původní časovač a převezme serverovou zbývající platnost.
  function init() {
    if (current) dispose(current);
    var page = document.querySelector('[data-smeny-lock]');
    current = null;
    if (!page) return;
    var form = page.querySelector('[data-smeny-lock-form]');
    if (!form) return;
    var remaining = Math.max(0, Math.min(1200, Number(page.dataset.lockRemaining)));
    var state = {page:page, form:form, fields:new URLSearchParams(new FormData(form)), lastActivity:Date.now() - (1200 - remaining) * 1000,
      lastSent:0, lastRequest:0, finished:false, checking:null, controller:null, retryAt:0, paused:false, controls:null, notice:null};
    state.lastSent = state.lastActivity;
    current = state;
    state.timer = setInterval(function () {
      if (expired(state)) return;
      if (state.checking) return;
      if (state.retryAt) {
        if (Date.now() >= state.retryAt) check(state, state.lastActivity > state.lastSent);
      } else if (state.lastActivity > state.lastSent && Date.now() - state.lastRequest >= 15000) {
        check(state, true);
      }
    }, 1000);
    // Čtení stránky samo zámek neprodlouží, ale ihned ověří jeho stále platného vlastníka.
    check(state, false);
  }

  // Pohyb, práce s klávesnicí a posun uvnitř plánování představují skutečnou aktivitu.
  ['pointerdown','pointermove','keydown','wheel','touchstart','input','click','change'].forEach(function (eventName) {
    document.addEventListener(eventName, function (event) {
      var state = current;
      if (!state || !state.page.contains(event.target)) return;
      if (expired(state)) { event.preventDefault(); event.stopImmediatePropagation(); return; }
      state.lastActivity = Date.now();
      if (state.paused && !['pointermove','wheel'].includes(eventName)) { event.preventDefault(); event.stopImmediatePropagation(); }
    }, {capture:true, passive:false});
  });

  // Odeslání směny i automatické formuláře musí projít kontrolou nečinnosti.
  document.addEventListener('submit', function (event) {
    var state = current;
    if (!state || !state.page.contains(event.target)) return;
    if (expired(state)) { event.preventDefault(); event.stopImmediatePropagation(); return; }
    if (state.paused) { event.preventDefault(); event.stopImmediatePropagation(); }
  }, true);

  // Zrušená navigace plánovač zachová. Při skutečném odchodu zahodíme i právě dobíhající požadavek.
  document.addEventListener('cb:main-before-load', function (event) {
    var state = current;
    queueMicrotask(function () { if (state && current === state && !event.defaultPrevented) dispose(state); });
  });

  // Probuzená karta se ověří před další prací; ztracený nebo propadlý zámek se nikdy neobnovuje.
  function resume() {
    var state = current;
    if (!state || document.hidden) return;
    if (expired(state)) return;
    pause(state, 'Ověřuji dostupnost plánování…');
    check(state, state.lastActivity > state.lastSent);
  }
  window.addEventListener('focus', resume);
  window.addEventListener('pageshow', resume);
  window.addEventListener('online', resume);
  document.addEventListener('visibilitychange', resume);
  document.addEventListener('DOMContentLoaded', init);
  document.addEventListener('cb:main-swapped', init);
  init();
}());
