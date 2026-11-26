// Ověří skutečný skript čekacího modálu: odpočet z platnosti serveru, expiraci a zachování výsledku schválení.
'use strict';
const fs=require('node:fs'),vm=require('node:vm');
const html=fs.readFileSync(0,'utf8');
const source=[...html.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/g)].map(m=>m[1]).find(s=>s.includes('function kontrola2fa'));
if(!source)throw Error('Chybí skutečný skript čekacího modálu.');
let checks=0;
function over(ok,message){if(!ok)throw Error(message);checks++;}
// Nahrazujeme pouze prohlížeč a čas; aplikační skript zůstává přesně jako v šabloně.
async function browser(first){
  let now=100000,response=first;
  const elements=new Map(),intervals=new Map(),timeouts=new Map();let serial=0;
  const element=id=>{if(!elements.has(id))elements.set(id,{textContent:'',hidden:false,disabled:false,dataset:{},addEventListener(){},setAttribute(){},querySelector(){return null;}});return elements.get(id);};
  const context={document:{getElementById:element},Date:{now:()=>now},window:{location:{}},
    setInterval:(fn,ms)=>{intervals.set(++serial,{fn,ms});return serial;},clearInterval:id=>intervals.delete(id),
    setTimeout:(fn,ms)=>{timeouts.set(++serial,{fn,ms});return serial;},clearTimeout:id=>timeouts.delete(id),
    fetch:async url=>({json:async()=>String(url).includes('check=1')?response:{}})};
  vm.createContext(context);new vm.Script(source).runInContext(context);
  const flush=async()=>{for(let i=0;i<5;i++)await new Promise(r=>setImmediate(r));};
  await flush();
  return {elements,intervals,flush,advance(ms){now+=ms;for(const item of [...intervals.values()])if(item.ms===1000)item.fn();},
    async poll(value){response=value;for(const item of [...intervals.values()])if(item.ms===2000)item.fn();await flush();}};
}
(async()=>{
  over(html.includes('Mám nový telefon,<br>chci si ho registrovat v IS.'),'Text nového telefonu má požadované zalomení.');
  over(/style="text-align:center;">Mám nový telefon,<br>/.test(html),'Text nového telefonu je vycentrovaný.');
  let page=await browser({ok:true,stav:'ceka',zbyva_sec:120});
  over(page.elements.get('cb2faStatus').textContent.endsWith('02:00'),'Dvouminutová výzva začíná 02:00.');
  page.advance(1000);
  over(page.elements.get('cb2faStatus').textContent.endsWith('01:59'),'Odpočet se mění každou sekundu bez nového pollingu.');
  await page.poll({ok:true,stav:'ceka',zbyva_sec:37});
  over(page.elements.get('cb2faStatus').textContent.endsWith('00:37'),'Načtení kratší platnosti z DB nesmí obnovit dvě minuty.');
  page.advance(37000);
  over(page.elements.get('cb2faPushInfo').hidden,'Po místním vypršení zmizí informace o odeslané notifikaci.');
  over(page.elements.get('cb2faStatus').textContent.includes('vypršela'),'Po vypršení se ukáže stav expirace.');
  page=await browser({ok:true,stav:'exp'});
  over(page.elements.get('cb2faPushInfo').hidden,'Expirace vrácená serverem také skryje text notifikace.');
  page=await browser({ok:true,stav:'ceka',zbyva_sec:20});
  await page.poll({ok:true,stav:'ok'});page.advance(30000);
  over(page.elements.get('cb2faStatus').textContent.includes('Přístup schválen'),'Odpočet nesmí přepsat schválené přihlášení.');
  console.log(`OK: ${checks} kontrol skutečného 2FA odpočtu bez sítě a DB.`);
})().catch(error=>{console.error(error);process.exitCode=1;});
