// Filtry obnovuji jen PP bez Restie; spolecne poznamky pridavaji text a obrazky existujicim e-mailovym editorem.
(function () {
  'use strict';
  let pending = null;
  const editors = new WeakMap();
  const drafts = new Map();
  const requests = new Map();

  // Stejne API slouzi pro nacteni cele konverzace i pridani jedine nove poznamky.
  async function noteRequest(root, item, body = null) {
    const url = new URL(root.dataset.rrNotesUrl, location.href);
    if (!body) url.searchParams.set('item', item);
    const response = await fetch(url, body ? {
      method: 'POST', credentials: 'same-origin', body,
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'Accept': 'application/json' }
    } : { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    const data = await response.json();
    if (!response.ok || !data.ok) throw new Error(data.message || 'Poznámku se nepodařilo načíst nebo uložit.');
    return data;
  }

  // Rozpracovany text prezije obnovu PP filtrem; ulozeni pridava pouze novy prispevek, historii nelze prepsat.
  async function openNotes(button) {
    const item = button.dataset.rrNoteToggle;
    const root = button.closest('[data-rr-page]');
    const panel = root.querySelector('#' + CSS.escape(button.getAttribute('aria-controls')));
    panel.hidden = !panel.hidden;
    button.setAttribute('aria-expanded', String(!panel.hidden));
    if (panel.hidden || editors.has(panel) || panel.dataset.loading) return;
    panel.dataset.loading = '1';
    const status = panel.querySelector('.rr-note-status');
    const save = panel.querySelector('.rr-note-save');
    save.disabled = true;
    try {
      const data = await noteRequest(root, item);
      panel.querySelector('.rr-note-history').innerHTML = data.html;
      const { createEditor } = await import(root.dataset.rrEditorUrl);
      const host = panel.querySelector('.rr-note-editor');
      const editor = await createEditor(host, host.dataset.label, () => {
        const html = editor.getHtml();
        if (html) drafts.set(item, html); else drafts.delete(item);
      }, {
        validate(images) { if (images.reduce((n, img) => n + img.size, 0) > 2 * 1024 * 1024) throw new Error('Obrázky v poznámce mohou mít dohromady nejvýše 2 MB.'); },
        error(message) { status.textContent = message; }
      });
      if (drafts.has(item)) editor.setHtml(drafts.get(item));
      editors.set(panel, editor);
      save.disabled = false;
      status.textContent = '';
      editor.focus();
    } catch (error) { status.textContent = error.message; }
    finally { delete panel.dataset.loading; }
  }

  // Ikona uvnitr summary nesmi zaroven rozbalit porovnavane rozdily.
  document.addEventListener('click', async function (event) {
    const toggle = event.target.closest('[data-rr-note-toggle]');
    if (toggle) { event.preventDefault(); openNotes(toggle); return; }
    const save = event.target.closest('.rr-note-save');
    if (!save || save.disabled) return;
    const panel = save.closest('[data-rr-note-panel]');
    const root = panel.closest('[data-rr-page]');
    const item = panel.dataset.rrNotePanel;
    const editor = editors.get(panel);
    const status = panel.querySelector('.rr-note-status');
    save.disabled = true;
    try {
      await editor.ready();
      const html = editor.getHtml();
      if (!html) throw new Error('Napište poznámku nebo vložte obrázek.');
      // Opakovani po sitove chybe nesmi vytvorit druhou kopii stejneho prispevku.
      let request = requests.get(item);
      if (!request || request.html !== html) { request = { html, id: crypto.randomUUID() }; requests.set(item, request); }
      editor.enable(false);
      const data = await noteRequest(root, item, new URLSearchParams({ item, html, token: root.dataset.rrNoteToken, request: request.id }));
      panel.querySelector('.rr-note-history').innerHTML = data.html;
      editor.setHtml('');drafts.delete(item);requests.delete(item);
      root.querySelector('[data-rr-note-toggle="' + CSS.escape(item) + '"]').classList.add('rr-note-present');
      status.textContent = 'Poznámka uložena.';
    } catch (error) { status.textContent = error.message; }
    finally { editor.enable(true);save.disabled = false; }
  });

  // Posledni vyber ma prednost; puvodni PP zustava viditelna az do prijeti cele odpovedi.
  async function refresh(form) {
    const pp = form.closest('.pp');
    if (!pp) return;
    if (pending) pending.abort();
    const controller = new AbortController();
    pending = controller;
    const body = new URLSearchParams(new FormData(form));
    body.set('cb_shell_module', 'provoz');
    body.set('page', 'rozdily_reportu');
    // Checkbox ma i skrytou nulovou hodnotu; server musi dostat prave jednu aktualni volbu.
    body.set('rr_pairs', form.querySelector('input[type="checkbox"][name="rr_pairs"]').checked ? '1' : '0');
    const scrollTop = pp.scrollTop;
    pp.setAttribute('aria-busy', 'true');
    const previousError = pp.querySelector('[data-rr-filter-error]');
    if (previousError) previousError.remove();
    try {
      const response = await fetch(form.action, {
        method: 'POST', credentials: 'same-origin', signal: controller.signal,
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
          'X-Comeback-Shell-Module': '1', 'X-Comeback-PP-Only': '1', 'Accept': 'text/html'
        },
        body: body.toString()
      });
      const html = await window.CB_CHYBY.readHtml(response, 'Rozdíly reportů se nepodařilo načíst.');
      // Odpoved nesmi vratit uzivatele z jine stranky ani prepsat novejsi zmenu filtru.
      if (pending !== controller || !pp.isConnected) return;
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const next = doc.querySelector('.pp');
      if (!next || !next.querySelector('[data-rr-page]')) throw new Error('Odpověď neobsahuje přehled rozdílů reportů.');
      pp.replaceWith(next);
      next.scrollTop = scrollTop;
      if (window.CB_TOOLTIP) window.CB_TOOLTIP.init(next);
    } catch (error) {
      if (controller.signal.aborted || pending !== controller || !pp.isConnected) return;
      const message = document.createElement('p');
      message.className = 'rr-warning';
      message.dataset.rrFilterError = '1';
      message.setAttribute('role', 'alert');
      message.textContent = error.message || 'Rozdíly reportů se nepodařilo načíst.';
      form.after(message);
    } finally {
      if (pending === controller) {
        pending = null;
        pp.removeAttribute('aria-busy');
      }
    }
  }

  // Delegace funguje take po vymene PP; nema inicializacni udalost spousteci ostatni moduly.
  document.addEventListener('change', function (event) {
    const form = event.target.closest('.rr-filters');
    if (form) refresh(form);
  });
  document.addEventListener('submit', function (event) {
    if (!event.target.matches('.rr-filters')) return;
    event.preventDefault();
    refresh(event.target);
  });
}());
