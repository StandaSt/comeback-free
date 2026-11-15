/* Okamzita navigace kalendare od listopadu 2026, vyber dne a editor s vlastni 24hodinovou pripominkou. */
(() => {
  'use strict';
  const rootOf = el => el.closest('[data-uk-kalendar]');
  const field = (form, name) => form.elements.namedItem(name);
  function error(form, text) {
    const box = form.querySelector('[data-uk-form-error]');
    if (box) { box.textContent = text; box.hidden = !text; }
  }
  // Zmena dne upravuje pouze existujici panely; nepouziva kotvu, ktera by skocila pod kalendar.
  function selectDay(root, day, remember = true) {
    if (!root.querySelector('[data-uk-day="' + day + '"]')) return;
    root.dataset.day = day;
    root.querySelectorAll('[data-uk-day]').forEach(el => el.setAttribute('aria-pressed', String(el.dataset.ukDay === day)));
    root.querySelectorAll('[data-uk-agenda]').forEach(el => { el.hidden = el.dataset.ukAgenda !== day; });
    root.querySelector('[data-uk-day-title]').textContent = 'Program ' + new Intl.DateTimeFormat('cs-CZ').format(new Date(day + 'T12:00:00'));
    if (remember) history.replaceState(history.state, '', location.pathname + location.search + '#uk-day-' + day);
  }
  function toggle(form) {
    const all = field(form, 'celodenni').checked;
    form.querySelector('[data-uk-times]').hidden = all;
    field(form, 'cas_od').required = !all; field(form, 'cas_do').required = !all;
    const one = field(form, 'udalost').value && field(form, 'rozsah').value === 'jeden';
    form.querySelector('[data-uk-exception-note]').hidden = !form._event || !form._event.vyjimky_pocet || Boolean(one);
    const repeat = field(form, 'opakovani'); repeat.disabled = form.dataset.extended !== '1' || Boolean(one);
    form.querySelector('[data-uk-repeat-fields]').hidden = repeat.disabled || repeat.value === 'zadne';
    form.querySelector('[data-uk-weekdays]').hidden = repeat.value !== 'tydne';
    const privateEvent = field(form, 'soukrome').checked;
    const people = form.querySelector('[data-uk-participants]'); people.hidden = privateEvent;
    people.querySelectorAll('select').forEach(el => { el.disabled = privateEvent; });
    if (window.CB_UK_UCASTNICI) window.CB_UK_UCASTNICI.sync(form);
    const choice = form.querySelector('[data-uk-lead-choice]');
    form.querySelector('[data-uk-lead-custom]').hidden = choice.value !== 'vlastni';
    if (choice.value !== 'vlastni') field(form, 'predstih_minut').value = choice.value;
  }
  function fill(form, data) {
    ['nazev', 'popis'].forEach(name => { field(form, name).value = data[name] || ''; });
    field(form, 'datum_od').value = data.zacatek.slice(0, 10);
    field(form, 'cas_od').value = data.zacatek.slice(11, 16);
    let end = data.konec;
    if (Number(data.celodenni)) {
      const d = new Date(end.slice(0, 10) + 'T12:00:00'); d.setDate(d.getDate() - 1);
      end = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0') + end.slice(10);
    }
    field(form, 'datum_do').value = end.slice(0, 10); field(form, 'cas_do').value = end.slice(11, 16);
    field(form, 'celodenni').checked = Boolean(Number(data.celodenni));
    field(form, 'soukrome').checked = Boolean(Number(data.soukrome));
    const rule = typeof data.opakovani === 'string' ? JSON.parse(data.opakovani || 'null') : data.opakovani;
    field(form, 'opakovani').value = rule ? rule.typ : 'zadne';
    field(form, 'interval').value = rule ? rule.interval : 1;
    field(form, 'opakovani_do').value = rule && rule.do || '';
    form.querySelectorAll('[name="dny[]"]').forEach(el => { el.checked = Boolean(rule && rule.dny.includes(Number(el.value))); });
    const ids = (data.prijemci || []).map(Number);
    Array.from(field(form, 'prijemci[]').options).forEach(option => { option.selected = ids.includes(Number(option.value)); });
    const lead = data.predstih_minut == null ? -2 : Number(data.predstih_minut);
    const choice = form.querySelector('[data-uk-lead-choice]');
    choice.value = Array.from(choice.options).some(option => option.value === String(lead)) ? String(lead) : 'vlastni';
    field(form, 'predstih_minut').value = lead;
    toggle(form);
  }
  function open(root, data = null) {
    const dialog = root.querySelector('[data-uk-event-dialog]'), form = dialog.querySelector('form');
    if (form.dataset.busy) return;
    form.querySelectorAll('[data-uk-extra]').forEach(el => el.remove());
    form.reset(); error(form, ''); delete form.dataset.saved;
    form.querySelectorAll('button').forEach(el => { el.disabled = false; });
    form.dataset.extended = field(form, 'celodenni').disabled ? '0' : '1';
    form._event = data;
    field(form, 'klient_id').value = Array.from(crypto.getRandomValues(new Uint8Array(18)), n => n.toString(16).padStart(2, '0')).join('');
    field(form, 'udalost').value = data ? data.id : '';
    field(form, 'verze').value = data ? data.verze : '';
    field(form, 'vyskyt').value = data ? data.vyskyt : '';
    form.action = data ? form.dataset.edit : form.dataset.create;
    field(form, 'rozsah').value = data && data.opakovani ? 'jeden' : 'vse';
    form.querySelector('[data-uk-scope-wrap]').hidden = !data || !data.opakovani;
    form.querySelector('[data-uk-event-cancel]').hidden = !data;
    form.querySelector('[data-uk-event-save]').textContent = data ? 'Uložit změny' : 'Vytvořit událost';
    dialog.querySelector('h2').textContent = data ? 'Úprava události' : 'Vložení události';
    fill(form, data || { zacatek: root.dataset.day + ' 10:00:00', konec: root.dataset.day + ' 11:00:00', prijemci: [], predstih_minut: form.dataset.extended === '1' ? 1440 : -2 });
    // U vyjimky jsou puvodni ucastnici mimo aktualni adresar viditelni, aby je otevreni samo neodebralo.
    if (data) for (const id of data.prijemci || []) {
      const select = field(form, 'prijemci[]');
      if (!Array.from(select.options).some(o => o.value === String(id))) { const option = new Option('Účastník #' + id, String(id), true, true); option.dataset.ukExtra = '1'; select.add(option); }
    }
    toggle(form); dialog.showModal(); field(form, 'nazev').focus({ preventScroll: true });
  }
  // Stejna cesta obnovuje ulozenou udalost i volbu obdobi; starsi odpoved nesmi prepsat novejsi filtr.
  async function refresh(root, selection = null) {
    root._calendarLoad?.abort();
    const control = new AbortController(); root._calendarLoad = control;
    const selected = selection || { month: root.dataset.month, person: root.dataset.person, day: root.dataset.day };
    const focusName = selection && root.querySelector('[data-uk-calendar-filter]')?.contains(document.activeElement) ? document.activeElement.name : null;
    const url = new URL(root.dataset.refresh, location.href);
    url.searchParams.set('mesic', selected.month); url.searchParams.set('osoba', selected.person); url.searchParams.set('den', selected.day);
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' }, signal: control.signal });
    const failed = selection ? 'Kalendář se nepodařilo načíst. Zkuste volbu znovu.' : 'Změna byla uložena, ale kalendář se nepodařilo obnovit. Obnovte stránku.';
    if (!response.ok) throw new Error(failed);
    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
    const replacement = doc.querySelector('[data-uk-kalendar]');
    if (!replacement) throw new Error(failed);
    if (!root.isConnected || root._calendarLoad !== control) return;
    const dialog = root.querySelector('dialog[open]'); if (dialog) dialog.close();
    root.replaceWith(replacement);
    if (selection) {
      const address = new URL(location.href); address.searchParams.set('m', 'ukoly'); address.searchParams.set('page', 'kalendar');
      address.searchParams.set('mesic', replacement.dataset.month); address.searchParams.set('osoba', replacement.dataset.person); address.searchParams.set('den', replacement.dataset.day);
      address.hash = 'uk-day-' + replacement.dataset.day; history.replaceState(history.state, '', address);
    }
    init();
    if (focusName) replacement.querySelector('[data-uk-calendar-filter]').elements.namedItem(focusName)?.focus({ preventScroll: true });
  }
  // Filtr uchova den v mesici, pokud existuje, a nikdy nenabidne obdobi pred spustenim kalendare.
  async function navigate(root, month, person) {
    month = month < root.dataset.minMonth ? root.dataset.minMonth : month;
    // Navrat na stejnou volbu nesmi vymenit DOM a spolknout soubezne kliknuti na den.
    if (month === root.dataset.month && String(person) === root.dataset.person) { root._calendarLoad?.abort(); root.querySelector('[data-uk-calendar-error]').hidden = true; return; }
    const last = new Date(Number(month.slice(0, 4)), Number(month.slice(5)), 0).getDate();
    const day = month + '-' + String(Math.min(Number(root.dataset.day.slice(8)), last)).padStart(2, '0');
    const box = root.querySelector('[data-uk-calendar-error]'); box.hidden = true;
    try { await refresh(root, { month, person, day }); }
    catch (e) { if (e.name !== 'AbortError' && root.isConnected) { box.textContent = e.message; box.hidden = false; } }
  }
  async function save(form, cancel = false) {
    if (form.dataset.busy || form.dataset.saved) return;
    const root = rootOf(form); error(form, '');
    if (!cancel && !form.reportValidity()) return;
    form.dataset.busy = '1';
    const buttons = Array.from(form.querySelectorAll('button')); buttons.forEach(el => { el.disabled = true; });
    try {
      const data = new FormData(form);
      // Jedina vyjimka nema vlastni opakovani, pravidlo serie zustava beze zmeny.
      if (data.get('udalost') && data.get('rozsah') === 'jeden') data.set('opakovani', 'zadne');
      const response = await fetch(cancel ? form.dataset.cancel : form.action, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Comeback-Crf': data.get('cb_crf') }, body: data });
      const result = await response.json();
      if (!response.ok || !result.ok) { const e = new Error(result.error || result.err || 'Uložení se nezdařilo.'); e.expected = true; throw e; }
      form.dataset.saved = '1'; await refresh(root);
    } catch (e) { error(form, form.dataset.saved || e.expected ? e.message : 'Nepodařilo se potvrdit uložení. Údaje zůstávají ve formuláři; můžete pokus opakovat.'); }
    finally { delete form.dataset.busy; buttons.forEach(el => { el.disabled = Boolean(form.dataset.saved); }); }
  }
  document.addEventListener('click', event => {
    const arrow = event.target.closest('[data-uk-calendar-month]');
    if (arrow && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) { event.preventDefault(); const root = rootOf(arrow); navigate(root, arrow.dataset.ukCalendarMonth, root.dataset.person); return; }
    const el = event.target.closest('button'); if (!el) return; const root = rootOf(el); if (!root) return;
    if (el.matches('[data-uk-day]')) selectDay(root, el.dataset.ukDay);
    if (el.matches('[data-uk-edit-event]')) open(root, JSON.parse(el.dataset.ukEditEvent));
    if (el.matches('[data-uk-dialog-close]') && !root.querySelector('[data-uk-event-form]').dataset.busy) root.querySelector('[data-uk-event-dialog]').close();
    if (el.matches('[data-uk-event-cancel]')) {
      const form = el.closest('form'), scope = field(form, 'rozsah').selectedOptions[0].textContent;
      if (window.confirm('Zrušit událost? Rozsah: ' + scope + '.')) save(form, true);
    }
  });
  document.addEventListener('dblclick', event => { const el = event.target.closest('[data-uk-day]'); if (el) { selectDay(rootOf(el), el.dataset.ukDay); open(rootOf(el)); } });
  document.addEventListener('change', event => {
    const filter = event.target.closest('[data-uk-calendar-filter]');
    if (filter) {
      const year = field(filter, 'rok'), month = field(filter, 'mesic_cislo');
      if (!year.reportValidity()) return;
      Array.from(month.options).forEach(option => { option.disabled = Number(year.value) === 2026 && Number(option.value) < 11; });
      if (Number(year.value) === 2026 && Number(month.value) < 11) month.value = '11';
      field(filter, 'mesic').value = year.value + '-' + String(month.value).padStart(2, '0');
      navigate(rootOf(filter), field(filter, 'mesic').value, field(filter, 'osoba').value); return;
    }
    const personal = event.target.closest('form');
    if (personal && personal.querySelector('[data-uk-personal-lead]')) {
      const choice = personal.querySelector('[data-uk-personal-lead]');
      personal.querySelector('[data-uk-personal-custom]').hidden = choice.value !== 'vlastni';
      field(personal, 'predstih_minut').value = choice.value === 'vlastni' ? field(personal, 'predstih_vlastni').value : choice.value;
    }
    const form = event.target.closest('[data-uk-event-form]'); if (!form) return;
    if (event.target.name === 'rozsah' && form._event) {
      const original = form._event;
      if (event.target.value === 'vse') fill(form, original.editor_serie);
      else {
        const data = { ...original };
        if (event.target.value === 'dalsi') {
          const rule = typeof original.opakovani === 'string' ? JSON.parse(original.opakovani) : original.opakovani;
          data.opakovani = rule;
        }
        fill(form, data);
      }
    }
    if (event.target.name === 'opakovani' && event.target.value === 'tydne' && !form.querySelector('[name="dny[]"]:checked')) {
      const day = new Date(field(form, 'datum_od').value + 'T12:00:00').getDay() || 7;
      form.querySelector('[name="dny[]"][value="' + day + '"]').checked = true;
    }
    toggle(form);
  });
  document.addEventListener('submit', event => { const filter = event.target.closest('[data-uk-calendar-filter]'); if (filter) { event.preventDefault(); field(filter, 'rok').dispatchEvent(new Event('change', { bubbles: true })); return; } const form = event.target.closest('[data-uk-calendar-form]'); if (form) { event.preventDefault(); save(form); } });
  document.addEventListener('cancel', event => { if (event.target.matches('[data-uk-event-dialog]') && event.target.querySelector('form').dataset.busy) event.preventDefault(); }, true);
  // Pri vymene pracovni plochy uvolnime modalni vrstvu stejne jako ostatni nativni dialogy IS.
  document.addEventListener('cb:main-before-load', () => document.querySelectorAll('[data-uk-event-dialog][open]').forEach(d => d.close()));
  function init() {
    document.querySelectorAll('[data-uk-kalendar]').forEach(root => {
      const match = location.hash.match(/^#uk-day-(\d{4}-\d{2}-\d{2})$/);
      selectDay(root, match ? match[1] : root.dataset.day, false);
    });
  }
  document.addEventListener('DOMContentLoaded', init); document.addEventListener('cb:main-swapped', init);
  if (document.readyState !== 'loading') init();
})();
