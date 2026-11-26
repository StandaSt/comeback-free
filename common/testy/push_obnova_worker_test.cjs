/* Spouští workery tří aplikací a ověřuje mobilní obnovu, vypnutí obnovy na PC i diagnostiku. */
'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict'),path=require('node:path');
const common=fs.readFileSync(path.join(__dirname,'../js/push_obnova_worker.js'),'utf8');
const page=fs.readFileSync(path.join(__dirname,'../js/push_obnova.js'),'utf8');
const display=fs.readFileSync(path.join(__dirname,'../js/notifikace_worker.js'),'utf8');
const roots={is:'',co_link:'co_link/',co_tym:'ukoly/'};
const entry={is:'../../sw.js',co_link:'../../co_link/sw.js',co_tym:'../../ukoly/uk_sw.js'};
const bootstrap={is:'index.php?cb_push_obnova=1',co_link:'co_ajax/co_api.php?akce=push_boot',co_tym:'uk_ajax/uk_tym_push_obnova.php'};
let checks=0;
function over(value,text){assert.ok(value,text);checks++;}
// Atrapy neotevírají síť ani DB. Cookie v bootstrapu zastupuje serverem ověřenou konkrétní identitu.
function setup(app,{permission='granted',sub='old',enabled=true,renew=false,registered=true,fail=false,saveFail=false,reportFail=false,cacheEntries=new Map(),userAgent='Android',mobileContext=false}={}){
  const root='https://example.invalid/'+roots[app],handlers={},requests=[],queued=[],messages=[],displayed=[],opened=[],reports=[];
  let current=sub,subscribes=0,unsubscribes=0,saves=0;
  const subscription=endpoint=>({endpoint,toJSON:()=>({endpoint,keys:{p256dh:'public',auth:'auth'}}),unsubscribe:async()=>{unsubscribes++;current=null;return true;}});
  const registration={scope:root,pushManager:{permissionState:async()=>permission,getSubscription:async()=>current?subscription(current):null,
    subscribe:async options=>{assert.equal(options.userVisibleOnly,true);subscribes++;current='new';return subscription(current);}},
    sync:{register:async tag=>queued.push(tag)},showNotification:async(title,options)=>displayed.push({title,options})};
  const context={URL,Uint8Array,atob,AbortController,Response,TextEncoder,setTimeout:(fn,ms)=>setTimeout(fn,ms<3000?0:ms),clearTimeout,crypto:require('node:crypto').webcrypto,console:{warn(){}},
    caches:{match:async url=>mobileContext&&url===root+'cb-push-mobile-context'?new Response('1'):undefined,
      open:async()=>({match:async key=>cacheEntries.get(key)?.clone(),put:async(key,response)=>cacheEntries.set(key,response),delete:async key=>cacheEntries.delete(key)})},
    registration,location:{href:root+'sw.js'},navigator:{userAgent,locks:{request:async(name,work)=>{assert.equal(name,'cb-push-obnova:'+root);return work();}}},
    addEventListener:(name,handler)=>handlers[name]=handler,clients:{
      matchAll:async()=>[{url:'https://example.invalid/other/',postMessage:data=>messages.push(data)}],
      openWindow:async url=>opened.push(url)
    },
    fetch:async(url,options)=>{
      requests.push({url,options});
      assert.equal(options.credentials,'same-origin');assert.equal(options.mode,'same-origin');assert.equal(options.cache,'no-store');
      if(fail)throw Error('offline');
      let data;
      if(!options.method)data={ok:true,registered,csrf:'verified-csrf',vapid:'dGVzdA'};
      else{
        const header=app==='co_link'?'X-Co-Csrf':'X-Comeback-Crf';assert.equal(options.headers[header],'verified-csrf');
        const body=JSON.parse(options.body);
        if(body.action==='report'){if(reportFail)throw new Error('Hlášení zatím nelze doručit.');reports.push(body);data={ok:true,reported:true};}
        else if(body.action==='check')data={ok:true,registered,enabled,base:42,renew:renew&&body.endpoint==='old'};
        else {assert.equal(body.base,42);assert.equal(body.permission,'granted');saves++;data={ok:!saveFail,saved:!saveFail};}
      }
      return {ok:true,status:200,json:async()=>data};
    }};
  context.self=context;
  context.importScripts=url=>{
    assert.match(url,/^https:\/\/example\.invalid\/common\/js\/(push_obnova|push_obnova_worker|notifikace_worker)\.js$/);
    vm.runInContext(url.endsWith('/notifikace_worker.js')?display:url.endsWith('/push_obnova.js')?page:common,context);
  };
  vm.createContext(context);
  vm.runInContext(fs.readFileSync(path.join(__dirname,entry[app]),'utf8'),context);
  return {get saves(){return saves;},get subscribes(){return subscribes;},get unsubscribes(){return unsubscribes;},current:()=>current,requests,queued,messages,displayed,opened,root,reports,
    online:()=>{fail=false;},event:async(name='pushsubscriptionchange',data={})=>{
      let work;handlers[name]({tag:'cb-push-obnova',waitUntil:promise=>{work=promise;},...data});await work;
    }};
}
(async()=>{
  for(const app of Object.keys(roots)){
    // Existující desktopový odběr zůstává nedotčený při změně odběru i naplánované obnově na pozadí.
    for(const userAgent of ['Windows NT 10.0','Macintosh; Intel Mac OS X','X11; Linux x86_64']){
      const pc=setup(app,{userAgent,renew:true});await pc.event();await pc.event('sync');
      over(pc.requests.length===0&&pc.unsubscribes===0&&pc.messages.length===0,'Worker PC ani nekontroluje odběr na serveru.');
      await pc.event('push',{data:{json:()=>({url:pc.root,body:'Zpráva'})}});
      over(pc.displayed.length===1,'Omezení obnovy nemění příjem oznámení ve workeru.');
    }
    const ipad=setup(app,{userAgent:'Macintosh; Intel Mac OS X',mobileContext:true});await ipad.event();
    over(ipad.saves===1,'iPad s desktopovým UA může využít dřívější zjištění mobilní stránky.');
    let r=setup(app,{sub:null});await r.event();over(r.subscribes===1&&r.saves===1,'Bez otevřeného okna obnoví chybějící dříve schválený odběr.');
    over(r.messages[0].scope==='https://example.invalid/'+roots[app],'Hlásí pouze vlastní rozsah.');
    over(r.requests[0].url.endsWith(bootstrap[app]),'Bootstrap používá vlastní server.');
    r=setup(app,{renew:true});await r.event();over(r.unsubscribes===1&&r.subscribes===1&&r.saves===1,'410 obnoví pouze odmítnutý aktuální odběr.');
    r=setup(app,{sub:'rotated'});await r.event();over(r.unsubscribes===0&&r.subscribes===0&&r.saves===1,'Novou verzi od prohlížeče uloží bez dalšího odhlášení.');
    for(const permission of ['prompt','denied']){
      r=setup(app,{permission,renew:true});await r.event();over(r.subscribes===0&&r.unsubscribes===0&&r.saves===0,'Neudělené oprávnění se neobchází a odběr se nemaže.');
    }
    r=setup(app,{registered:false,renew:true});await r.event();over(r.requests.length===1&&r.unsubscribes===0,'Neověřené zařízení nesmí měnit odběr.');
    r=setup(app,{sub:null,enabled:false});await r.event();over(r.subscribes===0,'Nové neaktivované oznámení worker sám nezapne.');
    r=setup(app,{fail:true,sub:null});await assert.rejects(r.event());over(r.queued[0]==='cb-push-obnova'&&r.saves===0,'Offline změna se zařadí k opakování.');
    r.online();await r.event('sync');over(r.saves===1&&r.subscribes===1,'Background Sync obnovu skutečně dokončí.');
    r=setup(app,{saveFail:true,sub:null});await assert.rejects(r.event());over(r.current()==='new'&&r.queued.length===1,'Výpadek uložení zachová nový lokální odběr pro opakování.');
    over(r.saves===3&&r.reports.length===1&&r.reports[0].attempts.length===3,'Worker po třetím neúspěchu odešle jeden přehled pokusů.');
    const cacheEntries=new Map();
    r=setup(app,{saveFail:true,reportFail:true,cacheEntries});await assert.rejects(r.event());
    over(cacheEntries.size===1,'Nedostupné hlášení se uloží pro příští instanci workeru.');
    r=setup(app,{cacheEntries});await r.event();over(r.reports.length===1&&cacheEntries.size===0,'Nový worker se stejným dokladem ohlásí starý neúspěch právě jednou.');
    r=setup(app,{renew:true});await Promise.all([r.event(),r.event()]);over(r.unsubscribes===1&&r.saves===1,'Souběžné události provedou pouze jednu obnovu.');
    const url=r.root+'index.php?id=5';
    await r.event('push',{data:{json:()=>({url,body:'Původní obsah'})}});
    over(r.displayed[0].options.data.url===url && r.displayed[0].options.body==='Původní obsah','Společný worker zobrazí i stávající obálku.');
    await r.event('notificationclick',{notification:{data:r.displayed[0].options.data,close(){}}});
    over(r.opened[0]===url,'Kliknutí otevře detail ve vlastním rozsahu.');
    await r.event('push',{data:{json:()=>({url:'https://elsewhere.invalid',type:'SYSTEM_ERROR_ADMIN',body:'Interní údaj'})}});
    over(r.displayed[1].options.data.url===r.root && r.displayed[1].options.body==='','Cizí odkaz a interní text se do upozornění nedostanou.');
  }
  console.log('OK: '+checks+' kontrol workerů IS, Co-Link a Co-Tým, bez sítě a DB.');
})().catch(error=>{console.error(error);process.exitCode=1;});
