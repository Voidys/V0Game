/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { zoneOffset, qs, qsa, post, now, pad, pretty_number, shortly_number, getRestTimeFormat, setVisibleInterval, clearVisibleInterval, NotifyBox, pageData } from '../app/core.js';
import { Dialog } from '../app/dialog.js';
import { registerActions } from '../app/actions.js';
import { env } from '../app/env.js';
import { onPage } from '../app/page.js';
import { noShips } from './flotten.js';

/**
 * Fleet table page: running fleets' timers, experience / cargo sums of the chosen ships, the quick cargo
 * selection and the saved fleet templates. Ship data (experience points, capacity per type) comes from
 * the data island #fleet-table-data; controls are data-action markup (app/actions.js).
 */
// refilled by the page init for every visit
let expValues = {};
let shipStorage = {};
let dbTemplates = [];
let tableUrls = {};
let tableTexts = {};

const byId = (id) => document.getElementById(id);
const field = (name) => document.getElementsByName(name)[0];
/** the amount field of a ship type in the selection table */
const shipInput = (id) => byId(`ship${id}_input`);

/** "H:MM:SS" of a date, prefixed with "nT " for a plain day count above zero. */
const clock = (date, dayDiff = 0) => {
  const time = `${pad(date.getHours(), 2)}:${pad(date.getMinutes(), 2)}:${pad(date.getSeconds(), 2)}`;
  return dayDiff > 0 ? `${dayDiff}T ${time}` : time;
};

/** Refreshes the remaining flight times (`.fleets`) and the "abort" times (`.aborttime`: time until the fleet could be recalled, shown in the player's timezone with a day prefix). */
const refreshTimers = () => {
  qsa('.fleets').forEach((el) => {
    const seconds = Number(el.dataset.fleetTime) - (now().getTime() - env.startTime) / 1000;
    el.textContent = seconds <= 0 ? '-' : getRestTimeFormat(seconds);
  });

  for (const fleet of qsa('.aborttime')) {
    const timeOffset = zoneOffset(env.serverTimezone, env.localTimezone);
    const cdate = new Date(now().getTime() + timeOffset);
    const startdate = new Date(new Date(1000 * parseInt(fleet.getAttribute('starttime'))).toLocaleString('en-US', { timeZone: env.localTimezone }));
    cdate.setMilliseconds(cdate.getMilliseconds() + (cdate - startdate));
    const dayDiff = Math.trunc((cdate - now()) / (1000 * 60 * 60 * 24));
    fleet.innerText = clock(cdate, dayDiff);
    // the recall question names the return time of a recall right now (the clock above)
    const recall = fleet.closest('td')?.querySelector('input[data-confirm-tpl]');
    if (recall) {
      recall.dataset.confirm = recall.dataset.confirmTpl.replace('%s', fleet.innerText);
    }
  }
};

/** Shows the experience points ("Exp: n / cap") and the total cargo space of the ships typed into the amount fields. */
const showValues = () => {
  let fpoints = 0;
  let tpoints = 0;
  for (const id in expValues) {
    const input = shipInput(id);
    if (input && input.value !== '') {
      fpoints += expValues[id] * parseInt(input.value);
      tpoints += shipStorage[id] * parseInt(input.value);
    }
  }
  const expoCount = byId('expocount');
  // the event also comes from the dispatch steps, and the timeout of an input may outlive the page
  if (!expoCount) return;
  expoCount.innerHTML = `Exp: ${fpoints} / ${expoCount.getAttribute('expocap')} <svg class="icon" aria-hidden="true"><use href="./styles/resource/icons/lucide.svg#i-info"></use></svg>`;
  const cargo = byId('cargospace');
  cargo.innerText = `${cargo.getAttribute('data')}:${pretty_number(tpoints)}`;
};
document.addEventListener('fleet:amounts', showValues);

/** Number of large and small cargos needed for the typed resources, using each ship's effective capacity from #fleet-table-data (falling back to 25000 / 5000). */
const updateButtons = () => {
  const names = ['met_storage', 'krist_storage', 'deut_storage'];
  const typed = names.map((name) => parseInt(field(name).value.replace(/\D/g, ''), 10));
  // nothing typed: the buttons size the fleet for the whole stock (the placeholders); the form itself then sends 0
  const amounts = typed.every(Number.isNaN) ? names.map((name) => Number(field(name).dataset.stock) || 0) : typed;
  const total = amounts.reduce((sum, amount) => sum + (Number.isNaN(amount) ? 0 : amount), 0);
  const gtCap = Number(shipStorage[203]) || 25000;
  const ktCap = Number(shipStorage[202]) || 5000;
  const gts = Math.ceil(total / gtCap);
  const kts = Math.ceil(total / ktCap);
  byId('kt_amt').innerText = ` ( ${pretty_number(kts)} ) `;
  byId('gt_amt').innerText = ` ( ${pretty_number(gts)} ) `;
};

/** Click on the large or small cargo button: clears all ships and enters the computed number of that cargo type, capped to available stock. */
const setAmount = (button) => {
  noShips();
  const isLarge = button.id === 'gt_select';
  const shipId = isLarge ? 203 : 202;
  const input = shipInput(shipId);
  if (input !== null) {
    const needed = parseInt(byId(isLarge ? 'gt_amt' : 'kt_amt').innerText.replace(/\D/g, ''), 10) || 0;
    const available = Number(byId(`ship${shipId}_value`)?.dataset.count ?? 0);
    input.value = Math.min(needed, available);
  }
  showValues();
};

/** Shows the planet's current stock (short number) as placeholder of the "carry resources" fields (empty = 0), hooks them to updateButtons() and the small/large cargo buttons to setAmount(). */
const initStorage = () => {
  for (const [name, resource] of [['met_storage', 'metal'], ['krist_storage', 'crystal'], ['deut_storage', 'deuterium']]) {
    field(name).addEventListener('input', updateButtons);
    const stock = parseInt(byId(`current_${resource}`).getAttribute('data-real'), 10) || 0;
    field(name).dataset.stock = stock;
    field(name).placeholder = String(shortly_number(stock, true)).replace(/&nbsp;/g, ' ');
  }
  updateButtons();
  for (const id of ['gt_select', 'kt_select']) {
    byId(id).addEventListener('click', (event) => setAmount(event.currentTarget));
  }
};

// ---------------------------------------------------------------------------------------- saved fleet templates

/** The mission of the last dispatch ({ships, target, mission, label}), remembered by the dispatch page (flotten.js); null when there is none. */
const lastFleet = () => {
  try {
    const last = JSON.parse(localStorage.getItem('last_fleet') ?? 'null');
    return last && last.ships && Object.keys(last.ships).length ? last : null;
  } catch (error) {
    return null;
  }
};

const chip = (label, action, data = {}) => {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'chip';
  button.dataset.action = action;
  Object.assign(button.dataset, data);
  button.textContent = label;
  return button;
};

/** Rebuilds the quick fleets: the last mission and the saved DB-backed fleet templates; the hint shows while there are none. */
const showFleetLinks = () => {
  const list = byId('customfleets');
  list.replaceChildren();
  const last = lastFleet();
  if (last) {
    const total = Object.values(last.ships).reduce((sum, amount) => sum + Number(amount), 0);
    const [galaxy, system, planet] = last.target;
    const button = chip(`${last.label} [${galaxy}:${system}:${planet}] · ${pretty_number(total)}`, 'last-fleet');
    button.classList.add('chip--last');
    list.append(button);
  }
  for (const tpl of dbTemplates) {
    const group = document.createElement('span');
    group.className = 'control-group';
    group.append(chip(tpl.name, 'db-template', { ships: tpl.ships }));
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'link';
    del.textContent = '×';
    del.title = tableTexts.tplDelete || 'Delete';
    del.setAttribute('aria-label', `${tableTexts.tplDelete || 'Delete'}: ${tpl.name}`);
    del.dataset.action = 'delete-fleet-template';
    del.dataset.id = tpl.id;
    del.dataset.name = tpl.name;
    group.append(del);
    list.append(group);
  }
  byId('customfleets-hint').hidden = list.childElementCount > 0;
};

/** Applies a DB-backed fleet template (`202:50,210:2`), capping each ship to available stock on the planet. */
const applyDbTemplate = (shipsStr) => {
  noShips();
  for (const part of String(shipsStr ?? '').split(',')) {
    const [id, count] = part.split(':').map((val) => Number(val));
    if (!id || !count || count < 1) {
      continue;
    }
    const input = shipInput(id);
    if (input) {
      const available = Number(byId(`ship${id}_value`)?.dataset.count ?? 0);
      input.value = Math.min(count, available);
    }
  }
  showValues();
};

/** Saves the currently selected ships on the fleet table as a DB-backed fleet template. */
const saveDbTemplate = () => {
  const nameInput = byId('fleet-tpl-name');
  const errorEl = byId('fleet-tpl-error');
  const form = byId('fleet-form');
  if (!nameInput || !form || !tableUrls.tplSave) {
    return;
  }
  const parts = [];
  for (const input of qsa('input[name^="ship"]', form)) {
    const match = input.name.match(/^ship(\d+)$/);
    const amount = Math.floor(Number(input.value));
    if (match && Number(match[1]) !== 212 && amount > 0) {
      parts.push(`${match[1]}:${amount}`);
    }
  }
  const showError = (msg) => {
    if (errorEl) {
      errorEl.hidden = !msg;
      errorEl.textContent = msg ?? '';
    }
  };
  if (parts.length === 0 || nameInput.value.trim() === '') {
    showError(tableTexts.tplInvalid || '');
    return;
  }
  post(tableUrls.tplSave, { name: nameInput.value, ships: parts.join(',') }, 'json').then((answer) => {
    showError(answer.ok ? '' : answer.error);
    if (answer.ok) {
      nameInput.value = '';
      dbTemplates = answer.templates ?? [];
      showFleetLinks();
      NotifyBox(tableTexts.tplSaved || 'OK');
    }
  });
};

/** Deletes a DB-backed fleet template after confirmation. */
const deleteDbTemplate = async (button) => {
  if (!tableUrls.tplDelete) {
    return;
  }
  const promptText = (tableTexts.tplDelConfirm || '%s').replace('%s', button.dataset.name ?? '');
  const confirmed = await Dialog.confirm(promptText, { danger: true });
  if (confirmed === false) {
    return;
  }
  post(tableUrls.tplDelete, { id: button.dataset.id }, 'json').then((answer) => {
    dbTemplates = answer.templates ?? [];
    showFleetLinks();
  });
};

/** Quick chip "last mission": the ships (as far as the planet still has them), the target and the mission of the last dispatch go into the form. */
const applyLastFleet = () => {
  const last = lastFleet();
  if (!last) {
    return;
  }
  noShips();
  for (const [id, amount] of Object.entries(last.ships)) {
    const input = shipInput(id);
    if (input) {
      input.value = Math.min(Number(amount), Number(byId(`ship${id}_value`)?.dataset.count ?? 0));
    }
  }
  const form = byId('fleet-form');
  const [galaxy, system, planet, type] = last.target;
  Object.entries({ galaxy, system, planet, type, target_mission: last.mission }).forEach(([name, value]) => {
    form.elements[name].value = value;
  });
  showValues();
};

/** Continue without a ship: shows the reason above the table and focuses the first amount field (returns false to stop the submit). */
const validateFleet = () => {
  const form = byId('fleet-form');
  const chosen = Array.from(form.querySelectorAll('input[name^="ship"]')).some((input) => Number(input.value) > 0);
  if (chosen) {
    return true;
  }
  let notice = byId('fleet-notice');
  if (!notice) {
    notice = document.createElement('div');
    notice.id = 'fleet-notice';
    notice.className = 'globalWarning';
    notice.setAttribute('role', 'alert');
    notice.append(document.createElement('span'));
    document.querySelector('.content').prepend(notice);
  }
  notice.querySelector('span').textContent = form.dataset.emptyMsg;
  notice.scrollIntoView({ block: 'nearest' });
  form.querySelector('input[name^="ship"]')?.focus();
  return false;
};

const SORT_STORAGE_KEY = 'fleet.ships.sort';

/** Applies a ship-row sort by `key` (`name`, `speed`, `cap` or `count`) and remembers it when `persist` is true. */
const applyShipSort = (key, descending, persist = true) => {
  if (!['name', 'speed', 'cap', 'count'].includes(key)) return;
  const button = qs(`[data-action="sort-ships"][data-key="${key}"]`);
  const body = byId('ship-rows');
  if (!button || !body) return;
  const head = button.closest('td');
  const value = (row) => (key === 'name' ? row.dataset.name : Number(row.dataset[key]));
  const rows = Array.from(body.querySelectorAll('.ship-row')).sort((a, b) => {
    const result = key === 'name' ? value(a).localeCompare(value(b)) : value(a) - value(b);
    return descending ? -result : result;
  });
  body.append(...rows);
  body.querySelectorAll('.fleet-select__head > td').forEach((cell) => cell.setAttribute('aria-sort', 'none'));
  head.setAttribute('aria-sort', descending ? 'descending' : 'ascending');
  if (persist) {
    try {
      localStorage.setItem(SORT_STORAGE_KEY, JSON.stringify({ key, descending }));
    } catch (error) {
      /* storage unavailable: the sort only lasts for this visit */
    }
  }
};

/** Sorts the ship rows by name, speed, cargo capacity or available amount (a second click on the same column reverses). */
const sortShips = (button) => {
  const head = button.closest('td');
  const descending = head.getAttribute('aria-sort') === 'ascending';
  applyShipSort(button.dataset.key, descending);
};

/** Restores the ship-row sort chosen in an earlier visit. */
const restoreShipSort = () => {
  let saved = null;
  try {
    saved = JSON.parse(localStorage.getItem(SORT_STORAGE_KEY) ?? 'null');
  } catch (error) {
    return;
  }
  if (!saved || typeof saved !== 'object' || typeof saved.key !== 'string') return;
  applyShipSort(saved.key, Boolean(saved.descending), false);
};

/** Empties the three "resources to take along" fields. */
const clearResources = () => {
  ['met_storage', 'krist_storage', 'deut_storage'].forEach((name) => { field(name).value = ''; });
  updateButtons();
};

/** Fills ship amounts from the URL hash (`#ship_input[<id>]=<amount>`), e.g. from a link in a report or the simulator. */
const fillShips = () => {
  for (const { groups } of document.location.hash.matchAll(/ship_input\[(?<shiptype>[0-9]+)\]=(?<shipamount>[0-9]+)/g)) {
    const input = qs(`input#ship${groups.shiptype}_input`);
    if (input !== null) {
      input.value = groups.shipamount;
    }
  }
  showValues();
};

onPage(import.meta.url, () => {
  const page = pageData('fleet-table-data');
  expValues = {};
  shipStorage = {};
  dbTemplates = page.templates ?? [];
  tableUrls = page.urls ?? {};
  tableTexts = page.texts ?? {};
  for (const ship of page.ships ?? []) {
    expValues[ship.id] = ship.expo;
    shipStorage[ship.id] = ship.capacity;
  }
  const timer = setVisibleInterval(refreshTimers, 500);

  showValues();
  for (const id in expValues) {
    shipInput(id)?.addEventListener('input', () => setTimeout(showValues, 100));
  }
  initStorage();
  updateButtons();
  showFleetLinks();
  fillShips();
  restoreShipSort();
  return () => clearVisibleInterval(timer);
});

registerActions({
  'db-template': (button) => applyDbTemplate(button.dataset.ships),
  'save-fleet-template': () => saveDbTemplate(),
  'delete-fleet-template': (button) => deleteDbTemplate(button),
  'last-fleet': () => applyLastFleet(),
  'fleet-validate': () => validateFleet(),
  'sort-ships': (button) => sortShips(button),
  'clear-resources': () => clearResources(),
});
