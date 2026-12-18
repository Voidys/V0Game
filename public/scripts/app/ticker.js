/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Live resource counters of the top bar (formerly topnav.js). The layout lists the resources in the data
 * island #resource-tickers ({tickers: [{available, limit, production, valueElem}]}), initResourceTickers()
 * registers one shared one-second task for all entries; elements are matched by data-ticker="current_<name>"
 * (or the legacy #id).
 */
import { qsa, now, pretty_number, shortly_number, pageData, getRestTimeFormat, onSecond } from './core.js';

const tooltipCache = new WeakMap();

/** Full number below 1e9, from 1e9 on billions with three decimals and the language's billion suffix (numberSuffixes[3]); same rule as the Twig millions_number(). */
function millionsNumber(amount) {
  if (Math.abs(amount) < 1e9) return pretty_number(amount);
  const suffix = Array.isArray(window.numberSuffixes) && window.numberSuffixes[3] ? window.numberSuffixes[3] : 'B';
  return `${pretty_number(Math.floor(amount / 1e6) / 1000, 3)}&nbsp;${suffix}`;
}

/** Converts the entity-based HTML strings of the number formatters to plain text for textContent writes. */
const asText = (markup) => markup.replace(/&nbsp;/g, '\u00a0');

/**
 * Refreshes the tooltip content of a resource (`[data-ticker-tip]`): the live amount (`.res_current`, skipped when
 * `amount` is null), and the "full in" row (`.res_full`): time until the storage limit at the current production, or
 * the full text (the element's data-full-text) once it is reached. The tooltip markup is parsed once and cached; the
 * cached nodes are updated and the attribute is only rewritten when the rendered markup changed.
 */
function updateTooltip(element, amount, full, limit, production) {
  let cache = tooltipCache.get(element);
  if (!cache) {
    const holder = document.createElement('div');
    holder.innerHTML = element.getAttribute('data-tooltip-content') ?? '';
    cache = {
      holder,
      current: holder.querySelector('.res_current'),
      row: holder.querySelector('.res_full'),
      value: holder.querySelector('.res_full_val'),
      lastHtml: null,
    };
    tooltipCache.set(element, cache);
  }
  if (cache.current) {
    if (amount !== null) cache.current.textContent = pretty_number(amount);
    cache.current.classList.toggle('colorNegative', Boolean(full));
  }
  if (cache.row && limit > 0 && production > 0) {
    if (full) {
      if (cache.row.textContent !== (element.dataset.fullText ?? '')) {
        cache.row.textContent = element.dataset.fullText ?? '';
        cache.value = null;
      }
    } else if (amount !== null && cache.value) {
      cache.value.textContent = getRestTimeFormat((limit - amount) / (production / 3600), true);
    }
  }
  const html = cache.holder.innerHTML;
  if (html !== cache.lastHtml) {
    cache.lastHtml = html;
    element.setAttribute('data-tooltip-content', html);
  }
}

/** Updates one resource's displayed amount, fill bar and tooltip text from absolute time. */
function renderTicker(config, state) {
  const seconds = (now().getTime() - (window.startTime ?? now().getTime())) / 1000;
  const amount = Math.max(0, Math.floor(parseFloat(config.available) + parseFloat(config.production) / 3600 * seconds));
  const limit = config.limit[1];

  // fill bar under the value (top bar): share of the storage capacity
  if (state.bar && limit > 0) {
    const fill = Math.min(100, amount / limit * 100);
    const fillKey = `${fill.toFixed(1)}%`;
    if (state.lastFill !== fillKey) {
      state.lastFill = fillKey;
      state.bar.style.setProperty('--fill', fillKey);
      state.bar.classList.toggle('is-warn', fill >= 90 && fill < 100);
      state.bar.classList.toggle('is-full', fill >= 100);
    }
  }

  for (const element of state.elements) {
    if (element.classList.contains('res_current_max')) continue;
    if (amount < limit) {
      if (amount >= limit * 0.9) element.classList.add('res_current_warn');
      const text = asText(window.viewShortlyNumber || element.classList.contains('resource__value--short')
        ? shortly_number(amount, true)
        : millionsNumber(amount));
      if (state.lastText.get(element) !== text) {
        state.lastText.set(element, text);
        element.textContent = text;
      }
    } else {
      element.classList.add('colorNegative', 'res_current_max');
    }
  }

  const full = limit > 0 && amount >= limit;
  for (const tip of state.tips) {
    updateTooltip(tip, full ? null : amount, full, limit, parseFloat(config.production));
  }
}

/** Builds the cached element references of one ticker configuration. */
function tickerState(config) {
  let elements = qsa(`[data-ticker="${config.valueElem}"]`);
  if (!elements.length) {
    elements = qsa(`#${CSS.escape(config.valueElem)}`);
  }
  return {
    config,
    elements,
    bar: document.querySelector(`[data-ticker-bar="${config.valueElem}"]`),
    tips: qsa(`[data-ticker-tip="${config.valueElem}"]`),
    lastText: new Map(),
    lastFill: null,
  };
}

/** starts the tickers listed in the #resource-tickers island (none in vacation mode); the returned cleanup stops them */
export function initResourceTickers() {
  const configs = pageData('resource-tickers').tickers ?? [];
  if (!configs.length) return () => {};
  const states = configs.map(tickerState);
  const tick = () => states.forEach((state) => renderTicker(state.config, state));
  tick();
  return onSecond(tick);
}

/** current amount of a resource as rendered (data-real of #current_<name>) */
export function getRessource(name) {
  return parseInt(document.getElementById(`current_${name}`)?.dataset.real ?? '0', 10);
}
