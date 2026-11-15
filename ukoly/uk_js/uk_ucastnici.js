/* Filtry pracovnich skupin a checkboxy jmen; filtr neztraci vyber ani nemeni serverova opravneni. */
(() => {
  'use strict';
  // Kanonickym vyberem zustava select pouzivany editorem i FormData; viditelne checkboxy jej pouze ovladaji.
  function sync(form) {
    const picker = form.querySelector('[data-uk-participant-picker]'); if (!picker) return;
    const select = picker.querySelector('[data-uk-participant-values]');
    const filters = Array.from(picker.querySelectorAll('[data-uk-participant-filter]'));
    const groups = filters.filter(el => el.checked).map(el => el.dataset.ukParticipantFilter);
    const options = Array.from(select.options), ids = new Set(options.map(o => o.value));
    // Historicky ucastnik muze byt mimo aktualni adresar. Editor jej nesmi pouhym otevrenim odebrat.
    picker.querySelectorAll('[data-uk-participant-row]').forEach(row => { if (!ids.has(row.dataset.ukParticipantRow)) row.remove(); });
    for (const option of options) {
      let row = Array.from(picker.querySelectorAll('[data-uk-participant-row]')).find(el => el.dataset.ukParticipantRow === option.value);
      if (!row) {
        row = document.createElement('label'); row.className = 'uk-check uk-participant-person'; row.dataset.ukParticipantRow = option.value;
        const check = document.createElement('input'); check.type = 'checkbox'; check.dataset.ukParticipantPerson = option.value;
        const text = document.createElement('span'); text.textContent = option.textContent;
        row.append(check, text); picker.querySelector('[data-uk-participant-grid]').append(row);
      }
      row.querySelector('input').checked = option.selected; row.querySelector('input').disabled = select.disabled;
      row.hidden = !groups.includes('all') && !groups.includes(option.dataset.ukGroup || 'other');
    }
    filters.forEach(el => { el.disabled = select.disabled; });
    const selected = options.filter(o => o.selected).length;
    const shown = Array.from(picker.querySelectorAll('[data-uk-participant-row]')).filter(el => !el.hidden);
    const hiddenSelected = options.filter(o => o.selected && !groups.includes('all') && !groups.includes(o.dataset.ukGroup || 'other')).length;
    picker.querySelector('[data-uk-participant-count]').textContent = 'Vybráno: ' + selected + (hiddenSelected ? ' (mimo filtr: ' + hiddenSelected + ')' : '');
    picker.querySelector('[data-uk-participant-empty]').hidden = shown.length > 0;
  }
  document.addEventListener('change', event => {
    const picker = event.target.closest('[data-uk-participant-picker]'); if (!picker) return;
    const filter = event.target.dataset.ukParticipantFilter;
    if (filter) {
      if (filter === 'all' && event.target.checked) picker.querySelectorAll('[data-uk-participant-filter]:not([data-uk-participant-filter="all"])').forEach(el => { el.checked = false; });
      else if (filter !== 'all' && event.target.checked) picker.querySelector('[data-uk-participant-filter="all"]').checked = false;
    }
    const id = event.target.dataset.ukParticipantPerson;
    if (id) { const option = Array.from(picker.querySelector('select').options).find(o => o.value === id); if (option) option.selected = event.target.checked; }
    sync(picker.closest('form'));
  });
  document.addEventListener('reset', event => { if (event.target.querySelector('[data-uk-participant-picker]')) queueMicrotask(() => sync(event.target)); });
  // Volani po naplneni editoru zahrne i hodnoty doplnene bez udalosti change.
  window.CB_UK_UCASTNICI = { sync };
  function init() { document.querySelectorAll('form[data-uk-event-form]').forEach(sync); }
  document.addEventListener('DOMContentLoaded', init); document.addEventListener('cb:main-swapped', init);
  if (document.readyState !== 'loading') init();
})();
