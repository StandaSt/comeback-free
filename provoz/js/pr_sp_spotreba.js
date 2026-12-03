// Ovládá filtry Spotřeby, návrh objednávky, graf, šarže, receptury a verzovaný závozový kalendář.
(() => {
  'use strict';
  if (window.prSpInitialize) { window.prSpInitialize(); return; }
  const layoutKey = 'comeback.spotrebaSurovin.layout';
  const historyLayouts = ['Tabulka', 'Karty', 'Graf v popředí'];
  const predictionLayouts = ['Tabulka', 'Karty', 'Návrh a rozpad'];
  let observedGraph;
  let chartObserver;

  // Prohlížeč drží zvolenou variantu i mezi požadavky filtrů.
  const initLayout = root => {
    const button = root.querySelector('[data-sp-layout-toggle]');
    if (!button) return;
    const label = button.querySelector('[data-sp-layout-label]');
    const prediction = root.dataset.spMode === 'predikce';
    const layouts = prediction ? predictionLayouts : historyLayouts;
    const foreground = root.querySelector(prediction ? '.sp-prediction > .sp-details' : '.sp-graph');
    const container = foreground?.parentElement;
    const originalNext = foreground?.nextElementSibling;
    const setLayout = value => {
      root.dataset.spLayout = value;
      label.textContent = `${value}/${layouts.length} · ${layouts[Number(value) - 1]}`;
      // Přesun stejného bloku zachová zadané hodnoty i přirozené pořadí při ovládání klávesnicí.
      if (container) container.insertBefore(foreground,
        value === '3' ? (prediction ? container.querySelector('[data-sp-plan]') : container.firstElementChild) : originalNext);
    };
    let saved;
    try {
      saved = localStorage.getItem(layoutKey);
    } catch (_) { /* V anonymním režimu stačí přepnutí v aktuálním přehledu. */ }
    setLayout(['1', '2', '3'].includes(saved) ? saved : '1');
    button.addEventListener('click', () => {
      const value = String(Number(root.dataset.spLayout) % layouts.length + 1);
      setLayout(value);
      try { localStorage.setItem(layoutKey, value); } catch (_) { /* Volba platí v aktuálním přehledu. */ }
    });
    button.hidden = false;
  };

  // Jedna použitelná zásoba se čerpá den po dni. Závoz má krýt jen dny, kdy jej lze použít.
  const initMainOrder = order => {
    const reference = Number(order.dataset.spReference);
    const revenue = order.querySelector('[data-sp-main-revenue]');
    const rows = [...order.querySelectorAll('[data-sp-main-resource]')].map(row => {
      const {spPack, spUnitFactor, spPackage, spDays} = row.dataset;
      return {stock: row.querySelector('input'), output: row.querySelector('output'),
        pack: Number(spPack), unitFactor: Number(spUnitFactor), packageName: spPackage, days: JSON.parse(spDays)};
    });
    const update = () => {
      const target = revenue.value === '' ? reference : revenue.valueAsNumber;
      const factor = target / reference;
      rows.forEach(({stock, output, pack, unitFactor, packageName, days}) => {
        let available = stock.valueAsNumber * unitFactor;
        if (!revenue.validity.valid || !Number.isFinite(factor) || !stock.validity.valid || !Number.isFinite(available)) {
          output.textContent = '—';
          return;
        }
        let amount = 0;
        for (const [baseNeed, canOrder, canUseStock] of days) {
          const scaledNeed = Math.max(0, baseNeed * factor);
          const need = unitFactor === 1 ? Math.ceil(scaledNeed - 0.0000001) : scaledNeed;
          const used = canUseStock ? Math.min(available, need) : 0;
          available -= used;
          if (canOrder) amount += need - used;
        }
        const packs = Math.max(0, Math.ceil(amount / pack - 0.0000001));
        output.textContent = `${packs.toLocaleString('cs-CZ')} × ${packageName}`;
      });
    };
    order.addEventListener('input', update);
    update();
  };

  // Formular prebira hodnoty platne verze; ukonceni pouze uzavre jeji platnost a nic nemaze.
  const initCalendar = root => {
    const form = root.querySelector('[data-sp-calendar]');
    if (!form) return;
    const rows = JSON.parse(root.querySelector('[data-sp-calendar-data]').textContent);
    const field = name => form.elements.namedItem(name);
    const summary = form.querySelector('[data-sp-calendar-summary]');
    const status = form.querySelector('[data-sp-calendar-status]');
    const reload = form.querySelector('[data-sp-calendar-reload]');
    const button = form.querySelector('button[type="submit"]');
    const days = ['Pondělí', 'Úterý', 'Středa', 'Čtvrtek', 'Pátek', 'Sobota', 'Neděle'];
    const setMode = () => {
      const ending = field('action').value === 'ukoncit';
      form.querySelectorAll('[data-sp-calendar-setting]').forEach(part => {
        part.hidden = ending;
        part.querySelectorAll('input,select').forEach(input => { input.disabled = ending; });
      });
      updateSummary();
    };
    const updateSummary = () => {
      if (field('action').value === 'ukoncit') {
        const from = field('effective').value ? new Date(`${field('effective').value}T12:00:00`).toLocaleDateString('cs-CZ') : 'zvoleného dne';
        summary.textContent = `Od ${from} se podle dosavadního pravidla pro tento den už nebude objednávat. Případná pozdější naplánovaná verze zůstane zachovaná.`;
        return;
      }
      const delay = Number(field('delay').value);
      const day = Number(field('day').value);
      summary.textContent = Number.isInteger(delay) && delay >= 0 && delay <= 14
        ? `Objednání: ${days[day - 1]}. Závoz: ${days[(day - 1 + delay) % 7]} (+${delay} dnů).`
        : 'Zadejte počet dnů mezi objednáním a závozem.';
    };
    const fill = resetDate => {
      const versions = rows.filter(r => Number(r.den_objednani) === Number(field('day').value));
      const activeToday = versions.some(r => r.platnost_od <= form.dataset.today && (!r.platnost_do || r.platnost_do >= form.dataset.today));
      const minimum = activeToday || field('action').value === 'ukoncit' ? form.dataset.tomorrow : form.dataset.today;
      field('effective').min = minimum;
      if (resetDate || field('effective').value < minimum) field('effective').value = minimum;
      const effective = field('effective').value;
      const current = versions.find(r => r.platnost_od <= effective && (!r.platnost_do || r.platnost_do >= effective));
      const defaults = {posun_zavozu_dni: 2, cas_zavozu_od: '', cas_zavozu_do: '', pouzitelne_od_dne: 1, preferovane_od_dne: 2, max_stari_dni: 5, platnost_do: ''};
      const values = current || defaults;
      for (const [name, key] of Object.entries({delay: 'posun_zavozu_dni', time_from: 'cas_zavozu_od', time_to: 'cas_zavozu_do', usable: 'pouzitelne_od_dne', preferred: 'preferovane_od_dne', max_age: 'max_stari_dni', until: 'platnost_do'})) {
        field(name).value = name.startsWith('time_') ? String(values[key] || '').slice(0, 5) : values[key] ?? '';
      }
      setMode();
    };
    field('day').addEventListener('change', () => fill(true));
    field('effective').addEventListener('change', () => fill(false));
    field('action').addEventListener('change', () => fill(false));
    form.addEventListener('input', () => {
      updateSummary();
      if (!button.disabled) status.textContent = '';
    });
    // Po ulozeni nebo kolizi se stary otisk uz nepouzije. Obnova zobrazi serverem potvrzeny kalendar.
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (button.disabled) return;
      const body = new FormData(form);
      button.disabled = true;
      form.querySelectorAll('input,select').forEach(input => { input.disabled = true; });
      const busy = window.CB_PAGE_BUSY?.start('Ukládám závozový kalendář…');
      status.textContent = 'Ukládám závozový kalendář…';
      try {
        const response = await fetch(form.getAttribute('action'), {method: 'POST', credentials: 'same-origin', body, headers: {Accept: 'application/json'}});
        const result = await response.json();
        status.textContent = result.message || 'Kalendář se nepodařilo uložit.';
        if (response.ok && result.ok) {
          reload.hidden = false;
          form.querySelectorAll('input,select').forEach(input => { input.disabled = true; });
        } else {
          button.disabled = response.status === 409;
          reload.hidden = response.status !== 409;
          if (!button.disabled) {
            form.querySelectorAll('input,select').forEach(input => { input.disabled = false; });
            setMode();
          }
        }
      } catch (_) {
        status.textContent = 'Výsledek uložení se nepodařilo ověřit. Obnovte kalendář před dalším pokusem.';
        reload.hidden = false;
      } finally {
        if (busy !== undefined) window.CB_PAGE_BUSY.stop(busy);
      }
    });
    fill(true);
  };

  // Stejna inicializace funguje po prvnim nacteni i po vymene pracovni plochy bez celeho reloadu IS.
  const initPage = root => {
    if (root.dataset.spReady) return;
    root.dataset.spReady = '1';
    initLayout(root);
    initCalendar(root);
    const mainOrder = root.querySelector('[data-sp-main-order]');
    if (mainOrder) initMainOrder(mainOrder);
    // Výběr pobočky v predikci a členění historie se použije hned a zachová ostatní filtry.
    root.querySelectorAll('[data-sp-submit-group],[data-sp-submit-branch]').forEach(select =>
      select.addEventListener('change', () => select.form.requestSubmit()));
    const graph = root.querySelector('[data-sp-chart]');
    const metrics = [...root.querySelectorAll('[data-sp-metric]')];
    // Graf používá stejná čísla jako tabulka, bez externí knihovny nebo síťových požadavků.
    if (graph && metrics.length) {
      let metric = metrics.find(button => button.getAttribute('aria-pressed') === 'true') ?? metrics[0];
      const points = JSON.parse(root.querySelector('[data-sp-chart-data]').textContent);
      const draw = () => {
        const width = graph.clientWidth;
        const height = graph.clientHeight;
        if (!width || !height) return;
        graph.setAttribute('viewBox', `0 0 ${width} ${height}`);
        graph.replaceChildren();
        const values = points.map(p => Number(p.values[metric.dataset.spMetric] || 0));
        const max = Math.max(1, ...values);
        const make = (name, attrs, text) => {
          const el = document.createElementNS('http://www.w3.org/2000/svg', name);
          Object.entries(attrs).forEach(([k, v]) => el.setAttribute(k, String(v)));
          if (text !== undefined) el.textContent = text;
          graph.append(el); return el;
        };
        const left = 44, right = Math.max(left + 1, width - 12), bottom = height - 31;
        const step = (right - left) / points.length;
        const barWidth = Math.max(.4, Math.min(40, step * .64));
        const xAt = i => left + (i + .5) * step;
        const yAt = v => bottom - v * (bottom - 26) / max;
        const format = value => value.toLocaleString('cs-CZ', {maximumFractionDigits: 2});
        // Osa může popisky vynechat, ale každý sloupec zůstává na své pozici a má přesnou hodnotu.
        const labelCount = Math.min(points.length, 9, Math.max(1, Math.floor((right - left) / 70)));
        const labelIndices = new Set(Array.from({length: labelCount}, (_, i) =>
          Math.round(i * (points.length - 1) / Math.max(1, labelCount - 1))));
        [0, .5, 1].forEach(t => {
          const y = yAt(t * max);
          make('line', {x1: left, x2: right, y1: y, y2: y, class: 'sp-chart-line'});
          make('text', {x: left - 6, y: y + 4, 'text-anchor': 'end'}, format(t * max));
        });
        points.forEach((point, i) => {
          const x = xAt(i), value = values[i], y = yAt(value);
          // Nulový zaznamenaný den má krátkou značku na základně, průběžný sloupec svůj vlastní styl.
          const bar = make('rect', {x: x - barWidth / 2, y: value === 0 ? bottom - 2 : y,
            width: barWidth, height: value === 0 ? 2 : bottom - y, rx: Math.min(3, barWidth / 2),
            class: point.live ? 'sp-bar sp-bar-live' : 'sp-bar'});
          const title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
          title.textContent = `${point.label}: ${format(value)} ${metric.dataset.unit}${point.live ? ' · průběžně' : ''}`;
          bar.append(title);
          if (step >= 50 && points.length <= 12) {
            make('text', {x, y: Math.min(y - 6, bottom - 8), 'text-anchor': 'middle', class: 'sp-bar-value'}, format(value));
          }
          if (labelIndices.has(i)) {
            make('text', {x, y: height - 10, 'text-anchor': 'middle'}, point.axis);
          }
        });
      };
      // Právě jedna surovina je aktivní a její tlačítko má oznámený stav.
      metrics.forEach(button => button.addEventListener('click', () => {
        if (button === metric) return;
        metric.setAttribute('aria-pressed', 'false');
        metric = button;
        metric.setAttribute('aria-pressed', 'true');
        draw();
      }));
      draw();
      chartObserver?.disconnect();
      observedGraph = graph;
      chartObserver = new ResizeObserver(draw);
      chartObserver.observe(graph);
    }
    // Šarže mají unikátní názvy polí i po odebrání prostředního řádku.
    const lots = root.querySelector('[data-sp-lots]');
    let counter = lots ? Math.max(0, ...Array.from(lots.querySelectorAll('[name]'), el => Number(el.name.match(/\[(\d+)\]/)?.[1] || 0))) + 1 : 0;
    root.querySelector('[data-sp-add]')?.addEventListener('click', () => {
      if (lots.children.length >= 20) return;
      const row = lots.querySelector('[data-sp-lot]')?.cloneNode(true);
      if (!row) return;
      row.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/\[\d+\]/, `[${counter}]`); if (el.type === 'number') el.value = '0'; });
      counter++; lots.append(row);
    });
    lots?.addEventListener('click', e => {
      const remove = e.target.closest('[data-sp-remove]');
      if (remove && lots.children.length > 1) remove.closest('tr').remove();
    });
    // Po uložení se starý otisk už nepoužije; uživatel obnoví stránku s novou verzí.
    const recipe = root.querySelector('[data-sp-recipe]');
    if (recipe) {
      const current = JSON.parse(root.querySelector('[data-sp-recipes]').textContent);
      const fillRecipe = () => {
        const product = recipe.elements.product.value, date = recipe.elements.effective.value;
        recipe.elements.cheese.value = '';
        current.recipes.filter(r => String(r.id_vyrobek) === product && r.platnost_od <= date && (!r.platnost_do || r.platnost_do >= date)).forEach(r => {
          const resource = current.resources[r.id_surovina];
          if (resource.jednotka === 'ks' && Number(r.mnozstvi) > 0) recipe.elements.dough.value = String(r.id_surovina);
          if (resource.jednotka === 'g') recipe.elements.cheese.value = String(Number(r.mnozstvi));
        });
      };
      recipe.elements.product.addEventListener('change', fillRecipe);
      recipe.elements.effective.addEventListener('change', fillRecipe); fillRecipe();
    }
    recipe?.addEventListener('submit', async e => {
      e.preventDefault();
      const status = recipe.querySelector('[data-sp-recipe-status]'), button = recipe.querySelector('button[type="submit"]');
      button.disabled = true; status.textContent = 'Ukládám…';
      try {
        const response = await fetch(recipe.action, {method: 'POST', credentials: 'same-origin', body: new FormData(recipe), headers: {Accept: 'application/json'}});
        const data = await response.json();
        status.textContent = data.message || 'Uložení se nepodařilo.';
        if (data.ok) {
          const reload = document.createElement('a'); reload.href = window.location.href; reload.textContent = ' Obnovit přehled'; status.append(reload);
        } else button.disabled = false;
      } catch (_) { status.textContent = 'Spojení selhalo. Před opakováním obnov přehled a ověř, zda změna proběhla.'; }
    });
  };
  const init = () => {
    // Po výměně obsahu IS uvolníme graf předchozího přehledu.
    if (observedGraph && !observedGraph.isConnected) {
      chartObserver.disconnect();
      observedGraph = undefined;
      chartObserver = undefined;
    }
    document.querySelectorAll('[data-pr-sp]').forEach(initPage);
  };
  window.prSpInitialize = init;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
  document.addEventListener('cb:main-swapped', init);
  document.addEventListener('cb:filters-swapped', init);
})();
