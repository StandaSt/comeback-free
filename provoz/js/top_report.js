// Panel checkboxů vybírá i více poboček a mění pouze Top report; delegovaná obsluha funguje i po jeho částečné obnově.
(function () {
  'use strict';
  // Výběr Vše a konkrétních poboček je vzájemně výlučný i u manažera bez MAIN.
  document.addEventListener('change', function (event) {
    var form = event.target.closest('[data-top-branches]');
    if (!form || !window.CB_GN_REFRESH) return;
    if (form.dataset.mode === 'multiple') {
      if (event.target.name === 'top_pobocky_all' && event.target.checked) {
        form.querySelectorAll('[name="top_pobocky[]"]').forEach(function (field) { field.checked = false; });
      } else if (event.target.name === 'top_pobocky[]') {
        form.elements.top_pobocky_all.checked = false;
      }
    }
    // Ostatní bloky, pracovní plocha i celá stránka zůstávají beze změny.
    window.CB_GN_REFRESH.refreshBlock('top_report', 'top_pobocky');
  });
  // Kliknutí mimo panel, včetně tlačítka Období, zavře nabídku poboček.
  document.addEventListener('click', function (event) {
    document.querySelectorAll('[data-top-branches] details[open]').forEach(function (panel) {
      if (!panel.contains(event.target)) panel.open = false;
    });
  });
  // Enter v místním filtru nesmí spustit klasické odeslání a navigaci celé stránky.
  document.addEventListener('submit', function (event) {
    if (!event.target.matches('[data-top-branches]')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
  }, true);
}());
