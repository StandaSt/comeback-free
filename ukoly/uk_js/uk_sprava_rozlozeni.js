/* Prehledove matice vsech levelu a vyber zdroje vztahu; na mobilu ukazuje zvoleny sloupec bez zmen prav. */
(() => {
  'use strict';
  const initialized=new WeakSet();
  // Zmena cile pouze vybere sloupec pro mobil; desktop nadale zobrazuje celou matici.
  function targetColumn(pane){
    const value=pane.querySelector('[data-uk-target-level]').value;
    pane.querySelectorAll('[data-uk-target]').forEach(cell=>cell.classList.toggle('is-mobile-target',cell.dataset.ukTarget===value));
  }
  // Vybrany level je osobni stav pohledu, nikdy zmena hierarchie nebo prav.
  function init(){
    document.querySelectorAll('[data-uk-layout]').forEach(form=>{
      if(initialized.has(form))return;initialized.add(form);
      const source=form.querySelector('[data-uk-source-level]'),overview=form.querySelector('[data-uk-overview-select]'),panes=[...form.querySelectorAll('[data-uk-level-pane]')];
      const key='uk-sprava-pohled:'+form.dataset.ukViewer;
      function show(value){
        if(!panes.some(p=>p.dataset.ukLevelPane===value))value=panes[0]?.dataset.ukLevelPane;
        source.value=value;panes.forEach(p=>{p.hidden=p.dataset.ukLevelPane!==value;});
        overview.value=value;
        form.querySelectorAll('[data-uk-level-column]').forEach(cell=>{const selected=cell.dataset.ukLevelColumn===value;cell.classList.toggle('is-mobile-level',selected);cell.classList.toggle('is-selected-level',selected);});
        try{sessionStorage.setItem(key,value);}catch{/* Soukromy rezim muze uloziste zakazat. */}
      }
      let selected=source.value;try{selected=sessionStorage.getItem(key)||selected;}catch{/* Staci vychozi level. */}
      show(selected);panes.forEach(targetColumn);
      source.addEventListener('change',()=>show(source.value));
      overview.addEventListener('change',()=>show(overview.value));
      form.addEventListener('change',event=>{if(event.target.matches('[data-uk-target-level]'))targetColumn(event.target.closest('[data-uk-level-pane]'));});
      form.addEventListener('uk:setting-saved',event=>{
        if(event.detail.typ!=='nazev')return;
        form.querySelectorAll('[data-uk-level-name]').forEach(label=>{if(Number(label.dataset.ukLevelName)===event.detail.level)label.textContent=event.detail.hodnota;});
      });
    });
  }
  document.addEventListener('DOMContentLoaded',init);document.addEventListener('cb:main-swapped',init);
  if(document.readyState!=='loading')init();
})();
