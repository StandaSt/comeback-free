/* Účel: Ovládá náhled týdne a rozlišuje čtecí vstup od potvrzení zveřejnění; samotné otevření ani zavření nic neukládá. Funguje i po částečné navigaci IS. */
(function () {
  'use strict';
  // Panely i ovladače hledáme jen uvnitř konkrétního dialogu, nikoli napříč jinými týdny.
  function select(dialog, value) {
    dialog.querySelectorAll('[data-smeny-preview-tab]').forEach(function (tab) {
      var active=tab.dataset.smenyPreviewTab===value;
      tab.setAttribute('aria-selected',String(active)); tab.tabIndex=active?0:-1;
    });
    dialog.querySelectorAll('[data-smeny-preview-panel]').forEach(function (panel) {
      panel.hidden=panel.dataset.smenyPreviewPanel!==value;
    });
  }
  // Delegace preklopi pouze rezim dialogu; zapis odesle az zelene potvrzovaci tlacitko.
  document.addEventListener('click',function (event) {
    var target=event.target instanceof Element ? event.target : null;
    if (!target) return;
    var opener=target.closest('[data-smeny-preview-open]');
    if (opener) {
      var dialog=document.getElementById(opener.getAttribute('aria-controls'));
      if (!(dialog instanceof HTMLDialogElement) || !dialog.hasAttribute('data-smeny-week-preview') || dialog.open) return;
      var publish=opener.hasAttribute('data-smeny-preview-publish');
      var heading=dialog.querySelector('[data-smeny-preview-title]');
      var form=dialog.querySelector('[data-smeny-preview-publish-form]');
      if (heading) heading.textContent=publish?'Přehled týdne před zveřejněním':'Náhled týdne';
      if (form) form.hidden=!publish;
      dialog.showModal();
      if (window.CB_TOOLTIP) window.CB_TOOLTIP.init(dialog);
      return;
    }
    var preview=target.closest('[data-smeny-week-preview]');
    if (!preview) return;
    if (target.closest('[data-smeny-preview-close]')) preview.close();
    var tab=target.closest('[data-smeny-preview-tab]');
    if (tab) select(preview,tab.dataset.smenyPreviewTab);
  });
  // Šipky a Home/End drží standardní klávesnicové ovládání záložek; Escape zavírá nativní dialog.
  document.addEventListener('keydown',function (event) {
    var tab=event.target instanceof Element ? event.target.closest('[data-smeny-preview-tab]') : null;
    if (!tab || !['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
    var dialog=tab.closest('[data-smeny-week-preview]');
    var tabs=Array.from(dialog.querySelectorAll('[data-smeny-preview-tab]'));
    var index=event.key==='Home'?0:event.key==='End'?tabs.length-1:(tabs.indexOf(tab)+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;
    event.preventDefault(); select(dialog,tabs[index].dataset.smenyPreviewTab); tabs[index].focus();
  });
  // Před navigací uvolníme top layer; odpojený dialog nesmí držet fokus ani blokovat další stránku.
  document.addEventListener('cb:main-before-load',function () {
    document.querySelectorAll('[data-smeny-week-preview][open]').forEach(function (dialog) { dialog.close(); });
  });
}());
