// Řídí denní report, výběr pobočky před Kontrolou, bubliny u chybějících polí, důvody storen a ukládání.
'use strict';

(function (w) {
  const FORM_CONTROL_SELECTOR = 'input, select, button';
  const reportCalcTimers = new WeakMap();
  const stornoSaveStates = new WeakMap();
  const missingFieldHints = new WeakMap();
  let missingFieldHintId = 0;

  function getFieldValue(root, selector) {
    const field = root.querySelector(selector);
    if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLSelectElement)) {
      return '';
    }
    return String(field.value || '').trim();
  }

  function getForm(root) {
    if (root instanceof HTMLFormElement) return root;
    const form = root.querySelector('[data-zr-form]');
    return form instanceof HTMLFormElement ? form : null;
  }

  function getReportValue(root, selector) {
    const field = root.querySelector(selector);
    return (field instanceof HTMLInputElement || field instanceof HTMLSelectElement) ? String(field.value || '').trim() : '';
  }

  // Zachytí i odkazy po AJAX obnově dříve než společná navigace opustí Denní report.
  document.addEventListener('click', function (event) {
    const link = event.target instanceof Element ? event.target.closest('[data-zr-kontrola-link]') : null;
    if (!(link instanceof HTMLAnchorElement)) return;
    const pp = link.closest('.pp[data-page="denni_report"]');
    const form = pp instanceof HTMLElement ? getForm(pp) : null;
    const branchId = form instanceof HTMLFormElement ? Number(getReportValue(form, '[name="zr_id_pob"]')) : 0;
    if (Number.isInteger(branchId) && branchId > 0) {
      // Odkaz musí odpovídat aktuálnímu formuláři i před dokončením jeho obnovy.
      syncControlReportLink(form);
      return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    w.alert('Nemáte vybranou pobočku. Nejprve ji vyberte v Denním reportu, abych věděl, co chcete kontrolovat.');
  }, true);

  function syncControlReportLink(root) {
    const form = getForm(root);
    const pp = form instanceof HTMLFormElement ? form.closest('.pp[data-page="denni_report"]') : null;
    const link = pp instanceof HTMLElement ? pp.querySelector('[data-zr-kontrola-link]') : null;
    const settingsLink = pp instanceof HTMLElement ? pp.querySelector('[data-zr-nastaveni-link]') : null;
    if (!(form instanceof HTMLFormElement)) return;

    const branchId = getReportValue(form, '[name="zr_id_pob"]');
    const reportDate = getReportValue(form, '[name="datum_reportu"]');
    if (link instanceof HTMLAnchorElement) {
      const url = new URL(link.getAttribute('href') || '', w.location.href);
      url.searchParams.set('zr_id_pob', branchId);
      if (reportDate !== '') {
        url.searchParams.set('datum_reportu', reportDate);
      } else {
        url.searchParams.delete('datum_reportu');
      }
      link.setAttribute('href', url.pathname + url.search + url.hash);
    }
    if (settingsLink instanceof HTMLAnchorElement) {
      const settingsUrl = new URL(settingsLink.getAttribute('href') || '', w.location.href);
      settingsUrl.searchParams.set('zr_id_pob', branchId);
      settingsLink.setAttribute('href', settingsUrl.pathname + settingsUrl.search + settingsUrl.hash);
    }
  }

  // U finalniho reportu presune cas ulozeni k titulku; autora ponecha v tooltipu casu.
  function syncFinalSavedHeader(root) {
    const form = getForm(root);
    const pp = form instanceof HTMLFormElement ? form.closest('.pp[data-page="denni_report"]') : null;
    const title = pp instanceof HTMLElement ? pp.querySelector(':scope > .pp_header h1') : null;
    if (!(title instanceof HTMLHeadingElement)) return;

    title.querySelector('[data-zr-final-saved-header]')?.remove();
    const source = form.querySelector('[data-zr-final-saved-source]');
    const savedAt = source instanceof HTMLElement ? String(source.getAttribute('data-zr-saved-at') || '').trim() : '';
    const savedBy = source instanceof HTMLElement ? String(source.getAttribute('data-zr-saved-by') || '').trim() : '';
    if (savedAt === '') return;

    const meta = document.createElement('small');
    meta.className = 'zr_final_saved_header';
    meta.setAttribute('data-zr-final-saved-header', '1');
    meta.append(document.createTextNode('uloženo: '));

    const time = document.createElement('span');
    time.className = 'zr_final_saved_header_time';
    time.textContent = savedAt;
    if (savedBy !== '') {
      time.title = 'Uložil: ' + savedBy;
    }
    meta.append(time);
    title.append(meta);
    // Dynamicky vlozeny cas se musi dodatecne napojit na spolecny tooltip nad prvkem.
    if (w.CB_TOOLTIP && typeof w.CB_TOOLTIP.init === 'function') {
      w.CB_TOOLTIP.init(meta);
    }
  }

  function usesDraftPersistence(root) {
    const form = getForm(root);
    return form instanceof HTMLFormElement && String(form.getAttribute('data-zr-draft-mode') || '0') === '1';
  }

  function getFormMode(root) {
    const form = getForm(root);
    return form instanceof HTMLFormElement ? String(form.getAttribute('data-zr-form-mode') || '') : '';
  }

  function isSubmitBusy(root) {
    const form = getForm(root);
    return form instanceof HTMLFormElement && String(form.getAttribute('data-zr-submit-busy') || '0') === '1';
  }

  function setSubmitBusy(root, busy) {
    const form = getForm(root);
    if (!(form instanceof HTMLFormElement)) return;
    form.setAttribute('data-zr-submit-busy', busy ? '1' : '0');
  }

  function isReadOnlyForm(root) {
    const form = getForm(root);
    return form instanceof HTMLFormElement && String(form.getAttribute('data-zr-readonly') || '0') === '1';
  }

  function saveDraftAction(root, action, data) {
    const form = getForm(root);
    if (!(form instanceof HTMLFormElement)) return Promise.resolve({ ok: true });

    const body = action === 'final_save' ? new FormData(form) : new FormData();
    body.set('dr_action', action);
    body.set('id_pob', getReportValue(root, 'input[name="id_pob"]'));
    body.set('datum_reportu', getReportValue(root, '[name="datum_reportu"]'));
    Object.keys(data || {}).forEach((key) => {
      body.set(key, String(data[key] ?? ''));
    });

    return fetch(form.action || (window.CB_ENDPOINT || 'index.php'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        [action === 'final_save' ? 'X-Comeback-Reporty-Is' : 'X-Comeback-Dr-Pracovni']: '1'
      },
      body
    }).then((res) => {
      return res.text().then((text) => {
        let json = null;
        try {
          json = JSON.parse(String(text || '{}'));
        } catch (e) {
          json = null;
        }
        if (!res.ok || !json || json.ok !== true) {
          throw new Error((json && json.err) ? String(json.err) : 'Uložení pole selhalo.');
        }
        return json;
      });
    });
  }

  function dbMoneyField(uiField) {
    const map = {
      pokladna_hotovost: 'hotovost',
      pokladna_terminal: 'terminal',
      pokladna_stravenky: 'stravenky',
      vydaje_benzin: 'vydaje_benzin',
      vydaje_auta: 'vydaje_auta',
      vydaje_suroviny: 'vydaje_suroviny',
      vydaje_ostatni: 'vydaje_ostatni',
      vydaje_phm_soukrome: 'vydaje_phm_soukrome'
    };
    return map[String(uiField || '')] || '';
  }

  function parseMoneyValue(raw, kind) {
    let value = String(raw || '').replace(/\s+/g, '').replace(/Kč/gi, '').replace(',', '.');
    if (kind === 'decimal') {
      value = value.replace(/[^0-9.]/g, '');
      const firstDot = value.indexOf('.');
      if (firstDot !== -1) {
        value = value.slice(0, firstDot + 1) + value.slice(firstDot + 1).replace(/\./g, '');
      }
      return value.replace(/^0+(?=\d)/, '');
    }
    return value.replace(/\D+/g, '').replace(/^0+(?=\d)/, '');
  }

  function formatMoneyValue(raw, kind) {
    const clean = parseMoneyValue(raw, kind);
    if (clean === '') return '';

    if (kind === 'decimal') {
      const numeric = Number.parseFloat(clean);
      if (Number.isNaN(numeric)) return '';
      const parts = numeric.toFixed(2).replace(/\.00$/, '').replace(/(\.\d)0$/, '$1').split('.');
      const whole = String(parts[0] || '0').replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
      const decimal = parts[1] ? ',' + parts[1] : '';
      return whole + decimal + ' Kč';
    }

    const numeric = Number.parseInt(clean, 10);
    if (Number.isNaN(numeric)) return '';
    return String(numeric).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' Kč';
  }

  function applyReportCalculation(root, json) {
    const visible = root.querySelector('[data-zr-report-rozdil]');
    const hidden = root.querySelector('[data-zr-report-rozdil-value]');
    if (visible instanceof HTMLElement) {
      visible.textContent = String(json && json.rozdil_label ? json.rozdil_label : '-- K\u010d');
    }
    if (hidden instanceof HTMLInputElement) {
      hidden.value = json && json.rozdil !== null && json.rozdil !== undefined ? Number(json.rozdil).toFixed(2) : '';
    }

    const colVisible = root.querySelector('[data-zr-report-col]');
    const colHidden = root.querySelector('[data-zr-report-col-value]');
    if (colVisible instanceof HTMLElement) {
      colVisible.textContent = String(json && json.col_label ? json.col_label : '-- %');
    }
    if (colHidden instanceof HTMLInputElement) {
      colHidden.value = json && json.col_pomer !== null && json.col_pomer !== undefined ? Number(json.col_pomer).toFixed(6) : '';
    }

  }

  function requestReportCalculation(root) {
    const form = getForm(root);
    if (!(form instanceof HTMLFormElement)) return Promise.resolve(null);

    const body = new FormData(form);
    body.set('dr_action', 'prepocet_col_rozdil');
    body.set('id_pob', getReportValue(root, 'input[name="id_pob"]'));
    body.set('datum_reportu', getReportValue(root, '[name="datum_reportu"]'));
    const isFinalEdit = getFormMode(root) === 'final_edit';

    return fetch(form.action || (window.CB_ENDPOINT || 'index.php'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        [isFinalEdit ? 'X-Comeback-Reporty-Is' : 'X-Comeback-Dr-Pracovni']: '1'
      },
      body
    }).then((res) => {
      return res.text().then((text) => {
        let json = null;
        try {
          json = JSON.parse(String(text || '{}'));
        } catch (e) {
          json = null;
        }
        if (!res.ok || !json || json.ok !== true) {
          throw new Error((json && json.err) ? String(json.err) : 'Prepocet reportu selhal.');
        }
        applyReportCalculation(root, json);
        return json;
      });
    });
  }

  function syncReportDifference(root) {
    if (!(root instanceof HTMLElement)) return;
    const oldTimer = reportCalcTimers.get(root);
    if (oldTimer) {
      w.clearTimeout(oldTimer);
    }
    const timer = w.setTimeout(() => {
      reportCalcTimers.delete(root);
      requestReportCalculation(root).catch((err) => {
        if (w.console && w.console.warn) w.console.warn(err);
      });
    }, 200);
    reportCalcTimers.set(root, timer);
  }

  function denniReportPpUrl(form) {
    const rawUrl = form instanceof HTMLFormElement && form.action ? form.action : (w.CB_ENDPOINT || 'index.php');
    const url = new URL(rawUrl, w.location.href);
    url.searchParams.set('m', 'provoz');
    url.searchParams.set('page', 'denni_report');
    return url.toString();
  }

  function replacePpFromHtml(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html || '').trim();
    const nextPp = template.content.querySelector('.pp');
    const currentPp = document.querySelector('.pp[data-module="provoz"]');
    if (!(nextPp instanceof HTMLElement) || !(currentPp instanceof HTMLElement)) {
      throw new Error('Obsah PP se nepodařilo načíst.');
    }
    currentPp.replaceWith(nextPp);
    document.dispatchEvent(new CustomEvent('cb:main-swapped'));
    return nextPp;
  }

  // Přepnutí pobočky používá společné čtení chyb, aby se neztratil popis vrácený serverem.
  function reloadReportPp(root) {
    const form = getForm(root);
    if (!(form instanceof HTMLFormElement)) {
      return Promise.reject(new Error('Formulář denního reportu nebyl nalezen.'));
    }

    const branchSelect = form.querySelector('[name="zr_id_pob"]');
    const branchHidden = form.querySelector('input[name="id_pob"]');
    if (branchSelect instanceof HTMLSelectElement && branchHidden instanceof HTMLInputElement) {
      branchHidden.value = String(branchSelect.value || '');
    }

    const pp = form.closest('.pp');
    if (pp instanceof HTMLElement) {
      pp.classList.add('is-page-loading');
      pp.setAttribute('aria-busy', 'true');
    }
    form.setAttribute('data-zr-pp-loading', '1');
    const pageBusy = w.CB_PAGE_BUSY && typeof w.CB_PAGE_BUSY.start === 'function' && typeof w.CB_PAGE_BUSY.stop === 'function'
      ? w.CB_PAGE_BUSY
      : null;
    const pageBusyHandle = pageBusy
      ? pageBusy.start('Načítám denní report ...', 'Připravuji data reportu')
      : null;

    const body = new FormData(form);
    return fetch(denniReportPpUrl(form), {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'X-Comeback-PP-Only': '1',
        'Accept': 'text/html'
      },
      body
    }).then((res) => w.CB_CHYBY.readHtml(res, 'Denní report se nepodařilo načíst.'))
      .then(replacePpFromHtml).catch((error) => {
        throw new Error(w.CB_CHYBY.errorMessage(error, 'Denní report se nepodařilo načíst.'));
      }).finally(() => {
      if (pageBusy) {
        pageBusy.stop(pageBusyHandle);
      }
      form.removeAttribute('data-zr-pp-loading');
      if (pp instanceof HTMLElement) {
        pp.classList.remove('is-page-loading');
        pp.removeAttribute('aria-busy');
      }
    });
  }

  function formatDuration(totalSeconds) {
    const safeSeconds = Math.max(0, Math.floor(Number(totalSeconds) || 0));
    const hours = Math.floor(safeSeconds / 3600);
    const minutes = Math.floor((safeSeconds % 3600) / 60);
    const seconds = safeSeconds % 60;
    return hours + ':' + String(minutes).padStart(2, '0') + ':' + String(seconds).padStart(2, '0');
  }

  function setSubmitLocked(button, text) {
    button.disabled = true;
    button.setAttribute('aria-disabled', 'true');
    button.style.background = '#d9dee8';
    button.style.borderColor = '#c1c9d6';
    button.style.color = '#5f6b7a';
    button.style.cursor = 'not-allowed';
    button.style.opacity = '1';
    button.textContent = text;
  }

  function setSubmitReady(button, text) {
    button.disabled = false;
    button.setAttribute('aria-disabled', 'false');
    button.style.background = '';
    button.style.borderColor = '';
    button.style.color = '';
    button.style.cursor = '';
    button.style.opacity = '';
    button.textContent = text;
  }

  function setSubmitMissing(button, text) {
    button.disabled = true;
    button.setAttribute('aria-disabled', 'true');
    button.style.background = '#f8d7da';
    button.style.borderColor = '#f1aeb5';
    button.style.color = '#842029';
    button.style.cursor = 'not-allowed';
    button.style.opacity = '1';
    button.textContent = text;
  }

  // Každá stornovaná objednávka potřebuje před uzavřením reportu skutečný důvod.
  function areStornoReasonsFilled(root) {
    return Array.from(root.querySelectorAll('[data-zr-storno-note]'))
      .every((input) => input instanceof HTMLInputElement && String(input.value || '').trim() !== '');
  }

  function areSubmitRequiredFieldsFilled(root) {
    if (
      getFieldValue(root, '[data-zr-field="oteviral"]') === ''
      || getFieldValue(root, '[data-zr-field="zaviral"]') === ''
      || parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_hotovost"]'), 'int') === ''
      || parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_terminal"]'), 'decimal') === ''
      || parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_stravenky"]'), 'int') === ''
    ) {
      return false;
    }

    const personRows = root.querySelectorAll('[data-zr-person-row="instor"], [data-zr-person-row="kuryr"]');
    for (const row of personRows) {
      const start = row.querySelector('[data-zr-start]');
      const end = row.querySelector('[data-zr-end]');
      if (
        !(start instanceof HTMLInputElement)
        || !(end instanceof HTMLInputElement)
        || String(start.value || '').trim() === ''
        || String(end.value || '').trim() === ''
        || row.getAttribute('data-zr-time-valid') !== '1'
      ) {
        return false;
      }
    }

    return areStornoReasonsFilled(root);
  }

  function personRowsValidationError(root) {
    const personRows = root.querySelectorAll('[data-zr-person-row="instor"], [data-zr-person-row="kuryr"]');
    for (const row of personRows) {
      if (!(row instanceof HTMLElement) || row.getAttribute('data-zr-time-valid') === '1') {
        continue;
      }
      const name = String(row.querySelector('td:first-child .zr_saved_value')?.textContent || 'Pracovník').trim();
      const start = String(row.querySelector('[data-zr-start]')?.value || '').trim() || '—';
      const end = String(row.querySelector('[data-zr-end]')?.value || '').trim() || '—';
      const reason = String(row.getAttribute('data-zr-time-error') || 'Zkontrolujte začátek, konec a pauzu směny.').trim();
      return name + ': ' + reason + ' Zadaná směna: ' + start + '–' + end + '.';
    }
    return '';
  }

  function syncSubmitButton(root) {
    const button = root.querySelector('[data-zr-submit]');
    if (!(button instanceof HTMLButtonElement)) {
      return true;
    }

    // Stejný odpočet zapne upozornění i bez zásahu uživatele do formuláře.
    syncMissingFieldHints(root);

    if (isSubmitBusy(root)) {
      setSubmitLocked(button, 'Ukládám report');
      return false;
    }

    const isFinalEdit = getFormMode(root) === 'final_edit';
    const targetTs = isFinalEdit ? 0 : (Number.parseInt(String(button.getAttribute('data-zr-submit-at') || '0'), 10) || 0);
    const lockedText = String(button.getAttribute('data-zr-submit-locked-text') || (isFinalEdit ? 'Chci uložit opravený report' : 'Report bude možné uložit za'));
    const readyText = String(button.getAttribute('data-zr-submit-ready-text') || (isFinalEdit ? 'Chci uložit opravený report' : 'Report je zkontrolovaný, uložit'));
    const missingText = String(button.getAttribute('data-zr-submit-missing-text') || 'Vyplň povinná pole');
    const remaining = targetTs - Math.floor(Date.now() / 1000);

    if (remaining > 0) {
      setSubmitLocked(button, lockedText + ' ' + formatDuration(remaining));
      return false;
    }

    const personError = personRowsValidationError(root);
    if (personError !== '') {
      setSubmitMissing(button, personError);
      return false;
    }

    if (!areSubmitRequiredFieldsFilled(root)) {
      setSubmitMissing(button, missingText);
      return false;
    }

    setSubmitReady(button, readyText);
    return true;
  }

  function bindSubmitCountdown(root) {
    const button = root.querySelector('[data-zr-submit]');
    if (!(button instanceof HTMLButtonElement) || button.getAttribute('data-zr-countdown-bound') === '1') {
      return;
    }
    button.setAttribute('data-zr-countdown-bound', '1');

    if (syncSubmitButton(root)) {
      return;
    }

    const timer = w.setInterval(() => {
      if (!document.body.contains(button) || syncSubmitButton(root)) {
        w.clearInterval(timer);
      }
    }, 1000);
  }

  function bindFinalSubmit(root) {
    const button = root.querySelector('[data-zr-submit]');
    if (!(button instanceof HTMLButtonElement) || button.getAttribute('data-zr-final-bound') === '1') {
      return;
    }
    button.setAttribute('data-zr-final-bound', '1');

    button.addEventListener('click', () => {
      if (isSubmitBusy(root) || button.disabled || !syncSubmitButton(root)) {
        return;
      }
      setSubmitBusy(root, true);
      button.disabled = true;
      button.textContent = 'Ukládám report';
      // Nejdříve dokončíme rozpracovaná uložení storen, aby je finální report nepředběhl.
      saveAllStornoNotes(root)
        .then(() => saveDraftAction(root, 'final_save', {
          rozdil: getReportValue(root, '[data-zr-report-rozdil-value]'),
          col_pomer: getReportValue(root, '[data-zr-report-col-value]')
        }))
        .then(() => {
          const form = getForm(root);
          if (form instanceof HTMLFormElement) {
            const editFinalInput = form.querySelector('[data-zr-edit-final]');
            if (editFinalInput instanceof HTMLInputElement) {
              editFinalInput.value = '0';
            }
            reloadReportPp(root).catch((err) => {
              if (w.alert) w.alert(err && err.message ? err.message : 'Načtení reportu selhalo.');
            });
            return;
          }
          button.textContent = 'Report uložen';
        })
        .catch((err) => {
          setSubmitBusy(root, false);
          syncSubmitButton(root);
          if (w.alert) w.alert(err && err.message ? err.message : 'Uložení reportu selhalo.');
        });
    });
  }

  function bindEditFinalButton(root) {
    const button = root.querySelector('[data-zr-edit-final-button]');
    if (!(button instanceof HTMLButtonElement) || button.getAttribute('data-zr-edit-final-bound') === '1') {
      return;
    }
    button.setAttribute('data-zr-edit-final-bound', '1');

    button.addEventListener('click', () => {
      const form = getForm(root);
      if (!(form instanceof HTMLFormElement)) {
        return;
      }
      const editFinalInput = form.querySelector('[data-zr-edit-final]');
      if (editFinalInput instanceof HTMLInputElement) {
        editFinalInput.value = '1';
      }
      reloadReportPp(root).catch((err) => {
        if (w.alert) w.alert(err && err.message ? err.message : 'Načtení reportu selhalo.');
      });
    });
  }

  function syncWeekdayFromDate(root) {
    const dateInput = root.querySelector('[data-zr-date]');
    const dateDisplay = root.querySelector('[data-zr-date-display]');
    if (!(dateInput instanceof HTMLInputElement) && !(dateInput instanceof HTMLSelectElement)) {
      return;
    }
    if (!(dateDisplay instanceof HTMLInputElement)) {
      return;
    }

    const raw = String(dateInput.value || '').trim();
    if (raw === '') {
      dateDisplay.value = '';
      return;
    }

    const date = new Date(raw + 'T12:00:00');
    if (Number.isNaN(date.getTime())) {
      dateDisplay.value = raw;
      return;
    }

    const weekdays = [
      'Neděle',
      'Pondělí',
      'Úterý',
      'Středa',
      'Čtvrtek',
      'Pátek',
      'Sobota'
    ];
    const day = weekdays[date.getDay()] || '';
    const formatted = date.getDate() + '.' + (date.getMonth() + 1) + '.' + date.getFullYear();
    dateDisplay.value = day.toLowerCase() + ' ' + formatted;
  }

  function isRequiredFilled(root, key) {
    switch (key) {
      case 'datum':
        return getFieldValue(root, '[data-zr-date]') !== '';
      case 'oteviral':
        return getFieldValue(root, '[data-zr-field="oteviral"]') !== '';
      case 'zaviral':
        return getFieldValue(root, '[data-zr-field="zaviral"]') !== '';
      case 'pokladna_hotovost':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_hotovost"]'), 'int') !== '';
      case 'pokladna_terminal':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_terminal"]'), 'decimal') !== '';
      case 'pokladna_stravenky':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="pokladna_stravenky"]'), 'int') !== '';
      case 'vydaje_benzin':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="vydaje_benzin"]'), 'int') !== '';
      case 'vydaje_auta':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="vydaje_auta"]'), 'int') !== '';
      case 'vydaje_suroviny':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="vydaje_suroviny"]'), 'int') !== '';
      case 'vydaje_ostatni':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="vydaje_ostatni"]'), 'int') !== '';
      case 'vydaje_phm_soukrome':
        return parseMoneyValue(getFieldValue(root, '[data-zr-field="vydaje_phm_soukrome"]'), 'int') !== '';
      case 'instor_jmeno': {
        const field = root.querySelector('[data-zr-saved-list="instor"] input[name="instor_jmeno[]"]');
        return field instanceof HTMLInputElement && String(field.value || '').trim() !== '';
      }
      case 'instor_zacatek': {
        const field = root.querySelector('[data-zr-saved-list="instor"] input[name="instor_zacatek[]"]');
        return field instanceof HTMLInputElement && String(field.value || '').trim() !== '';
      }
      case 'instor_konec': {
        const field = root.querySelector('[data-zr-saved-list="instor"] input[name="instor_konec[]"]');
        return field instanceof HTMLInputElement && String(field.value || '').trim() !== '';
      }
      case 'instor_pauza': {
        const field = root.querySelector('[data-zr-saved-list="instor"] input[name="instor_pauza_hod[]"]');
        return field instanceof HTMLInputElement && String(field.value || '').trim() !== '';
      }
      default:
        return false;
    }
  }

  // Každé chybějící povinné pole má vlastní bublinu; ostatní pole ani pravidla uložení neměníme.
  function syncMissingFieldHints(root) {
    const form = getForm(root);
    if (!(form instanceof HTMLFormElement)) return;
    const button = form.querySelector('[data-zr-submit]');
    const submitAt = Number.parseInt(String(button?.getAttribute('data-zr-submit-at') || '0'), 10) || 0;
    const showHints = button instanceof HTMLButtonElement && !isReadOnlyForm(form)
      && (getFormMode(form) === 'final_edit' || submitAt <= Math.floor(Date.now() / 1000));
    const selector = '[data-zr-field="oteviral"], [data-zr-field="zaviral"], '
      + '[data-zr-field="pokladna_hotovost"], [data-zr-field="pokladna_terminal"], '
      + '[data-zr-field="pokladna_stravenky"], [data-zr-start], [data-zr-end], '
      + '[data-zr-break-start], [data-zr-break-end], [data-zr-storno-note]';
    form.querySelectorAll(selector).forEach((field) => {
      if (!(field instanceof HTMLInputElement) && !(field instanceof HTMLSelectElement)) return;
      let required = true;
      if (field.hasAttribute('data-zr-break-start') || field.hasAttribute('data-zr-break-end')) {
        // Pauza je nepovinná, ale její rozepsaný interval potřebuje oba konce.
        const row = field.closest('[data-zr-person-row]');
        const other = row?.querySelector(field.hasAttribute('data-zr-break-start') ? '[data-zr-break-end]' : '[data-zr-break-start]');
        required = other instanceof HTMLInputElement && String(other.value || '').trim() !== '';
      }
      const value = field.hasAttribute('data-zr-money')
        ? parseMoneyValue(field.value, field.getAttribute('data-zr-money'))
        : String(field.value || '').trim();
      const missing = showHints && !field.disabled && !field.readOnly && required && value === '';
      let hint = missingFieldHints.get(field);
      if (missing && !hint) {
        const bubble = document.createElement('span');
        bubble.className = 'zr_missing_field_hint';
        bubble.id = 'zr-missing-field-' + (++missingFieldHintId);
        bubble.textContent = 'Doplň toto pole';
        hint = { bubble, invalid: field.getAttribute('aria-invalid') };
        missingFieldHints.set(field, hint);
        field.insertAdjacentElement('afterend', bubble);
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', [field.getAttribute('aria-describedby'), bubble.id].filter(Boolean).join(' '));
        field.classList.add('zr_missing_field');
      } else if (!missing && hint) {
        hint.bubble.remove();
        const describedBy = String(field.getAttribute('aria-describedby') || '').split(/\s+/).filter((id) => id && id !== hint.bubble.id).join(' ');
        if (describedBy) field.setAttribute('aria-describedby', describedBy);
        else field.removeAttribute('aria-describedby');
        if (hint.invalid === null) field.removeAttribute('aria-invalid');
        else field.setAttribute('aria-invalid', hint.invalid);
        field.classList.remove('zr_missing_field');
        missingFieldHints.delete(field);
      }
    });
  }

  function syncRequiredState(root) {
    if (!(root instanceof HTMLElement)) return;

    syncMissingFieldHints(root);

    root.querySelectorAll('[data-zr-required-label]').forEach((label) => {
      if (!(label instanceof HTMLElement)) return;
      const key = String(label.getAttribute('data-zr-required-label') || '');
      label.classList.toggle('is-valid', isRequiredFilled(root, key));
    });

  }

  function bindMoneyInputs(root) {
    root.querySelectorAll('[data-zr-money]').forEach((input) => {
      if (!(input instanceof HTMLInputElement) || input.getAttribute('data-zr-money-bound') === '1') {
        return;
      }
      input.setAttribute('data-zr-money-bound', '1');

      const kind = String(input.getAttribute('data-zr-money') || 'int');

      input.addEventListener('focus', () => {
        input.value = parseMoneyValue(input.value, kind);
      });

      input.addEventListener('input', () => {
        input.value = parseMoneyValue(input.value, kind);
        syncReportDifference(root);
      });

      input.addEventListener('blur', () => {
        input.value = formatMoneyValue(input.value, kind);
        syncRequiredState(root);
        syncReportDifference(root);
        const field = dbMoneyField(input.getAttribute('data-zr-field'));
        if (field !== '' && usesDraftPersistence(root)) {
          saveDraftAction(root, 'update_money', {
            field,
            value: parseMoneyValue(input.value, kind)
          }).catch((err) => {
            if (w.alert) w.alert(err && err.message ? err.message : 'Uložení částky selhalo.');
          });
        }
      });

      if (String(input.value || '').trim() !== '') {
        input.value = formatMoneyValue(input.value, kind);
      }
    });
  }

  function bindNoteInput(root) {
    const input = root.querySelector('[data-zr-note]');
    if (!(input instanceof HTMLInputElement) || input.getAttribute('data-zr-note-bound') === '1') {
      return;
    }
    input.setAttribute('data-zr-note-bound', '1');

    input.addEventListener('blur', () => {
      if (!usesDraftPersistence(root)) return;
      saveDraftAction(root, 'update_note', {
        value: String(input.value || '').trim()
      }).catch((err) => {
        if (w.alert) w.alert(err && err.message ? err.message : 'Uložení poznámky selhalo.');
      });
    });
  }

  // Krátký stav u pole potvrzuje obsluze, zda je důvod uložený, nebo čeká na finální report.
  function setStornoNoteStatus(input, text) {
    const cell = input.parentElement;
    const status = cell instanceof HTMLElement ? cell.querySelector('[data-zr-storno-status]') : null;
    if (!(status instanceof HTMLElement)) return;
    status.textContent = text;
    status.hidden = text === '';
  }

  // Uložení jednoho důvodu se řadí za předchozí požadavek, aby starší odpověď nepřepsala novější text.
  function saveStornoNote(root, input) {
    const value = String(input.value || '').trim();
    let state = stornoSaveStates.get(input);
    if (!state) {
      state = {
        savedValue: String(input.getAttribute('data-zr-storno-saved-value') || '').trim(),
        pendingValue: '',
        pending: null
      };
      stornoSaveStates.set(input, state);
    }

    if (!usesDraftPersistence(root)) {
      if (!isReadOnlyForm(root) && value !== state.savedValue) {
        setStornoNoteStatus(input, 'Uloží se s reportem');
      }
      return Promise.resolve({ ok: true });
    }

    if (state.pending && state.pendingValue === value) {
      return state.pending;
    }
    if (!state.pending && state.savedValue === value) {
      return Promise.resolve({ ok: true });
    }

    setStornoNoteStatus(input, 'Ukládám…');
    const previous = state.pending ? state.pending.catch(() => ({ ok: false })) : Promise.resolve({ ok: true });
    const pending = previous
      .then(() => saveDraftAction(root, 'update_storno_note', {
        id_obj: String(input.getAttribute('data-id-obj') || ''),
        value
      }))
      .then((result) => {
        state.savedValue = value;
        input.setAttribute('data-zr-storno-saved-value', value);
        if (String(input.value || '').trim() === value) {
          setStornoNoteStatus(input, 'Uloženo');
        }
        return result;
      })
      .catch((err) => {
        if (String(input.value || '').trim() === value) {
          setStornoNoteStatus(input, 'Uložení selhalo');
        }
        throw err;
      })
      .finally(() => {
        if (state.pending === pending) {
          state.pending = null;
          state.pendingValue = '';
        }
      });

    state.pendingValue = value;
    state.pending = pending;
    return pending;
  }

  // Finální uložení čeká na všechny právě zapisované důvody storna.
  function saveAllStornoNotes(root) {
    if (!usesDraftPersistence(root)) return Promise.resolve([]);
    const saves = Array.from(root.querySelectorAll('[data-zr-storno-note]'))
      .filter((input) => input instanceof HTMLInputElement)
      .map((input) => saveStornoNote(root, input));
    return Promise.all(saves);
  }

  function bindStornoNotes(root) {
    root.querySelectorAll('[data-zr-storno-note]').forEach((input) => {
      if (!(input instanceof HTMLInputElement) || input.getAttribute('data-zr-storno-note-bound') === '1') {
        return;
      }
      input.setAttribute('data-zr-storno-note-bound', '1');

      input.addEventListener('blur', () => {
        saveStornoNote(root, input).catch((err) => {
          if (w.alert) w.alert(err && err.message ? err.message : 'Uložení poznámky ke stornu selhalo.');
        });
      });

      input.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.shiftKey || event.ctrlKey || event.altKey || event.metaKey) return;
        // Pole je v tabulce poslední; Enter proto musí vyvolat blur a tím i skutečné uložení.
        event.preventDefault();
        event.stopPropagation();
        input.blur();
      });
    });

    root.querySelectorAll('[data-zr-storno-toggle]').forEach((button) => {
      if (!(button instanceof HTMLButtonElement) || button.getAttribute('data-zr-storno-toggle-bound') === '1') {
        return;
      }
      button.setAttribute('data-zr-storno-toggle-bound', '1');

      button.addEventListener('click', () => {
        const detailId = String(button.getAttribute('aria-controls') || '');
        const detail = detailId !== '' ? document.getElementById(detailId) : null;
        if (!(detail instanceof HTMLTableRowElement)) return;
        const willOpen = detail.hidden;
        detail.hidden = !willOpen;
        button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      });
    });
  }

  function bindEnterNavigation(root) {
    const form = root.querySelector('[data-zr-form]');
    if (!(form instanceof HTMLFormElement) || form.getAttribute('data-zr-enter-bound') === '1') {
      return;
    }
    form.setAttribute('data-zr-enter-bound', '1');

    form.addEventListener('keydown', (event) => {
      if (event.key !== 'Enter' || event.shiftKey || event.ctrlKey || event.altKey || event.metaKey) {
        return;
      }

      const target = event.target;
      if (!(target instanceof HTMLElement) || !target.matches(FORM_CONTROL_SELECTOR)) {
        return;
      }

      if (target instanceof HTMLButtonElement) {
        return;
      }

      event.preventDefault();

      const focusables = Array.from(form.querySelectorAll(FORM_CONTROL_SELECTOR))
        .filter((el) => {
          if (!(el instanceof HTMLElement)) return false;
          if (el instanceof HTMLInputElement && el.type === 'hidden') return false;
          if (el instanceof HTMLInputElement && el.readOnly) return false;
          return !el.hasAttribute('disabled') && !el.classList.contains('is-hidden') && el.offsetParent !== null;
        });

      const currentIndex = focusables.indexOf(target);
      if (currentIndex === -1) return;

      const next = focusables[currentIndex + 1];
      if (next instanceof HTMLElement) {
        next.focus();
        if (next instanceof HTMLInputElement) {
          next.select();
        }
      }
    });
  }

  function initOne(root) {
    if (!(root instanceof HTMLElement) || root.getAttribute('data-zr-form-init') === '1') {
      return;
    }
    root.setAttribute('data-zr-form-init', '1');
    const modeForm = getForm(root);
    const formMode = modeForm instanceof HTMLFormElement ? String(modeForm.getAttribute('data-zr-form-mode') || '') : '';
    syncControlReportLink(root);
    syncFinalSavedHeader(root);

    bindMoneyInputs(root);
    bindNoteInput(root);
    bindStornoNotes(root);
    bindEnterNavigation(root);
    bindSubmitCountdown(root);
    bindFinalSubmit(root);
    bindEditFinalButton(root);
    syncWeekdayFromDate(root);
    syncRequiredState(root);
    if (!isReadOnlyForm(root)) {
      syncReportDifference(root);
    }

    const dateInput = root.querySelector('[data-zr-date]');
    if (dateInput instanceof HTMLInputElement || dateInput instanceof HTMLSelectElement) {
      dateInput.addEventListener('change', () => {
        syncWeekdayFromDate(root);
        syncRequiredState(root);
      });
      dateInput.addEventListener('input', () => {
        syncWeekdayFromDate(root);
        syncRequiredState(root);
      });
    }

    const form = root.querySelector('[data-zr-form]');
    if (form instanceof HTMLFormElement) {
      form.addEventListener('submit', (event) => {
        event.preventDefault();
      });
      form.addEventListener('input', () => {
        syncRequiredState(root);
        syncSubmitButton(root);
      });
      form.addEventListener('change', (event) => {
        syncRequiredState(root);
        syncSubmitButton(root);
        const target = event.target;
        if (target instanceof HTMLSelectElement && target.getAttribute('data-zr-reload-pp') === '1') {
          reloadReportPp(root).catch((err) => {
            if (w.alert) w.alert(err && err.message ? err.message : 'Načtení reportu selhalo.');
          });
          return;
        }
        if (!(target instanceof HTMLSelectElement)) return;
        const field = String(target.getAttribute('data-zr-field') || '');
        if (field !== 'oteviral' && field !== 'zaviral') return;

        if (!usesDraftPersistence(root)) return;
        saveDraftAction(root, 'update_user', {
          field,
          value: String(target.value || '')
        }).catch((err) => {
          if (w.alert) w.alert(err && err.message ? err.message : 'Uložení jména selhalo.');
        });
      });
    }
  }

  function initDenniReportForm() {
    document.querySelectorAll('.cb-zadani-reportu, [data-zr-form]').forEach(initOne);
  }

  w.cbSyncReportFormState = function (root) {
    syncRequiredState(root);
    syncSubmitButton(root);
  };
  // Obnovený seznam storen potřebuje handlery i kontrolu nových povinných důvodů.
  document.addEventListener('cb:report-storno-updated', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    bindStornoNotes(form);
    syncRequiredState(form);
    syncSubmitButton(form);
  });
  w.cbPrepocetReportValues = function (root) {
    const target = root instanceof HTMLElement ? root : document.querySelector('[data-zr-form]');
    return target instanceof HTMLElement ? requestReportCalculation(target) : Promise.resolve(null);
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initDenniReportForm);
  } else {
    initDenniReportForm();
  }
  document.addEventListener('cb:main-swapped', initDenniReportForm);
}(window));
