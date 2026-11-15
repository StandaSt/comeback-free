/* Co-Tým: krátký instalační krok oddělený od přihlášení, potvrzení spuštění z ikony a místní QR v menu PC. */
(() => {
  'use strict';
  let installPrompt = null;
  let qrLibrary = null;
  let browserMode = false;
  try { browserMode = sessionStorage.getItem('uk_install_browser') === '1'; } catch (_) { /* Volba zůstane dostupná i bez úložiště. */ }
  const standalone = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const ios = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
  const mobile = () => ios() || navigator.userAgentData?.mobile === true || /Android/.test(navigator.userAgent);

  /** QR knihovna je místní a načítá se jen při skutečně zobrazené nabídce, bez externí služby. */
  async function drawQr(menu) {
    const box = menu.querySelector('[data-uk-install-qr]');
    if (!box || box.childNodes.length || menu.querySelector('[data-uk-install-offer]').hidden) return;
    if (!window.QRCode) {
      qrLibrary ||= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = menu.dataset.qrLib;
        script.onload = resolve;
        script.onerror = () => { script.remove(); qrLibrary = null; reject(new Error('QR kód se nepodařilo načíst. Použijte instalační odkaz.')); };
        document.head.append(script);
      });
      await qrLibrary;
    }
    if (box.childNodes.length) return;
    new window.QRCode(box, {text:new URL(box.dataset.url, location.href).href, width:144, height:144, correctLevel:window.QRCode.CorrectLevel.M});
  }

  /** PC skrývá QR jen podle potvrzení přihlášeného účtu, nikoli podle instalace desktopového prohlížeče. */
  async function refreshMenu(menu) {
    try {
      const response = await fetch(menu.dataset.statusUrl, {credentials:'same-origin', cache:'no-store'});
      if (!response.ok) throw new Error('Stav instalace nelze ověřit.');
      const data = await response.json();
      menu.querySelector('[data-uk-install-offer]').hidden = data.installed === true;
      menu.querySelector('[data-uk-install-another]').hidden = data.installed !== true;
      await drawQr(menu);
    } catch (error) {
      menu.querySelector('[data-uk-install-status]').textContent = error.message;
      // Nedostupný stav nepředstírá dokončenou instalaci; odkaz zůstává přístupný.
    }
  }

  /** Návod funguje ještě před registrací a nikdy nepřenáší pozvánku do QR ani jiné služby. */
  function showGuide(guide) {
    const content = document.querySelector('[data-uk-install-content]');
    if (content) content.hidden = false;
    if (standalone() || guide.dataset.invitation === '1' || browserMode) { guide.hidden = true; return; }
    guide.hidden = !mobile() && guide.dataset.force !== '1';
    // Na telefonu nemícháme instalaci s volbou účtu; pozvánka vede nejdřív na registraci.
    if (content) content.hidden = mobile() && !guide.hidden;
    const text = guide.querySelector('[data-uk-install-instructions]');
    const button = guide.querySelector('[data-uk-install-button]');
    button.hidden = !installPrompt || !mobile() || ios();
    if (ios()) {
      text.textContent = 'V Safari klepněte na Sdílet → Přidat na plochu → Přidat.';
    } else if (mobile()) {
      text.textContent = installPrompt ? 'Klepněte na tlačítko a potvrďte instalaci.' : 'V nabídce Chromu ⋮ klepněte na Nainstalovat aplikaci nebo Přidat na plochu.';
    } else {
      text.textContent = 'Tuto stránku otevřete na telefonu. Průvodce na něm nabídne postup pro jeho systém a prohlížeč.';
    }
  }

  /** Potvrzení je vázané na ověřený účet a CSRF; pouhé povolení oznámení není instalace. */
  async function confirmMobile(guide) {
    if (!standalone() || !mobile() || guide.dataset.authenticated !== '1') return;
    try {
      const response = await fetch(guide.dataset.statusUrl, {method:'POST', credentials:'same-origin', headers:{'Content-Type':'application/json','X-Comeback-Crf':guide.dataset.csrf}, body:JSON.stringify({mobilni_aplikace:true})});
      if (!response.ok) throw new Error('Potvrzení instalace se nepodařilo uložit. Obnovte aplikaci a zkuste to znovu.');
      const data = await response.json();
      if (data.installed !== true) throw new Error('Instalace zatím nebyla potvrzena.');
    } catch (error) {
      guide.hidden = false;
      guide.querySelector('[data-uk-install-result]').textContent = error.message;
    }
  }

  /** Průvodce i menu se připojí jednou; navigace IS může jejich HTML opakovaně vyměnit. */
  function scan() {
    document.querySelectorAll('[data-uk-install-guide]').forEach(guide => {
      if (guide.dataset.ready) return;
      guide.dataset.ready = '1';
      showGuide(guide);
      guide.querySelector('[data-uk-install-continue]').addEventListener('click', () => {
        browserMode = true;
        // Výslovná volba platí pro tuto kartu i při návratu z přihlášení, ale nepotvrzuje instalaci.
        try { sessionStorage.setItem('uk_install_browser', '1'); } catch (_) { /* Bez úložiště platí jen do obnovení stránky. */ }
        showGuide(guide);
      });
      if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register(guide.dataset.sw).catch(() => {
          guide.hidden = false;
          guide.querySelector('[data-uk-install-result]').textContent = 'Příprava aplikace se nepodařila. Zkontrolujte připojení a obnovte stránku.';
        });
      }
      guide.querySelector('[data-uk-install-button]').addEventListener('click', async () => {
        if (!installPrompt) return;
        const prompt = installPrompt;
        installPrompt = null;
        await prompt.prompt();
        await prompt.userChoice;
        showGuide(guide);
      });
      confirmMobile(guide);
    });
    document.querySelectorAll('[data-uk-install-menu]').forEach(menu => {
      if (menu.dataset.ready) return;
      menu.dataset.ready = '1';
      refreshMenu(menu);
    });
  }
  window.addEventListener('beforeinstallprompt', event => {
    // Událost zachytí jen samostatný Co-Tým, nikoli hlavní aplikace IS.
    if (!document.querySelector('[data-uk-install-guide]')) return;
    event.preventDefault();
    installPrompt = event;
    document.querySelectorAll('[data-uk-install-guide]').forEach(showGuide);
  });
  window.addEventListener('appinstalled', () => {
    installPrompt = null;
    document.querySelectorAll('[data-uk-install-guide]').forEach(guide => {
      guide.querySelector('[data-uk-install-button]').hidden = true;
      guide.querySelector('[data-uk-install-instructions]').textContent = 'Co-Tým je přidaný. Spusťte jej z nové ikony na ploše telefonu a přihlaste se.';
    });
  });
  // Otevřený PC převezme potvrzení z telefonu bez nového přihlášení a bez trvalého dotazování skrytých modulů.
  setInterval(() => {
    if (!document.hidden) document.querySelectorAll('[data-uk-install-menu]').forEach(refreshMenu);
  }, 60000);
  window.addEventListener('focus', () => document.querySelectorAll('[data-uk-install-menu]').forEach(refreshMenu));
  document.addEventListener('cb:main-swapped', scan);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
  else scan();
})();
