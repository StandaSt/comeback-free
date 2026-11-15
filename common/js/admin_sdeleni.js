/* Účel: Zobrazuje všechna platná nepřečtená sdělení pod sebou ve společné kostře IS, včetně druhu, autora a HR pozice.
 * Zobrazení se zapisuje až po skutečné viditelnosti karty; přečtení pouze výslovným tlačítkem.
 * Po zveřejnění se samostatně obnoví archiv bez navigace a bez zásahu do formuláře nebo horní lišty.
 * Tři sloupce oddělují druh s autorem a pozicí, obsah a datum s vlastním potvrzením.
 * Souběžné odpovědi nesmějí vrátit již přečtené sdělení.
 * Archiv dovoluje opravit obsah nebo ukončit platnost; ostatní rozpracované formuláře zachovává.
 * Správa vybírá druh z číselníku; všechna sdělení patří trvalému místu mimo DOM modulu.
 */
(function () {
  'use strict';
  var messages=[], serverOffset=0, busy=false, revision=0, timer=0, shown=new Set(), marking=new Set(), ackPending=new Set(), cards=new Map(), visibleCards=new Set();
  var banner=document.createElement('section');banner.className='sd_banners';banner.hidden=true;
  banner.setAttribute('aria-label','Veřejné info');

  /** Pevná ID určují pouze vzhled; zobrazovaný název přichází vždy z číselníku. */
  function kindClass(id){return [1,2,3,4].indexOf(Number(id))>=0?'sd_kind_'+Number(id):'sd_kind_4';}

  /** Karty zachováváme podle ID, aby obnova dat nebrala fokus tlačítkům ani neblikala. */
  function createCard(id){
    var node=document.createElement('article');node.className='sd_banner';node.dataset.sdeleniId=id;
    var content=document.createElement('div');content.className='sd_banner_content';
    var heading=document.createElement('div');heading.className='sd_banner_heading';
    var category=document.createElement('span');category.className='sd_kind';
    var identity=document.createElement('div');identity.className='sd_banner_identity';
    var author=document.createElement('span');author.className='sd_banner_author';
    var title=document.createElement('h2');title.className='sd_title';
    var meta=document.createElement('p');meta.className='sd_meta';
    var date=document.createElement('time');date.className='sd_banner_date sd_meta';
    var body=document.createElement('div');body.className='sd_banner_body';
    var text=document.createElement('p');text.className='sd_text';
    var status=document.createElement('p');status.className='sd_status';status.setAttribute('role','status');
    var actions=document.createElement('div');actions.className='sd_banner_actions';
    var ack=document.createElement('button');ack.type='button';ack.className='sd_button';ack.textContent='Přečteno';
    ack.addEventListener('click',function(){acknowledge(id);});
    identity.append(author,meta);heading.append(category,identity);body.append(text,status);content.append(title,body);actions.append(date,ack);node.append(heading,content,actions);
    var card={node:node,category:category,author:author,title:title,meta:meta,date:date,text:text,status:status,ack:ack};
    cards.set(id,card);banner.append(node);observer.observe(node);return card;
  }

  /** Jediný transport zachovává standardní session a CRF ochranu aplikace. */
  function request(action, data) {
    var url=new URL(window.CB_ENDPOINT||'index.php',window.location.href);url.search='';url.searchParams.set('cb_sdeleni',action);
    var opts={credentials:'same-origin',headers:{Accept:'application/json'}};
    if(data){opts.method='POST';opts.body=data;}
    return fetch(url.toString(),opts).then(function(response){return response.json().then(function(result){
      if(!response.ok||!result.ok)throw new Error(result.err||'Požadavek na sdělení se nezdařil.');
      return result;
    });});
  }
  function params(values){var p=new URLSearchParams();Object.keys(values).forEach(function(k){p.set(k,String(values[k]));});return p;}

  /** Karta zůstává ve společné kostře i při výměně modulové PP. */
  function mount(){var slot=document.querySelector('[data-cb-system-info]');if(slot&&banner.parentElement!==slot)slot.append(banner);}
  function receive(data){messages=data.zpravy||[];serverOffset=Number(data.server_ts)*1000-Date.now();render();}
  /** Po přečtení nebo uplynutí platnosti se sdělení přestane zobrazovat v horním seznamu. */
  function current(){var now=Date.now()+serverOffset;return messages.filter(function(m){return !m.precteno&&Number(m.platnost_do_ts)*1000>now;});}
  /** Všechny zprávy se vykreslí najednou; nejbližší konec platnosti naplánuje další kontrolu. */
  function render(){
    clearTimeout(timer);mount();var list=current();banner.hidden=!list.length;
    var slot=banner.parentElement;if(slot&&slot.hasAttribute('data-cb-system-info'))slot.hidden=banner.hidden;
    var active=new Set(list.map(function(m){return String(m.id_sdeleni);}));
    cards.forEach(function(card,id){if(!active.has(id)){observer.unobserve(card.node);visibleCards.delete(id);card.node.remove();cards.delete(id);}});
    list.forEach(function(m,index){
      var id=String(m.id_sdeleni),card=cards.get(id)||createCard(id);
      card.node.className='sd_banner '+kindClass(m.id_druh);
      card.category.textContent=m.druh_nazev||'Veřejné info';card.title.textContent=m.nadpis;card.text.textContent=m.obsah;
      card.author.textContent=m.autor||'Uživatel #'+m.id_user_vytvoril;card.meta.textContent=m.autor_pozice||'';
      card.date.textContent=m.odeslano_text;card.date.dateTime=String(m.odeslano||'').replace(' ','T');
      card.ack.disabled=ackPending.has(id);card.ack.setAttribute('aria-label','Přečteno: '+m.nadpis);
      if(banner.children[index]!==card.node)banner.insertBefore(card.node,banner.children[index]||null);
    });
    if(!list.length)return;
    var expires=Math.min.apply(null,list.map(function(m){return Number(m.platnost_do_ts)*1000;}));
    timer=setTimeout(render,Math.max(100,Math.min(2147483000,expires-Date.now()-serverOffset+100)));
    seen();
  }
  /** Pouhé stažení dat nestačí: karta musí být na obrazovce ve viditelné záložce. */
  function seen(){
    var list=current();if(!list.length||banner.hidden||document.visibilityState!=='visible')return;
    list.forEach(function(m){
      var id=String(m.id_sdeleni),card=cards.get(id);if(!card)return;
      var r=card.node.getBoundingClientRect();
      if(!visibleCards.has(id)||m.zobrazeno||shown.has(id)||marking.has(id)||r.bottom<=0||r.top>=window.innerHeight||!card.node.isConnected)return;
      markSeen(id);
    });
  }
  function markSeen(id){
    if(shown.has(id)||marking.has(id))return;
    marking.add(id);
    request('zobrazeno',params({id_sdeleni:id})).then(function(){shown.add(id);}).catch(function(error){var card=cards.get(id);if(card)card.status.textContent=error.message;}).finally(function(){marking.delete(id);});
  }
  // Observer respektuje i ořezání posuvným seznamem; zpráva pod jeho okrajem ještě není zobrazená.
  var observer=new IntersectionObserver(function(entries){
    entries.forEach(function(entry){var id=entry.target.dataset.sdeleniId;if(entry.isIntersecting)visibleCards.add(id);else visibleCards.delete(id);});
    seen();
  },{threshold:0});
  // Také osobní archiv eviduje první skutečné zobrazení, nikoli přednačtení všech řádků.
  var archiveObserver=new IntersectionObserver(function(entries){
    if(document.visibilityState!=='visible')return;
    entries.forEach(function(entry){if(entry.isIntersecting&&entry.target.dataset.sdeleniZobrazeno==='0')markSeen(entry.target.dataset.sdeleniArchivId);});
  },{threshold:0});
  function observeArchives(){archiveObserver.disconnect();document.querySelectorAll('[data-sdeleni-archiv-id]').forEach(function(el){archiveObserver.observe(el);});}
  /** Odpověď potvrzení mění jen konkrétní kartu, nikoli starší snímek celého seznamu. */
  function acknowledge(id){
    var card=cards.get(id);if(!card||ackPending.has(id))return;
    ackPending.add(id);revision++;card.ack.disabled=true;card.status.textContent='';
    request('precteno',params({id_sdeleni:id})).then(function(){
      revision++;messages=messages.filter(function(m){return String(m.id_sdeleni)!==id;});render();
      window.dispatchEvent(new Event('cb:sdeleni-precteno'));
    }).catch(function(error){var currentCard=cards.get(id);if(currentCard){currentCard.status.textContent=error.message;currentCard.ack.disabled=false;}})
      .finally(function(){ackPending.delete(id);if(!ackPending.size)refresh();});
  }
  // Opožděná starší odpověď nesmí vrátit již potvrzenou zprávu zpět na obrazovku.
  function refresh(){if(busy||ackPending.size)return;busy=true;var ticket=revision;request('seznam').then(function(data){if(ticket===revision)receive(data);}).catch(function(error){cards.forEach(function(card){card.status.textContent=error.message;});}).finally(function(){busy=false;});}

  /** Nacte prvni stranu archivu stejnym HTML vystupem; jinou otevrenou stranku nikdy neprepise. */
  function refreshAdminArchive(root,id){
    var url=new URL('index.php?m=provoz&page=sdeleni',new URL(window.CB_ENDPOINT,window.location.href));
    if(id)url.searchParams.set('sd_id',id);
    return fetch(url.toString(),{credentials:'same-origin',headers:{'X-Comeback-PP-Only':'1'}})
      .then(function(response){return window.CB_CHYBY.readHtml(response,'Archiv sdělení se nepodařilo obnovit.');})
      .then(function(html){
        if(!root.isConnected)return;
        var selector=id?'[data-sdeleni-item="'+id+'"]':'[data-sdeleni-admin-archive]';
        var next=new DOMParser().parseFromString(html,'text/html').querySelector(selector);
        var current=root.querySelector(selector);
        if(!next||!current)throw new Error('Archiv sdělení se nepodařilo obnovit.');
        if(id){
          next.open=current.open;
          // Řádek načtený přes detail nesmí měnit navigaci původní stránky archivu.
          var oldNav=current.querySelector('[data-sdeleni-nav]'),newNav=next.querySelector('[data-sdeleni-nav]');
          if(oldNav&&newNav)newNav.replaceWith(oldNav.cloneNode(true));
          if(!current.querySelector('.sd_table_scroll')){var table=next.querySelector('.sd_table_scroll');if(table)table.remove();}
        }
        current.replaceWith(next);
      });
  }

  /** Samostatná obsluha formuláře nezávislá na AJAX životním cyklu Provozu. */
  function initAdmin(){
    var root=document.querySelector('[data-sdeleni-admin]');if(!root||root.dataset.ready)return;root.dataset.ready='1';
    var form=root.querySelector('[data-sdeleni-form]'),notice=root.querySelector('[data-sdeleni-status]');
    var userList=form.querySelector('[data-sdeleni-users]'),userSummary=form.querySelector('[data-sdeleni-users-summary]');
    var preview=root.querySelector('[data-sdeleni-preview]'),previewBtn=root.querySelector('[data-sdeleni-preview-btn]'),publish=root.querySelector('[data-sdeleni-publish]');
    var token='',pending=false,sequence=0;
    /** Delegace funguje i po výměně jediného řádku archivu; jiný rozepsaný obsah se neztrácí. */
    function changeItem(item,action,data){
      if(item.dataset.pending)return;
      item.dataset.pending='1';revision++;
      var message=item.querySelector('[data-sdeleni-item-status]');message.textContent='Ukládám…';
      var controls=Array.from(item.querySelectorAll('button,input,textarea')).filter(function(el){return !el.disabled;});
      controls.forEach(function(el){el.disabled=true;});
      request(action,data).then(function(result){
        // Úspěšný zápis se nezamění za chybu případného následného čtení lišty.
        revision++;
        messages=messages.filter(function(m){return action!=='ukoncit'||String(m.id_sdeleni)!==String(result.id_sdeleni);});
        if(action==='upravit')messages.forEach(function(m){if(String(m.id_sdeleni)===String(result.id_sdeleni)){m.nadpis=data.get('nadpis').trim();m.obsah=data.get('obsah').trim();}});
        render();refresh();
        message.textContent=action==='ukoncit'?'Zobrazování bylo ukončeno.':'Změny byly uloženy.';
        return refreshAdminArchive(root,item.dataset.sdeleniItem).catch(function(){
          // Uložení již uspělo; chyba obnovy nesmí vybízet k opakovanému zápisu.
          message.append(document.createTextNode(' Obnovte stránku pro načtení aktuálního detailu.'));
        });
      }).catch(function(error){message.textContent=error.message;controls.forEach(function(el){el.disabled=false;});})
        .finally(function(){delete item.dataset.pending;});
    }
    root.addEventListener('click',function(event){
      var button=event.target.closest('[data-sdeleni-edit],[data-sdeleni-edit-cancel],[data-sdeleni-stop]');
      if(!button||!root.contains(button))return;
      var item=button.closest('[data-sdeleni-item]');if(!item||item.dataset.pending)return;
      var edit=item.querySelector('[data-sdeleni-edit-form]'),actions=item.querySelector('[data-sdeleni-actions]');
      if(button.hasAttribute('data-sdeleni-stop')){
        if(window.confirm('Ukončit zobrazování tohoto sdělení všem příjemcům? Sdělení zůstane v archivu.'))changeItem(item,'ukoncit',params({id_sdeleni:item.dataset.sdeleniItem}));
      }else{
        var opening=button.hasAttribute('data-sdeleni-edit');edit.hidden=!opening;actions.hidden=opening;
        item.querySelector('[data-sdeleni-item-status]').textContent='';
        if(opening)edit.elements.nadpis.focus();else edit.reset();
      }
    });
    root.addEventListener('submit',function(event){
      var edit=event.target;if(!edit.matches('[data-sdeleni-edit-form]'))return;
      event.preventDefault();if(edit.reportValidity())changeItem(edit.closest('[data-sdeleni-item]'),'upravit',new URLSearchParams(new FormData(edit)));
    });
    function invalidate(){sequence++;token='';preview.hidden=true;}
    function mode(){var m=form.elements.rezim.value;
      var group=form.querySelector('[data-sdeleni-skupina]'),person=form.querySelector('[data-sdeleni-jednotlivec]');
      group.hidden=m!=='skupina';person.hidden=m!=='jednotlivec';
      group.querySelectorAll('input').forEach(function(i){i.disabled=m!=='skupina';});
      userList.querySelectorAll('input').forEach(function(i){i.disabled=m!=='jednotlivec';});
      var selected=userList.querySelectorAll('input:checked').length;
      userSummary.textContent=selected?'Vybráno: '+selected:'Vyberte uživatele';
    }
    form.addEventListener('input',invalidate);form.addEventListener('change',function(){invalidate();mode();});
    request('ciselniky').then(function(data){
      data.druhy.forEach(function(item){var option=document.createElement('option');option.value=item.id;option.textContent=item.nazev;form.elements.id_druh.append(option);});
      ['role','sloty','pobocky'].forEach(function(key){var list=form.querySelector('[data-sdeleni-list="'+key+'"]');
        data[key].forEach(function(item){var label=document.createElement('label'),input=document.createElement('input');input.type='checkbox';input.name=key+'[]';input.value=item.id;label.append(input,document.createTextNode(item.nazev));list.append(label);});
      });
      // id_person rozlisi stejne nazvy; odesilany checkbox nadale nese puvodni id_user prijemce.
      data.lide.forEach(function(person){var label=document.createElement('label'),input=document.createElement('input');input.type='checkbox';input.name='id_users[]';input.value=person.id_user;label.append(input,document.createTextNode((person.jmeno||'Uživatel #'+person.id_user)+' (id_person: '+person.id_person+')'));userList.append(label);});
      mode();previewBtn.disabled=false;
    }).catch(function(error){notice.textContent=error.message;});
    form.addEventListener('submit',function(event){event.preventDefault();if(pending||!form.reportValidity())return;
      if(form.elements.rezim.value==='jednotlivec'&&!userList.querySelector('input:checked')){notice.textContent='Vyberte alespoň jednoho uživatele.';return;}
      pending=true;invalidate();var ticket=sequence;notice.textContent='Načítám příjemce…';previewBtn.disabled=true;
      request('nahled',new URLSearchParams(new FormData(form))).then(function(data){
        if(ticket!==sequence){notice.textContent='Formulář se změnil. Obnovte náhled.';return;}
        token=data.token;root.querySelector('[data-sdeleni-preview-title]').textContent=data.nadpis;root.querySelector('[data-sdeleni-preview-body]').textContent=data.obsah;
        var previewKind=root.querySelector('[data-sdeleni-preview-kind]');previewKind.textContent=data.druh_nazev;previewKind.className='sd_kind '+kindClass(data.id_druh);
        previewKind.parentElement.className='sd_note '+kindClass(data.id_druh);
        root.querySelector('[data-sdeleni-preview-count]').textContent='Počet příjemců: '+data.prijemci.length+'. Platnost ve dnech: '+data.dny+' (od zveřejnění).';
        var names=root.querySelector('[data-sdeleni-preview-names]');names.replaceChildren();data.prijemci.forEach(function(person){var li=document.createElement('li');li.textContent=person.jmeno||'Uživatel #'+person.id_user;names.append(li);});
        preview.hidden=false;publish.disabled=false;notice.textContent='';
      }).catch(function(error){notice.textContent=error.message;}).finally(function(){pending=false;previewBtn.disabled=false;});
    });
    publish.addEventListener('click',function(){if(pending||!token)return;pending=true;publish.disabled=true;previewBtn.disabled=true;
      // Při zveřejňování nelze měnit formulář ani omylem odeslat jiný rozpracovaný obsah.
      var enabled=Array.from(form.querySelectorAll('input,select,textarea')).filter(function(e){return !e.disabled;});enabled.forEach(function(e){e.disabled=true;});
      request('zverejnit',params({token:token})).then(function(data){token='';preview.hidden=true;notice.textContent='Sdělení bylo zveřejněno pro '+data.pocet+' uživatelů.';form.reset();refresh();
        // Zverejneni uz uspelo; chyba nasledneho cteni archivu nesmi vyvolat dojem neuspesneho odeslani.
        return refreshAdminArchive(root).catch(function(){
          if(!root.isConnected)return;
          notice.append(document.createTextNode(' Archiv se nepodařilo obnovit. '));
          var link=document.createElement('a');link.href=new URL('index.php?m=provoz&page=sdeleni',new URL(window.CB_ENDPOINT,window.location.href)).toString();link.textContent='Obnovit archiv';notice.append(link);
        });
      }).catch(function(error){notice.textContent=error.message;token='';preview.hidden=true;}).finally(function(){pending=false;previewBtn.disabled=false;enabled.forEach(function(e){e.disabled=false;});mode();});
    });
  }
  document.addEventListener('cb:main-swapped',function(){mount();observeArchives();initAdmin();refresh();});
  document.addEventListener('visibilitychange',function(){if(document.visibilityState==='visible'){seen();observeArchives();refresh();}});
  window.addEventListener('focus',refresh);
  mount();observeArchives();initAdmin();refresh();setInterval(refresh,60000);
}());
