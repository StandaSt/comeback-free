/* Co-Tým: ověřuje instalační větve telefonů a potvrzení pouze přihlášené mobilní aplikace; bez sítě a databáze. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../uk_js/uk_tym_instalace.js'), 'utf8');

/** Malý DOM zachytí skutečný výstup průvodce a požadavky, které by odešly při spuštění z ikony. */
function run({ua = 'Android Chrome', installed = false, authenticated = true, force = false, touch = 0, menuStatus = null, invitation = false} = {}) {
  const elements = new Map();
  const events = {};
  const requests = [];
  const content = {hidden:false};
  const guide = {hidden:true, dataset:{authenticated:authenticated ? '1' : '0', invitation:invitation ? '1' : '0', force:force ? '1' : '0', statusUrl:'/status', csrf:'test'}, querySelector(selector) {
    if (!elements.has(selector)) elements.set(selector, {hidden:false, textContent:'', addEventListener(type, handler) { this[type] = handler; }});
    return elements.get(selector);
  }};
  const menuElements = new Map([
    ['[data-uk-install-offer]', {hidden:false}],
    ['[data-uk-install-another]', {hidden:true}],
    ['[data-uk-install-status]', {textContent:''}],
    ['[data-uk-install-qr]', {childNodes:[], dataset:{url:'/ukoly/index.php?instalace=1'}}]
  ]);
  const menu = {dataset:{statusUrl:'/status'}, querySelector:selector => menuElements.get(selector)};
  const document = {readyState:'complete', hidden:false, querySelector:selector => selector === '[data-uk-install-content]' ? content : guide, querySelectorAll:selector => selector === '[data-uk-install-guide]' ? [guide] : (selector === '[data-uk-install-menu]' && menuStatus !== null ? [menu] : []), addEventListener() {}};
  const context = {document, navigator:{userAgent:ua, maxTouchPoints:touch}, matchMedia:() => ({matches:installed}), setInterval() {}, URL,
    location:{href:'https://example.test/'}, fetch:async (url, options) => { requests.push({url, options}); return {ok:true, json:async () => ({installed:menuStatus ?? true})}; }};
  context.window = {isSecureContext:true, addEventListener:(type, handler) => { events[type] = handler; }};
  context.window.QRCode = Object.assign(function(box, options) { box.childNodes.push(options.text); }, {CorrectLevel:{M:0}});
  vm.runInNewContext(source, context);
  return {guide, content, elements, events, requests, menuElements};
}

(async () => {
  const iphone = run({ua:'iPhone Safari'});
  assert.match(iphone.elements.get('[data-uk-install-instructions]').textContent, /Safari.*Sdílet/);
  assert.equal(iphone.guide.hidden, false);
  const ipad = run({ua:'Macintosh Safari', touch:5});
  assert.match(ipad.elements.get('[data-uk-install-instructions]').textContent, /Safari/);
  const android = run();
  let prevented = false;
  android.events.beforeinstallprompt({preventDefault() { prevented = true; }});
  assert.equal(prevented, true);
  assert.equal(android.elements.get('[data-uk-install-button]').hidden, false);
  const anonymous = run({authenticated:false});
  anonymous.events.beforeinstallprompt({preventDefault() {}});
  assert.equal(anonymous.elements.get('[data-uk-install-button]').hidden, false, 'Instalace z QR nesmí vyžadovat předchozí přihlášení.');
  assert.equal(anonymous.content.hidden, true, 'Instalační krok nemá současně ukazovat přihlašovací formuláře.');
  anonymous.elements.get('[data-uk-install-continue]').click();
  assert.equal(anonymous.content.hidden, false);
  assert.equal(anonymous.guide.hidden, true);
  const invited = run({authenticated:false, invitation:true});
  assert.equal(invited.guide.hidden, true, 'Pozvánka musí nejprve dovolit vytvoření účtu.');
  assert.equal(invited.content.hidden, false);
  const pc = run({ua:'Windows Chrome', installed:true});
  assert.equal(pc.requests.length, 0, 'Instalace na PC nesmí potvrdit mobil.');
  const desktopBrowser = run({ua:'Windows Chrome', force:true});
  desktopBrowser.events.beforeinstallprompt({preventDefault() {}});
  assert.equal(desktopBrowser.elements.get('[data-uk-install-button]').hidden, true);
  const browser = run();
  browser.events.appinstalled();
  assert.equal(browser.requests.length, 0, 'Potvrzení nabídky ještě není spuštění z mobilní ikony.');
  const app = run({ua:'iPhone Safari', installed:true});
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(app.requests.length, 1);
  assert.equal(app.requests[0].options.method, 'POST');
  assert.equal(JSON.parse(app.requests[0].options.body).mobilni_aplikace, true);
  assert.equal(app.guide.hidden, true);
  const anonymousApp = run({installed:true, authenticated:false});
  assert.equal(anonymousApp.requests.length, 0, 'Bez přihlášení nelze instalaci přiřadit účtu.');
  assert.equal(anonymousApp.guide.hidden, true);
  assert.equal(anonymousApp.content.hidden, false, 'Nainstalovaná aplikace rovnou nabídne přihlášení.');
  const confirmedMenu = run({ua:'Windows Chrome', menuStatus:true});
  const unconfirmedMenu = run({ua:'Windows Chrome', menuStatus:false});
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(confirmedMenu.menuElements.get('[data-uk-install-offer]').hidden, true);
  assert.equal(confirmedMenu.menuElements.get('[data-uk-install-another]').hidden, false);
  assert.equal(unconfirmedMenu.menuElements.get('[data-uk-install-offer]').hidden, false);
  assert.equal(unconfirmedMenu.menuElements.get('[data-uk-install-qr]').childNodes[0], 'https://example.test/ukoly/index.php?instalace=1');
  console.log('OK: 25 kontrol instalace, odděleného přihlášení a QR, bez sítě a DB.');
})().catch(error => { console.error(error); process.exitCode = 1; });
