/* Co-Link: vlastní cache a rozsah, společné doručování a obnova mobilních odběrů. */
const VERSION = 'co-link-v38';
// Klient, editor i formatovani maji prefix co_; puvodni adresy zustavaji v cache pro otevrene starsi klienty.
const STYLE_FILES = ['co_style/co_zaklad.css','co_style/co_rozlozeni.css','co_style/co_navigace.css','co_style/co_zpravy.css','co_style/co_psani.css','co_style/co_uvitani.css','co_style/co_dialogy.css','co_style/co_adresar.css','co_style/co_is.css'];
// Vsechny casti klienta musi byt dostupne i pri startu bez site.
const APP_FILES = ["co_js/co_ukoly.js","co_js/co_vyuziti.js","co_js/co_vyrizeni.js","co_js/co_rozhrani.js","co_js/co_zpravy.js","co_js/co_psani.js","co_js/co_adresar.js","co_js/co_preposlani.js","co_js/co_sprava_konverzaci.js","co_js/co_nastaveni.js"];
const ROOT = new URL('./', self.location.href);
// Společný neprivilegovaný popis zařízení potřebuje i offline start samostatného klienta.
const DEVICE_SCRIPT = new URL('../common/js/zarizeni.js', ROOT);
const PUSH_SCRIPT = new URL('../common/js/push_obnova.js', ROOT);
importScripts(PUSH_SCRIPT.href);
importScripts(new URL('../common/js/push_obnova_worker.js',ROOT).href);
self.cbPushWorkerStart({root:ROOT,bootstrap:new URL('co_ajax/co_api.php?akce=push_boot',ROOT).href,
  endpoint:new URL('co_ajax/co_api.php?akce=push_obnova',ROOT).href,header:'X-Co-Csrf'});
self.addEventListener('install', event => {
  event.waitUntil(caches.open(VERSION).then(cache => cache.addAll([...STYLE_FILES,...APP_FILES,DEVICE_SCRIPT.href,PUSH_SCRIPT.href,'style.css','co_style/co_editor.css','co_style/editor.css','co_js/co_message_format.js','co_js/message_format.js','co_js/co_emoji.js','co_js/emoji.js','co_js/co_editor.js','co_js/editor.js','co_js/co_installation.js','co_js/installation.js','co_js/co_push.js','co_js/push.js','co_js/co_auth_restore.js','co_js/auth_restore.js','co_js/co_app.js','app.js','co_pwa/co_icon.php?size=192','co_pwa/icon.php?size=192'])));
  self.skipWaiting();
});
self.addEventListener('activate', event => {
  event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(k => k.startsWith('co-link-') && k !== VERSION).map(k => caches.delete(k)))).then(() => self.clients.claim()));
});
// Sit ma prednost, aby oprava klienta nezustala schovana za starou cache.
self.addEventListener('fetch', event => {
  const url = new URL(event.request.url);
  if (url.origin !== ROOT.origin || (url.pathname !== DEVICE_SCRIPT.pathname && url.pathname !== PUSH_SCRIPT.pathname && ![...STYLE_FILES,...APP_FILES,'style.css','co_style/co_editor.css','co_style/editor.css','co_js/co_message_format.js','co_js/message_format.js','co_js/co_emoji.js','co_js/emoji.js','co_js/co_editor.js','co_js/editor.js','co_js/co_installation.js','co_js/installation.js','co_js/co_push.js','co_js/push.js','co_js/co_auth_restore.js','co_js/auth_restore.js','co_js/co_app.js','app.js','co_pwa/co_icon.php','co_pwa/icon.php'].some(p => url.pathname === ROOT.pathname+p))) return;
  event.respondWith(fetch(event.request).catch(() => caches.match(event.request, {ignoreSearch:true})));
});
importScripts(new URL('../common/js/notifikace_worker.js',ROOT).href);
self.cbNotifikaceWorker({root:ROOT,app:'co_link',icon:new URL('co_pwa/co_icon.php?size=192',ROOT).href});
