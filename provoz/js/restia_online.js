// js/restia_online.js * Verze: V1
'use strict';

/*
 * Účel souboru: Spouští a sleduje online aktualizaci dat Restie.
 * Selhání aktualizace oznamuje nad pracovní plochou a neblokuje další práci v IS.
 * Jednorazovou kontrolu po loginu spusti az nactena stranka v libovolnem modulu.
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

  function fetchState() {
    return fetch(requestUrl(), {
      method: 'GET',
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

  function waitForFinish(options) {
    const opts = (options && typeof options === 'object') ? options : {};
    const timeoutMs = Math.max(1000, Number(opts.timeoutMs) || 180000);
    const pollMs = Math.max(200, Number(opts.pollMs) || 500);
    const startedAt = Date.now();

    return new Promise((resolve, reject) => {
      function check() {
        fetchState()
          .then((state) => {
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
  CB_RESTIA.run = function run(options) {
    const opts = (options && typeof options === 'object') ? options : {};
    const triggerRestia = opts.triggerRestia !== false;
    const stateJob = triggerRestia ? triggerCheck(opts) : fetchState();

    return stateJob.then((state) => {
      if (!state || state.ok !== true) throw new Error(failureMessage);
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
