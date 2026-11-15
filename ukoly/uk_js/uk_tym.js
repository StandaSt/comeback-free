/* Co-Tým eviduje vlastní připojení, verze odběrů a pozorované oprávnění; registraci IS ani jiné workery nemění. */
(() => {
  'use strict';
  /** Prevede verejny VAPID klic na binarni tvar pro systemovy push dialog. */
  function ukKlic(value) {
    const text = atob((value + '='.repeat((4 - value.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(text, char => char.charCodeAt(0));
  }
  /** Kazdy koren inicializuje jen jednou i po navigaci uvnitr IS. */
  async function ukInit(root) {
    if (root.dataset.ukReady) return;
    root.dataset.ukReady = '1';
    const type = root.querySelector('[data-uk-tym-type]');
    if (type) {
      const select = type.form.querySelector('[name="prijemci[]"]');
      const due = type.form.querySelector('[name="termin"]');
      /** Projekt vzdy jeden resitel a povinny termin; server ma stejnou kontrolu. */
      const change = () => { const project = type.value === 'projekt'; select.multiple = !project; select.size = project ? 1 : 5; due.required = project || !!due.max; };
      type.addEventListener('change', change); change();
    }
    // Evidenci a push spravuje jen samostatný vstup; vložený modul v IS má vlastní společný shell.
    if (!document.body.classList.contains('uk-tym-app') || !root.dataset.sw || !root.querySelector('.uk-tym-head') || !('serviceWorker' in navigator)) return;
    const panel = root.querySelector('[data-uk-tym-notify]');
    const result = root.querySelector('[data-uk-tym-notify-result]');
    try {
      const workerUrl=new URL(root.dataset.sw,location.href);
      const scope=new URL('./',workerUrl).href;
      const sw = await navigator.serviceWorker.register(workerUrl.href,{scope});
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
      await save(subscription?.toJSON() || null);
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
          const permission = await Notification.requestPermission();
          if (permission !== 'granted') { result.textContent = 'Notifikace můžete povolit později v nastavení prohlížeče.'; return; }
          if (!root.dataset.vapid) throw new Error('Oznámení zatím nejsou připravena.');
          const sub = await sw.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:ukKlic(root.dataset.vapid)});
          await save(sub.toJSON()); panel.hidden = true;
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
