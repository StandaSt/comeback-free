/* Co-Link: osobní záložky K vyřízení, přechod na zprávu a vrácení omylem odebraného označení. */
(window.CoLinkParts ||= Object.create(null)).vyrizeni=function(ctx){
  'use strict';
  const {$,state}=ctx;
  // Osobní stav pochází výhradně ze serveru aktuálního účtu, nikoli z lokální paměti zařízení.
  function reminderState(value){
    const next=value||{pripraveno:false,zpravy:[]};
    const changed=JSON.stringify(next)!==JSON.stringify(state.vyrizeni);
    if(changed)state.signature='';
    state.vyrizeni=next;
    const send=$('send-reminder');if(send){send.disabled=!next.pripraveno;send.title=next.pripraveno?'Odeslat a připomenout':'Osobní připomínky zatím nejsou připravené.';}
    return changed;
  }
  // Počet připomínek je samostatný a nikdy se nepřičítá k nepřečteným zprávám.
  function reminderButton(action=showTasks,cls='conversation task-menu'){
    const count=state.vyrizeni?.zpravy.length||0;
    const btn=ctx.button('⚑ K vyřízení · '+count,action,cls);
    btn.disabled=!state.vyrizeni?.pripraveno;
    return btn;
  }
  // Změnu zvýraznění zobrazíme až po potvrzení zápisu; chyba ponechá původní stav.
  async function toggleReminder(message,marked,showUndo=true){
    const d=await ctx.api('vyrizeni',{zprava:Number(message.id),oznaceno:marked});
    reminderState(d.vyrizeni);ctx.conversationList();
    if(state.cid)ctx.renderMessages();
    if(ctx.taskHost?.isConnected)await loadTasks(ctx.taskHost);
    if(!marked&&showUndo)ctx.notice('Označeno jako vyřízené.',()=>toggleReminder(message,true,false));
  }
  // Seznam má vlastní kořen, aby pomalá odpověď nepřepsala nově otevřený dialog.
  async function showTasks(){
    const p=ctx.panel('K vyřízení'),host=ctx.node('div',undefined,'task-list');p.append(host);ctx.taskHost=host;
    await loadTasks(host);
  }
  // Obsah zůstává textem se stejným bezpečným formátováním jako v konverzaci.
  async function loadTasks(host){
    const request=(host.taskRequest||0)+1;host.taskRequest=request;host.replaceChildren(ctx.node('p','Načítám…','hint'));
    const d=await ctx.api('k_vyrizeni');if(!host.isConnected||host.taskRequest!==request)return;host.replaceChildren();
    if(!d.zpravy.length)host.append(ctx.node('p','Vše je vyřízené.','hint'));
    for(const m of d.zpravy){
      const row=ctx.node('article',undefined,'task-item'),c=state.conversations.find(c=>Number(c.id)===Number(m.konverzace));
      row.append(ctx.node('strong',c?ctx.title(c):'Konverzace'),ctx.node('small',m.jmeno+' · '+ctx.date(m.vytvoreno)));
      const text=ctx.node('div',undefined,'message-text');ctx.textContent(text,m.text||'Zpráva s přílohou');row.append(text);
      const tools=ctx.node('div',undefined,'message-tools');
      tools.append(ctx.button('Přejít na zprávu',async()=>{$('panel').close();await ctx.openChat(Number(m.konverzace),{zprava:Number(m.id),rodic:Number(m.rodic)||0});}),ctx.button('Vyřízeno ✓',()=>toggleReminder(m,false)));
      row.append(tools);host.append(row);
    }
  }
  return {reminderState,reminderButton,toggleReminder,showTasks,loadTasks};
};
