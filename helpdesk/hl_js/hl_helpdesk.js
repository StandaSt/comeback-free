// Ovládání seznamu, detailu a založení tiketu HelpDesku i události společné historie; obsah zpráv a formulářových textů se do ní nekopíruje.
(function () {
  'use strict';
  var viewedPage='';
  // Odchod do jiného modulu ukončí návštěvu; vnitřní výměna pohledu nevytváří druhé otevření modulu.
  document.addEventListener('cb:main-swapped',function(){if(!document.querySelector('[data-cb-helpdesk-module="1"]'))viewedPage='';});

  // Inicializuje skutečně vložený pohled jednou a naváže jeho ovládání na společný odesílač.
  function initHelpdesk(root) {
    var scope = root && root.querySelector ? root : document;
    var container = scope.querySelector('[data-cb-helpdesk-module="1"]');
    if (!(container instanceof HTMLElement)) { return; }
    if (container.dataset.cbCinnostInit==='1') return;
    container.dataset.cbCinnostInit='1';

    if (typeof window.__CB_HELPDESK_CLEANUP__ === 'function') {
      window.__CB_HELPDESK_CLEANUP__();
    }

    var apiUrl = container.getAttribute('data-cb-hd-api-url') || window.CB_ENDPOINT || 'index.php';
    var isAdmin = container.getAttribute('data-cb-hd-is-admin') === '1';
    var authorId = Number(container.getAttribute('data-cb-hd-author-id') || '0');
    var activityPage=Number(container.dataset.cbCinnostPage);
    var activityPages=JSON.parse(container.dataset.cbCinnostPages || '{}');
    var fieldValues=new WeakMap(),fieldTimers=new Map();
    // Každé místo ovládání používá stejné volání; identitu i modul doplní server.
    function activity(action,parameters){if(window.CB_CINNOST)window.CB_CINNOST.zapsat(action,Object.assign({id_stranka:activityPage},parameters||{}));}
    if(!viewedPage)activity(1);
    if(viewedPage!==String(activityPage)){activity(2);viewedPage=String(activityPage);}
    // Sdílený profil má vlastní obsluhu; Helpdesk zde zaznamená pouze otevření pohledu.
    if(container.dataset.page==='uprava_profilu')return;

    // Textová pole evidují pouze skutečnost změny. Hodnoty voleb mají číselníkové ID.
    function activityField(field){
      if(field.matches('#hl-ticket-typ'))return {id:6002,value:{chyba:1,dotaz:2,navrh:3}[field.value]};
      if(field.matches('#hl-ticket-modul'))return {id:6003,value:{provoz:1,hr:2,smeny:3,ukoly:4,obecne:5}[field.value]};
      if(field.matches('[name="urceni"]'))return {id:6004,value:{admin:1,reagovat:2,cist:3}[field.value]};
      if(field.matches('#hl-ticket-predmet'))return {id:6007,value:field.value};
      if(field.matches('#hl-ticket-popis'))return {id:6008,value:field.value};
      if(field.matches('[data-cb-hd-reply-text]'))return {id:6009,value:field.value};
      if(field.matches('#hl-ticket-prilohy'))return {id:6010,value:Array.from(field.files||[]).map(function(f){return f.name+':'+f.size;}).join('|')};
      return null;
    }
    // Výchozí hodnoty se pouze zapamatují; naplnění nebo obnova formuláře nejsou ruční změna.
    function rememberFields(){container.querySelectorAll('input,select,textarea').forEach(function(field){var def=activityField(field);if(def && !fieldValues.has(field))fieldValues.set(field,def.value);});}
    // Jedna skutečná změna má jeden záznam i při posloupnosti input a change.
    function changedField(field){
      var def=activityField(field);if(!def)return;
      var old=fieldValues.get(field),next=def.value;
      if(def.id===6004){old=container.dataset.cbCinnostUrceni || '2';container.dataset.cbCinnostUrceni=String(next);if(Number(old)===next)return;}
      if(old===next)return;
      fieldValues.set(field,next);
      var p={id_pole:def.id};if(activeDetailId)p.cil_id=Number(activeDetailId);
      if(def.id<6007){p.data={puvodni:old===undefined?null:Number(old),nova:next};activity(6002,p);}else activity(6001,p);
    }
    // Před odesláním nebo odchodem se zachytí i poslední ještě odložená editace.
    function flushFields(){fieldTimers.forEach(function(timer,field){clearTimeout(timer);changedField(field);});fieldTimers.clear();}
    // Psaní se sloučí do změny po krátké odmlce, nikoli do záznamu každého znaku.
    function fieldInput(event){var field=event.target;if(!(field instanceof Element)||!activityField(field))return;clearTimeout(fieldTimers.get(field));fieldTimers.set(field,setTimeout(function(){fieldTimers.delete(field);changedField(field);},600));}
    // Potvrzená volba zruší čekající odklad stejného prvku.
    function fieldChange(event){if(!(event.target instanceof Element))return;clearTimeout(fieldTimers.get(event.target));fieldTimers.delete(event.target);changedField(event.target);}
    // Odeslání formuláře ještě není potvrzení jeho uložení.
    function activitySubmit(){flushFields();activity(11);window.CB_CINNOST?.flush(true);}
    // Menu se zaznamená ještě před výměnou pracovní plochy.
    function activityMenu(event){
      var link=event.target.closest?.('#cb-main-menu a');if(!link)return;
      var url=new URL(link.href,location.href),page=activityPages[url.searchParams.get('hd')||'all'];
      if(url.searchParams.get('m')==='helpdesk' && page){flushFields();activity(18,{id_stranka:page});window.CB_CINNOST?.flush(true);}
    }

  function apiActionUrl(action) {
    var moduleName = window.CB_HELPDESK_SOURCE_MODULE || window.CB_ACTIVE_MAIN_MODULE || 'provoz';
    var sep = apiUrl.indexOf('?') === -1 ? '?' : '&';
    return apiUrl + sep + 'helpdesk_action=' + encodeURIComponent(action) + '&cb_helpdesk_module=' + encodeURIComponent(String(moduleName));
  }
  var activeDetailId = '';
  var pollTimerId = 0;
  var scrollDetailToBottomOnRender = false;

  var btnBaseClass = 'helpdesk_action_btn';
  var btnPrimaryClass = btnBaseClass + ' helpdesk_action_btn_primary';

  function initNewTicketForm() {
    var description = container.querySelector('#hl-ticket-popis');
    var counter = container.querySelector('[data-cb-hd-description-counter="1"]');
    var attachments = container.querySelector('#hl-ticket-prilohy');
    var attachmentError = container.querySelector('[data-cb-hd-file-error="1"]');
    var submit = container.querySelector('[data-cb-hd-submit-ticket="1"]');
    if (
      !(description instanceof HTMLTextAreaElement)
      || !(counter instanceof HTMLElement)
      || !(attachments instanceof HTMLInputElement)
      || !(attachmentError instanceof HTMLElement)
      || !(submit instanceof HTMLButtonElement)
    ) {
      return function () {};
    }

    var minimum = Number(description.getAttribute('minlength') || '0');
    var maximumFileSize = Number(attachments.getAttribute('data-cb-hd-max-file-size') || '0');
    function refreshDescriptionState() {
      var length = Array.from(description.value.trim()).length;
      var remaining = Math.max(0, minimum - length);
      submit.disabled = remaining > 0;
      counter.textContent = remaining > 0
        ? 'Ještě chybí ' + remaining + (remaining === 1 ? ' znak.' : ' znaků.')
        : 'Minimální délka je splněna.';
    }

    function refreshAttachmentState() {
      var files = Array.from(attachments.files || []);
      var rejected = files.filter(function (file) {
        return maximumFileSize > 0 && Number(file.size || 0) > maximumFileSize;
      });

      if (!rejected.length) {
        attachmentError.textContent = '';
        attachmentError.hidden = true;
        return;
      }

      var valid = files.filter(function (file) {
        return rejected.indexOf(file) === -1;
      });
      var validFilesPreserved = false;
      try {
        var transfer = new DataTransfer();
        valid.forEach(function (file) { transfer.items.add(file); });
        attachments.files = transfer.files;
        validFilesPreserved = true;
      } catch (error) {
        attachments.value = '';
      }

      attachmentError.textContent = rejected.length === 1
        ? 'Soubor „' + rejected[0].name + '“ je větší než povolených 5 MB. Vyberte menší soubor.'
        : 'Některé vybrané soubory jsou větší než povolených 5 MB. Vyberte menší soubory.';
      if (!validFilesPreserved && valid.length) {
        attachmentError.textContent += ' Ostatní soubory vyberte znovu.';
      }
      attachmentError.hidden = false;
    }

    description.addEventListener('input', refreshDescriptionState);
    attachments.addEventListener('change', refreshAttachmentState);
    refreshDescriptionState();
    return function () {
      description.removeEventListener('input', refreshDescriptionState);
      attachments.removeEventListener('change', refreshAttachmentState);
    };
  }

  function text(v) {
    if (v === null || v === undefined) { return ''; }
    return String(v);
  }

  function responseErrorMessage(status, data, fallback) {
    if (data && typeof data.err === 'string' && data.err.trim() !== '') {
      return data.err.trim();
    }
    if (Number(status) === 401) {
      return 'Platnost přihlášení vypršela. Přihlaste se prosím znovu.';
    }
    if (Number(status) === 403) {
      return 'K této akci nemáte oprávnění.';
    }
    if (Number(status) >= 500) {
      return 'Server vrátil chybu HTTP ' + Number(status) + ' bez konkrétního chybového popisu.';
    }
    return fallback;
  }

  function esc(v) {
    return text(v).replace(/[&<>'"]/g, function (ch) {
      return {'&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'}[ch];
    });
  }

  function hasNewReplyValue(value) {
    return Number(value || 0) === 1 ? '1' : '0';
  }

  function buildBellHtml(hasNewReply) {
    if (hasNewReplyValue(hasNewReply) === '1') {
      return '<span class="helpdesk_ticket_bell helpdesk_state_unread" data-hd-bell="1" title="Nová reakce" aria-label="Nová reakce"></span>';
    }

    return '<span class="helpdesk_ticket_bell" data-hd-bell="0" title="Bez nové reakce" aria-label="Bez nové reakce"></span>';
  }

  function formatMessageDateTime(raw) {
    var value = text(raw).trim();
    if (value === '') { return ''; }

    var match = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
    if (!match) { return value; }

    var year = Number(match[1]);
    var month = Number(match[2]);
    var day = Number(match[3]);
    var hour = match[4];
    var minute = match[5];
    if (!Number.isFinite(year) || !Number.isFinite(month) || !Number.isFinite(day)) {
      return value;
    }

    var now = new Date();
    var todayKey = (new Date(now.getFullYear(), now.getMonth(), now.getDate())).getTime();
    var messageKey = (new Date(year, month - 1, day)).getTime();
    var yesterdayKey = todayKey - 86400000;
    var timeText = hour + ':' + minute;

    if (messageKey === todayKey) {
      return 'Dnes ' + timeText;
    }
    if (messageKey === yesterdayKey) {
      return 'Včera ' + timeText;
    }

    return String(day) + '. ' + String(month) + '. ' + String(year) + ' ' + timeText;
  }

  function messageCountValue(value) {
    var count = Number(value || 0);
    if (!Number.isFinite(count) || count < 1) {
      count = 1;
    }
    return String(Math.trunc(count));
  }

  function authorColorByRole(roleId) {
    var role = Number(roleId || 0);
    if (role > 0 && role <= 1) { return '#c77b7b'; }
    if (role === 2 || role === 3) { return '#6f8fcf'; }
    if (role >= 4 && role <= 7) { return '#5f8f63'; }
    return '#404040';
  }

  function filterStatusValue(state) {
    var value = text(state).trim();
    if (value === 'vyřešeno' || value === 'uzavřené') {
      return 'uzavřené';
    }
    if (value === 'řeší se') {
      return 'řeší se';
    }
    return 'nový';
  }

  function typeText(value) {
    var textValue = text(value);
    if (textValue === 'chyba') { return 'Chyba systému'; }
    if (textValue === 'dotaz') { return 'Dotaz'; }
    if (textValue === 'navrh') { return 'Námět na vylepšení'; }
    return textValue;
  }

  function areaText(value) {
    var areaId = Number(value || 0);
    if (areaId === 1) { return 'Provoz'; }
    if (areaId === 2) { return 'HR'; }
    if (areaId === 3) { return 'Směny'; }
    if (areaId === 4) { return 'Úkoly'; }
    if (areaId === 5) { return 'Obecný problém'; }
    return 'Nezařazeno';
  }

  function visibilityText(value) {
    var visibility = Number(value || 0);
    if (visibility === 1) { return 'Všichni mohou reagovat'; }
    if (visibility === 2) { return 'Všichni mohou číst'; }
    return 'Pouze pro admina';
  }

  function getRoot() {
    var roots = document.querySelectorAll('.helpdesk_module_content');
    for (var i = 0; i < roots.length; i++) {
      var item = roots[i];
      if (!(item instanceof HTMLElement)) {
        continue;
      }
      return item;
    }
    return null;
  }

  function getExpandedBox() {
    return getRoot();
  }

  // Stav filtrů patří k seznamu tiketů; kořen modulu jej nenese na všech stránkách.
  function getListStateBox() {
    var expanded = getExpandedBox();
    if (!(expanded instanceof HTMLElement)) { return null; }
    var listState = expanded.querySelector('.helpdesk_list_section');
    return listState instanceof HTMLElement ? listState : expanded;
  }

  function getListBox() {
    var expanded = getExpandedBox();
    if (!(expanded instanceof HTMLElement)) { return null; }
    return expanded.querySelector('[data-cb-hd-list]');
  }

  function isHelpdeskVisible() {
    var expanded = getExpandedBox();
    return expanded instanceof HTMLElement && !expanded.classList.contains('helpdesk_state_hidden');
  }

  function getDetailPanelBox() {
    var expanded = getExpandedBox();
    if (!(expanded instanceof HTMLElement)) { return null; }
    var box = expanded.querySelector('[data-cb-hd-detail-panel]');
    return box instanceof HTMLElement ? box : null;
  }

  function setDetailHeading(value) {
    var expanded = getExpandedBox();
    if (!(expanded instanceof HTMLElement)) { return; }
    var heading = expanded.querySelector('[data-cb-hd-detail-heading="1"]');
    if (heading instanceof HTMLElement) {
      heading.textContent = text(value);
    }
  }

  function setDetailBadges(ticket) {
    var expanded = getExpandedBox();
    if (!(expanded instanceof HTMLElement)) { return; }
    var badges = expanded.querySelector('[data-cb-hd-detail-badges="1"]');
    if (!(badges instanceof HTMLElement)) { return; }
    if (!ticket) {
      badges.hidden = true;
      badges.innerHTML = '';
      return;
    }
    badges.hidden = false;
    badges.innerHTML = '<span class="helpdesk_detail_badge">' + esc(text(ticket.stav || '')) + '</span>'
      + '<span class="helpdesk_detail_badge">' + esc(areaText(ticket.modul)) + '</span>'
      + '<span class="helpdesk_detail_badge">' + esc(typeText(ticket.typ)) + '</span>'
      + '<span class="helpdesk_detail_badge">' + esc(visibilityText(ticket.verejny)) + '</span>';
  }

  function getDetailScrollBox() {
    var panel = getDetailPanelBox();
    if (!(panel instanceof HTMLElement)) { return null; }
    var box = panel.parentElement;
    return box instanceof HTMLElement ? box : null;
  }

  function getItemRow(id) {
    var list = getListBox();
    if (!(list instanceof HTMLElement)) { return null; }
    return list.querySelector('[data-hd-item="' + String(id).replace(/"/g, '') + '"]');
  }

  function updateRowHasNewReply(id, hasNewReply) {
    var row = getItemRow(id);
    if (!(row instanceof HTMLElement)) { return; }

    row.setAttribute('data-hd-has-new-reply', hasNewReplyValue(hasNewReply));

    var bellWrap = row.querySelector('[data-hd-bell-wrap="1"]');
    if (bellWrap instanceof HTMLElement) {
      bellWrap.innerHTML = buildBellHtml(hasNewReply);
    }
  }

  function updateRowViewCount(id, viewCount, uniqueViewCount) {
    var row = getItemRow(id);
    if (!(row instanceof HTMLElement)) { return; }

    var count = Math.max(0, Math.trunc(Number(viewCount || 0)));
    var viewCountBox = row.querySelector('[data-hd-view-count="1"]');
    if (viewCountBox instanceof HTMLElement) {
      viewCountBox.textContent = String(count);
    }

    var viewBox = row.querySelector('.helpdesk_ticket_views');
    if (viewBox instanceof HTMLElement) {
      viewBox.setAttribute('aria-label', 'Celkový počet otevření detailu: ' + String(count));
    }

    var uniqueCount = Math.max(0, Math.trunc(Number(uniqueViewCount || 0)));
    var uniqueCountBox = row.querySelector('[data-hd-unique-view-count="1"]');
    if (uniqueCountBox instanceof HTMLElement) {
      uniqueCountBox.textContent = String(uniqueCount);
    }
    var uniqueViewBox = row.querySelector('.helpdesk_ticket_unique_views');
    if (uniqueViewBox instanceof HTMLElement) {
      uniqueViewBox.setAttribute('aria-label', 'Unikátní uživatelé: ' + String(uniqueCount));
    }
  }

  function normalizeFilterValue(value) {
    var normalized = text(value).trim().toLowerCase();
    if (normalized === '' || normalized === 'all' || normalized === 'vše') { return 'all'; }
    if (normalized === 'nový' || normalized === 'novy' || normalized === 'new') { return 'new'; }
    if (normalized === 'řeší se' || normalized === 'resi se' || normalized === 'active') { return 'active'; }
    if (normalized === 'vyřešeno' || normalized === 'vyreseno' || normalized === 'resolved') { return 'resolved'; }
    if (normalized === 'uzavřené' || normalized === 'uzavrene' || normalized === 'closed') { return 'closed'; }
    if (normalized === 'mine' || normalized === 'moje') { return 'mine'; }
    if (normalized === 'watched' || normalized === 'sledovane' || normalized === 'sledované') { return 'watched'; }
    return 'all';
  }

  function getCurrentFilterValue() {
    var listState = getListStateBox();
    if (!(listState instanceof HTMLElement)) { return 'all'; }
    return normalizeFilterValue(listState.getAttribute('data-cb-hd-filter-value') || 'all');
  }

  function getUnreadOnlyValue() {
    var listState = getListStateBox();
    return listState instanceof HTMLElement && listState.getAttribute('data-cb-hd-unread-only') === '1';
  }

  function getIncludeClosedValue() {
    var listState = getListStateBox();
    return listState instanceof HTMLElement && listState.getAttribute('data-cb-hd-include-closed') === '1';
  }

  // Ruční výběr z upozornění zaznamená jen změněné filtry; běžný polling tento postup nevolá.
  function setFilterValue(value, unreadOnly) {
    var listState = getListStateBox();
    if (!(listState instanceof HTMLElement)) { return; }
    var oldFilter=getCurrentFilterValue(),nextFilter=normalizeFilterValue(value),oldUnread=getUnreadOnlyValue();
    listState.setAttribute('data-cb-hd-filter-value', nextFilter);
    if (arguments.length > 1) {
      listState.setAttribute('data-cb-hd-unread-only', unreadOnly ? '1' : '0');
    }
    applyFilter();
    var filterIds={all:0,new:1,active:2,resolved:3,closed:4,mine:5,watched:6};
    if(oldFilter!==nextFilter)activity(5,{id_pole:6012,data:{puvodni:filterIds[oldFilter],nova:filterIds[nextFilter]}});
    if(arguments.length>1 && oldUnread!==!!unreadOnly)activity(5,{id_pole:6011,data:{puvodni:oldUnread,nova:!!unreadOnly}});
  }

  function openUnreadFilter(value) {
    waitForExpanded(function () {
      setFilterValue(value, true);
      pollTicketStates();
    }, 0);
  }

  function waitForExpanded(callback, attempt) {
    var tries = Number(attempt || 0);
    var listBox = getListBox();
    if (listBox instanceof HTMLElement) {
      callback();
      return;
    }
    if (tries >= 25) {
      return;
    }
    window.setTimeout(function () {
      waitForExpanded(callback, tries + 1);
    }, 120);
  }

  // Prázdný detail odkazuje na stejné založení tiketu jako položka menu.
  function renderEmptyDetailPanel() {
    var box = getDetailPanelBox();
    if (!(box instanceof HTMLElement)) { return; }
    setDetailHeading('Vyber tiket ze seznamu vlevo');
    setDetailBadges(null);
    box.innerHTML = '<div class="helpdesk_detail_notice ram_normal zaobleni_10">'
      + '<div class="helpdesk_detail_notice_text">Není co zobrazit,<br>ale vlevo je seznam všech problémů které admin řeší dnem i nocí.<br>Tak si vyber které neštěstí tě zajímá a hned ti to ukážu :-)<br><br>Pokud máš sám nějaký problém s tímto skromným informačním systémem, v menu je tlačítko &quot;Založit nový tiket&quot;.<br>Říkám to nerad, ale klidně ho použij, snad to přežiju.</div>'
      + '</div>';
  }

  function refreshActiveRowUi() {
    var list = getListBox();
    if (list instanceof HTMLElement) {
      list.querySelectorAll('[data-hd-item]').forEach(function (row) {
        if (!(row instanceof HTMLElement)) { return; }
        var isActive = activeDetailId !== '' && row.getAttribute('data-hd-item') === activeDetailId;
        var rowState = normalizeFilterValue(row.getAttribute('data-hd-stav') || '');
        row.classList.toggle('helpdesk_state_active', isActive);
        row.classList.toggle('helpdesk_state_read', row.getAttribute('data-hd-has-new-reply') !== '1');
        row.classList.toggle('helpdesk_state_status_active', rowState === 'active');
        row.classList.toggle('helpdesk_state_status_resolved', rowState === 'resolved');
      });
    }

  }

  // Ruční odchod se odlišuje od interní obnovy detailu a od automatického filtrování.
  function closeActiveDetail(userAction) {
    if(activeDetailId){flushFields();if(userAction)activity(17,{cil_id:Number(activeDetailId)});}
    activeDetailId = '';
    refreshActiveRowUi();
    renderEmptyDetailPanel();
  }

  // Obnova po odeslané reakci není nové uživatelské otevření stejného tiketu.
  function reloadOpenDetail(id) {
    var targetId = String(id || '').trim();
    if (targetId === '') {
      return;
    }

    if (activeDetailId === targetId) {
      activeDetailId = '';
    }
    loadDetail(targetId,true);
  }

  function scrollDetailToBottom() {
    var box = getDetailScrollBox();
    if (!(box instanceof HTMLElement)) { return; }
    box.scrollTop = box.scrollHeight;
  }

  function postJson(url, data) {
    return fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Comeback-Helpdesk': '1'
      },
      credentials: 'same-origin',
      body: JSON.stringify(data)
    }).then(function (r) {
      return r.json().catch(function () { return {}; }).then(function (json) {
        if (!r.ok && (!json || typeof json.err !== 'string' || json.err.trim() === '')) {
          json = {ok: false, err: responseErrorMessage(r.status, json, 'Požadavek se nepodařilo dokončit.')};
        }
        return {ok: r.ok, status: r.status, data: json};
      });
    }).catch(function () {
      return {
        ok: false,
        status: 0,
        data: {ok: false, err: 'Spojení se serverem se nezdařilo. Zkontrolujte připojení a zkuste to znovu.'}
      };
    });
  }

  // Příloha nese své ID pro historii kliknutí; původní adresa a způsob otevření zůstávají zachované.
  function renderAttachments(prilohy) {
    if (!Array.isArray(prilohy) || !prilohy.length) {
      return '';
    }

    var html = '<div class="helpdesk_attachments">';
    html += '<span class="helpdesk_attachments_label">Přílohy:</span>';
    for (var i = 0; i < prilohy.length; i++) {
      var p = prilohy[i] || {};
      var name = text(p.puvodni_nazev || p.ulozeny_nazev || ('Příloha ' + String(i + 1)));
      var path = text(p.cesta || '');
      if (path === '') { continue; }
      html += '<a class="helpdesk_attachment_link" data-cb-hd-priloha="' + Number(p.id_helpdesk_priloha || 0) + '" href="' + esc(path) + '" target="_blank" rel="noopener">' + esc(name) + '</a>';
    }
    html += '</div>';
    return html;
  }

  function renderMessages(zpravy) {
    if (!Array.isArray(zpravy) || !zpravy.length) {
      return '<div class="helpdesk_messages_empty">Zatím bez reakcí.</div>';
    }

    var html = '<div class="helpdesk_messages">';
    var detailBox = getDetailPanelBox();
    var ownerId = 0;
    var currentUserId = 0;
    if (detailBox instanceof HTMLElement) {
      ownerId = Number(detailBox.getAttribute('data-cb-hd-owner-id') || '0');
      currentUserId = Number(detailBox.getAttribute('data-cb-hd-current-user-id') || '0');
    }
    for (var i = 0; i < zpravy.length; i++) {
      var z = zpravy[i] || {};
      var first = text(z.jmeno || '');
      var last = text(z.prijmeni || '');
      // Zobrazene jmeno vcetne titulu pripravuje stejny zdroj jako ostatni moduly.
      var author = text(z.cele_jmeno || (first + ' ' + last).trim());
      var isAdminMessage = text(z.typ_autora || '') === 'admin';
      if (isAdminMessage) {
        author = 'Admin';
      }
      if (author === '') {
        author = 'ID ' + text(z.id_user || '0');
      }
      var messageUserId = Number(z.id_user || 0);
      var messageClass = 'helpdesk_message ram_normal zaobleni_10';
      if (isAdminMessage) {
        messageClass += ' helpdesk_state_admin';
      } else if (!isAdmin && messageUserId === currentUserId) {
        messageClass += ' helpdesk_state_current_user';
      } else if (isAdmin && messageUserId === ownerId) {
        messageClass += ' helpdesk_state_admin_owner';
      }
      html += '<div class="' + esc(messageClass) + '">';
      html += '<div class="helpdesk_message_head">';
      html += '<strong class="helpdesk_message_author">' + esc(author) + '</strong>';
      html += '<span class="helpdesk_message_time">' + esc(formatMessageDateTime(z.vytvoreno || '')) + '</span>';
      html += '</div>';
      html += '<div class="helpdesk_message_text">' + esc(text(z.zprava || '')) + '</div>';
      html += '</div>';
    }
    html += '</div>';
    return html;
  }

  function renderReplyActions(id, ticket, data) {
    var canWrite = Number(data && data.can_write ? data.can_write : 0) === 1;
    var canResolve = Number(data && data.can_resolve ? data.can_resolve : 0) === 1;
    var currentUserId = Number(data && data.current_user_id ? data.current_user_id : 0);
    var ownerId = Number(ticket && ticket.id_user_zalozil ? ticket.id_user_zalozil : 0);
    var isResolved = filterStatusValue(ticket && ticket.stav ? ticket.stav : '') === 'uzavřené';
    var html = '';

    if (isResolved) {
      html += '<div class="helpdesk_detail_actions">';
      html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_small" data-cb-hd-close-detail="1">Zpět</button>';
      html += '</div>';
    } else if (canWrite) {
      html += '<textarea class="helpdesk_reply_textarea" data-cb-hd-reply-text="1" rows="4"></textarea>';
      html += '<div class="helpdesk_detail_actions">';
      if (!isAdmin && ownerId !== currentUserId) {
        html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_small" data-cb-hd-follow="' + esc(id) + '">Mám stejný problém</button>';
      }
      if (canResolve) {
        html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_wide" data-cb-hd-send-reply="' + esc(id) + '" data-cb-hd-resolve="1">Odeslat - tiket vyřešen</button>';
      }
      html += '<button type="button" class="' + esc(btnPrimaryClass) + ' helpdesk_action_btn_wide" data-cb-hd-send-reply="' + esc(id) + '">' + (canResolve ? 'Odeslat reakci admina' : 'Přidat komentář') + '</button>';
      html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_small" data-cb-hd-close-detail="1">Zpět</button>';
      html += '</div>';
    } else {
      html += '<div class="helpdesk_detail_note">Na tento požadavek už nelze odpovídat.</div>';
      html += '<div class="helpdesk_detail_actions">';
      if (!isAdmin && ownerId !== currentUserId) {
        html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_small" data-cb-hd-follow="' + esc(id) + '">Mám stejný problém</button>';
      }
      html += '<button type="button" class="' + esc(btnBaseClass) + ' helpdesk_action_btn_small" data-cb-hd-close-detail="1">Zpět</button>';
      html += '</div>';
    }

    return html;
  }

  // Po vykreslení se zapamatují výchozí hodnoty nových polí bez záznamu falešné editace.
  function renderDetail(data, row) {
    var ticket = data && data.ticket ? data.ticket : {};
    var detailBox = getDetailPanelBox();
    if (!(detailBox instanceof HTMLElement)) { return; }

    var id = text(ticket.id_helpdesk || '');
    setDetailHeading('Detail tiketu: ' + text(ticket.predmet || ''));
    setDetailBadges(ticket);
    detailBox.setAttribute('data-cb-hd-owner-id', text(ticket.id_user_zalozil || '0'));
    detailBox.setAttribute('data-cb-hd-current-user-id', text(data && data.current_user_id ? data.current_user_id : 0));
    var html = '<div class="helpdesk_detail_stack">';
    html += renderAttachments(data && data.prilohy ? data.prilohy : []);
    html += renderMessages(data && data.zpravy ? data.zpravy : []);
    html += '<div>' + renderReplyActions(id, ticket, data || {}) + '</div>';
    html += '</div>';

    detailBox.innerHTML = html;
    rememberFields();
    activeDetailId = text(ticket.id_helpdesk || row.getAttribute('data-hd-item') || '');
    updateRowHasNewReply(activeDetailId, data && data.has_new_reply ? data.has_new_reply : 0);
    updateRowViewCount(activeDetailId, ticket.pocet_zobrazeni, ticket.pocet_unikatnich_zobrazeni);
    if (getUnreadOnlyValue() && row instanceof HTMLElement) {
      row.classList.add('helpdesk_state_hidden');
    }
    if (window.CB_HELPDESK_HEADER && typeof window.CB_HELPDESK_HEADER.refresh === 'function') {
      window.CB_HELPDESK_HEADER.refresh();
    }
    refreshActiveRowUi();
    if (scrollDetailToBottomOnRender) {
      scrollDetailToBottomOnRender = false;
      window.requestAnimationFrame(function () {
        scrollDetailToBottom();
      });
    }
  }

  // Otevření se eviduje až po úspěšném vykreslení odpovědi, nikoli při chybném načtení.
  function loadDetail(id,automatic) {
    var row = getItemRow(id);
    if (!(row instanceof HTMLElement)) { return; }
    var detailBox = getDetailPanelBox();
    if (!(detailBox instanceof HTMLElement)) { return; }

    if (activeDetailId === String(id)) {
      closeActiveDetail(!automatic);
      return;
    }

    closeActiveDetail(!automatic);
    activeDetailId = String(id);
    scrollDetailToBottomOnRender = true;
    refreshActiveRowUi();
    detailBox.innerHTML = '<div class="helpdesk_detail_notice helpdesk_state_loading ram_normal zaobleni_10">Načítám detail...</div>';

    fetch(apiActionUrl('detail') + '&id_helpdesk=' + encodeURIComponent(String(id)), {
      method: 'GET',
      credentials: 'same-origin',
      headers: {
        'X-Comeback-Helpdesk': '1'
      }
    })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (data) {
          return {response: r, data: data};
        });
      })
      .then(function (result) {
        var data = result.data;
        if (!data || data.ok !== true) {
          var message = responseErrorMessage(result.response.status, data, 'Detail se nepodařilo načíst.');
          detailBox.innerHTML = '<div class="helpdesk_detail_notice helpdesk_state_error ram_normal zaobleni_10">' + esc(message) + '</div>';
          activeDetailId = '';
          refreshActiveRowUi();
          return;
        }
        renderDetail(data, row);
        if(!automatic)activity(3,{cil_id:Number(id)});
      })
      .catch(function () {
        detailBox.innerHTML = '<div class="helpdesk_detail_notice helpdesk_state_error ram_normal zaobleni_10">Spojení se serverem se nezdařilo. Zkontrolujte připojení a zkuste to znovu.</div>';
        activeDetailId = '';
        refreshActiveRowUi();
      });
  }

  function filterMatchesState(filterValue, rowState, row) {
    var state = text(rowState).trim();
    if (filterValue === 'all') { return true; }
    if (filterValue === 'new') { return state === 'nový'; }
    if (filterValue === 'active') { return state === 'řeší se'; }
    if (filterValue === 'resolved') { return state === 'vyřešeno'; }
    if (filterValue === 'closed') { return state === 'vyřešeno'; }
    if (filterValue === 'mine') { return row instanceof HTMLElement && Number(row.getAttribute('data-hd-owner-id') || '0') === authorId; }
    if (filterValue === 'watched') { return row instanceof HTMLElement && row.getAttribute('data-hd-watched') === '1'; }
    return true;
  }

  function applyFilter() {
    var value = getCurrentFilterValue();
    var unreadOnly = getUnreadOnlyValue();
    var includeClosed = getIncludeClosedValue();
    var list = getListBox();
    if (!(list instanceof HTMLElement)) { return; }

    list.querySelectorAll('[data-hd-item]').forEach(function (row) {
      if (!(row instanceof HTMLElement)) { return; }
      var rowState = text(row.getAttribute('data-hd-stav') || '');
      var rowUnread = row.getAttribute('data-hd-has-new-reply') === '1';
      var rowClosed = rowState === 'vyřešeno';
      row.classList.toggle('helpdesk_state_hidden', !(filterMatchesState(value, rowState, row) && (!unreadOnly || rowUnread) && (includeClosed || !rowClosed)));
    });

    var activeRow = getItemRow(activeDetailId);
    if (activeDetailId !== '' && activeRow instanceof HTMLElement && activeRow.classList.contains('helpdesk_state_hidden')) {
      closeActiveDetail();
      return;
    }
    refreshActiveRowUi();
  }

  function updateRowState(id, state) {
    var row = getItemRow(id);
    if (!(row instanceof HTMLElement)) { return; }
    var oldState = row.getAttribute('data-hd-stav') || '';
    row.setAttribute('data-hd-stav', text(state));
    row.setAttribute('data-hd-filtr', filterStatusValue(state));
    var stateBox = row.querySelector('[data-hd-state-text="1"]');
    if (stateBox instanceof HTMLElement) {
      stateBox.textContent = text(state);
    }
    applyFilter();
  }

  function pollTicketStates() {
    if (!isHelpdeskVisible()) { return; }

    fetch(apiActionUrl('stav_tiketu'), {
      method: 'GET',
      credentials: 'same-origin',
      headers: {
        'X-Comeback-Helpdesk': '1'
      }
    })
      .then(function (r) { return r.json().catch(function () { return {}; }); })
      .then(function (data) {
        if (!data || data.ok !== true || !Array.isArray(data.tickets)) {
          return;
        }

        var map = {};
        data.tickets.forEach(function (item) {
          if (!item) { return; }
          map[String(item.id_helpdesk || '')] = Number(item.has_new_reply || 0);
        });

        var list = getListBox();
        if (!(list instanceof HTMLElement)) { return; }

        list.querySelectorAll('[data-hd-item]').forEach(function (row) {
          if (!(row instanceof HTMLElement)) { return; }
          var rowId = String(row.getAttribute('data-hd-item') || '');
          if (!Object.prototype.hasOwnProperty.call(map, rowId)) { return; }
          updateRowHasNewReply(rowId, map[rowId]);
        });
      })
      .catch(function () {
      });
  }

  // Význam kliknutí předává historii; ukládání reakcí a sledování nadále potvrzují serverové handlery.
  function handleClick(e) {
    var target = e.target;
    if (!(target instanceof Element)) { return; }
    var attachment=target.closest('[data-cb-hd-priloha]');
    if(attachment && activeDetailId){activity(6005,{cil_id:Number(activeDetailId),data:{id_priloha:Number(attachment.dataset.cbHdPriloha)}});return;}

    if (target.closest('[data-cb-hd-close-detail="1"]')) {
      closeActiveDetail(true);
      return;
    }

    var followBtn = target.closest('[data-cb-hd-follow]');
    if (followBtn instanceof HTMLElement) {
      postJson(apiActionUrl('sledovat'), {
        id_helpdesk: followBtn.getAttribute('data-cb-hd-follow') || '',
        duvod: 'stejny_problem'
      }).then(function (result) {
        if (!result.ok || !result.data || result.data.ok !== true) {
          window.alert(result.data && result.data.err ? String(result.data.err) : 'Zápis sledování selhal.');
          return;
        }
        window.alert('Zapsáno.');
      });
      return;
    }

    var replyBtn = target.closest('[data-cb-hd-send-reply]');
    if (replyBtn instanceof HTMLElement) {
      var detailBox = getDetailPanelBox();
      if (!(detailBox instanceof HTMLElement)) { return; }
      var replyInput = detailBox.querySelector('[data-cb-hd-reply-text="1"]');
      if (!(replyInput instanceof HTMLTextAreaElement)) { return; }
      var replyText = text(replyInput.value || '').trim();
      if (replyText === '') {
        window.alert('Doplň zprávu.');
        return;
      }
      var replyId = replyBtn.getAttribute('data-cb-hd-send-reply') || '';
      flushFields();activity(11,{cil_id:Number(replyId)});
      var replyPayload = {
        id_helpdesk: replyId,
        zprava: replyText
      };
      if (replyBtn.getAttribute('data-cb-hd-resolve') === '1') {
        replyPayload.uzavrit = 1;
      }
      postJson(apiActionUrl('zprava_pridat'), replyPayload).then(function (result) {
        if (!result.ok || !result.data || result.data.ok !== true) {
          window.alert(result.data && result.data.err ? String(result.data.err) : 'Odeslání odpovědi selhalo.');
          return;
        }
        if (result.data && result.data.stav) {
          updateRowState(replyId, String(result.data.stav));
        }
        updateRowHasNewReply(replyId, result.data && result.data.has_new_reply ? result.data.has_new_reply : 0);
        if (replyPayload.uzavrit === 1 || (result.data && filterStatusValue(result.data.stav || '') === 'uzavřené')) {
          closeActiveDetail();
          return;
        }
        scrollDetailToBottomOnRender = true;
        reloadOpenDetail(replyId);
      });
      return;
    }

    var row = target.closest('article[data-hd-item]');
    if (row instanceof HTMLElement) {
      loadDetail(row.getAttribute('data-hd-item') || '');
    }
  }

  // Přepínač uzavřených tiketů zachová původní filtrování a doplní jeho číselníkový záznam.
  function handleChange(e) {
    var target = e.target;
    if (!(target instanceof HTMLInputElement) || !target.matches('[data-cb-hd-include-closed="1"]')) { return; }

    var listState = getListStateBox();
    if (!(listState instanceof HTMLElement)) { return; }
    listState.setAttribute('data-cb-hd-include-closed', target.checked ? '1' : '0');
    activity(5,{id_pole:6001,data:{puvodni:!target.checked,nova:target.checked}});
    applyFilter();
  }

  var cleanupNewTicketForm = initNewTicketForm();
  rememberFields();
  container.addEventListener('input',fieldInput);
  container.addEventListener('change',fieldChange);
  container.addEventListener('submit',activitySubmit);
  document.addEventListener('click',activityMenu,true);
  document.addEventListener('cb:main-before-load',flushFields);
  container.addEventListener('click', handleClick);
  container.addEventListener('change', handleChange);

  renderEmptyDetailPanel();
  applyFilter();
  pollTimerId = window.setInterval(pollTicketStates, 15000);

  window.CB_HELPDESK = {
    openUnreadFilter: openUnreadFilter
  };

    if (window.CB_HELPDESK_PENDING_FILTER) {
      openUnreadFilter(window.CB_HELPDESK_PENDING_FILTER);
      window.CB_HELPDESK_PENDING_FILTER = '';
    }

  window.__CB_HELPDESK_CLEANUP__ = function () {
      flushFields();
      container.removeEventListener('input',fieldInput);
      container.removeEventListener('change',fieldChange);
      container.removeEventListener('submit',activitySubmit);
      document.removeEventListener('click',activityMenu,true);
      document.removeEventListener('cb:main-before-load',flushFields);
      cleanupNewTicketForm();
      container.removeEventListener('click', handleClick);
      container.removeEventListener('change', handleChange);
      if (pollTimerId) {
        window.clearInterval(pollTimerId);
        pollTimerId = 0;
      }
      window.CB_HELPDESK = null;
      window.__CB_HELPDESK_CLEANUP__ = null;
    };
  }

  window.CB_HELPDESK_INIT = initHelpdesk;
  document.addEventListener('DOMContentLoaded', function () {
    initHelpdesk(document);
  });
})();
