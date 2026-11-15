/* Potvrzeni otevreni nabidky prezije vymenu PP; neprovadi prevzeti ani zmenu odpovednosti. */
(() => {
  'use strict';
  function init() {
    document.querySelectorAll('[data-uk-read]:not([data-uk-read-sent])').forEach(el => {
      el.dataset.ukReadSent='1';
      fetch(el.dataset.endpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-Comeback-Crf':el.dataset.token},body:JSON.stringify({id:Number(el.dataset.ukRead)})}).catch(()=>{delete el.dataset.ukReadSent;});
    });
  }
  document.addEventListener('DOMContentLoaded',init);
  document.addEventListener('cb:main-swapped',init);
  if(document.readyState!=='loading')init();
})();
