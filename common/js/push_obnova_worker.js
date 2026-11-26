/* Mobilní obnova IS, Co-Linku a Co-Týmu bez okna, s ověřením zařízení a diagnostikou opakovaných chyb. */
(() => {
  'use strict';
  // Každý worker má jediný pevný rozsah a server. Konfiguraci ani tajemství z oken nepřebíráme.
  self.cbPushWorkerStart = function ({root,bootstrap,endpoint,header}) {
    let running=null,owner='',pending=[];
    const tag='cb-push-obnova';
    // Síťové čekání musí skončit i při přerušeném spojení; neúspěšný zápis nikdy není úspěšná obnova.
    async function request(url,options={}) {
      const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);
      try {
        const response=await fetch(url,{...options,credentials:'same-origin',mode:'same-origin',cache:'no-store',signal:controller.signal});
        let data;
        try{data=await response.json();}
        catch(error){if(error.name==='AbortError')throw error;throw Object.assign(error,{reason:'invalid_response',status:response.status});}
        if(!response.ok||!data.ok)throw Object.assign(new Error('Obnova oznámení: HTTP '+response.status),{reason:'http',status:response.status});
        return data;
      } finally {clearTimeout(timer);}
    }
    // Událost platí pro všechny druhy push. Identita telefonu i předchozí souhlas zůstávají zachovány.
    async function reconcile(trace) {
      if(self.registration.scope!==root.href)throw new Error('Neplatný rozsah obnovy.');
      trace.phase='bootstrap';
      const config=await request(bootstrap);
      if(!config.registered||!config.vapid)return;
      if(trace.csrf&&trace.csrf!==config.csrf)return;
      trace.csrf=config.csrf;trace.phase='local';
      const observed=await self.registration.pushManager.permissionState({userVisibleOnly:true});
      const permission=observed==='prompt'?'default':observed;
      let sub=await self.registration.pushManager.getSubscription();
      const send=data=>request(endpoint,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json',[header]:config.csrf},body:JSON.stringify(data)});
      const diagnostic={source:'worker',permission,permission_api:observed,scope:root.pathname,subscription:!!sub};
      trace.diagnostic=diagnostic;trace.eligible=trace.eligible||!!sub;trace.phase='check';
      const metadata={cycle:trace.cycle,attempt:trace.attempt};
      const state=await send({action:'check',permission,endpoint:sub?.endpoint||'',diagnostic,...metadata});
      if(!state.registered||permission!=='granted'||(!sub&&!state.enabled))return;
      trace.eligible=true;
      if(sub&&state.renew){
        trace.phase='unsubscribe';
        if(!await sub.unsubscribe())throw new Error('Odmítnutý odběr se nepodařilo uvolnit.');
        sub=null;
      }
      if(!sub){
        trace.phase='subscribe';
        const raw=config.vapid.replace(/-/g,'+').replace(/_/g,'/');
        const key=Uint8Array.from(atob(raw+'='.repeat((4-raw.length%4)%4)),c=>c.charCodeAt(0));
        sub=await self.registration.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:key});
      }
      trace.phase='save';
      const result=await send({...sub.toJSON(),action:'save',permission,base:state.base,diagnostic,...metadata});
      if(!result.saved)throw Object.assign(new Error('Uložení nebylo potvrzeno.'),{reason:'unconfirmed'});
      return result;
    }

    /** Hlášení přežije ukončení workeru a pošle se jen se stejným ověřeným připojením. */
    async function report(csrf,body=null){
      let cache,key;
      const changed=owner!==csrf;
      if(changed){owner=csrf;pending=[];}
      try{
        if(self.caches&&self.crypto.subtle){
          const digest=await self.crypto.subtle.digest('SHA-256',new TextEncoder().encode(csrf));
          const suffix=Array.from(new Uint8Array(digest),b=>b.toString(16).padStart(2,'0')).join('');
          key=new URL('cb-push-reports/'+suffix,root).href;
          cache=await self.caches.open('cb-push-obnova-reports');
        }
        if(changed){
          const previous=await cache?.match(key);
          if(previous)pending=(await previous.json()).filter(item=>Date.now()-item.created<86400000).slice(-8);
        }
      }catch(_) { /* Soukromý režim může zakázat úložiště workeru. */ }
      if(body)pending.push({...body,created:Date.now()});
      if(!pending.length)return;
      const persist=async()=>{
        try{
          if(pending.length)await cache?.put(key,new Response(JSON.stringify(pending.slice(-8))));
          else await cache?.delete(key);
        }catch(_) { /* Hlášení je nadále k dispozici v tomto běhu. */ }
      };
      if(body)await persist();
      try {
        while(pending.length){
          const result=await request(endpoint,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json',[header]:csrf},body:JSON.stringify(pending[0])});
          if(!result.reported&&result.registered!==false)break;
          pending.shift();await persist();
        }
      } catch (_) { /* Další běh se stejným dokladem znovu odešle čekající výsledek. */ }
    }

    /** Série v workeru má stejný limit jako stránka a nikdy nevyžaduje uživatelský souhlas znovu. */
    async function recover(){
      const cycle=Array.from(self.crypto.getRandomValues(new Uint8Array(12)),b=>b.toString(16).padStart(2,'0')).join('');
      const trace={cycle,eligible:false},attempts=[];
      let lastError=null,outcome='stopped';
      for(let attempt=1;attempt<=3;attempt++){
        trace.attempt=attempt;trace.phase='lock';
        const from=Date.now();
        const work=()=>reconcile(trace);
        try{
          const result=await (self.navigator.locks?self.navigator.locks.request('cb-push-obnova:'+root.href,work):work());
          lastError=null;
          if(result?.saved && attempt>1){outcome='recovered';attempts.push({attempt,phase:'save',reason:'ok',ms:Math.max(0,Date.now()-from),status:200,at:Date.now()});}
          break;
        }catch(error){
          lastError=error;
          const reason=error.reason||(error.name==='AbortError'?'timeout':error.name==='TypeError'?'network':'browser');
          attempts.push({attempt,phase:trace.phase||'lock',reason,ms:Math.max(0,Date.now()-from),status:error.status||0,at:Date.now()});
          if(attempt===3){outcome='failed';break;}
          await new Promise(resolve=>setTimeout(resolve,attempt*1000));
        }
      }
      if(trace.csrf){
        const body=trace.eligible&&attempts.length?{action:'report',cycle,attempts,diagnostic:trace.diagnostic,outcome}:null;
        await report(trace.csrf,body);
      }
      if(lastError)throw lastError;
    }
    // Sdílený zámek se stránkou chrání jednotlivé pokusy. Během prodlevy může pracovat druhá karta.
    function renew() {
      if(running)return running;
      const task=recover()
        .finally(()=>{if(running===task)running=null;});
      running=task;return task;
    }
    // Offline změnu zopakuje Background Sync, pokud jej prohlížeč podporuje; stránka má vlastní kontrolu návratu.
    self.addEventListener('pushsubscriptionchange',event=>event.waitUntil((async()=>{
      if(!await self.cbPushMobileInWorker(root))return;
      try {await renew();}
      catch(error){
        if(self.registration.sync)await self.registration.sync.register(tag);
        console.warn('Automatická obnova oznámení nebyla dokončena.');
        throw error;
      } finally {
        const windows=await self.clients.matchAll({type:'window',includeUncontrolled:true});
        for(const client of windows)client.postMessage({type:'CB_PUSH_SUBSCRIPTION_CHANGE',scope:root.href});
      }
    })()));
    self.addEventListener('sync',event=>{if(event.tag===tag)event.waitUntil((async()=>{
      if(await self.cbPushMobileInWorker(root))await renew();
    })());});
  };
})();
