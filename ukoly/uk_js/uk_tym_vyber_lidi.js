/* Co-Tým: vyhledávání a výběr řešitelů prstem i klávesnicí nad původním formulářem. */
(() => {
  'use strict';

  /** Původní select zůstává zdrojem hodnot pro POST a funguje i bez skriptu. */
  function init(native) {
    if (native.hidden) return;
    const select = native.querySelector('select');
    if (!select?.form || !select.options.length) return;
    const required = select.required;
    const people = Array.from(select.options).filter(option => option.value);
    if (!people.length) return;
    const picker = document.createElement('details');
    picker.className = 'uk-tym-picker';
    picker.innerHTML = '<summary></summary><label>Hledat řešitele<input type="search" autocomplete="off"></label><div class="uk-tym-picked"></div><div class="uk-tym-people-options"></div><p class="uk-tym-muted" hidden>Nikdo neodpovídá hledání.</p>';
    const summary = picker.querySelector('summary');
    const search = picker.querySelector('input');
    const picked = picker.querySelector('.uk-tym-picked');
    const list = picker.querySelector('.uk-tym-people-options');
    const empty = picker.querySelector('p');
    const normalize = text => text.toLocaleLowerCase('cs').normalize('NFD').replace(/\p{Diacritic}/gu, '');

    /** Vybraní lidé zůstávají vidět i po zadání jiného hledaného jména. */
    function sync() {
      const names = people.filter(option => option.selected).map(option => option.text);
      summary.textContent = names.length ? 'Vybráno: ' + names.length : 'Vybrat řešitele';
      picked.textContent = names.join(', ');
      picked.hidden = !names.length;
      search.setCustomValidity('');
    }

    /** Přepnutí úkolu na projekt omezí výběr na jednoho řešitele. */
    function rebuild() {
      const find = normalize(search.value.trim());
      list.replaceChildren();
      for (const option of people) {
        if (!normalize(option.text).includes(find)) continue;
        const row = document.createElement('label');
        const input = document.createElement('input');
        input.type = 'checkbox';
        input.checked = option.selected;
        row.append(input, document.createTextNode(option.text));
        list.append(row);
        input.addEventListener('change', () => {
          if (!select.multiple) select.selectedIndex = -1;
          option.selected = input.checked;
          if (!select.multiple) {
            for (const other of list.querySelectorAll('input')) {
              if (other !== input) other.checked = false;
            }
          }
          sync();
        });
      }
      empty.hidden = list.childElementCount > 0;
      sync();
    }

    native.after(picker);
    native.hidden = true;
    select.required = false;
    search.addEventListener('input', rebuild);
    search.addEventListener('keydown', event => {
      if (event.key === 'Enter') event.preventDefault();
    });
    select.form.querySelector('[data-uk-tym-type]')?.addEventListener('change', rebuild);
    select.form.addEventListener('submit', event => {
      if (!required || people.some(option => option.selected)) return;
      event.preventDefault();
      picker.open = true;
      search.setCustomValidity('Vyberte alespoň jednoho řešitele.');
      search.reportValidity();
      search.setCustomValidity('');
    });
    rebuild();
  }

  /** Sdílený detail se může v IS vyměnit bez načtení celého dokumentu. */
  function scan() {
    document.querySelectorAll('[data-uk-people-native]').forEach(init);
  }
  document.addEventListener('cb:main-swapped', scan);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
  else scan();
})();
