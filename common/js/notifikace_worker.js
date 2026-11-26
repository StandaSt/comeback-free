/* Společná obsluha přijetí, zobrazení a otevření Web Push pro stávající rozsahy aplikací. */
(() => {
  'use strict';
  self.cbNotifikaceWorker = function ({root, app, icon}) {
    // Starší i nová obálka rozpozná vlastní detail. Přesměrování na jiný web se nepředává.
    function target(value) {
      try {
        const url = new URL(typeof value === 'string' && value ? value : root.href, root);
        if (url.origin === root.origin && !url.username && !url.password && url.pathname.startsWith(root.pathname)) {
          return url.href;
        }
      } catch (_) { /* Poškozený detail otevře obvyklý vstup do aplikace. */ }
      return root.href;
    }
    self.addEventListener('push', event => {
      let data = {};
      try { data = event.data?.json() || {}; } catch (_) { /* Chybná data nezobrazí soukromý obsah. */ }
      const type = typeof data.type === 'string' ? data.type : '';
      let title = app === 'is' ? (data.title || 'Comeback') : (app === 'co_link' ? 'Co-Link' : 'Co-Tým');
      const fallback = app === 'co_link' ? 'Máte novou zprávu.' : (app === 'co_tym' ? 'V Co-Týmu máte novou informaci.' : 'Notifikace');
      let body = typeof data.body === 'string' && data.body.trim() ? data.body : fallback;
      if (type === 'SYSTEM_ERROR_ADMIN') title = 'Chyba v IS';
      if (type === 'SYSTEM_ERROR_ADMIN' || type === 'HELPDESK_CREATE_ERROR_ADMIN') body = '';
      const tag = app === 'co_link' ? 'co-link-'+String(data.konverzace || '')
        : app === 'co_tym' ? (data.tag || 'uk-tym')
          : type === 'SMENY' && /^cb-smeny-[0-9]+$/.test(data.tag || '') ? data.tag : 'cb-push';
      const options = {body,icon,tag,data:{url:target(data.url),type}};
      if (app === 'is') Object.assign(options,{badge:icon,renotify:true});
      if (app === 'co_link' && Number.isFinite(data.timestamp) && data.timestamp > 0) options.timestamp=data.timestamp;
      event.waitUntil(self.registration.showNotification(title,options));
    });
    self.addEventListener('notificationclick', event => {
      event.notification.close();
      const url = target(event.notification.data?.url);
      event.waitUntil((async () => {
        if (app === 'co_link') {
          const windows = await self.clients.matchAll({type:'window',includeUncontrolled:true});
          const win = windows.find(client => client.url.startsWith(root.href));
          if (win) { await win.navigate(url); return win.focus(); }
        }
        return self.clients.openWindow(url);
      })());
    });
  };
})();
