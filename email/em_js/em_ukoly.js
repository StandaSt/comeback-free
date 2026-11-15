/* Samostatny dialog predani spolecneho e-mailu lidem s pristupem ke schrance. */
export async function predat(api,reference,onSaved) {
  const result=await api('task_recipients',reference);
  const dialog=document.createElement('dialog');dialog.className='uk-email-dialog';
  const form=document.createElement('form');form.style.cssText='display:grid;gap:10px;min-width:0';
  const title=document.createElement('h3');title.textContent='Předat e-mail k řešení';form.append(title);
  function field(text,element){const label=document.createElement('label');label.style.cssText='display:grid;gap:4px';label.append(document.createTextNode(text),element);form.append(label);return element;}
  const select=field('Příjemce',document.createElement('select'));select.required=true;
  for(const p of result.people){const option=document.createElement('option');option.value=p.id;option.textContent=p.jmeno;select.append(option);}
  const due=field('Termín vyřešení',document.createElement('input'));due.type='datetime-local';due.required=true;
  const note=field('Zadání pro příjemce',document.createElement('textarea'));note.maxLength=4000;
  const info=document.createElement('p');info.textContent='Text zprávy a přílohy se uloží jako podklady úkolu. Příjemce musí mít přístup ke společné schránce.';form.append(info);
  const error=document.createElement('p');error.setAttribute('role','alert');form.append(error);
  const submit=document.createElement('button');submit.textContent='Předat k přijetí';submit.disabled=!result.people.length;form.append(submit);
  if(!result.people.length)error.textContent='Není dostupný příjemce s potřebnými právy a přístupem ke schránce.';
  const cancel=document.createElement('button');cancel.type='button';cancel.textContent='Zrušit';cancel.onclick=()=>dialog.close();form.append(cancel);
  const key=crypto.randomUUID();
  form.onsubmit=async event=>{event.preventDefault();submit.disabled=true;error.textContent='';try{const saved=await api('task_assign',{...reference,prijemce:Number(select.value),termin:due.value,popis:note.value,klient_id:key},true);await onSaved(saved);dialog.close();}catch(e){error.textContent=e.message;submit.disabled=false;}};
  dialog.style.cssText='width:min(480px,calc(100vw - 24px));max-height:90dvh;overflow:auto;padding:16px;border:1px solid #888;border-radius:8px;background:var(--cb-bg-panel,#fff);color:inherit';
  dialog.append(form);dialog.addEventListener('close',()=>dialog.remove(),{once:true});document.body.append(dialog);dialog.showModal();
}
