/* Diagnostika zařízení a okamžitá volba Automaticky / Mobil / PC při nejasném rozpoznání v přihlašovacích modálech; nikdy neověřuje registraci telefonu. */
(() => {
  'use strict';
  if (window.CB_ZARIZENI) return;
  const key='cb-zobrazeni-zarizeni-v1';
  const choices=['auto','mobil','pc'],controls=new Set();
  let preference='auto',hints={},profile='',storageSaved=true;
  try { const saved=localStorage.getItem(key);if(choices.includes(saved))preference=saved; } catch(_) { /* Zakázané úložiště nesmí blokovat aplikaci. */ }
  // Náhodný profil pomáhá spojit diagnostiku při změně UA; jeho smazání ani podvržení neudělí přístup.
  try {
    profile=localStorage.getItem('cb-diagnostika-profil-v1')||'';
    if(!/^[a-f0-9]{32}$/.test(profile)){
      profile=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
      localStorage.setItem('cb-diagnostika-profil-v1',profile);
    }
  } catch(_) { profile=''; }
  const media=query=>window.matchMedia(query).matches;
  // Kombinace ovládání zachytí i Android s desktopovým Linux UA; samotný dotyk nestačí (např. notebook).
  function info(){
    const ua=navigator.userAgent||'',touch=Number(navigator.maxTouchPoints||0)>0;
    const coarse=media('(pointer:coarse)'),hover=media('(hover:hover)');
    // Výslovné mobilní hlášení má přednost; běžné desktopové hlášení s myší nevyžaduje dotaz uživateli.
    const clearMobile=!!navigator.userAgentData?.mobile||/Android|iPhone|iPad|iPod/.test(ua)||(/Macintosh/.test(ua)&&navigator.maxTouchPoints>1);
    const clearPc=!clearMobile&&(/Windows NT|CrOS/.test(ua)||(/X11|Macintosh/.test(ua)&&hover&&!coarse));
    const uncertain=!clearMobile&&!clearPc;
    const automatic=clearMobile||(!/Windows|CrOS/.test(ua)&&touch&&coarse&&!hover);
    // Uložená oprava patří jen nejasnému případu; jasné mobilní/desktopové hlášení ruční volbu nepotřebuje.
    const selected=uncertain?preference:'auto';
    const brands=value=>Array.isArray(value)?value.slice(0,16).map(b=>String(b.brand)+' '+String(b.version)).join('; '):'';
    return {v:1,typ:selected==='auto'?(automatic?'mobil':'pc'):selected,volba:selected,nejiste:uncertain,
      zdroj:selected!=='auto'?'uzivatel':automatic?'prohlizec_a_ovladani':'prohlizec',
      screen_w:Math.round(screen.width),screen_h:Math.round(screen.height),
      viewport_w:Math.round(innerWidth),viewport_h:Math.round(innerHeight),
      is_touch:touch?1:0,touch_points:Math.min(100,Number(navigator.maxTouchPoints||0)),
      coarse:coarse?1:0,hover:hover?1:0,
      profil:profile,platforma:String(hints.platform||navigator.userAgentData?.platform||navigator.platform||'').slice(0,80),
      platforma_verze:hints.platformVersion||'',model:hints.model||'',architektura:hints.architecture||'',bitnost:hints.bitness||'',
      ua_mobile:typeof navigator.userAgentData?.mobile==='boolean'?(navigator.userAgentData.mobile?1:0):null,
      prohlizece:brands(hints.fullVersionList||navigator.userAgentData?.brands),vendor:navigator.vendor||'',
      form_factors:Array.isArray(hints.formFactors)?hints.formFactors.slice(0,8).join(', '):'',
      avail_w:screen.availWidth,avail_h:screen.availHeight,color_depth:screen.colorDepth,pixel_depth:screen.pixelDepth,
      dpr:devicePixelRatio,orientace:screen.orientation?.type||'',uhel:screen.orientation?.angle??null,
      visual_w:window.visualViewport?Math.round(visualViewport.width):null,visual_h:window.visualViewport?Math.round(visualViewport.height):null,
      visual_scale:window.visualViewport?.scale??null,any_coarse:media('(any-pointer:coarse)')?1:0,any_hover:media('(any-hover:hover)')?1:0,
      jadra:navigator.hardwareConcurrency??null,pamet_gb:navigator.deviceMemory??null,
      jazyky:(navigator.languages||[]).slice(0,10).join(', '),casove_pasmo:Intl.DateTimeFormat().resolvedOptions().timeZone||'',
      cookies:navigator.cookieEnabled?1:0,standalone:media('(display-mode:standalone)')||navigator.standalone===true?1:0};
  }
  // Volba patří konkrétnímu prohlížeči na tomto webu, nikoli účtu nebo jeho bezpečnostnímu zařízení.
  function setPreference(value){
    if(!choices.includes(value))return false;
    preference=value;storageSaved=true;
    try { if(value==='auto')localStorage.removeItem(key);else localStorage.setItem(key,value); } catch(_) { storageSaved=false; }
    changed();return storageSaved;
  }
  // Změna rozměrů při rozložení telefonu i změna volby v jiné kartě se projeví bez reloadu.
  function changed(){
    const data=info();
    document.documentElement.classList.toggle('cb-device-mobile',data.typ==='mobil');
    document.documentElement.classList.toggle('cb-device-pc',data.typ==='pc');
    for(const control of controls){if(control.host.isConnected)control.update();else controls.delete(control);}
    window.dispatchEvent(new CustomEvent('cb-zarizeni-change',{detail:data}));
  }
  // Přepínač je pouze u nejasné identifikace; přepínání upravuje CSS bez odeslání nebo restartu přihlášení.
  function mount(host){
    if(!host||host.querySelector('[data-cb-device-choice]'))return;
    const label=document.createElement('label'),select=document.createElement('select'),text=document.createElement('span');
    label.style.cssText='display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;min-height:44px';
    select.dataset.cbDeviceChoice='1';select.setAttribute('aria-label','Zobrazení zařízení');
    select.style.cssText='width:auto;min-width:140px;min-height:44px;margin:0;padding:6px 8px;font-size:16px;border:1px solid #9ca3af;border-radius:8px;background:#fff;color:#111827';
    for(const [value,title]of [['auto','Automaticky'],['mobil','Mobil'],['pc','PC']]){const option=document.createElement('option');option.value=value;option.textContent=title;select.append(option);}
    text.textContent='Zobrazení zařízení';label.append(text,select);
    const note=document.createElement('small');note.style.cssText='display:block;line-height:1.4;margin:0 0 10px';
    const update=()=>{host.hidden=!info().nejiste;select.value=preference;note.textContent=storageSaved
      ?'Zařízení se nepodařilo jednoznačně rozpoznat. Změna se projeví ihned a uloží pro tento prohlížeč.'
      :'Úložiště prohlížeče není dostupné. Volba platí pouze do obnovení stránky.';};
    select.addEventListener('change',()=>setPreference(select.value));
    host.append(label,note);controls.add({host,update});update();
  }
  window.CB_ZARIZENI=Object.freeze({info,setPreference,mount});
  window.addEventListener('resize',changed,{passive:true});
  for(const query of ['(pointer:coarse)','(hover:hover)'])window.matchMedia(query).addEventListener('change',changed);
  window.addEventListener('storage',event=>{if(event.key===key||event.key===null){preference=choices.includes(event.newValue)?event.newValue:'auto';storageSaved=true;changed();}});
  changed();
  // Podrobnosti může prohlížeč odmítnout nebo omezit. Jejich načítání nikdy nezdržuje odeslání formuláře.
  try { navigator.userAgentData?.getHighEntropyValues?.(['model','architecture','bitness','platformVersion','fullVersionList','formFactors']).then(value=>{hints=value;changed();}).catch(()=>{}); } catch(_) {}
})();
