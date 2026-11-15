/* Co-Link: kompaktní přehled soukromých out/in, skupinových out a nepřečtených; pevné ovládání a evidence aktivity bez pollingu. */
(window.CoLinkParts ||= Object.create(null)).vyuziti=function(ctx){
  'use strict';
  const {$,state,embedded}=ctx;
  const node=(...args)=>ctx.node(...args),button=(...args)=>ctx.button(...args),api=(...args)=>ctx.api(...args);
  const periods=[['dnes','Dnes'],['7dni','Posledních 7 dní'],['30dni','Posledních 30 dní'],['mesic','Tento měsíc'],['vse','Vše']];
  const columns=[['jmeno','Uživatel'],['soukrome_out','Soukromé out'],['soukrome_in','Soukromé in'],['skupiny_out','Skupiny out'],['neprectene','Nepřečtené'],['pc','Otevření PC'],['mobil','Otevření mobil'],['aktivni_dny','Aktivní dny'],['posledni_otevreni','Poslední otevření'],['posledni_odeslani','Poslední odeslání']];
  const number=value=>Number(value||0).toLocaleString('cs-CZ');
  const moment=value=>value?new Date(value.replace(' ','T')).toLocaleString('cs-CZ',{day:'numeric',month:'numeric',year:'numeric',hour:'2-digit',minute:'2-digit'}):'—';
  let period='30dni',query='',inactive=true,sort='soukrome_out',direction=-1;

  // Počet se zapisuje při spuštění nebo návratu po půlhodině bez obsluhy, nikoli při obnově seznamu zpráv.
  let instance='',lastInteraction=0,lastSaved=0,usagePending=false,usageBound=false;
  const makeInstance=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
  // Společné rozpoznání respektuje Fold s desktopovým UA i ruční volbu; malé okno PC samo není mobil.
  function usagePlatform(){
    if(window.CB_ZARIZENI)return window.CB_ZARIZENI.info().typ;
    if(navigator.userAgentData?.mobile||/Android|iPhone|iPad|iPod/.test(navigator.userAgent)||(/Macintosh/.test(navigator.userAgent)&&navigator.maxTouchPoints>1))return 'mobil';
    return navigator.userAgent?'pc':'nezname';
  }
  // Iframe v IS není aktivní, když je skrytý jeho rodič nebo uživatel odešel do jiné záložky prohlížeče.
  function usageVisible(){
    if(document.hidden)return false;
    if(embedded){try{if(window.parent.document.hidden||!window.frameElement?.getClientRects().length)return false;}catch(_){return false;}}
    return true;
  }
  // Aktivita se odesílá nejvýše jednou za minutu, při výpadku se opakuje stejné ID návštěvy.
  async function usageTouch(){
    if(!state.me||!usageVisible())return;
    const now=Date.now();
    if(!instance||now-lastInteraction>=30*60*1000){instance=makeInstance();lastSaved=0;}
    lastInteraction=now;
    if(usagePending||now-lastSaved<60000)return;
    const sentInstance=instance;
    usagePending=true;
    try{
      await api('vyuziti_aktivita',{instance:sentInstance,platforma:usagePlatform(),prostredi:embedded?'is':'samostatne'});
      if(instance===sentInstance)lastSaved=now;
    }catch(_){/* Síťový výpadek se znovu zkusí se stejným ID, běžná komunikace pokračuje. */}
    finally{usagePending=false;}
  }
  // Posluchače jsou svázány jen jednou, i když se po obnovení identity znovu spustí klient.
  function initUsage(){
    if(!usageBound){
      usageBound=true;
      for(const event of ['pointerdown','keydown','wheel','touchstart'])document.addEventListener(event,usageTouch,{passive:true});
      document.addEventListener('visibilitychange',()=>{if(!document.hidden)usageTouch();});
      window.addEventListener('focus',usageTouch);
      window.addEventListener('online',usageTouch);
    }
    usageTouch();
  }

  // Jediný panel zobrazuje jen povolené záložky; data statistik server navíc chrání právem 704.
  async function coAdministrace(){
    if(!state.rights[703]&&!state.rights[704])return;
    const panel=ctx.panel('Administrace Co-Linku');panel.className='co-admin';
    const root=node('div',undefined,'co-admin-root'),tabs=node('div',undefined,'co-admin-tabs'),content=node('div');
    tabs.setAttribute('role','tablist');tabs.setAttribute('aria-label','Administrace Co-Linku');
    root.append(tabs,content);panel.append(root);
    let generation=0;
    const available=[];
    if(state.rights[703])available.push(['prilohy','Přílohy']);
    if(state.rights[704])available.push(['vyuziti','Využití Co-Linku']);
    // Odpověď ze zavřené záložky nesmí přepsat novější obsah společného panelu.
    async function select(id){
      const ticket=++generation;
      const current=()=>ticket===generation&&root.isConnected&&$('panel').open;
      content.classList.toggle('co-usage-active',id==='vyuziti');
      for(const b of tabs.children){const selected=b.dataset.tab===id;b.setAttribute('aria-selected',String(selected));b.tabIndex=selected?0:-1;}
      content.replaceChildren(node('p','Načítám…','hint'));content.id='co-admin-tab-content';content.setAttribute('role','tabpanel');content.setAttribute('aria-labelledby','co-admin-tab-'+id);
      try{
        if(id==='prilohy'){
          const data=await api('nastaveni');if(!current())return;
          content.replaceChildren();
          const limit=ctx.field(content,'Maximální velikost jedné přílohy (MB)',data.nastaveni.priloha_mb,'number');limit.min=1;limit.max=2048;limit.required=true;
          const save=button('Uložit nastavení',async()=>{
            if(!limit.reportValidity())return;
            save.disabled=true;
            try{await api('nastaveni_ulozit',{priloha_mb:Number(limit.value)});if(current())ctx.notice('Nastavení bylo uloženo.');}
            finally{save.disabled=false;}
          },'primary');content.append(save);
        }else await overview(content,current);
      }catch(error){if(current())content.replaceChildren(node('p',error.message,'hint'),button('Zkusit znovu',()=>select(id)));}
    }
    for(const [id,label] of available){
      const b=button(label,()=>select(id));b.dataset.tab=id;b.id='co-admin-tab-'+id;b.setAttribute('role','tab');b.setAttribute('aria-controls','co-admin-tab-content');tabs.append(b);
      b.addEventListener('keydown',event=>{
        if(!['ArrowLeft','ArrowRight','Home','End'].includes(event.key))return;
        event.preventDefault();const list=[...tabs.children],index=list.indexOf(b);
        const next=event.key==='Home'?0:event.key==='End'?list.length-1:(index+(event.key==='ArrowRight'?1:-1)+list.length)%list.length;
        list[next].focus();list[next].click();
      });
    }
    await select(available[0][0]);
  }

  // Souhrnné bloky zůstávají zachovány, počet a popisek jsou vedle sebe v nízkém řádku.
  function cards(parent,items){const grid=node('div',undefined,'co-usage-cards');for(const [label,value] of items){const card=node('div');card.append(node('strong',value),node('span',label));grid.append(card);}parent.append(grid);}
  // Stejně jako tabulky IS má přehled horní řádek filtrů a pod ním názvy se šipkami řazení.
  function usageTable(parent,rows,onPerson,includeInactive){
    const wrap=node('div',undefined,'co-usage-table-wrap cb_table_wrap'),table=node('table',undefined,'co-usage-table cb_table');wrap.tabIndex=0;wrap.setAttribute('aria-label','Využití Co-Linku podle uživatelů');
    const head=node('thead'),filters=node('tr',undefined,'filter-row'),tr=node('tr');
    const search=node('input',undefined,'filter-input');search.type='search';search.value=query;search.placeholder='Jméno…';search.setAttribute('aria-label','Filtrovat uživatele');
    for(const [index,[key,label]] of columns.entries()){
      const filter=node('th');if(index===0)filter.append(search);filters.append(filter);
      const th=node('th'),link=node('a',undefined,'co-usage-sort');link.href='#';
      link.addEventListener('click',event=>{event.preventDefault();direction=sort===key?-direction:(key==='jmeno'?1:-1);sort=key;render();});
      th.scope='col';link.append(node('span',label),node('span',undefined,'co-usage-sort-arrow'));th.append(link);tr.append(th);
    }
    head.append(filters,tr);const body=node('tbody');table.append(head,body);wrap.append(table);parent.append(wrap);
    // Překresluje jen řádky; rozepsaný filtr a jeho kurzor i pevná hlavička zůstávají na místě.
    function render(){
      for(const [index,[key]] of columns.entries()){const th=tr.children[index];th.setAttribute('aria-sort',sort===key?(direction===1?'ascending':'descending'):'none');th.querySelector('.co-usage-sort-arrow').textContent=sort===key?(direction===1?'↑':'↓'):'↕';}
      const ordered=rows.filter(row=>(includeInactive()||row.aktivni_dny>0)&&row.jmeno.toLocaleLowerCase('cs').includes(query.toLocaleLowerCase('cs'))).sort((a,b)=>{
        const x=a[sort],y=b[sort],order=typeof x==='number'?x-y:String(x||'').localeCompare(String(y||''),'cs',{numeric:true});
        return direction*order||a.jmeno.localeCompare(b.jmeno,'cs');
      });
      body.replaceChildren();
      for(const row of ordered){const line=node('tr');for(const [key] of columns){const td=node('td');if(key==='jmeno'){const link=node('a',row.jmeno,'co-usage-person');link.href='#';if(!row.pristup)link.title='Bez aktuálního přístupu do Co-Linku';link.addEventListener('click',event=>{event.preventDefault();onPerson(row.uzivatel);});td.append(link);}else td.textContent=key.startsWith('posledni_')?moment(row[key]):number(row[key]);line.append(td);}body.append(line);}
      if(!ordered.length){const td=node('td','Pro vybraný filtr nejsou žádní uživatelé.');td.colSpan=columns.length;const line=node('tr');line.append(td);body.append(line);}
      wrap.scrollTop=0;
    }
    search.addEventListener('input',()=>{query=search.value;render();});render();return render;
  }

  // Filtry si pamatují období při návratu z detailu; rychlé přepnutí nezobrazí starou odpověď.
  async function overview(parent,current){
    parent.replaceChildren();
    const controls=node('div',undefined,'co-usage-filters'),label=node('label','Období','field'),select=node('select');
    for(const [value,text] of periods){const option=node('option',text);option.value=value;select.append(option);}select.value=period;label.append(select);controls.append(label);
    const include=ctx.check(controls,'Zobrazit i uživatele bez aktivity',inactive);
    const result=node('div',undefined,'co-usage-result');parent.append(controls,result);
    let redraw=null;
    include.addEventListener('change',()=>{inactive=include.checked;redraw?.();});
    let request=0;
    async function load(){
      const ticket=++request;redraw=null;include.closest('label').hidden=false;result.replaceChildren(node('p','Načítám statistiku…','hint'));
      try{
        const data=await api('vyuziti',null,{obdobi:period});if(!current()||ticket!==request||!result.isConnected)return;
        result.replaceChildren();
        if(!data.pripraveno){result.append(node('p','Statistika zatím není připravená. Nejdříve je potřeba spustit připravené SQL pro evidenci využití.','hint'));return;}
        const rows=data.uzivatele,currentPeople=rows.filter(r=>r.pristup),active=currentPeople.filter(r=>r.aktivni_dny>0).length;
        const sum=key=>rows.reduce((total,row)=>total+row[key],0);
        cards(result,[['Využilo Co-Link',number(active)+' z '+number(currentPeople.length)],['Odeslané zprávy',number(sum('odeslano'))],['Otevření na PC',number(sum('pc'))],['Otevření na mobilu',number(sum('mobil'))]]);
        if(sum('nezname'))result.append(node('p','Otevření s nerozlišeným zařízením: '+number(sum('nezname')),'hint'));
        redraw=usageTable(result,rows,id=>detail(id),()=>inactive);
      }catch(error){if(current()&&ticket===request&&result.isConnected)result.replaceChildren(node('p',error.message,'hint'),button('Zkusit znovu',load));}
    }
    async function detail(id){
      const ticket=++request;redraw=null;include.closest('label').hidden=true;select.disabled=true;result.replaceChildren(node('p','Načítám detail…','hint'));
      try{
        const data=await api('vyuziti',null,{obdobi:period,uzivatel:id});if(!current()||ticket!==request||!result.isConnected)return;
        const heading=node('div',undefined,'co-usage-detail-head');heading.append(button('← Zpět na přehled',load));result.replaceChildren(heading);
        if(!data.pripraveno){result.append(node('p','Evidence využití není dostupná.','hint'));return;}
        const person=data.uzivatel;heading.append(node('h3',person.jmeno));
        cards(result,[['Soukromé out',number(person.soukrome_out)],['Soukromé in',number(person.soukrome_in)],['Skupiny out',number(person.skupiny_out)],['Nepřečtené',number(person.neprectene)],['Otevření PC / mobil',number(person.pc)+' / '+number(person.mobil)],['Aktivní dny',number(person.aktivni_dny)],['Poslední otevření',moment(person.posledni_otevreni)],['Poslední odeslání',moment(person.posledni_odeslani)]]);
        cards(result,[['Odeslané přílohy',number(data.prilohy.pocet)],['Velikost příloh',Number(data.prilohy.bajtu)===0?'0 B':ctx.bytes(data.prilohy.bajtu)]]);
        const names={soukroma:'Soukromé zprávy',skupina:'Skupiny',kanal:'Kanály'};
        const detailRows=[['Zprávy podle druhu konverzace']];
        for(const [key,name] of Object.entries(names)){const r=data.typy.find(row=>row.skupina===key)||{};detailRows.push([name,...['soukrome_out','soukrome_in','skupiny_out','neprectene'].map(k=>number(r[k])),'—','—']);}
        detailRows.push(['Využití po dnech']);
        for(const r of data.dny.sort((a,b)=>b.skupina.localeCompare(a.skupina)))detailRows.push([r.skupina.split('-').reverse().join('.'),...['soukrome_out','soukrome_in','skupiny_out','neprectene','pc','mobil'].map(k=>number(r[k]))]);
        simpleTable(result,['Druh / den','Soukromé out','Soukromé in','Skupiny out','Nepřečtené','Otevření PC','Otevření mobil'],detailRows);
      }catch(error){if(current()&&ticket===request&&result.isConnected)result.replaceChildren(node('p',error.message,'hint'),button('Zpět na přehled',load));}
      finally{if(ticket===request)select.disabled=false;}
    }
    select.addEventListener('change',()=>{period=select.value;load();});await load();
  }
  // Detail má jedinou posuvnou tabulku pro druhy konverzací i dny; souhrny a návrat zůstávají pevné.
  function simpleTable(parent,headings,rows){
    const wrap=node('div',undefined,'co-usage-table-wrap cb_table_wrap'),table=node('table',undefined,'co-usage-table cb_table');wrap.tabIndex=0;
    const head=node('thead'),line=node('tr');for(const text of headings){const th=node('th',text);th.scope='col';line.append(th);}head.append(line);table.append(head);
    const body=node('tbody');for(const values of rows){const tr=node('tr');if(values.length===1){const th=node('th',values[0]);th.colSpan=headings.length;th.scope='rowgroup';tr.className='co-usage-section';tr.append(th);}else for(const value of values)tr.append(node('td',value));body.append(tr);}
    if(!rows.length){const td=node('td','Za vybrané období nejsou zaznamenané údaje.');td.colSpan=headings.length;const tr=node('tr');tr.append(td);body.append(tr);}table.append(body);wrap.append(table);parent.append(wrap);
  }
  return {coAdministrace,initUsage};
};
