/* Obnovuje dříve povolený mobilní odběr IS, Co-Linku a Co-Týmu a sdílí rozpoznání zařízení s workerem. */
(() => {
  'use strict';
  const context=typeof window==='undefined'?self:window;

  // Rozhodnutí platí jen pro automatickou obnovu. Typ zařízení nikdy nenahrazuje ověřenou registraci na serveru.
  const ua=navigator.userAgent||'';
  const platform=navigator.userAgentData?.platform||navigator.platform||'';
  const mobile=!!navigator.userAgentData?.mobile||/Android|iPhone|iPad|iPod/i.test(ua+' '+platform)||/^iOS$/i.test(platform);
  const desktop=!mobile&&/Windows|\bWin(?:32|64)\b|Chrome\s*OS|CrOS/i.test(ua+' '+platform);
  const mobilePage=mobile||(!desktop&&typeof window!=='undefined'&&(
    (/Macintosh/i.test(ua)||/^Mac/i.test(platform))&&navigator.maxTouchPoints>1
    || (!navigator.userAgentData?.platform&&navigator.maxTouchPoints>0
      &&window.matchMedia?.('(pointer: coarse)')?.matches&&!window.matchMedia?.('(hover: hover)')?.matches)
  ));

  // Worker nevidí dotykové ovládání. U nejasného UA (např. iPad v režimu PC) si přečte rozhodnutí mobilní stránky.
  async function mobileInWorker(root){
    if(mobile||desktop)return mobile;
    try{return !!(await context.caches?.match(new URL('cb-push-mobile-context',root).href,{cacheName:'cb-push-platforma'}));}
    catch(_) {return false;}
  }
  // Uložíme i jasný mobil, protože stránka a worker nemusí dostat stejné údaje o prohlížeči.
  async function saveMobileContext(root){
    if(!context.caches)return;
    try{
      const cache=await context.caches.open('cb-push-platforma');
      const key=new URL('cb-push-mobile-context',root).href;
      if(!await cache.match(key))await cache.put(key,new Response('1'));
    }
    catch(_) { /* Omezené úložiště nebrání obnově na právě otevřeném mobilu. */ }
  }
  if(typeof window==='undefined'){context.cbPushMobileInWorker=mobileInWorker;return;}
  if(window.CB_PUSH_OBNOVA)return;
  const script=document.currentScript;
  const retryDelays=[5000,10000];
  const pauseAfterFailure=300000;

  // Limit platí i pro tělo odpovědi. Diagnostika rozezná HTTP chybu od přerušeného spojení.
  async function post(url,csrf,data,header='X-Comeback-Crf'){
    const control=new AbortController(),timer=setTimeout(()=>control.abort(),15000);
    try{
      const response=await fetch(url,{method:'POST',credentials:'same-origin',cache:'no-store',signal:control.signal,
        keepalive:data.action==='report',headers:{'Content-Type':'application/json',Accept:'application/json',[header]:csrf},body:JSON.stringify(data)});
      let result;
      try{result=await response.json();}
      catch(error){
        if(control.signal.aborted)throw error;
        throw Object.assign(new Error('Neplatná odpověď serveru.'),{status:response.status,reason:'invalid_response'});
      }
      if(!response.ok||!result.ok)throw Object.assign(new Error(result.err||'Požadavek se nepodařilo dokončit.'),{status:response.status});
      return result;
    }finally{clearTimeout(timer);}
  }

  // Ukládají se výčtové příčiny a časy. Text výjimky může obsahovat soukromá data.
  function failure(error,phase){
    if(error.name==='AbortError'||error.name==='TimeoutError')return 'timeout';
    if(error.reason)return error.reason;
    if(error.status)return 'http';
    if(phase==='check'||phase==='save')return navigator.onLine===false?'offline':(error.name==='TypeError'?'network':'invalid_response');
    return ['NotAllowedError','NotSupportedError','InvalidStateError'].includes(error.name)?error.name:'browser';
  }

  function create({root,vapid,request,label='Comeback',workerFile='sw.js',known=false,proof=''}){
    root=new URL(root,location.href);
    let running=null,series=null,resumeTimer=null,lastAttempt=0,nextCycle=0,started=false;
    let status=null,announcement=null,reporting=false,pending=[],activeCycle='';
    const permission=()=>('Notification'in window?Notification.permission:'unsupported');
    const supported=()=>window.isSecureContext&&'serviceWorker'in navigator&&'PushManager'in window&&'Notification'in window;

    // Neodeslané hlášení přežije zavření stránky. Jednotlivé série mají vlastní klíč i při souběhu více karet.
    const storageKey='cb-push-obnova:'+root.pathname+':';
    const storageOwner=proof&&window.crypto?.subtle
      ?window.crypto.subtle.digest('SHA-256',new TextEncoder().encode(proof))
        .then(buf=>Array.from(new Uint8Array(buf),byte=>byte.toString(16).padStart(2,'0')).join('')).catch(()=>null)
      :Promise.resolve(null);
    const readPending=storageOwner.then(owner=>{
      try{
        if(!owner)return;
        const storage=window.localStorage,keys=[];
        for(let i=0;i<storage.length;i++){const key=storage.key(i);if(key?.startsWith(storageKey))keys.push(key);}
        for(const key of keys){
          const report=JSON.parse(storage.getItem(key)||'null');
          if(!report || Date.now()-report.created>=86400000){storage.removeItem(key);continue;}
          if(key===storageKey+owner+':'+report.cycle)pending.push(report);
        }
      }catch(_) { /* Soukromé okno nemusí povolit ukládání. */ }
    });
    async function persist(report,remove=false){
      const owner=await storageOwner;
      try{
        if(!owner)return;
        const key=storageKey+owner+':'+report.cycle;
        if(remove)window.localStorage.removeItem(key);
        else window.localStorage.setItem(key,JSON.stringify(report));
      }
      catch(_) { /* Evidence zůstane v otevřené kartě. */ }
    }
    async function flushReports(){
      if(reporting||navigator.onLine===false)return;
      reporting=true;
      try{
        await readPending;
        for(let report; (report=pending.find(item=>item.cycle!==activeCycle));){
          const result=await request({action:'report',...report});
          if(!result.reported&&result.registered!==false)break;
          pending=pending.filter(item=>item!==report);
          await persist(report,true);
        }
      }catch(_) { /* Další běh nebo návrat online zkusí doručit stejné hlášení. */ }
      finally{reporting=false;}
    }

    /** Uchová i jednotlivou chybu, kdyby uživatel kartu zavřel ještě před koncem odpočtu. */
    async function remember(cycle,attempts,diagnostic,outcome){
      await readPending;
      pending=pending.filter(report=>report.cycle!==cycle);
      const report={cycle,attempts:[...attempts],diagnostic,outcome,created:Date.now()};
      pending.push(report);
      await persist(report);
    }

    // Řádek je součást rozvržení. Pracovní oblast se zmenší o jeden řádek, žádné tlačítko nepřekrývá.
    function message(text,live=text){
      if(!text&&!status)return;
      if(!status){
        const style=document.createElement('style');
        style.textContent=`.cb-push-obnova{box-sizing:border-box;height:26px;flex:none;width:100%;max-width:100%;padding:4px 6px;text-align:center;font:12px/18px Arial,sans-serif;background:#f4f1e7;color:#3d321d;overflow:hidden}
          .cb-push-obnova[hidden]{display:none!important}.cb-push-obnova-live{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}
          body:has(> .cb-push-obnova:not([hidden])) > :is(#obal_main,#app){height:calc(100dvh - 26px)}`;
        document.head?.append(style);
        status=document.createElement('div');status.className='cb-push-obnova';
        const visual=document.createElement('span');visual.setAttribute('aria-hidden','true');
        announcement=document.createElement('span');announcement.className='cb-push-obnova-live';announcement.setAttribute('role','status');
        status.append(visual,announcement);
        (document.body.matches?.('.modal-page')?document.querySelector('.modal')||document.body:document.body).prepend(status);
      }
      status.hidden=!text;
      status.firstChild.textContent=text;
      const accessible=live?label+': '+live:'';
      if(announcement.textContent!==accessible)announcement.textContent=accessible;
    }

    // Ověří aktivaci právě nalezeného workeru, obecné ready může odkazovat na jinou aplikaci.
    async function worker(){
      const r=await navigator.serviceWorker.register(new URL(workerFile,root).href,{scope:root.href,updateViaCache:'none'});
      if(r.scope!==root.href)throw Object.assign(new Error('Nesprávný rozsah oznámení.'),{reason:'scope'});
      if(r.active?.state==='activated')return r;
      await new Promise((resolve,reject)=>{
        const candidate=r.installing||r.waiting||r.active;
        const done=error=>{clearTimeout(timer);candidate?.removeEventListener('statechange',check);error?reject(error):resolve();};
        const check=()=>{if(candidate?.state==='activated')done();else if(candidate?.state==='redundant')done(new Error('Příprava oznámení selhala.'));};
        const timer=setTimeout(()=>done(Object.assign(new Error('Příprava oznámení trvá příliš dlouho.'),{name:'TimeoutError'})),15000);
        candidate?.addEventListener('statechange',check);check();
      });
      return r;
    }

    // Teprve po ověření identity lze odhlásit prokazatelně odmítnutý vlastní odběr.
    async function reconcile(interactive,trace){
      trace.phase='worker';
      const r=await worker();
      trace.phase='local';
      let sub=await r.pushManager.getSubscription();
      if(sub)trace.eligible=true;
      let pushPermission='unknown',apiPermission='unknown';
      try{pushPermission=await r.pushManager.permissionState({userVisibleOnly:true});}catch(_) { /* Starší API použije Notification.permission. */ }
      try{apiPermission=(await navigator.permissions.query({name:'notifications'})).state;}catch(_) { /* Permissions API není všude dostupné. */ }
      const observed=['granted','denied','prompt'].includes(pushPermission)?(pushPermission==='prompt'?'default':pushPermission):permission();
      const diagnostic={source:'page',notification:permission(),permission_api:apiPermission,push_permission:pushPermission,
        scope:new URL(r.scope).pathname,subscription:!!sub,frame:window.top!==window,
        standalone:window.matchMedia?.('(display-mode: standalone)').matches===true||navigator.standalone===true};
      trace.diagnostic={...diagnostic,permission:observed};
      // Bez dřívějšího odběru a bez souhlasu PC oznámení nepotřebuje. Neznámý profil nesmí vyvolat výstrahu.
      if(!known&&!sub&&observed!=='granted'&&!interactive){message('');return;}
      const metadata=trace.cycle?{cycle:trace.cycle,attempt:trace.attempt}:{};
      trace.phase='check';
      const state=await request({action:'check',permission:observed,endpoint:sub?.endpoint||'',diagnostic,...metadata});
      if(!state.registered){if(interactive)throw new Error('Otevřete aplikaci ve svém registrovaném prohlížeči.');message('');return;}
      if(state.enabled||sub){known=true;trace.eligible=true;}
      if(observed!=='granted'){
        if(state.enabled||interactive)message('Oznámení jsou v prohlížeči vypnutá.');
        return;
      }
      if(!sub&&!state.enabled&&!interactive){message('');return;}
      if(sub&&state.renew){
        trace.phase='unsubscribe';
        if(!await sub.unsubscribe())throw new Error('Starý odběr se nepodařilo uvolnit.');
        sub=null;
      }
      if(!sub){
        trace.phase='subscribe';
        const raw=vapid.replace(/-/g,'+').replace(/_/g,'/');
        const key=Uint8Array.from(atob(raw+'='.repeat((4-raw.length%4)%4)),c=>c.charCodeAt(0));
        sub=await r.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
      }
      trace.phase='save';
      const saved=await request({...sub.toJSON(),action:'save',permission:observed,base:state.base,...metadata,diagnostic});
      if(!saved.saved)throw Object.assign(new Error('Uložení oznámení nebylo potvrzeno.'),{reason:'unconfirmed'});
      if(!series)message('');
      return saved;
    }

    // Systémový dotaz patří výhradně ke skutečnému prvnímu povolení, přímo v obsluze kliknutí.
    function sync(interactive=false,trace={}){
      if(!interactive&&!mobilePage)return Promise.resolve();
      if(running&&!interactive&&!trace.cycle)return running;
      if(!supported()||!vapid)return interactive?Promise.reject(new Error('Toto prostředí nepodporuje oznámení.')):Promise.resolve();
      const consent=interactive&&permission()!=='granted'?Notification.requestPermission():Promise.resolve();
      const previous=running;
      const work=()=>reconcile(interactive,trace);
      const task=consent.then(()=>previous?.catch(()=>{})).then(()=>navigator.locks?navigator.locks.request('cb-push-obnova:'+root.href,work):work())
        .finally(()=>{if(running===task)running=null;});
      running=task;
      return task;
    }

    // Skutečný termín zůstane správný i v kartě s uspávanými časovači.
    function waitForRetry(delay){
      const until=Date.now()+delay;
      return new Promise(resolve=>{
        const tick=()=>{
          const left=until-Date.now();
          if(left<=0){message('Obnovuji oznámení…');resolve();return;}
          message('Za '+Math.ceil(left/1000)+' s se pokusím obnovit spojení.','Obnova oznámení se za chvíli automaticky zopakuje.');
          setTimeout(tick,Math.min(1000,left));
        };
        tick();
      });
    }

    // Tři pokusy tvoří jednu sérii. Úspěch po chybě i vyčerpání pokusů posílají serveru bezpečnou diagnostiku.
    async function recover(){
      const cycle=Array.from(window.crypto.getRandomValues(new Uint8Array(12)),byte=>byte.toString(16).padStart(2,'0')).join('');
      activeCycle=cycle;
      const attempts=[];
      let diagnostic={},outcome='stopped';
      for(let attempt=1;attempt<=3;attempt++){
        const trace={cycle,attempt,phase:'lock',eligible:known};
        const from=Date.now();
        try{
          const result=await sync(false,trace);
          if(result?.saved){
            outcome='recovered';
            if(attempt>1)attempts.push({attempt,phase:'save',reason:'ok',ms:Math.max(0,Date.now()-from),status:200,at:Date.now()});
            message(attempt>1?'Oznámení jsou obnovená.':'');
            if(attempt>1)setTimeout(()=>{if(status?.firstChild.textContent==='Oznámení jsou obnovená.')message('');},3500);
          }
          break;
        }catch(error){
          if(!trace.eligible){message('');break;}
          diagnostic=trace.diagnostic||diagnostic;
          attempts.push({attempt,phase:trace.phase,reason:failure(error,trace.phase),ms:Math.max(0,Date.now()-from),status:error.status||0,at:Date.now()});
          if(attempt===3){
            outcome='failed';nextCycle=Date.now()+pauseAfterFailure;
            message('Oznámení se teď nedaří obnovit.');
            break;
          }
          await remember(cycle,attempts,diagnostic,outcome);
          await waitForRetry(retryDelays[attempt-1]);
        }
      }
      if(attempts.length)await remember(cycle,attempts,diagnostic,outcome);
      activeCycle='';
      flushReports();
    }

    // Návrat z nastavení a online události nesmějí přeskočit čekání ani spustit druhou sérii.
    function resume(){
      flushReports();
      if(document.hidden||series||Date.now()<nextCycle)return;
      const delay=running?300:Math.max(0,3000-(Date.now()-lastAttempt));
      if(delay>0){clearTimeout(resumeTimer);resumeTimer=setTimeout(resume,delay);return;}
      lastAttempt=Date.now();
      series=recover().finally(()=>{series=null;});
    }
    // Návrat připojení nebo změna oprávnění je nový důvod zkontrolovat odběr i po vyčerpání pokusů.
    function environmentChanged(){nextCycle=0;resume();}
    function start(){
      if(started||!mobilePage||!supported()||!vapid)return;
      started=true;
      saveMobileContext(root);
      window.addEventListener('focus',resume);window.addEventListener('pageshow',resume);window.addEventListener('online',environmentChanged);
      document.addEventListener('visibilitychange',resume);
      navigator.serviceWorker?.addEventListener('message',e=>{if(e.data?.type==='CB_PUSH_SUBSCRIPTION_CHANGE'&&e.data.scope===root.href)resume();});
      navigator.permissions?.query({name:'notifications'}).then(p=>p.addEventListener('change',environmentChanged)).catch(()=>{});
      window.setInterval?.(resume,60000);
      resume();
    }
    return {sync,start};
  }

  window.CB_PUSH_OBNOVA={create,post};
  // Hlavní IS načítá klienta jen v prohlížeči s dokladem dřívější registrace.
  if(script?.dataset.url){
    const config=script.dataset;
    create({root:config.root,vapid:config.vapid,known:true,proof:config.reportOwner,request:data=>post(config.url,config.crf,data)}).start();
  }
})();
