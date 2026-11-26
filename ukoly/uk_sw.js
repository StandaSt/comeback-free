/* Co-Tým zapojí společné doručování a obnovu mobilních odběrů v původním rozsahu. */
const root = new URL('./',self.registration.scope);
const endpoint = new URL('uk_ajax/uk_tym_push_obnova.php',root).href;
importScripts(new URL('../common/js/push_obnova.js',root).href);
importScripts(new URL('../common/js/push_obnova_worker.js',root).href);
importScripts(new URL('../common/js/notifikace_worker.js',root).href);
self.cbPushWorkerStart({root,bootstrap:endpoint,endpoint,header:'X-Comeback-Crf'});
self.cbNotifikaceWorker({root,app:'co_tym',icon:new URL('uk_ikona.svg',root).href});
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));
