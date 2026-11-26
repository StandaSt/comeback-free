/* Spouští klienty Co-Týmu a obnovu Co-Linku s izolovaným browserovým API; ověřuje vlastní scope a zachování odběrů. */
'use strict';
const fs=require('node:fs'),path=require('node:path'),vm=require('node:vm'),assert=require('node:assert/strict');
let checks=0;
/** Selhání pojmenuje testované chování, nikdy nevypisuje provozní tajemství. */
function over(value,message){assert.ok(value,message);checks++;}
const settle=async()=>{for(let i=0;i<6;i++)await new Promise(resolve=>setImmediate(resolve));};
/** Skutečný klient Co-Týmu dostane vlastní worker, úložiště a odpovědi ověřeného serveru. */
async function cotym({subscription=null,permission='granted',rotate=false,enabled=false}={}){
  const requests=[],workers=[],handlers={},stored=new Map([['uk_zarizeni','a'.repeat(64)]]);
  const panel={hidden:true,querySelector:()=>({textContent:'',hidden:false})},result={textContent:''};
  const root={dataset:{sw:'/ukoly/uk_sw.js',endpoint:'/ukoly/uk_ajax/uk_tym_zarizeni.php',renew:'/ukoly/uk_ajax/uk_tym_push_obnova.php',csrf:'test',vapid:'dGVzdA'},querySelector(selector){
    return selector==='[data-uk-tym-type]'?null:selector==='.uk-tym-head'?{}:selector==='[data-uk-tym-notify]'?panel:selector==='[data-uk-tym-notify-result]'?result:{addEventListener(name,fn){handlers[selector]=fn;}};
  }};
  const notification={permission,async requestPermission(){this.permission='granted';return this.permission;}};
  let subscribed=0;
  const registration={scope:'https://example.invalid/ukoly/',active:{state:'activated'},pushManager:{async getSubscription(){return subscription;},async subscribe(){subscribed++;return {toJSON:()=>({endpoint:'https://fcm.googleapis.com/new',keys:{p256dh:'test',auth:'test'}})};}}};
  const sandbox={URL,Uint8Array,atob,setTimeout,clearTimeout,TextEncoder,AbortController,crypto:require('node:crypto').webcrypto,location:{href:'https://example.invalid/ukoly/index.php'},
    isSecureContext:true,Notification:notification,PushManager:{},addEventListener(){},
    navigator:{userAgent:'Android Chrome',serviceWorker:{addEventListener(){},async register(url,options){workers.push([url,options]);return registration;}}},
    localStorage:{getItem:key=>stored.get(key),setItem:(key,value)=>stored.set(key,value)},matchMedia:()=>({matches:true}),
    document:{readyState:'complete',body:{classList:{contains:()=>true},append(){}},addEventListener(){},querySelectorAll:()=>[root],
      createElement(){return {style:{},setAttribute(){},firstChild:{},addEventListener(){},append(){}};}},
    async fetch(url,options){
      const body=JSON.parse(options.body);requests.push({url,body});
      const conflict=rotate&&requests.length===1;
      const data=body.action==='check'?{ok:true,registered:true,enabled,base:42}:body.action==='save'?{ok:true,saved:true}:{token_obnovit:true};
      return {ok:!conflict,status:conflict?409:200,async json(){return data;}};
    },console};
  sandbox.window=sandbox;
  vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(path.join(__dirname,'../js/push_obnova.js'),'utf8'),sandbox);
  vm.runInContext(fs.readFileSync(path.join(__dirname,'../../ukoly/uk_js/uk_tym.js'),'utf8'),sandbox);await settle();
  return {requests,workers,stored,panel,result,handlers,get subscribed(){return subscribed;}};
}
/** Skutečný klient Co-Linku musí zachovat již existující vlastní subscription. */
async function colink(){
  const workers=[],saves=[],observations=[],elements=[];
  const notification={permission:'granted',async requestPermission(){return this.permission;}};
  const sub={endpoint:'https://fcm.googleapis.com/co-link',toJSON:()=>({endpoint:'https://fcm.googleapis.com/co-link',keys:{p256dh:'public-test',auth:'auth-test'}})};
  const registration={scope:'https://example.invalid/co_link/',active:{state:'activated'},pushManager:{async getSubscription(){return sub;},async subscribe(){throw Error('Existující odběr se nemá nahrazovat.');}}};
  const sandbox={URL,Uint8Array,atob,setTimeout,clearTimeout,Date,TextEncoder,AbortController,crypto:require('node:crypto').webcrypto,Notification:notification,navigator:{userAgent:'Android Chrome',serviceWorker:{addEventListener(){},async register(url,options){workers.push([url,options]);return registration;}}},
    isSecureContext:true,PushManager:{},addEventListener(){},location:{href:'https://example.invalid/co_link/'},matchMedia:()=>({matches:true}),
    async fetch(url,options){
      assert.equal(options.headers['X-Co-Csrf'],'verified');
      const data=JSON.parse(options.body);
      if(data.action==='check')return {ok:true,json:async()=>({ok:true,registered:true,enabled:true,base:42,renew:false})};
      saves.push(data);return {ok:true,json:async()=>({ok:true,saved:true})};
    },
    document:{currentScript:null,hidden:false,addEventListener(){},createElement(tag){const element={tag,style:{},append(){},setAttribute(){},addEventListener(event,handler){this[event]=handler;}};elements.push(element);return element;}}};
  sandbox.window=sandbox;
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../js/push_obnova.js'),'utf8'),sandbox);
  vm.runInNewContext(fs.readFileSync(path.join(__dirname,'../../co_link/co_js/co_push.js'),'utf8'),sandbox);
  sandbox.CoPush.configure('dGVzdA','verified');
  sandbox.CoPush.show({append(){}},'dGVzdA',async value=>observations.push(value));
  await elements.find(e=>e.tag==='button').click();await settle();
  over(workers.length>0&&workers.every(w=>w[1].scope==='https://example.invalid/co_link/'),'Co-Link smí registrovat pouze vlastní scope.');
  over(saves[0].endpoint===sub.toJSON().endpoint&&saves[0].permission==='granted','Co-Link použije existující vlastní odběr a předá pozorované oprávnění.');
  over(observations.every(value=>value==='granted'),'Pozorování stavu není odhlášení odběru.');
}
(async()=>{
  const empty=await cotym({permission:'denied'});
  over(empty.requests.length===1&&empty.requests[0].body.subscription===null,'Chybějící odběr se pouze eviduje a bez souhlasu se nespouští obnova.');
  over(empty.requests[0].body.permission==='denied','Server dostane skutečně pozorovaný stav oznámení.');
  over(empty.workers[0][1].scope==='https://example.invalid/ukoly/','Co-Tým nesmí přepsat root worker IS.');
  over(empty.subscribed===0,'Pouhé otevření aplikace nevytváří ani neruší odběr.');
  await empty.handlers['[data-uk-tym-enable]']({currentTarget:{disabled:false}});await settle();
  over(empty.subscribed===1&&empty.requests.at(-1).body.endpoint.endsWith('/new'),'Teprve výslovná volba povolí první odběr vlastní aplikace.');
  const renewed=await cotym({enabled:true});
  over(renewed.subscribed===1&&renewed.requests.at(-1).body.action==='save','Dříve povolený chybějící odběr se obnoví automaticky.');
  over(renewed.stored.get('uk_zarizeni')==='a'.repeat(64),'Automatická obnova zachová token původního připojení.');
  const rotate=await cotym({rotate:true});
  over(rotate.requests.length===3&&rotate.requests[0].body.token!==rotate.requests[1].body.token,'Ověřená změna účtu dostane nový token připojení místo přepsání historického vlastníka.');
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
