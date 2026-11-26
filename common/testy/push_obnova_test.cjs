/* Ověří automatickou obnovu na mobilu, odpočet, trojí selhání a vypnutí obnovy na PC bez sítě a DB. */
'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const source=fs.readFileSync(__dirname+'/../js/push_obnova.js','utf8');
// Minimální DOM a ručně posouvaný čas dovolují zkontrolovat skutečný stav odpočtu.
function element(tag){return {tag,children:[],style:{},hidden:false,append(...xs){this.children.push(...xs);},prepend(...xs){this.children.unshift(...xs);},setAttribute(){},addEventListener(){},get firstChild(){return this.children[0];}};}
const settle=()=>new Promise(resolve=>setImmediate(resolve));
async function run({root='https://example.invalid/',sub='old',enabled=true,renew=false,permission='granted',pushPermission,registered=true,failSave=false,failures=0,interactive=false,wrongScope=false,auto=false,newEndpoint='new',known=false,offline=false,userAgent='Android',platform='',touchPoints=0,uaData=null,coarse=false}={}){
  const calls=[],body=element('body'),events={},timers=new Map(),reports=[],mobileContexts=new Map();
  let subscriptions=0,unsubscribed=0,saves=0,current=sub,clock=10000,timerId=0;
  const schedule=(fn,delay)=>{const id=++timerId;timers.set(id,{fn,at:clock+delay});return id;};
  async function advance(ms=4000){
    const end=clock+ms;
    for(let next; (next=[...timers].sort((a,b)=>a[1].at-b[1].at)[0])&&next[1].at<=end;){
      clock=next[1].at;timers.delete(next[0]);next[1].fn();await settle();
    }
    clock=end;await settle();
  }
  const subscription=value=>({endpoint:value,toJSON:()=>({endpoint:value,keys:{p256dh:'test',auth:'test'}}),unsubscribe:async()=>{unsubscribed++;current=null;return true;}});
  const reg={scope:wrongScope?'https://example.invalid/co_link/':root,active:{state:'activated'},pushManager:{
    getSubscription:async()=>current?subscription(current):null,
    permissionState:async()=>pushPermission??context.Notification.permission,
    subscribe:async()=>{subscriptions++;current=newEndpoint;return subscription(current);}}};
  const context={URL,Uint8Array,atob,Response,setTimeout:schedule,clearTimeout:id=>timers.delete(id),Date:{now:()=>clock},console,crypto:require('node:crypto').webcrypto,
    caches:{open:async()=>({match:async key=>mobileContexts.get(key),put:async(key,value)=>mobileContexts.set(key,value)})},
    document:{currentScript:null,hidden:false,body,createElement:element,addEventListener:(n,f)=>{events[n]=f;}},
    navigator:{userAgent,platform,maxTouchPoints:touchPoints,userAgentData:uaData,onLine:!offline,serviceWorker:{register:async(url,options)=>{calls.push(['worker',url,options.scope]);return reg;},addEventListener(){}},permissions:{query:async()=>({addEventListener:(n,f)=>{events.permission=f;}})}},
    matchMedia:query=>({matches:coarse&&query==='(pointer: coarse)'}),
    Notification:{permission,requestPermission:()=>{calls.push(['permission']);context.Notification.permission='granted';return Promise.resolve('granted');}},PushManager:class{},
    location:{href:root},isSecureContext:true,addEventListener:(n,f)=>{events[n]=f;}};
  context.window=context;vm.createContext(context);vm.runInContext(source,context);
  const client=context.CB_PUSH_OBNOVA.create({root,vapid:'dGVzdA',known,request:async data=>{
    calls.push([data.action,data.endpoint,data.diagnostic]);
    if(data.action==='report'){reports.push(data);return {reported:true};}
    if(data.action==='check')return {registered,enabled,base:42,renew:renew&&data.endpoint==='old'};
    saves++;if(failSave||saves<=failures)throw Object.assign(new Error('Test: server neuložil odběr'),{name:'AbortError'});
    assert.equal(data.base,42);assert.equal(data.permission,'granted');return {saved:true};}});
  let error=null;try{if(auto){client.start();await new Promise(resolve=>setImmediate(resolve));}else await client.sync(interactive);}catch(e){error=e;}
  return {get subscriptions(){return subscriptions;},get unsubscribed(){return unsubscribed;},get saves(){return saves;},calls,error,client,context,body,reports,mobileContexts,current:()=>current,events,advance,status:()=>body.children[0]?.firstChild.textContent};
}
(async()=>{
  for(const root of ['https://example.invalid/','https://example.invalid/co_link/']){
    // Odlišná hodnota Notification API nesmí zablokovat skutečně udělené oprávnění konkrétního push správce.
    let mismatch=await run({root,permission:'default',pushPermission:'granted',sub:null});
    assert.equal(mismatch.subscriptions,1);assert.equal(mismatch.saves,1);
    assert.equal(mismatch.calls.find(c=>c[0]==='check')[2].notification,'default');
    mismatch=await run({root,permission:'granted',pushPermission:'denied',renew:true});
    assert.equal(mismatch.subscriptions,0);assert.equal(mismatch.unsubscribed,0);
    const google='https://jmt17.google.com/fcm/send/test';
    let automatic=await run({root,renew:true,auto:true,newEndpoint:google});
    assert.equal(automatic.current(),google);assert.equal(automatic.saves,1);assert.equal(automatic.unsubscribed,1);
    assert.equal(automatic.calls.some(c=>c[0]==='permission'),false);
    // Přesný případ otevřeného Co-Linku: prohlížeč už odběr má, server jej dříve odmítl a dosud neuložil.
    automatic=await run({root,sub:google,enabled:false,auto:true});
    assert.equal(automatic.saves,1);assert.equal(automatic.subscriptions,0);assert.equal(automatic.unsubscribed,0);
    assert.equal(automatic.calls.some(c=>c[0]==='permission'),false);
    automatic=await run({root,renew:true,auto:true,permission:'denied',newEndpoint:google});
    automatic.context.Notification.permission='granted';await automatic.advance();automatic.events.permission();
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(automatic.current(),google);assert.equal(automatic.saves,1);assert.equal(automatic.body.children[0].hidden,true);
    assert.equal(automatic.calls.some(c=>c[0]==='permission'),false);
    let r=await run({root,renew:true});assert.equal(r.unsubscribed,1);assert.equal(r.subscriptions,1);assert.equal(r.saves,1);assert.equal(r.error,null);
    assert.deepEqual(r.calls[0],['worker',root+'sw.js',root]);
    r=await run({root,sub:null});assert.equal(r.subscriptions,1);assert.equal(r.saves,1);
    r=await run({root});assert.equal(r.subscriptions,0);assert.equal(r.unsubscribed,0);assert.equal(r.saves,1);
    r=await run({root,sub:'new',renew:true});assert.equal(r.unsubscribed,0);assert.equal(r.saves,1);
    r=await run({root,registered:false,renew:true});assert.equal(r.unsubscribed,0);assert.equal(r.saves,0);
    r=await run({root,permission:'denied',renew:true});assert.equal(r.unsubscribed,0);assert.equal(r.saves,0);assert.equal(r.body.children.length,1);
    r.context.Notification.permission='granted';await r.client.sync();assert.equal(r.current(),'new');assert.equal(r.body.children[0].hidden,true);
    r=await run({root,renew:true,failSave:true});assert.ok(r.error);assert.equal(r.current(),'new');
    r=await run({root,sub:null,enabled:false});assert.equal(r.subscriptions,0);
    r=await run({root,sub:null,enabled:false,interactive:true,permission:'default'});assert.equal(r.calls[0][0],'permission');assert.equal(r.subscriptions,1);assert.equal(r.saves,1);
    r=await run({root});const before=r.calls.length;await Promise.all([r.client.sync(),r.client.sync(),r.client.sync()]);assert.equal(r.calls.length-before,3);
  }
  const wrong=await run({wrongScope:true});assert.ok(wrong.error);assert.equal(wrong.saves,0);assert.equal(wrong.unsubscribed,0);
  // Starý fungující odběr na PC ani doklad v HTML nesmějí obnovu na pozadí spustit.
  for(const device of [
    {userAgent:'Windows NT 10.0',touchPoints:10,coarse:true},
    {userAgent:'Macintosh; Intel Mac OS X',platform:'MacIntel'},
    {userAgent:'X11; Linux x86_64',uaData:{platform:'Linux',mobile:false},touchPoints:10,coarse:true},
    {userAgent:'X11; CrOS',touchPoints:10,coarse:true},
  ]){
    const pc=await run({auto:true,known:true,renew:true,...device});
    await pc.client.sync();
    assert.deepEqual(pc.calls,[]);assert.equal(pc.body.children.length,0);assert.equal(pc.mobileContexts.size,0);
  }
  for(const device of [
    {userAgent:'Macintosh; Intel Mac OS X',platform:'MacIntel',touchPoints:5},
    {userAgent:'X11; Linux x86_64',uaData:{platform:'Android',mobile:false}},
    {userAgent:'X11; Linux x86_64',touchPoints:5,coarse:true},
  ]){
    const tablet=await run({auto:true,known:true,renew:true,...device});
    assert.equal(tablet.saves,1);assert.ok(tablet.mobileContexts.has('https://example.invalid/cb-push-mobile-context'));
  }
  const failed=await run({auto:true,failSave:true,offline:true});
  assert.match(failed.status(),/^Za 5 s/);
  assert.ok(failed.body.children[0].children.every(child=>child.tag!=='button'));
  failed.events.focus();await failed.advance(1000);assert.match(failed.status(),/^Za 4 s/);assert.equal(failed.saves,1);
  await failed.advance(4000);assert.match(failed.status(),/^Za 10 s/);assert.equal(failed.saves,2);
  await failed.advance(10000);assert.equal(failed.saves,3);assert.match(failed.status(),/nedaří obnovit/);
  assert.equal(failed.reports.length,0);
  failed.context.navigator.onLine=true;failed.events.online();await settle();
  assert.equal(failed.reports.length,1);assert.equal(failed.reports[0].outcome,'failed');
  assert.deepEqual(Array.from(failed.reports[0].attempts,a=>a.reason),['timeout','timeout','timeout']);
  const restored=await run({auto:true,failures:1});await restored.advance(5000);
  assert.equal(restored.saves,2);assert.equal(restored.status(),'Oznámení jsou obnovená.');assert.equal(restored.reports[0].outcome,'recovered');
  await restored.advance(3500);assert.equal(restored.body.children[0].hidden,true);
  console.log('OK: obnova, povolení, 410, nový i chybějící odběr, souběh, výpadek uložení a oddělené workery IS/Co-Link; bez sítě a DB.');
})().catch(e=>{console.error(e);process.exitCode=1;});
