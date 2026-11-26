/* Co-Tým eviduje vlastní připojení a předává správu i diagnostiku oznámení společné obnově. */
(() => {
  'use strict';
  /** Kazdy koren inicializuje jen jednou i po navigaci uvnitr IS. */
  async function ukInit(root) {
    if (root.dataset.ukReady) return;
    root.dataset.ukReady = '1';
    const type = root.querySelector('[data-uk-tym-type]');
    if (type) {
      const select = type.form.querySelector('[name="prijemci[]"]');
      const due = type.form.querySelector('[name="termin"]');
      /** Projekt vzdy jeden resitel a povinny termin; server ma stejnou kontrolu. */
      const change = () => {
        const project = type.value === 'projekt';
        const selected = select.selectedOptions[0]?.value;
        select.multiple = !project;
        select.size = project ? 1 : 5;
        if (project) select.value = selected ?? '';
        due.required = project || !!due.max;
      };
      type.addEventListener('change', change); change();
    }
    // Evidenci a push spravuje jen samostatný vstup; vložený modul v IS má vlastní společný shell.
    if (!document.body.classList.contains('uk-tym-app') || !root.dataset.sw || !root.querySelector('.uk-tym-head') || !('serviceWorker' in navigator)) return;
    const panel = root.querySelector('[data-uk-tym-notify]');
    const result = root.querySelector('[data-uk-tym-notify-result]');
    try {
      const workerUrl=new URL(root.dataset.sw,location.href);
      const scope=new URL('./',workerUrl).href;
      const sw = await navigator.serviceWorker.register(workerUrl.href,{scope,updateViaCache:'none'});
      if(sw.scope!==scope)throw new Error('Nesprávný rozsah aplikace Co-Tým.');
      if (!window.isSecureContext) return;
      let token;
      try { token = localStorage.getItem('uk_zarizeni'); } catch (_) { /* Soukromy rezim muze zakazat uloziste. */ }
      if (!/^[a-f0-9]{64}$/.test(token || '')) token = Array.from(crypto.getRandomValues(new Uint8Array(32)), n => n.toString(16).padStart(2, '0')).join('');
      /** Technicka evidence zarizeni nema vliv na identitu IS ani souhlas s push. */
      let firstSave=true;
      const save = async subscription => {
        const permission='Notification' in window ? Notification.permission : 'unsupported';
        const request=()=>fetch(root.dataset.endpoint, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','X-Comeback-Crf':root.dataset.csrf}, body:JSON.stringify({token, subscription,permission,vstup:firstSave})});
        let response=await request();
        // Zrušené připojení ani vlastnictví nepřepisujeme; nový ověřený účet dostane vlastní nový záznam.
        if(response.status===409 && (await response.json()).token_obnovit===true){
          token=Array.from(crypto.getRandomValues(new Uint8Array(32)),n=>n.toString(16).padStart(2,'0')).join('');
          response=await request();
        }
        if (!response.ok) throw new Error('Uložení se nepodařilo. Zkuste to později.');
        firstSave=false;
        try { localStorage.setItem('uk_zarizeni', token); } catch (_) { /* Evidence funguje i po dobu teto session. */ }
      };
      const subscription = await sw.pushManager?.getSubscription();
      // Doklad patří stávajícímu tokenu připojení. Obnovu provádí až společný klient s kontrolou verze.
      await save(null);
      const {create,post}=window.CB_PUSH_OBNOVA;
      const renewal = create({
        root:scope, workerFile:'uk_sw.js', vapid:root.dataset.vapid, label:'Co-Tým',proof:token,
        request:async data=>{
          const saved=await post(root.dataset.renew,root.dataset.csrf,data);
          if(saved.saved&&panel)panel.hidden=true;
          return saved;
        }
      });
      renewal.start();
      // V IS panel vubec neni; uzke okno PC ani dotykovy notebook nejsou mobilni aplikace.
      const mobile = navigator.userAgentData?.mobile || /Android|iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
      const installed = matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
      if (!panel || !mobile || !installed) return;
      if (!('Notification' in window) || !('PushManager' in window)) {
        if (/iPad|iPhone|iPod/.test(navigator.userAgent) && !navigator.standalone) {
          panel.hidden = false; panel.querySelector('span').textContent = 'Pro oznámení přidejte Co-Tým na plochu přes Sdílet → Přidat na plochu.';
          panel.querySelector('[data-uk-tym-enable]').hidden = true;
        }
      } else if (Notification.permission !== 'granted' || !subscription) panel.hidden = false;
      root.querySelector('[data-uk-tym-later]')?.addEventListener('click', () => { panel.hidden = true; });
      root.querySelector('[data-uk-tym-enable]')?.addEventListener('click', async event => {
        event.currentTarget.disabled = true;
        try {
          const saved = await renewal.sync(true);
          if (saved?.saved) panel.hidden = true;
        } catch (error) { result.textContent = error.message; }
        finally { event.currentTarget.disabled = false; }
      });
    } catch (error) {
      // Selhání evidence nezablokuje úkoly, ale nesmí zmizet bez viditelné informace.
      if(result)result.textContent=error.message||'Evidenci zařízení se nepodařilo uložit.';
      if(panel)panel.hidden=false;
      console.error('Co-Tým: evidence zařízení nebyla dokončena.');
    }
  }
  /** Obnovi pouze vlastni modul, bez zasahu do jinych aplikaci. */
  function scan() { document.querySelectorAll('[data-uk-tym]').forEach(ukInit); }
  document.addEventListener('cb:main-swapped', scan);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
  else scan();
})();
