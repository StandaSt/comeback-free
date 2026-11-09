/*
 * Udržuje kontakt zařízení a posílá skutečné uživatelské akce pro šestihodinový limit.
 * Heartbeat neprodlužuje platnost; server vrací společný konec pro všechny karty stejného loginu.
 */
(function () {
  'use strict';

  var sessionToken = String(window.CB_PC_SESSION_TOKEN || '');
  if (sessionToken === '' || typeof window.fetch !== 'function') {
    return;
  }

  var heartbeatRunning = null;
  var lastHeartbeatAt = 0;
  var heartbeatIntervalMs = 60 * 1000;
  var minimumRepeatMs = 15 * 1000;
  var actionVersion = 0, sentVersion = 0, actionTimer = 0, lastActionSent = 0, actionAt = 0;
  var expiry = 0, serverAt = 0, receivedAt = 0;
  var retryAt = 0, stoppedStatus = 0;

  // Hodiny odvozujeme ze serveru; změna času na počítači neukončí aktivní přihlášení.
  function remainingMs() {
    return expiry ? (expiry - serverAt) * 1000 - (performance.now() - receivedAt) : null;
  }

  // Jedna fronta obsluhuje heartbeat i akce; potvrzení starší dávky nesmaže novější akci.
  function heartbeat(force) {
    var now = Date.now();
    if (stoppedStatus) return Promise.resolve({ok:false,status:stoppedStatus});
    if (heartbeatRunning) return heartbeatRunning;
    if (!force && (now - lastHeartbeatAt) < minimumRepeatMs) return Promise.resolve(null);
    lastHeartbeatAt = now;
    var version = actionVersion;
    // Starou neodeslanou akci po dlouhém výpadku neopakujeme jako novou aktivitu.
    if (version>sentVersion && now-actionAt>30000) sentVersion=version;
    var hasAction = version > sentVersion;
    var headers = {'X-Comeback-Heartbeat':'1','X-Comeback-Pc-Session':sessionToken, 'Accept':'application/json'};
    if (hasAction) {
      headers['X-Comeback-User-Action'] = '1';
      headers['X-Comeback-Crf'] = String(window.CB_CRF_TOKEN || '');
      lastActionSent = now;
    }
    heartbeatRunning = window.fetch(window.CB_ENDPOINT || 'index.php', {
      method: 'POST',
      headers: headers,
      credentials: 'same-origin',
      cache: 'no-store', keepalive:true
    }).then(function(response) {
      if (!response.ok) {
        if (response.status===401 || response.status===409) stoppedStatus=response.status;
        retryAt=Date.now()+15000;
        return {ok:false,status:response.status};
      }
      return response.json().then(function(data) {
        if (data.ok && Number(data.session_end_ts)>0) {
          retryAt=0;
          expiry=Number(data.session_end_ts); serverAt=Number(data.server_ts); receivedAt=performance.now();
          if (hasAction) sentVersion=Math.max(sentVersion,version);
          document.dispatchEvent(new CustomEvent('cb:session-expiry'));
        }
        return data;
      });
    }).catch(function () {
      // Výpadek spojení neznamená odhlášení; o platnosti vždy rozhoduje server.
      retryAt=Date.now()+15000;
      return null;
    }).finally(function () {
      heartbeatRunning = null;
      if (!stoppedStatus && actionVersion>sentVersion) scheduleAction();
    });
    return heartbeatRunning;
  }

  // Při souvislém psaní posíláme nejvýše jednu dávku za deset sekund, včetně poslední akce.
  function scheduleAction() {
    var remaining=remainingMs();
    var delay=remaining!==null && remaining<15000 ? 0 : Math.max(0,10000-(Date.now()-lastActionSent));
    delay=Math.max(delay,retryAt-Date.now());
    if (actionTimer && delay>0) return;
    if (actionTimer) window.clearTimeout(actionTimer);
    actionTimer=window.setTimeout(function(){actionTimer=0;heartbeat(true);},delay);
  }
  // Pouze skutečné ovládání člověkem obnoví limit, nikoli syntetické události aplikace.
  function userAction(event) {
    if (!event.isTrusted) return;
    actionVersion++;
    actionAt=Date.now();
    scheduleAction();
  }
  ['pointerdown','click','keydown','input','change','wheel','touchstart'].forEach(function(name){
    document.addEventListener(name,userAction,{capture:true,passive:true});
  });
  // Vložený Co-Link má vlastní dokument; jeho skutečné ovládání patří i k aktivitě otevřeného IS.
  var frameDocuments=new WeakSet();
  function bindFrame(frame) {
    if (!frame || !frame.matches || !frame.matches('iframe.co_link_frame')) return;
    try {
      if (frame.contentWindow.location.origin!==location.origin) return;
      var doc=frame.contentDocument;
      if (!doc || frameDocuments.has(doc)) return;
      frameDocuments.add(doc);
      ['pointerdown','click','keydown','input','change','wheel','touchstart'].forEach(function(name){
        doc.addEventListener(name,userAction,{capture:true,passive:true});
      });
    } catch(error) { /* Cizí rámce ani jejich obsah nikdy nečteme. */ }
  }
  document.addEventListener('load',function(event){bindFrame(event.target);},true);
  document.querySelectorAll('iframe.co_link_frame').forEach(bindFrame);
  window.addEventListener('pagehide',function(){if(actionVersion>sentVersion)heartbeat(true);});
  window.CB_PC_SESSION={heartbeat:heartbeat,remainingMs:remainingMs};

  heartbeat(true);
  window.setInterval(function () {
    heartbeat(false);
  }, heartbeatIntervalMs);

  window.addEventListener('focus', function () {
    heartbeat(true);
  });
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') {
      heartbeat(true);
    }
  });
}());
