/* Tiche automaticke ukladani jednotlivych poli; uspesny zapis nemeni rozlozeni, zobrazuje se jen chyba. */
(() => {
  'use strict';
  const forms=new WeakMap();
  // Hodnota checkboxu je explicitni nula nebo jednicka, nikoli nepritomnost v celem formulari.
  function value(el){return el.type==='checkbox'?(el.checked?1:0):el.value;}
  function field(el){
    let m;
    if((m=el.name.match(/^role\[(\d+)\]\[\]$/)))return {typ:'role',level:Number(m[1]),role:Number(el.value)};
    if((m=el.name.match(/^schopnost\[(\d+):([a-z_]+)\]$/)))return {typ:'schopnost',level:Number(m[1]),akce:m[2]};
    if((m=el.name.match(/^pravidlo\[(\d+):(\d+):([a-z_]+)\]$/)))return {typ:'pravidlo',level:Number(m[1]),cil:Number(m[2]),akce:m[3]};
    if((m=el.name.match(/^nazev\[(\d+)\]$/)))return {typ:'nazev',level:Number(m[1])};
    if(['limit_hodin','vedeni_level'].includes(el.name))return {typ:el.name};
    return null;
  }
  // Bezny zapis nevklada zadny radek nad tabulky a neposouva obsah ani fokus.
  function showError(form,text){
    const box=form.querySelector('[data-uk-save-status]');
    box.textContent=text;box.hidden=false;box.classList.toggle('uk-alert',true);
  }
  // Jediny zapis bezi vzdy az po potvrzeni predchoziho; dalsi klik si pamatuje vlastni cilovou hodnotu.
  async function flush(form,state){
    if(state.busy||state.failed)return;state.busy=true;
    try{
      while(state.queue.length){
        const item=state.queue.shift();
        const payload=item.create?item.payload:{...field(item.el),puvodni:state.saved.get(item.el),hodnota:item.next};
        if(['limit_hodin','vedeni_level'].includes(payload.typ))payload.hodnota=Number(payload.hodnota);
        const response=await fetch(form.dataset.endpoint,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json','X-Comeback-Crf':form.elements.cb_crf.value},body:JSON.stringify(payload)});
        let result;try{result=await response.json();}catch{throw new Error('Server nepotvrdil uložení. Obnovte stránku před další úpravou.');}
        if(!response.ok||!result.ok)throw new Error(result.error||'Změna se neuložila. Obnovte stránku.');
        if(item.el){
          state.saved.set(item.el,result.hodnota);
          // Odezva nesmi prepsat novejsi rozepsanou zmenu stejneho pole.
          if(item.el.type!=='checkbox'&&value(item.el)===item.next)item.el.value=String(result.hodnota);
          if(form.dispatchEvent)form.dispatchEvent(new CustomEvent('uk:setting-saved',{detail:{...field(item.el),hodnota:result.hodnota}}));
        }
        if(result.obnovit)state.reload=true;
      }
    }catch(error){
      // Po ztrate odpovedi nelze predpokladat ani uspech, ani rollback. Stav obnovi az novy GET.
      state.failed=true;state.queue.length=0;
      for(const el of form.querySelectorAll('input,select'))el.disabled=true;
      showError(form,error.message+' Další změny jsou pozastavené do obnovení stránky.');
      const retry=document.createElement('button');retry.type='button';retry.textContent='Obnovit stránku';retry.addEventListener('click',()=>location.assign(form.dataset.returnUrl));form.querySelector('[data-uk-save-status]').append(' ',retry);
    }finally{state.busy=false;}
    if(state.reload&&!state.failed)location.assign(form.dataset.returnUrl);
  }
  // Vlozeni levelu ceka na opusteni obou poli, aby mohl uzivatel nejprve upravit i poradi.
  function createLevel(form,state){
    if(state.creating||state.failed)return;
    const name=form.elements.novy_level,order=form.elements.nove_poradi;
    if(!name.value.trim())return;
    if(!name.checkValidity()||!order.checkValidity()){showError(form,'Vyplňte platný název a pořadí nového levelu.');return;}
    state.creating=true;
    state.queue.push({create:true,payload:{typ:'novy_level',hodnota:name.value.trim(),poradi:Number(order.value),puvodni:form.dataset.structure}});
    name.disabled=true;order.disabled=true;flush(form,state);
  }
  // Delegovane udalosti pracuji i po vymene obsahu pracovni plochy bez dvojiteho navazani.
  function init(){
    document.querySelectorAll('[data-uk-settings]').forEach(form=>{
      if(forms.has(form))return;
      const state={saved:new WeakMap(),queue:[],busy:false,failed:false,creating:false,reload:false};forms.set(form,state);
      form.querySelectorAll('input,select').forEach(el=>{if(field(el))state.saved.set(el,value(el));});
      form.addEventListener('change',event=>{
        const el=event.target;if(state.failed||!field(el))return;
        if(!el.checkValidity()){showError(form,'Hodnota není platná a nebyla uložena.');return;}
        if(!form.querySelector(':invalid'))form.querySelector('[data-uk-save-status]').hidden=true;
        state.queue.push({el,next:value(el)});flush(form,state);
      });
      form.addEventListener('focusout',event=>{const group=event.target.closest('[data-uk-new-level]');if(group&&!group.contains(event.relatedTarget))createLevel(form,state);});
      form.addEventListener('submit',event=>{event.preventDefault();if(document.activeElement?.closest('[data-uk-new-level]'))createLevel(form,state);else document.activeElement?.blur();});
    });
  }
  function pending(){return [...document.querySelectorAll('[data-uk-settings]')].some(form=>{const s=forms.get(form);return s&&(s.busy||s.queue.length);});}
  window.addEventListener('beforeunload',event=>{if(pending()){event.preventDefault();event.returnValue='';}});
  document.addEventListener('cb:main-before-load',event=>{if(pending())event.preventDefault();});
  document.addEventListener('DOMContentLoaded',init);document.addEventListener('cb:main-swapped',init);
  if(document.readyState!=='loading')init();
})();
