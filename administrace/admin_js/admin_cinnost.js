/* Účel: Otevírá autorizované detaily historie a skupiny Systémového přehledu kliknutím na řádek i klávesnicí a odesílá volbu počtu řádků. */
(function () {
  'use strict';
  // Změna počtu řádků odešle stejné filtry od první stránky přes společnou navigaci modulu.
  document.addEventListener('change', function (event) {
    if (event.target.matches?.('[data-dh-page-size]')) event.target.form?.requestSubmit();
  });
  // Celý hlavní řádek přepíná jen svůj sousední detail; ostatní otevřené akce zůstávají rozbalené.
  function toggleSystemRow(event) {
    var row=event.target.closest?.('[data-dh-toggle]');
    if (!row || !row.closest('.dh_panel')) return;
    if (event.type==='keydown' && (event.target!==row || !['Enter',' '].includes(event.key))) return;
    if (event.type==='click' && window.getSelection()?.toString()) return;
    var detail=document.getElementById(row.dataset.dhToggle);
    if (!detail || detail.previousElementSibling!==row) return;
    event.preventDefault();
    detail.hidden=!detail.hidden;
    row.setAttribute('aria-expanded',String(!detail.hidden));
    row.querySelector('button[aria-controls]')?.setAttribute('aria-expanded',String(!detail.hidden));
  }
  document.addEventListener('click',toggleSystemRow);
  document.addEventListener('keydown',toggleSystemRow);
  // Delegování funguje i po výměně pracovní plochy; dotaz i přepnutí zůstávají uvnitř aktuálního přehledu.
  document.addEventListener('click', function (event) {
    var button=event.target.closest?.('[data-nc-toggle]');
    if (!button) return;
    var root=button.closest('[data-nc-prehled]');
    var row=document.getElementById(button.dataset.ncToggle);
    if (!root || !row || !root.contains(row)) return;
    row.hidden=!row.hidden;
    root.querySelectorAll('[data-nc-toggle]').forEach(function (toggle) {
      if (toggle.dataset.ncToggle===row.id) toggle.setAttribute('aria-expanded',String(!row.hidden));
    });
  });
}());
