// js/restia_online.js * Verze: V1
'use strict';

/*
 * Účel souboru: Spouští a sleduje online aktualizaci dat Restie.
 * Selhání aktualizace oznamuje nad pracovní plochou a neblokuje další práci v IS.
 * Jednorazovou kontrolu po loginu spusti az nactena stranka v libovolnem modulu.
 * Behem dlouheho spousteciho POSTu soubezne cte prubeh pobocek a predava serverove casy loaderu.
 */

(function (w) {
  const CB_RESTIA = w.CB_RESTIA || (w.CB_RESTIA = {});
  const failureMessage = 'Selhala aktualizace dat z Restie.';

  // Upozornění je mimo měněnou PP, proto přetrvá i po přepnutí modulu.
  function showFailure() {
    let notice = document.getElementById('cb-restia-warning');
    const host = document.querySelector('[data-cb-workspace]');
    if (!notice && host) {
      notice = document.createElement('div');
      notice.id = 'cb-restia-warning';
      notice.className = 'cb_restia_warning';
      notice.setAttribute('role', 'alert');
      notice.textContent = failureMessage;
      host.prepend(notice);
    }
    return { ok: false, completed: 0, error: failureMessage };
  }

  // Pouhé přeskočení importu nepotvrzuje, že se podařilo obnovit data.
  function clearFailure() {
    const notice = document.getElementById('cb-restia-warning');
    if (notice) notice.remove();
  }

  function requestUrl() {
    return String(w.location.href || (w.CB_ENDPOINT || 'index.php'));
  }

  function readJson(res) {
    if (!res.ok) {
      throw new Error('HTTP ' + res.status);
    }

    const contentType = String(res.headers.get('Content-Type') || '').toLowerCase();
    return res.text().then((text) => {
      const trimmed = String(text || '').trim();
      if (trimmed === '') {
        throw new Error('Prázdná odpověď serveru.');
      }
      if (contentType.indexOf('application/json') === -1 && trimmed.charAt(0) === '<') {
        throw new Error('Session pravděpodobně vypršela. Obnovte stránku a přihlaste se znovu.');
      }
      try {
        return JSON.parse(trimmed);
      } catch (err) {
        throw new Error('Neplatná JSON odpověď serveru.');
      }
    });
  }

  // Prubeh se nesmi nacitat z cache, protoze se meni jeste behem dlouheho importu.
  function fetchState() {
    return fetch(requestUrl(), {
      method: 'GET',
      cache: 'no-store',
      headers: { 'X-Comeback-Restia-State': '1' },
      credentials: 'same-origin'
    }).then(readJson);
  }

  function triggerCheck(options) {
    const opts = (options && typeof options === 'object') ? options : {};
    const moduleName = String(opts.moduleName || w.CB_ACTIVE_MAIN_MODULE || '');
    if (moduleName !== 'provoz') {
      return Promise.resolve({
        ok: true,
        started: 0,
        active: 0,
        skipped_module: 1
      });
    }

    const headers = {
      'X-Comeback-Restia-Trigger': '1',
      'X-Comeback-Module': moduleName,
      'Accept': 'application/json'
    };
    if (opts.forceRestia === true) {
      headers['X-Comeback-Restia-Force'] = '1';
    }
    if (opts.manualOrdersRefresh === true) {
      headers['X-Comeback-Restia-Orders-Refresh'] = '1';
    }

    return fetch(requestUrl(), {
      method: 'POST',
      headers: headers,
      credentials: 'same-origin'
    }).then(readJson);
  }

  // Pri cekani na cizi aktivni beh predava loaderu stejne prubezne snimky jako vlastni trigger.
  function waitForFinish(options) {
    const opts = (options && typeof options === 'object') ? options : {};
    const timeoutMs = Math.max(1000, Number(opts.timeoutMs) || 180000);
    const pollMs = Math.max(200, Number(opts.pollMs) || 500);
    const startedAt = Date.now();

    return new Promise((resolve, reject) => {
      function check() {
        fetchState()
          .then((state) => {
            reportProgress(opts, state);
            const running = !!(state && Number(state.active || 0) === 1);
            if (!running) {
              resolve(state || {});
              return;
            }
            if ((Date.now() - startedAt) >= timeoutMs) {
              reject(new Error('Aktualizace Restie běží příliš dlouho.'));
              return;
            }
            w.setTimeout(check, pollMs);
          })
          .catch((err) => {
            reject(err);
          });
      }

      check();
    });
  }

  // Prubeh patri stejnemu behu jako stav; bez techto udaju se stare radky do loaderu neprenaseji.
  function reportProgress(opts, state) {
    const progress = state && state.progress;
    if (typeof opts.onProgress === 'function' && progress
      && Number(progress.id_akce) === Number(state.id_akce) && Array.isArray(progress.branches)) {
      opts.onProgress(progress);
    }
  }

  // Trigger odpovi az po importu. Sledovani proto musi bezet uz soubezne s nim, ne az po jeho odpovedi.
  function triggerWithProgress(opts) {
    if (typeof opts.onProgress !== 'function') return triggerCheck(opts);
    return fetchState().then((baseline) => {
      const baselineId = Number(baseline.id_akce || 0);
      const baselineRunning = Number(baseline.active || 0) === 1;
      let latestId = baselineId;
      let pending = true;
      let timer = null;
      const pollMs = Math.max(200, Number(opts.pollMs) || 500);
      function report(state) {
        const id = Number(state && state.id_akce || 0);
        if (id < latestId || (id === baselineId && !baselineRunning && Number(state.active || 0) !== 1)) return;
        latestId = id;
        reportProgress(opts, state);
      }
      function poll() {
        fetchState().then((state) => { if (pending) report(state); })
          .catch((error) => { console.warn('Restia: nepodarilo se nacist prubeh.', error); })
          .finally(() => { if (pending) timer = w.setTimeout(poll, pollMs); });
      }
      report(baseline);
      timer = w.setTimeout(poll, pollMs);
      return triggerCheck(opts).then((state) => {
        report(state);
        return state;
      }).finally(() => {
        pending = false;
        w.clearTimeout(timer);
      });
    });
  }

  // Login uz ma ulozenou novou relaci; aktualizace muze bez blokovani IS dobehnout na pozadi.
  function checkAfterLogin() {
    if (w.CB_RESTIA_AFTER_LOGIN !== true) return;
    w.CB_RESTIA_AFTER_LOGIN = false;
    fetch(String(w.CB_ENDPOINT || 'index.php'), {
      method: 'POST',
      headers: { 'X-Comeback-Restia-After-Login': '1', 'Accept': 'application/json' },
      credentials: 'same-origin'
    }).then(readJson).then((state) => {
      if (!state || state.ok !== true) {
        showFailure();
        return;
      }
      if (state && state.ok === true && state.checked === true) {
        clearFailure();
        w.dispatchEvent(new CustomEvent('cb:restia-finished'));
      }
    }).catch(showFailure);
  }

  CB_RESTIA.fetchState = fetchState;
  // Vlastni trigger i pripojeni k bezicimu importu sdileji zpracovani vysledku a chyb.
  CB_RESTIA.run = function run(options) {
    const opts = (options && typeof options === 'object') ? options : {};
    const triggerRestia = opts.triggerRestia !== false;
    const stateJob = triggerRestia ? triggerWithProgress(opts) : fetchState();

    return stateJob.then((state) => {
      if (!state || state.ok !== true) throw new Error(failureMessage);
      if (!triggerRestia) reportProgress(opts, state);
      const running = !!(state && Number(state.active || 0) === 1);
      if (!running) {
        const completed = triggerRestia && Number(state && state.completed || 0) === 1;
        return { state: state || {}, finished: completed };
      }
      return waitForFinish(opts).then((finishedState) => ({ state: finishedState || {}, finished: true }));
    }).then((result) => {
      if (result.finished) {
        if (result.state.ok !== true) throw new Error(failureMessage);
        // Ukončení cizího běhu samo nepotvrzuje úspěšný import.
        if (Number(result.state.completed || 0) === 1) clearFailure();
        w.dispatchEvent(new CustomEvent('cb:restia-finished'));
      }
      return result.state;
    }).catch(showFailure);
  };
  if (document.readyState === 'complete') {
    w.setTimeout(checkAfterLogin, 0);
  } else {
    w.addEventListener('load', checkAfterLogin, { once: true });
  }
})(window);
