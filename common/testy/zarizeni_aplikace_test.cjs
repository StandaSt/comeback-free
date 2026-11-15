/* Spouští skutečné klienty Co-Týmu a Co-Linku s izolovaným browserovým API; ověřuje vlastní scope a zachování odběrů. */
'use strict';
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),assert=require('node:assert/strict');
let checks=0;
/** Selhání pojmenuje testované chování, nikdy nevypisuje provozní tajemství. */
function over(value,message){assert.ok(value,message);checks++;}
const settle=async()=>{for(let i=0;i<6;i++)await new Promise(resolve=>setImmediate(resolve));};
/** Skutečný klient Co-Týmu dostane vlastní worker, úložiště a odpovědi ověřeného serveru. */
async function cotym({subscription=null,permission='granted',rotate=false}={}){
  const requests=[],workers=[],handlers={},stored=new Map([['uk_zarizeni','a'.repeat(64)]]);
  const panel={hidden:true,querySelector:()=>({textContent:'',hidden:false})},result={textContent:''};
  const root={dataset:{sw:'/ukoly/uk_sw.js',endpoint:'/ukoly/uk_ajax/uk_tym_zarizeni.php',csrf:'test',vapid:'dGVzdA'},querySelector(selector){
    return selector==='[data-uk-tym-type]'?null:selector==='.uk-tym-head'?{}:selector==='[data-uk-tym-notify]'?panel:selector==='[data-uk-tym-notify-result]'?result:{addEventListener(name,fn){handlers[selector]=fn;}};
  }};
  const notification={permission,async requestPermission(){this.permission='granted';return this.permission;}};
  let subscribed=0;
  const registration={scope:'https://example.invalid/ukoly/',pushManager:{async getSubscription(){return subscription;},async subscribe(){subscribed++;return {toJSON:()=>({endpoint:'https://fcm.googleapis.com/new',keys:{p256dh:'test',auth:'test'}})};}}};
  const sandbox={URL,Uint8Array,atob,crypto:require('node:crypto').webcrypto,location:{href:'https://example.invalid/ukoly/index.php'},
    window:{isSecureContext:true,Notification:notification,PushManager:{}},Notification:notification,
    navigator:{userAgent:'Android Chrome',serviceWorker:{async register(url,options){workers.push([url,options]);return registration;}}},
    localStorage:{getItem:key=>stored.get(key),setItem:(key,value)=>stored.set(key,value)},matchMedia:()=>({matches:true}),
    document:{readyState:'complete',body:{classList:{contains:()=>true}},addEventListener(){},querySelectorAll:()=>[root]},
    async fetch(url,options){requests.push({url,body:JSON.parse(options.body)});return {ok:!(rotate&&requests.length===1),status:rotate&&requests.length===1?409:200,async json(){return {token_obnovit:true};}};},console};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../ukoly/uk_js/uk_tym.js'),'utf8'),sandbox);await settle();
  return {requests,workers,stored,panel,result,handlers,get subscribed(){return subscribed;}};
}
/** Skutečný klient Co-Linku musí zachovat již existující vlastní subscription. */
async function colink(){
  const workers=[],saves=[],observations=[],elements=[];
  const notification={permission:'granted',async requestPermission(){return this.permission;}};
  const sub={toJSON:()=>({endpoint:'https://fcm.googleapis.com/co-link',keys:{p256dh:'public-test',auth:'auth-test'}})};
  const registration={scope:'https://example.invalid/co_link/',active:{state:'activated'},pushManager:{async getSubscription(){return sub;},async subscribe(){throw Error('Existující odběr se nemá nahrazovat.');}}};
  const sandbox={URL,Uint8Array,atob,setTimeout,clearTimeout,Notification:notification,navigator:{userAgent:'Android Chrome',serviceWorker:{async register(url,options){workers.push([url,options]);return registration;}}},
    window:{Notification:notification,PushManager:{}},location:{href:'https://example.invalid/co_link/'},matchMedia:()=>({matches:true}),
    document:{createElement(tag){const element={tag,append(){},setAttribute(){},addEventListener(event,handler){this[event]=handler;}};elements.push(element);return element;}}};
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../co_link/co_js/co_push.js'),'utf8'),sandbox);
  sandbox.window.CoPush.show({append(){}},'dGVzdA',async data=>saves.push(data),async value=>observations.push(value));
  await elements.find(e=>e.tag==='button').click();await settle();
  over(workers.length===1&&workers[0][1].scope==='https://example.invalid/co_link/','Co-Link smí registrovat pouze vlastní scope.');
  over(saves[0].endpoint===sub.toJSON().endpoint&&saves[0].permission==='granted','Co-Link použije existující vlastní odběr a předá pozorované oprávnění.');
  over(observations.every(value=>value==='granted'),'Pozorování stavu není odhlášení odběru.');
}
(async()=>{
  const empty=await cotym({permission:'denied'});
  over(empty.requests.length===1&&empty.requests[0].body.subscription===null,'Chybějící subscription se eviduje jako pozorování, bez odhlašování browserového odběru.');
  over(empty.requests[0].body.permission==='denied','Server dostane skutečně pozorovaný stav oznámení.');
  over(empty.workers[0][1].scope==='https://example.invalid/ukoly/','Co-Tým nesmí přepsat root worker IS.');
  over(empty.subscribed===0,'Pouhé otevření aplikace nevytváří ani neruší odběr.');
  await empty.handlers['[data-uk-tym-enable]']({currentTarget:{disabled:false}});await settle();
  over(empty.subscribed===1&&empty.requests.at(-1).body.subscription.endpoint.endsWith('/new'),'Teprve výslovná volba povolí nový odběr vlastní aplikace.');
  const rotate=await cotym({rotate:true});
  over(rotate.requests.length===2&&rotate.requests[0].body.token!==rotate.requests[1].body.token,'Změna účtu dostane nový token připojení místo přepsání historického vlastníka.');
  over(rotate.stored.get('uk_zarizeni')===rotate.requests[1].body.token,'Nový token se uloží až po přijetí serverem.');
  await colink();
  for(const app of ['co_link','ukoly']){
    const walk=dir=>fs.readdirSync(dir,{withFileTypes:true}).flatMap(e=>e.isDirectory()?walk(path.join(dir,e.name)):[path.join(dir,e.name)]);
    for(const file of walk(path.join(__dirname,'../..',app)).filter(file=>file.endsWith('.php')&&!file.includes('testy'))){
      const source=fs.readFileSync(file,'utf8');
      over(!/\b(?:UPDATE|INSERT\s+INTO|DELETE\s+FROM)\s+`?push_zarizeni\b/i.test(source),'Aplikace nesmí obsahovat přímý zápis do registrace IS: '+file);
    }
  }
  console.log('OK: '+checks+' kontrol klientů a hranice zápisů aplikací, bez prohlížeče, sítě a DB.');
})().catch(error=>{console.error(error);process.exitCode=1;});
