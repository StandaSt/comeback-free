/* Co-Tym: push a otevreni vlastni aplikace; soukroma data ani stranky se necachuji. */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
/** Oznámení nese jen obecny text a odkaz, obsah reseni se nacita po prihlaseni. */
self.addEventListener('push', event => {
  let data = {}; try { data = event.data?.json() || {}; } catch (_) { /* Poskozena zprava nezverejni obsah. */ }
  event.waitUntil(self.registration.showNotification('Co-Tým', {body:data.body || 'V Co-Týmu máte novou informaci.', icon:'uk_ikona.svg', tag:data.tag || 'uk-tym', data:{url:data.url || 'index.php'}}));
});
/** Cizi URL z push dat se nikdy neotevira; povolen je jen rozsah Co-Tymu. */
self.addEventListener('notificationclick', event => {
  event.notification.close(); const url = new URL(event.notification.data?.url || 'index.php', self.registration.scope);
  if (!url.href.startsWith(self.registration.scope)) return;
  event.waitUntil(self.clients.openWindow(url.href));
});
