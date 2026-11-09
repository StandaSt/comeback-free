/* Skutečné ovládání šesti agend IS: otevření, navigace, hledání, změny ovládání a odeslání formuláře bez jeho obsahu. */
(() => {
  'use strict';
  if(window.CB_CINNOST_MODULY)return;window.CB_CINNOST_MODULY=true;
  const boot=window.CB_CINNOST_KONTEXT||{},sent=new WeakMap();let lastModule='',queued=false;
  // ID stránky a endpoint pocházejí z katalogu serveru; odmítnuté/neznámé stránky se nezaměňují za přehled.
  function context(target){
    const root=target?.closest?.('[data-module][data-page]');if(!root||!root.isConnected)return null;
    const module=root.dataset.module,config=boot.moduly?.[module],page=config?.stranky?.[root.dataset.page];
    if(!page||!boot.owner)return null;return {root,module,page,url:config.url,owner:boot.owner};
  }
  // Odesíláme jen druh události a ID stránky, nikdy hodnoty polí, text hledání nebo tokeny.
  function record(c,action){if(c)window.CB_CINNOST?.zapsatKontext(c,action,{id_stranka:c.page});}
  function scan(){
    queued=false;
    for(const root of document.querySelectorAll('.pp[data-module][data-page]')){
      const c=context(root);if(!c||!root.getClientRects().length||sent.get(root)===c.page)continue;
      sent.set(root,c.page);if(lastModule!==c.module){record(c,1);lastModule=c.module;}record(c,2);
    }
  }
  function schedule(){if(!queued){queued=true;queueMicrotask(scan);}}
  document.addEventListener('change',e=>{
    const c=context(e.target);if(!c||!e.target.matches('input,select,textarea')||e.target.type==='password'||e.target.type==='hidden')return;
    record(c,e.target.closest('.filter-row,.hc_filtry,.filters,[data-filter]')?60002:60001);
  });
  document.addEventListener('search',e=>record(context(e.target),19));
  document.addEventListener('submit',e=>{const c=context(e.target);if(c){record(c,11);window.CB_CINNOST?.flush(true);}});
  // Odkaz menu lze přiřadit pouze již povolené stránce v serverovém katalogu, bez změny cíle odkazu.
  document.addEventListener('click',e=>{
    const link=e.target.closest?.('#cb-main-menu a[href]');if(!link)return;
    const u=new URL(link.href,location.href),module=u.searchParams.get('m'),config=boot.moduly?.[module];
    const page=config?.stranky?.[u.searchParams.get('page')||'prehled'];
    if(page)record({module,page,url:config.url,owner:boot.owner},18);
  });
  new MutationObserver(schedule).observe(document.body,{subtree:true,childList:true,attributes:true,attributeFilter:['data-page']});
  scan();
})();
