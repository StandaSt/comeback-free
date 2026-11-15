/* Kompaktni zadani ze zpravy: protistrana konverzace, povoleny typ a nove prilohy bez zmeny prav. */
(window.CoLinkParts ||= Object.create(null)).ukoly=function(ctx){
  'use strict';
  // Kontext zachytime pred cekanim na API, aby zmena konverzace nevybrala jinou protistranu.
  async function vytvoritUkol(message){
    const conversation=ctx.state.conversations.find(c=>Number(c.id)===Number(message.konverzace||ctx.state.cid));
    const peers=conversation?.typ==='soukroma'?(conversation.clenove||[]).map(Number).filter(id=>id!==Number(ctx.state.me.id)):[];
    const response=await ctx.api('ukol_prijemci',{});
    const p=ctx.panel('Zadání ze zprávy');p.classList.add('co-task-panel');
    if(!response.people.length){p.append(ctx.node('p','Nejsou dostupní příjemci podle pravidel Úkolů.'));return;}
    const form=ctx.node('form',undefined,'co-task-form');p.append(form);
    const title=ctx.field(form,'Název zadání','');title.required=true;title.maxLength=200;
    const row=ctx.node('div',undefined,'co-task-row');form.append(row);
    const typeLabel=ctx.node('label','Typ','field co-task-type'),type=ctx.node('select');typeLabel.append(type);row.append(typeLabel);
    const label=ctx.node('label','Příjemce','field co-task-recipient'),select=ctx.node('select');select.required=true;
    const empty=ctx.node('option','Vyberte příjemce');empty.value='';select.append(empty);
    for(const person of response.people){const o=ctx.node('option',person.jmeno);o.value=person.id_user;select.append(o);}label.append(select);row.append(label);
    if(peers.length===1&&response.people.some(person=>Number(person.id_user)===peers[0]))select.value=String(peers[0]);
    // Nabidka typu je pouze napoveda; rozhodujici kontrolu vztahu i prav nadale provadi server.
    function syncType(){
      const previous=type.value,person=response.people.find(person=>Number(person.id_user)===Number(select.value));
      type.replaceChildren();for(const [value,text] of [['ukol','Úkol'],['pozadavek','Požadavek']]){
        if(person&&!person.typy.includes(value))continue;
        const option=ctx.node('option',text);option.value=value;type.append(option);
      }
      if(Array.from(type.options).some(option=>option.value===previous))type.value=previous;
    }
    select.addEventListener('change',syncType);syncType();
    const due=ctx.field(form,'Termín','', 'datetime-local');due.required=true;due.parentElement.classList.add('co-task-due');
    const textLabel=ctx.node('label','Doplňující zadání','field'),text=ctx.node('textarea');text.rows=2;text.maxLength=4000;textLabel.append(text);form.append(textLabel);
    const filesLabel=ctx.node('label','Přidat přílohy','field'),files=ctx.node('input');files.type='file';files.multiple=true;filesLabel.append(files);form.append(filesLabel);
    form.append(ctx.node('p','Původní přílohy zůstávají v konverzaci. Sem přidejte nové podklady. Limit 20 MB na soubor, 50 MB celkem.','co-task-hint'));
    const error=ctx.node('p',undefined,'co-task-error');error.setAttribute('role','alert');error.hidden=true;form.append(error);
    const actions=ctx.node('div',undefined,'co-task-actions'),submit=ctx.node('button','Vytvořit zadání');submit.type='submit';actions.append(submit);form.append(actions);
    const client=crypto.randomUUID();
    // FormData predava soubory stejnym CSRF chranenym API; kopie podkladu vzniknou atomicky s ukolem.
    form.onsubmit=async e=>{e.preventDefault();error.hidden=true;submit.disabled=true;try{
      const picked=Array.from(files.files);if(picked.length>30||picked.some(file=>file.size<1||file.size>20*1024*1024)||picked.reduce((size,file)=>size+file.size,0)>50*1024*1024)throw new Error('Přílohy smí mít nejvýše 20 MB na soubor a 50 MB celkem, nejvýše 30 souborů.');
      const data=new FormData();for(const [key,value] of Object.entries({zprava:Number(message.id),prijemce:Number(select.value),nazev:title.value,typ:type.value,termin:due.value,popis:text.value,klient_id:client}))data.set(key,String(value));
      for(const file of picked)data.append('prilohy[]',file);
      const r=await ctx.api('ukol_vytvorit',data);if(p.isConnected&&p.contains(form))ctx.$('panel').close();ctx.notice('Vytvořeno zadání #'+r.id);
    }catch(e){error.textContent=e.message;error.hidden=false;submit.disabled=false;}};
  }
  return {vytvoritUkol};
};
