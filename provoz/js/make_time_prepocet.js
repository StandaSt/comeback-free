// Spousti MT bez opusteni PP; ukazuje prubeh, potvrzeny vysledek nebo chybu bez automatickeho opakovani zapisu.
(function () {
  'use strict';
  // Delegace funguje i po castecne navigaci IS do Nastaveni.
  document.addEventListener('click', async function (event) {
    const button = event.target.closest('[data-mt-start]');
    if (!button || button.disabled) return;
    const panel = button.closest('[data-mt-prepocet]');
    const form = button.closest('form');
    const status = panel.querySelector('[data-mt-status]');
    const bar = panel.querySelector('[data-mt-progress]');
    button.disabled = true;
    button.textContent = 'Probíhá přepočet…';
    panel.setAttribute('aria-busy', 'true');
    status.classList.remove('txt_cervena', 'txt_zelena');
    status.textContent = 'Probíhá přepočet. Načítám reporty a objednávky…';
    bar.hidden = false;
    bar.removeAttribute('value');
    let finished = false;
    // Prubeznych 100 % jeste neni potvrzeni zapisu; Hotovo prichazi vyhradne ze zpravy done po commit.
    function message(data) {
      if (data.type === 'error') throw new Error(data.message || 'Přepočet selhal.');
      if (data.type === 'progress') {
        bar.max = Math.max(1, data.celkem);
        bar.value = data.hotovo;
        status.textContent = data.hotovo === data.celkem
          ? 'Prošlo ' + data.hotovo + ' reportů. Potvrzuji výsledek přepočtu…'
          : 'Probíhá přepočet: ' + data.hotovo + ' / ' + data.celkem + ' reportů. MT se mění u ' + data.zmeneno + '.';
      } else if (data.type === 'done') {
        finished = true;
        bar.max = Math.max(1, data.reportu);
        bar.value = bar.max;
        status.classList.add('txt_zelena');
        status.textContent = 'Hotovo — změny jsou uložené. Prošlo ' + data.reportu + ' reportů, MT se změnil u ' + data.zmena_prumeru + ', beze změny ' + (data.reportu - data.zmena_prumeru) + '.';
      }
    }
    try {
      const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', body: new FormData(form), headers: {'Accept': 'application/x-ndjson', 'X-Comeback-Mt': '1'}});
      if (!response.headers.get('Content-Type')?.includes('application/x-ndjson') || !response.body) throw new Error('Server nevrátil výsledek přepočtu. Zkontrolujte přihlášení.');
      const reader = response.body.getReader();
      const decoder = new TextDecoder();
      let buffer = '';
      // Sit muze rozdelit jednu zpravu i znak do vice casti; cteme az cele radky.
      while (true) {
        const part = await reader.read();
        buffer += decoder.decode(part.value, {stream: !part.done});
        let end;
        while ((end = buffer.indexOf('\n')) >= 0) {
          const line = buffer.slice(0, end).trim();
          buffer = buffer.slice(end + 1);
          if (line) message(JSON.parse(line));
        }
        if (part.done) break;
      }
      if (buffer.trim()) message(JSON.parse(buffer));
      if (!finished) throw new Error('Spojení skončilo bez potvrzeného výsledku. Zápis nelze potvrdit; přepočet se automaticky neopakuje.');
    } catch (error) {
      bar.hidden = true;
      status.classList.remove('txt_zelena');
      status.classList.add('txt_cervena');
      status.textContent = 'Chyba: ' + (error.message || 'Nepodařilo se získat výsledek přepočtu.');
    } finally {
      button.disabled = false;
      button.textContent = 'Přepočítat make time';
      panel.setAttribute('aria-busy', 'false');
    }
  });
}());
