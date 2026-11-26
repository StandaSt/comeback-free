// Ověří skutečné skripty registrace a e-mailového vstupu: podporu prohlížeče, povolení a dokončení, bez sítě/DB.
'use strict';
const {execFileSync}=require('node:child_process'),vm=require('node:vm'),fs=require('node:fs');
const base=__dirname.replaceAll('\\','/');
const php=`require '${base}/prihlaseni_pamet.php';auth_test_functions('${base}/../mobil/mobil_registrace.php');$_GET=['t'=>str_repeat('c',64)];$_SERVER['REQUEST_METHOD']='GET';$s=file_get_contents('${base}/../mobil/mobil_registrace.php');ob_start();eval(substr($s,strpos($s,'$token=is_string($_GET')));$html=ob_get_clean();echo $html;`;
const html=process.argv.includes('--stdin')?fs.readFileSync(0,'utf8'):execFileSync('C:/xampp/php/php.exe',['-n','-d','extension_dir=C:/xampp/php/ext','-d','extension=mbstring','-r',php],{encoding:'utf8'});
const scripts=[...html.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/g)].map(m=>m[1]);
if(scripts.length!==1)throw Error('Nelze najít skutečný skript registrace.');
let checks=0;
function over(ok,why){if(!ok)throw Error(why);checks++;}

// E-mailový odkaz se spotřebuje až v prostředí, které zvládne další registrační krok.
if(process.argv.includes('--email')){
  over(/rel="manifest" crossorigin="use-credentials"/.test(html),'Manifest musí mít přístup k relaci.');
  for(const [name,ios,standalone,supported,expected] of [
    ['Android',false,false,true,1],['Email Android',false,false,false,0],
    ['iPhone prohlížeč',true,false,false,0],['iPhone ikona',true,true,true,1],['iPhone ikona bez podpory',true,true,false,0]]){
    const elements=new Map();let submitted=0;
    const element=id=>{if(!elements.has(id))elements.set(id,{hidden:true,textContent:'',requestSubmit:()=>submitted++});return elements.get(id);};
    const context={navigator:{userAgent:ios?'iPhone':'Android',standalone,platform:'test',maxTouchPoints:0},
      document:{getElementById:element},matchMedia:()=>({matches:standalone})};
    if(supported){context.Notification={};context.PushManager=class{};context.navigator.serviceWorker={};}
    context.window=context;vm.createContext(context);new vm.Script(scripts[0]).runInContext(context);
    over(submitted===expected,name+': nesprávné spotřebování odkazu.');
    if(ios&&!standalone)over(element('iphoneInfo').hidden===false,'iPhone nejdřív nabídne instalaci ikony.');
    else if(!supported)over(element('phoneInfo').textContent.includes('původní odkaz'),'Nepodporované prostředí vysvětlí další postup bez spotřebování odkazu.');
  }
  console.log(`OK: ${checks} kontrol skutečného e-mailového vstupu, bez sítě a DB.`);
  process.exit(0);
}

// Jen webová rozhraní jsou nahrazena atrapami; tělo aplikačního skriptu se nemění.
async function run({permission='granted',iphone=false,failConfirm=false}={}){
  const calls=[],elements=new Map(),listeners=new Map();let stored=0,confirmed=0;
  const element=id=>{if(!elements.has(id))elements.set(id,{hidden:false,disabled:false,textContent:'',open:false,addEventListener:(kind,fn)=>listeners.set(id+':'+kind,fn)});return elements.get(id);};
  for(const match of html.matchAll(/<[^>]+\bid="([^"]+)"[^>]*>/g))element(match[1]).hidden=/\shidden(?:[\s=>])/.test(match[0]);
  const sub={endpoint:'https://fcm.googleapis.com/test',toJSON:()=>({endpoint:'https://fcm.googleapis.com/test',keys:{p256dh:'fake',auth:'fake'}})};
  const reg={pushManager:{getSubscription:async()=>sub,subscribe:async()=>{throw Error('Funkční odběr se nesmí znovu vytvářet.');}}};
  const Notification={permission,requestPermission:async()=>{Notification.permission='granted';return 'granted';}};
  const navigator={userAgent:iphone?'iPhone':'Android',platform:'test',maxTouchPoints:0,standalone:false,serviceWorker:{register:async()=>reg,ready:Promise.resolve(reg)}};
  const context={navigator,Notification,PushManager:class{},document:{getElementById:element},history:{replaceState:()=>{}},
    matchMedia:()=>({matches:false}),setTimeout:()=>1,setInterval:()=>1,Uint8Array,atob,
    fetch:async(url,options)=>{
      const data=JSON.parse(options.body);calls.push(data);
      if(data.subscription)stored++;
      if(data.action==='potvrdit_prohlizec'){
        confirmed++;
        if(failConfirm&&confirmed===1)return {ok:false,json:async()=>({ok:false,err:'Dočasná chyba potvrzení.'})};
      }
      return {ok:true,json:async()=>({ok:true,cil:'/'})};
    }};
  context.window=context;vm.createContext(context);new vm.Script(scripts[0]).runInContext(context);
  // Počká pouze na frontu slibů, žádné skutečné časovače ani síťové čekání.
  const flush=async()=>{for(let i=0;i<12;i++)await new Promise(resolve=>setImmediate(resolve));};
  await flush();return {calls,elements,listeners,Notification,flush,get stored(){return stored;},get confirmed(){return confirmed;}};
}
(async()=>{
  over(/rel="manifest" crossorigin="use-credentials"/.test(html),'Párovací manifest musí mít přístup k relaci cílového telefonu.');
  over(!html.includes('id="btnPair"'),'Nesmí zbýt další tlačítko Dokončit registraci.');
  let state=await run();
  over(state.stored===1&&state.confirmed===1,'Povolený telefon se automaticky uloží a ověří cookie.');
  over(state.elements.get('done').hidden===false,'Úspěch se zobrazí až po potvrzení.');
  over(state.calls.findIndex(x=>x.subscription)<state.calls.findIndex(x=>x.action==='potvrdit_prohlizec'),'Potvrzení cookie musí být následný požadavek.');
  state=await run({permission:'default'});
  over(state.stored===0,'Bez povolení oznámení se registrace neukládá.');
  await state.listeners.get('btnPerm:click')();await state.flush();
  over(state.stored===1&&state.confirmed===1,'Povolit oznámení samo naváže celé dokončení.');
  state=await run({failConfirm:true});
  over(state.elements.get('done').hidden===true&&state.elements.get('btnRetry').hidden===false,'Chyba potvrzení nesmí zobrazit úspěch a nabídne pouze opakování.');
  state.listeners.get('btnRetry:click')();await state.flush();
  over(state.stored===1&&state.confirmed===2&&state.elements.get('done').hidden===false,'Opakované potvrzení nevytváří novou registraci.');
  state=await run({iphone:true});
  over(state.stored===0&&state.elements.get('btnPerm').disabled,'iPhone mimo ikonu nesmí začít předčasně registrovat jiné úložiště.');
  over(!html.includes('Otevřete tuto registrační stránku v Safari'),'Návod nepředepisuje Safari.');
  console.log(`OK: ${checks} kontrol skutečného klienta registrace, bez sítě a DB.`);
})().catch(error=>{console.error(error);process.exitCode=1;});
