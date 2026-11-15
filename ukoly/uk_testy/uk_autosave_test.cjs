// Izolovane overeni poradi kliku, ticheho ukladani bez zmen rozlozeni a zastaveni pri chybe, bez site.
const fs=require('fs'),vm=require('vm'),assert=require('assert');
const source=fs.readFileSync(require('path').join(__dirname,'../uk_js/uk_sprava.js'),'utf8');
function fixture(failure=false){
  const listeners={},requests=[],box={textContent:'',hidden:true,classList:{toggle(){}},append(){}};
  const checkbox={name:'role[3][]',type:'checkbox',value:'5',checked:false,disabled:false,checkValidity(){return true;}};
  const token={name:'cb_crf',value:'test-token'};
  const form={dataset:{endpoint:'/sprava',returnUrl:'/navrat',structure:'otisk'},elements:{cb_crf:token},querySelectorAll(){return [checkbox,token];},querySelector(selector){return selector==='[data-uk-save-status]'?box:null;},addEventListener(name,fn){listeners[name]=fn;}};
  const doc={readyState:'complete',querySelectorAll(){return [form];},addEventListener(){},createElement(){return {addEventListener(){}};}};
  const context={document:doc,window:{addEventListener(){}},location:{assign(){}},setTimeout(){return 0;},clearTimeout(){},console,fetch:async(url,options)=>{requests.push(JSON.parse(options.body));return {ok:!failure,json:async()=>failure?{ok:false,error:'Konflikt nastavení'}:{ok:true,hodnota:requests.at(-1).hodnota}};}};
  vm.runInNewContext(source,context);
  return {checkbox,listeners,requests,box};
}
async function drain(){for(let i=0;i<30;i++)await Promise.resolve();}
(async()=>{
  const a=fixture();a.checkbox.checked=true;a.listeners.change({target:a.checkbox});assert.equal(a.box.hidden,true,'Ani probihajici zapis nesmi pridat stavovy pruh');a.checkbox.checked=false;a.listeners.change({target:a.checkbox});await drain();
  assert.equal(a.requests.length,2);assert.deepEqual(a.requests[0],{typ:'role',level:3,role:5,puvodni:0,hodnota:1});assert.deepEqual(a.requests[1],{typ:'role',level:3,role:5,puvodni:1,hodnota:0});
  assert.equal(a.checkbox.checked,false);assert.equal(a.box.hidden,true);assert.equal(a.box.textContent,'');
  const b=fixture(true);b.checkbox.checked=true;b.listeners.change({target:b.checkbox});await drain();assert.equal(b.checkbox.disabled,true);assert.match(b.box.textContent,/Konflikt/);assert.doesNotMatch(b.box.textContent,/^Uloženo$/);
  b.checkbox.checked=false;b.listeners.change({target:b.checkbox});await drain();assert.equal(b.requests.length,1);
  console.log('OK: rychle kliky se ukladaji postupne a potichu; probihajici ani uspesny zapis nezobrazi pruh, chyba zustane viditelna.');
})().catch(e=>{console.error(e);process.exitCode=1;});
