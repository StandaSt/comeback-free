// Service Worker IS zapojí doručování a obnovu mobilních odběrů v původním rozsahu.

const CB_SW_ROOT = new URL('./', self.registration.scope);
const CB_LOGO_URL = new URL('common/img/logo_comeback.png', CB_SW_ROOT).toString();

importScripts(new URL('common/js/push_obnova.js',CB_SW_ROOT).href);
importScripts(new URL('common/js/push_obnova_worker.js',CB_SW_ROOT).href);
self.cbPushWorkerStart({root:CB_SW_ROOT,bootstrap:new URL('index.php?cb_push_obnova=1',CB_SW_ROOT).href,
  endpoint:new URL('index.php?cb_push_obnova=1',CB_SW_ROOT).href,header:'X-Comeback-Crf'});

self.addEventListener('install', (event) => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

// TEST: Přijímáme zprávu z webu a ukážeme notifikaci.
self.addEventListener('message', (event) => {
  const data = event.data || {};
  if (!data || data.type !== 'SHOW_TEST_NOTIFICATION') {
    return;
  }

  const title = (typeof data.title === 'string' && data.title !== '') ? data.title : 'Comeback';
  const body = (typeof data.body === 'string' && data.body !== '') ? data.body : 'Test notifikace';

  event.waitUntil(
    self.registration.showNotification(title, {
      body,
      icon: CB_LOGO_URL,
      badge: CB_LOGO_URL,
      tag: 'cb-test',
      renotify: false,
      data: { url: CB_SW_ROOT.href }
    })
  );
});

importScripts(new URL('common/js/notifikace_worker.js',CB_SW_ROOT).href);
self.cbNotifikaceWorker({root:CB_SW_ROOT,app:'is',icon:CB_LOGO_URL});
