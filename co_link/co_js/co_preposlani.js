/* Co-Link: výběr jiného příjemce a potvrzení přeposlání s náhledem podle obsahu u kurzoru. */
(window.CoLinkParts ||= Object.create(null)).preposlani=function(ctx){
  'use strict';
  const {$,state}=ctx;

  // Poslední přímé konverzace zrychlí výběr, úplný seznam zůstane dostupný přes hledání.
  function recentRecipients(people){
    const byId=new Map(people.map(person=>[Number(person.id),person]));
    const recent=new Set();
    for(const chat of state.conversations){
      if(chat.typ!=='soukroma'||Number(chat.archiv)||chat.clenove?.length!==2)continue;
      const peer=chat.clenove.find(id=>Number(id)!==Number(state.me.id));
      const person=byId.get(Number(peer));
      if(person)recent.add(person);
      if(recent.size===5)break;
    }
    return [...recent];
  }

  // Myš určuje bod otevření, klávesnice kotví panel k tlačítku a dotyk má vlastní spodní umístění.
  function pickerAnchor(event){
    if(event.pointerType==='touch'||(!event.pointerType&&event.detail>0&&matchMedia('(pointer:coarse)').matches))return null;
    if(event.detail>0)return {x:event.clientX,top:event.clientY,bottom:event.clientY};
    const trigger=event.currentTarget.getBoundingClientRect();
    return {x:trigger.left+8,top:trigger.top,bottom:trigger.bottom};
  }

  // Náhled změříme podle obsahu s limitem okna a až potom zvolíme stranu původního kliknutí.
  function placeForwardDialog(dialog,p,anchor,pickerHeight){
    const margin=6,gap=3;
    const belowStart=Math.min(innerHeight-margin,Math.max(margin,anchor.bottom+gap));
    const aboveEnd=Math.min(innerHeight-margin,Math.max(margin,anchor.top-gap));
    const below=innerHeight-margin-belowStart,above=aboveEnd-margin;
    let preferredHeight=pickerHeight;
    if(p.classList.contains('co-forward-confirm')){
      dialog.style.setProperty('--co-picker-height','calc(100dvh - 12px)');
      preferredHeight=dialog.offsetHeight;
    }
    const flip=below<preferredHeight&&above>below;
    const left=Math.max(margin,Math.min(anchor.x-8,innerWidth-dialog.offsetWidth-margin));
    p.classList.toggle('co-forward-above',flip);
    dialog.style.setProperty('--co-picker-left',`${left}px`);
    dialog.style.setProperty('--co-picker-edge',`${flip?innerHeight-aboveEnd:belowStart}px`);
    dialog.style.setProperty('--co-picker-height',`${flip?above:below}px`);
  }

  // Výběr jen připraví náhled. Změna konverzace ani zápis do ní v této fázi neprobíhá.
  async function forwardMessage(message,event){
    const anchor=pickerAnchor(event);
    const excluded=new Set([Number(state.me.id),Number(message.autor)]);
    const source=ctx.current();
    // Člen původního soukromého chatu by dostal kopii zpátky do stejné konverzace.
    if(source?.typ==='soukroma')for(const member of source.clenove??[])excluded.add(Number(member));
    const dialog=$('panel'),p=ctx.panel('Vybrat příjemce'),search=ctx.node('input',undefined,'co-forward-search');
    const toolbar=ctx.node('div',undefined,'co-forward-picker-bar');
    const close=ctx.button('×',()=>dialog.close(),'co-forward-picker-close');
    const results=ctx.node('div',undefined,'co-forward-scroll co-forward-recipients');
    p.classList.add('co-forward-flow');
    p.classList.toggle('co-forward-anchored',!!anchor);
    // Nahrazená hlavička má vlastní zavření a dialog si ponechá přístupný název.
    dialog.setAttribute('aria-label','Vybrat příjemce');
    close.setAttribute('aria-label','Zavřít');
    search.type='search';
    search.placeholder='Hledat jméno…';
    search.setAttribute('aria-label','Hledat příjemce podle jména');
    search.autocomplete='off';
    results.setAttribute('role','group');
    toolbar.append(search,close);
    p.append(toolbar,results);
    const pickerHeight=toolbar.offsetHeight+parseFloat(getComputedStyle(results).maxHeight)+2;
    const position=()=>{if(anchor)placeForwardDialog(dialog,p,anchor,pickerHeight);};
    ctx.panelCleanup=()=>{
      dialog.removeAttribute('aria-label');
      if(!anchor)return;
      window.removeEventListener('resize',position);
      for(const name of ['left','edge','height'])dialog.style.removeProperty('--co-picker-'+name);
    };
    if(anchor){
      position();
      window.addEventListener('resize',position);
    }
    // Na telefonu klávesnice nezakrývá poslední kontakty, dokud uživatel sám nezačne hledat.
    const focusSearch=anchor&&!matchMedia('(pointer:coarse)').matches;
    (focusSearch?search:close).focus({preventScroll:true});
    const render=()=>{
      // Stejný seznam povolených lidí používá hledání i nedávné konverzace.
      const people=state.people.filter(person=>!excluded.has(Number(person.id)));
      const term=ctx.nameKey(search.value);
      const recent=term?[]:recentRecipients(people);
      const matches=term?people.filter(person=>ctx.nameKey(person.jmeno).includes(term)):recent.length?recent:people.slice(0,5);
      results.replaceChildren();
      results.setAttribute('aria-label',recent.length?'Nedávné konverzace':'Příjemci');
      for(const person of matches){
        const pick=ctx.button(person.jmeno,()=>confirmForward(message,person,position),'co-forward-person');
        results.append(pick);
      }
      if(!matches.length)results.append(ctx.node('p',term?'Nikdo neodpovídá hledání.':'Nejsou k dispozici žádní příjemci.','co-forward-hint'));
      results.scrollTop=0;
    };
    render();
    search.addEventListener('input',render);
    // Čerstvý adresář vyrenderujeme jen do stále otevřeného výběru.
    try{
      await ctx.contacts();
      if(dialog.open&&results.isConnected)render();
    }catch(error){
      if(dialog.open&&results.isConnected&&!state.people.length){
        const message=error.name==='AbortError'?'Příjemce se nepodařilo načíst včas.':error.message;
        results.replaceChildren(ctx.node('p',message,'co-forward-hint'));
      }
    }
  }

  // Vymění obsah panelu a po změně rozměrů ho znovu umístí u původního kliknutí.
  function confirmForward(message,person,position){
    const dialog=$('panel'),p=$('panel-content');
    if(!dialog.open||!p.classList.contains('co-forward-flow')||p.classList.contains('co-forward-confirm'))return;
    const title='Přeposílaná zpráva';
    const heading=ctx.node('h2',title,'co-forward-heading');
    const recipient=ctx.node('p','Příjemce: ','co-forward-recipient');
    recipient.append(ctx.node('strong',person.jmeno));
    recipient.tabIndex=-1;
    const content=ctx.node('div',undefined,'co-forward-scroll co-forward-content');
    content.tabIndex=0;
    content.setAttribute('role','region');
    content.setAttribute('aria-label','Text a přílohy zprávy');
    const status=ctx.node('p',undefined,'co-forward-status');
    status.setAttribute('role','status');
    status.hidden=true;
    content.append(status);
    const preview=ctx.node('div',undefined,'message-text co-forward-preview');
    const files=message.prilohy;
    const plain=CoText.parse(message.text).text;
    const hasText=plain.replace(/!\[obrázek\]\(co:[1-9][0-9]{0,9}\)/g,'').trim()!=='';
    if(plain.trim()){
      ctx.textContent(preview,message.text,files);
      content.append(preview);
    }
    let include=null;
    const attachments=ctx.node('div',undefined,'co-forward-attachment-option');
    if(files.length){
      include=ctx.check(attachments,'Připojit přílohy ('+files.length+')',true);
      const list=ctx.node('ul',undefined,'co-forward-files');
      for(const file of files){
        const item=ctx.node('li',file.nazev+' ');
        item.append(ctx.node('small','('+ctx.bytes(file.velikost)+')'));
        list.append(item);
      }
      content.append(list);
    }
    const actions=ctx.node('div',undefined,'co-forward-actions');
    const back=ctx.button('Zpět',()=>dialog.close());
    const send=ctx.button('Ano, odeslat',sendForward,'primary');
    const clientId=crypto.randomUUID();
    let sending=false;
    const preventClose=event=>{if(sending)event.preventDefault();};
    dialog.addEventListener('cancel',preventClose);
    const cleanupPosition=ctx.panelCleanup;
    // Načtený obrázek může změnit velikost náhledu až po jeho otevření.
    preview.addEventListener('load',position,true);
    ctx.panelCleanup=()=>{
      dialog.removeEventListener('cancel',preventClose);
      preview.removeEventListener('load',position,true);
      cleanupPosition();
    };
    include?.addEventListener('change',updateSend);
    actions.append(back,send);
    $('panel-title').textContent=title;
    dialog.setAttribute('aria-label',title);
    p.classList.add('co-forward-confirm');
    p.replaceChildren(heading,recipient,content);
    if(include)p.append(attachments);
    p.append(actions);
    updateSend();
    position();
    recipient.focus({preventScroll:true});

    // Odeslání prázdné kopie bez textu i bez přílohy nemá smysl.
    function updateSend(){
      send.disabled=!hasText&&!include?.checked;
    }

    // Server osloví až potvrzení. Pokus po výpadku zachová stejný identifikátor a přílohy.
    async function sendForward(){
      if(sending||!dialog.open||!send.isConnected||send.disabled)return;
      sending=true;
      send.disabled=back.disabled=true;
      if(include)include.disabled=true;
      status.textContent='Přeposílám…';
      status.hidden=false;
      status.classList.remove('is-error');
      position();
      content.scrollTop=0;
      try{
        await ctx.api('preposlat',{
          zprava:Number(message.id),revize:Number(message.revize),prijemce:Number(person.id),
          s_prilohami:!!include?.checked,klient_id:clientId
        });
        if(dialog.open&&send.isConnected)dialog.close();
        ctx.notice('Přeposláno.');
      }catch(error){
        if(!dialog.open||!send.isConnected)return;
        sending=false;
        back.disabled=false;
        updateSend();
        status.classList.add('is-error');
        status.textContent=error.name==='AbortError'?'Server neodpověděl včas. Zkuste odeslání znovu.':error.message||'Zprávu se nepodařilo přeposlat.';
        position();
      }
    }
  }

  return {forwardMessage};
};
