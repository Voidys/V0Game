/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Autocomplete widget: suggestion list under an input, grouped by category (formerly catcomplete).
 */

/** Fills `element` with `text`, the first (case-insensitive) occurrence of `term` in a <b> element; DOM nodes only, no HTML parsing. */
function highlight(element, text, term) {
  const at = term === '' ? -1 : text.toLowerCase().indexOf(term.toLowerCase());
  if (at < 0) {
    element.textContent = text;
    return;
  }
  const bold = document.createElement('b');
  bold.textContent = text.slice(at, at + term.length);
  element.append(text.slice(0, at), bold, text.slice(at + term.length));
}

/**
 * Suggestion list under an input: source(term) resolves to [{label, value, category?}];
 * onSelect(item) runs when one is chosen. Grouped by category like the former catcomplete widget.
 */
export function autocomplete(input, { source, onSelect, minLength = 2, delay = 250 }) {
  if (!input) return;
  const list = document.createElement('ul');
  list.className = 'autocomplete';
  list.hidden = true;
  input.after(list);
  input.setAttribute('autocomplete', 'off');
  let timer;
  let items = [];
  let active = -1;

  /** Redraws the autocomplete list with category headings and the highlighted active item. */
  const render = () => {
    list.innerHTML = '';
    let category = null;
    items.forEach((item, index) => {
      if (item.category && item.category !== category) {
        category = item.category;
        const heading = document.createElement('li');
        heading.className = 'autocomplete__category';
        heading.textContent = category;
        list.append(heading);
      }
      const li = document.createElement('li');
      li.className = 'autocomplete__item' + (index === active ? ' is-active' : '');
      highlight(li, String(item.label ?? item.value), input.value.trim());
      li.addEventListener('mousedown', (event) => { event.preventDefault(); choose(index); });
      list.append(li);
    });
    list.hidden = items.length === 0;
  };
  const choose = (index) => {
    const item = items[index];
    if (!item) return;
    input.value = item.value ?? item.label;
    items = [];
    render();
    onSelect?.(item);
  };

  input.addEventListener('input', () => {
    window.clearTimeout(timer);
    const term = input.value.trim();
    if (term.length < minLength) { items = []; render(); return; }
    timer = window.setTimeout(async () => {
      try { items = await source(term); } catch { items = []; }
      active = -1;
      render();
    }, delay);
  });
  input.addEventListener('keydown', (event) => {
    if (list.hidden) return;
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      event.preventDefault();
      active = (active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      render();
    } else if (event.key === 'Enter' && active >= 0) {
      event.preventDefault();
      choose(active);
    } else if (event.key === 'Escape') {
      items = [];
      render();
    }
  });
  input.addEventListener('blur', () => window.setTimeout(() => { items = []; render(); }, 150));
}
