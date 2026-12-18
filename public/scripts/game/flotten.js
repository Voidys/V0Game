/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qsa, on, getJSON, post, serialize, pretty_number, setVisibleInterval, clearVisibleInterval, NotifyBox, now, show, hide, pageData } from '../app/core.js';
import { Dialog } from '../app/dialog.js';
import { registerActions } from '../app/actions.js';
import { env } from '../app/env.js';
import { getRessource } from '../app/ticker.js';
import { onPage, visit, reload } from '../app/page.js';
import { calculateDistance, calculateDuration, calculateConsumption, calculateStorage, formatFlightTime, formatClock } from './fleet/math.js';
import { setSignal, refreshFormData, updateFleetTime, showMissionInSummary, updateArrival, validateTarget, updateSendGate } from './fleet/summary.js';
import { createTradeController } from './fleet/trade.js';

/**
 * Fleet dispatch, steps 1 and 2 (target and speed, then mission and cargo) and the ship selection of the
 * fleet table. The server's numbers arrive in the data island #fleet-data (templates page.fleetStep1/
 * fleetStep2): {step, data (fleet), honorboost, config, token, questionList, tradeMarket, targetMission}.
 * The controls are data-action / data-on-* markup (see app/actions.js). Changing ship amounts is announced
 * with the document event "fleet:amounts" (the fleet table shows the sums).
 */
// set by the page init below (module state is per tab, the pages come and go with Turbo)
let fleetPage = {};
let data, honorboost, config, token, questionList = {}, tradeMarket, urls = {}, texts = {};

/** First form control with this name (the page has several fields of a name only in trade mode, where the first one counts). */
const field = (name) => document.getElementsByName(name)[0];

let dataFlyDistance = 0;
let dataFlyTime = 0;
let dataFlyConsumption = 0;
let dataFlyCargoSpace = 0;

/** Recomputes distance, duration, fuel and free cargo space after the target or speed changed and refreshes the form display. Resets the ACS group unless `resetAcs` is false. Targets beyond the last planet slot (expedition position) force the planet type to 1. */
const updateVars = (resetAcs = true) => {
  if (resetAcs) {
    field('group').value = 0;
  }
  const target = { galaxy: field('galaxy').value, system: field('system').value, planet: field('planet').value };
  dataFlyDistance = calculateDistance(data.planet, target, config);
  dataFlyTime = calculateDuration(dataFlyDistance, field('speed').value, data);
  dataFlyConsumption = calculateConsumption(data.ships, dataFlyDistance, dataFlyTime, data.gamespeed, honorboost);
  dataFlyCargoSpace = calculateStorage(data.fleetroom, dataFlyConsumption);
  validateTarget({ config, texts, field });
  if (config.max_planet < field('planet').value) {
    field('type').value = 1;
    field('type').disabled = true;
  } else {
    field('type').disabled = false;
  }
  const liveDeut = parseInt(document.getElementById('current_deuterium')?.getAttribute('data-real'), 10);
  const planetDeut = Number.isNaN(liveDeut) ? Number(data.planet?.deuterium) : liveDeut;
  refreshFormData({
    step: fleetPage.step,
    field,
    flyTime: dataFlyTime,
    flyDistance: dataFlyDistance,
    maxspeed: data.maxspeed,
    flyConsumption: dataFlyConsumption,
    flyCargoSpace: dataFlyCargoSpace,
    planetDeut,
  });
  showTargetTimes();
};

/** Step 1: shows the one-way flight time at the selected speed behind every own-planet, shortcut and special-place target link. */
const showTargetTimes = () => {
  if (fleetPage.step !== 1) {
    return;
  }
  const speed = field('speed').value;
  for (const link of qsa('a[data-action="set-target"]')) {
    let label = link.nextElementSibling;
    if (!label?.classList.contains('fleet-eta')) {
      label = document.createElement('span');
      label.className = 'fleet-eta';
      label.title = document.getElementById('duration')?.closest('tr')?.firstElementChild?.textContent ?? '';
      link.after(label);
    }
    const distance = calculateDistance(data.planet, { galaxy: link.dataset.galaxy, system: link.dataset.system, planet: link.dataset.planet }, config);
    label.textContent = formatFlightTime(calculateDuration(distance, speed, data));
  }
};

/** Writes target coordinates and planet type (1 planet, 2 debris field, 3 moon) into the form. */
const setTarget = (galaxy, solarsystem, planet, type) => {
  field('galaxy').value = galaxy;
  field('system').value = solarsystem;
  field('planet').value = planet;
  field('type').value = type;
};

/** Takes the target of an ACS group (fleet union) and remembers its id in the form. */
const setACSTarget = (galaxy, solarsystem, planet, type, tacs) => {
  setTarget(galaxy, solarsystem, planet, type);
  updateVars();
  field('group').value = tacs;
};

/** Shows arrival and return time of the planned flight (now + duration, return = twice the duration without a stay). */
const fleetTime = () => updateFleetTime(dataFlyTime);

/** Refreshes the step 2 send gate with the current page state. */
const refreshSendGate = () => updateSendGate({ step: fleetPage.step, protection: fleetPage.protection, texts, field });

/** Integer of a cargo field (NaN when empty). */
const cargoAmount = (name) => parseInt(field(name).value);

/** "Max" for one resource in step 2: fills the field with as much as the free cargo space and the planet's stock allow (deuterium minus the fuel). */
const maxResource = (id) => {
  const chosen = parseInt(field(id).value) || 0;
  let stock = getRessource(id) || 0;

  const storCap = data.fleetroom - data.consumption;

  if (id === 'deuterium') {
    stock -= data.consumption;
  }
  const loaded = ['metal', 'crystal', 'deuterium'].reduce((sum, name) => sum + (cargoAmount(name) || 0), 0);
  const freeCapacity = Math.max(storCap - loaded, 0);
  field(id).value = Math.min(freeCapacity + chosen, stock);
  calculateTransportCapacity();
};

const maxResources = () => {
  maxResource('metal');
  maxResource('crystal');
  maxResource('deuterium');
};

/** Sets all three step-2 cargo fields to 0 and refreshes the remaining capacity. */
const clearStep2Resources = () => {
  for (const name of ['metal', 'crystal', 'deuterium']) {
    if (field(name)) {
      field(name).value = 0;
    }
  }
  calculateTransportCapacity();
};

/** Applies the resources preselected by the previous page (`#selectedres` data: metal, crystal, deuterium, reserve), capped by the planet's stock. */
const selectedResources = () => {
  const amt = document.getElementById('selectedres').getAttribute('data').split(',');
  const wanted = (index) => parseInt(amt[index]);
  const stock = (name) => parseInt(document.getElementById(`current_${name}`).getAttribute('data-real'));

  field('metal').value = Number.isNaN(wanted(0)) ? 0 : Math.min(wanted(0), stock('metal'));
  field('crystal').value = Number.isNaN(wanted(1)) ? 0 : Math.min(wanted(1), stock('crystal'));
  field('deuterium').value = Number.isNaN(wanted(2)) ? 0 : Math.min(wanted(2), stock('deuterium'), stock('deuterium') - wanted(3));
  calculateTransportCapacity();
  trade.applySelectedResourcesToTrade();
};

/** Shows the cargo space left after fuel and the typed resources (red when overloaded), updates the trade ratio and returns the value. */
const calculateTransportCapacity = () => {
  refreshSendGate();
  const loaded = ['metal', 'crystal', 'deuterium'].reduce((sum, name) => sum + Math.abs(field(name).value), 0);
  const transportCapacity = data.fleetroom - data.consumption - loaded;
  setSignal(document.getElementById('remainingresources'), pretty_number(transportCapacity), transportCapacity < 0 ? 'colorNegative' : 'colorPositive');
  trade.updateTradeRatio();
  return transportCapacity;
};

const trade = createTradeController({
  field,
  getTradeMarket: () => tradeMarket,
  calculateTransportCapacity,
  maxResource,
});

// ---------------------------------------------------------------------------------------- ships

/** tells the page that the ship amounts changed (fleetTable.js recomputes its sums) */
const amountsChanged = () => document.dispatchEvent(new Event('fleet:amounts'));

const maxShip = (id) => {
  const input = field(id);
  const cell = document.getElementById(`${id}_value`);
  if (input && cell) {
    const raw = cell.getAttribute('data-count');
    input.value = (raw !== null && raw !== '') ? raw : cell.textContent.replace(/\D/g, '');
  }
  amountsChanged();
};

/** Fills every ship field with the maximum available. */
const maxShips = () => {
  qsa('input[name^="ship"]').forEach((input) => maxShip(input.name));
  amountsChanged();
};

const noShip = (id) => {
  if (field(id)) {
    field(id).value = 0;
  }
  amountsChanged();
};

/** Sets every ship field to 0. */
export const noShips = () => {
  qsa('input[name^="ship"]').forEach((input) => noShip(input.name));
  amountsChanged();
};

const setNumber = (name, number) => {
  const input = field(`ship${name}`);
  if (input) {
    input.value = number;
  }
};

/**
 * Cargo preset links ("send resources to ..."): chooses small and/or large cargos so that `total` units are carried
 * (the preferred type first, capped by what the planet has, the rest covered by the other type), fills the resource
 * storage fields and, if given, the target coordinates.
 * @param {number} type 202 (small cargo) or 203 (large cargo): the preferred ship
 * @param {number} total resources to carry; neededNNN = ships of that type needed alone; shipNNNCapacity = cargo per ship
 */
const setCargoPreset = (type, galaxy, system, planet, planetType, metal, crystal, deuterium, total, ship202, ship203, needed202, needed203, ship202Capacity, ship203Capacity) => {
  let ship202Needed = 0;
  let ship203Needed = 0;

  switch (type) {
    case 202: // Small Cargo
      ship202Needed = needed202 > ship202 ? ship202 : needed202;

      if (needed202 > ship202) {
        needed203 = Math.ceil((total - (ship202 * ship202Capacity)) / ship203Capacity);
        ship203Needed = needed203 > ship203 ? ship203 : needed203;
      }
      break;

    case 203: // Large Cargo
      ship203Needed = needed203 > ship203 ? ship203 : needed203;

      if (needed203 > ship203) {
        needed202 = Math.ceil((total - (ship203 * ship203Capacity)) / ship202Capacity);
        ship202Needed = needed202 > ship202 ? ship202 : needed202;
      }
      break;
  }

  setNumber(202, ship202Needed);
  setNumber(203, ship203Needed);

  field('met_storage').value = metal;
  field('krist_storage').value = crystal;
  field('deut_storage').value = deuterium;

  if (galaxy !== null && system !== null && planet !== null && planetType !== null) {
    setTarget(galaxy, system, planet, planetType);
  }
};

// ---------------------------------------------------------------------------------------- templates and fleet save (step 1)

/** Replaces the children of `list` with entries built by `build` (text only, never markup). */
const fillList = (list, items, build) => list.replaceChildren(...items.map(build));

/** `%s` placeholders of a translated text filled in order. */
const fill = (text, ...values) => values.reduce((out, value) => out.replace('%s', value), String(text ?? ''));

/** Draws the stored templates: name (applies it: step 1 reloads with `ships=` and the current target) and a delete button. */
const renderTemplates = (templates) => {
  const list = document.getElementById('tpl-list');
  if (templates.length === 0) {
    const none = document.createElement('li');
    none.textContent = texts.tplNone;
    list.replaceChildren(none);
    return;
  }
  fillList(list, templates, (template) => {
    const item = document.createElement('li');
    const apply = document.createElement('a');
    apply.href = '#';
    apply.textContent = template.name;
    apply.title = texts.tplApply;
    apply.dataset.action = 'tpl-apply';
    apply.dataset.ships = template.ships;
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'link';
    remove.textContent = texts.tplDelete;
    remove.dataset.action = 'tpl-delete';
    remove.dataset.id = template.id;
    item.append(apply, ' ', remove);
    return item;
  });
};

/** Applies a template: reload step 1 with its ships (the server caps them at what the planet holds), keeping target and mission. */
const applyTemplate = (link) => {
  removeBeforeUnload();
  const query = new URLSearchParams({
    ships: link.dataset.ships, galaxy: field('galaxy').value, system: field('system').value, planet: field('planet').value,
    type: field('type').value, target_mission: document.querySelector('#form input[name="target_mission"]')?.value ?? -1,
  });
  visit(`${new URL(urls.step1, document.location.href).pathname}?${query}`);
};

const showTemplateError = (message) => {
  const error = document.getElementById('tpl-error');
  error.hidden = !message;
  error.textContent = message ?? '';
};

/** Saves the current selection under the typed name (the CSRF token is added by app/csrf.js). Returns false (no native submit). */
const saveTemplate = () => {
  const name = document.getElementById('tpl-name');
  post(urls.tplSave, { token, name: name.value }, 'json').then((answer) => {
    showTemplateError(answer.ok ? '' : answer.error);
    if (answer.ok) {
      name.value = '';
      renderTemplates(answer.templates);
    }
  });
  return false;
};

const deleteTemplate = (button) => {
  post(urls.tplDelete, { id: button.dataset.id }, 'json').then((answer) => renderTemplates(answer.templates));
};

/** Asks the server for the slowest safe parking places and lists them; a click fills target, mission and speed 10 %. */
const findFleetSave = () => {
  const list = document.getElementById('save-choices');
  getJSON(`${urls.fleetSave}?token=${encodeURIComponent(token)}`).then(({ choices }) => {
    if (choices.length === 0) {
      const none = document.createElement('li');
      none.textContent = texts.saveNone;
      list.replaceChildren(none);
      return;
    }
    fillList(list, choices, (choice) => {
      const item = document.createElement('li');
      const link = document.createElement('a');
      link.href = '#';
      link.dataset.action = 'fleet-save-use';
      Object.assign(link.dataset, { galaxy: choice.galaxy, system: choice.system, planet: choice.planet, type: choice.type, mission: choice.mission, speed: choice.speed });
      link.textContent = fill(texts.saveChoice, choice.name, `[${choice.galaxy}:${choice.system}:${choice.planet}]`, formatClock(choice.duration), pretty_number(choice.fuel));
      item.append(link);
      return item;
    });
  });
};

/** Takes a fleet save suggestion over: target, speed and the deploy mission (the mission list of step 2 then preselects it). */
const useFleetSave = (link) => {
  setTarget(link.dataset.galaxy, link.dataset.system, link.dataset.planet, link.dataset.type);
  field('speed').value = link.dataset.speed;
  document.querySelector('#form input[name="target_mission"]').value = link.dataset.mission;
  updateVars();
};

// ---------------------------------------------------------------------------------------- arrival time picker (step 2)

/** Speed step (1 = 10 % ... 10 = 100 %) picked for the wanted arrival, null without a usable input. */
let arriveStep = null;

/**
 * "Arrive at": from the per-speed durations of the server (`speedPlan`, same formula as the dispatch) picks the highest affordable speed step
 * that arrives no earlier than the wanted time and shows its arrival and the difference. When no step is late enough the slowest one is
 * shown, when even the fastest is too late the fastest.
 */
const updateArriveAt = () => {
  const input = document.getElementById('arrive-at');
  const apply = document.getElementById('arrive-apply');
  const row = document.getElementById('arrive-result-row');
  const wantedMs = input.value ? new Date(input.value).getTime() : NaN;
  arriveStep = null;
  apply.hidden = true;
  row.hidden = Number.isNaN(wantedMs);
  if (Number.isNaN(wantedMs)) {
    return;
  }
  const wait = (wantedMs - now().getTime()) / 1000;
  const steps = Object.keys(fleetPage.speedPlan).map(Number).filter((step) => fleetPage.speedPlan[step].affordable).sort((a, b) => b - a);
  const late = steps.filter((step) => fleetPage.speedPlan[step].duration >= wait);
  const notes = [];
  if (steps.length === 0) {
    document.getElementById('arrive-result').textContent = '-';
    return;
  }
  arriveStep = late.length > 0 ? late[0] : steps[steps.length - 1];
  if (late.length === 0) {
    notes.push(texts.arriveTooEarly);
  } else if (late[0] === steps[0] && fleetPage.speedPlan[late[0]].duration > wait + 1) {
    notes.push(texts.arriveTooLate);
  }
  const plan = fleetPage.speedPlan[arriveStep];
  const arrival = new Date(now().getTime() + plan.duration * 1000);
  const diff = Math.round(plan.duration - wait);
  const diffText = diff === 0 ? texts.arriveExact : fill(diff > 0 ? texts.arriveLater : texts.arriveEarlier, formatClock(Math.abs(diff)));
  document.getElementById('arrive-result').textContent = [fill(texts.arriveSpeed, arriveStep * 10, arrival.toLocaleString(), diffText), ...notes].join(' ');
  if (arriveStep !== Number(fleetPage.speedStep)) {
    apply.hidden = false;
  }
};

const cargoStorageKey = (tok) => `fleet_step2_cargo:${tok}`;

/** Saves the typed step-2 cargo (and trade) inputs in sessionStorage so a speed reload preserves them. */
const saveStep2Cargo = () => {
  try {
    sessionStorage.setItem(cargoStorageKey(token), JSON.stringify({
      metal: field('metal')?.value ?? '',
      crystal: field('crystal')?.value ?? '',
      deuterium: field('deuterium')?.value ?? '',
      tradeOfferAmount: document.getElementById('tradeOfferAmount')?.value ?? '',
      resOffer: field('resOffer')?.value ?? '',
      exchange: field('exchange')?.value ?? '',
      resEx: field('resEx')?.value ?? '',
    }));
  } catch (error) {
    // storage disabled or full
  }
};

/** Restores step-2 cargo inputs saved before a speed change; returns true when values were restored. */
const restoreStep2Cargo = () => {
  try {
    const raw = sessionStorage.getItem(cargoStorageKey(token));
    if (!raw) {
      return false;
    }
    sessionStorage.removeItem(cargoStorageKey(token));
    const saved = JSON.parse(raw);
    for (const name of ['metal', 'crystal', 'deuterium', 'resOffer', 'exchange', 'resEx']) {
      if (field(name) && saved[name] !== undefined && saved[name] !== '') {
        field(name).value = saved[name];
      }
    }
    const offer = document.getElementById('tradeOfferAmount');
    if (offer && saved.tradeOfferAmount !== undefined && saved.tradeOfferAmount !== '') {
      offer.value = saved.tradeOfferAmount;
    }
    return true;
  } catch (error) {
    return false;
  }
};

/** Highlights the chosen speed step in the compact speed plan (also before the server-rendered reload lands). */
const markSpeedStep = (speedStep) => {
  const step = String(speedStep);
  qsa('.speed-step').forEach((button) => {
    const on = button.dataset.speedStep === step;
    button.classList.toggle('is-selected', on);
    button.setAttribute('aria-pressed', String(on));
  });
};

/** Reloads step 2 with the chosen speed step (preserving typed cargo inputs; the server updates the session fleetSpeed). */
const applyStep2Speed = (speedStep) => {
  const step = Number(speedStep);
  if (!step || step === Number(fleetPage.speedStep)) {
    return;
  }
  markSpeedStep(step);
  saveStep2Cargo();
  removeBeforeUnload();
  const url = new URL(urls.step2, document.location.href);
  const query = new URLSearchParams({
    token,
    galaxy: fleetPage.target[0],
    system: fleetPage.target[1],
    planet: fleetPage.target[2],
    type: fleetPage.target[3],
    target_mission: document.querySelector('input[name="mission"]:checked')?.value ?? fleetPage.targetMission,
    speed: step,
    group: fleetPage.group ?? 0,
  });
  visit(`${url.pathname}?${query}`);
};

/** Reloads step 2 with the picked arrival speed (same token, target, mission and preserved cargo). */
const applyArriveSpeed = () => {
  if (arriveStep !== null) {
    applyStep2Speed(arriveStep);
  }
};

// ---------------------------------------------------------------------------------------- steps

/** Fleet steps reserve the fleet on the server; leaving the page without sending releases it again through a beacon (`fleetStepAjax`): on unload, or in the page cleanup when a Turbo visit leaves the page. These functions manage that listener. */
const handleBeforeUnload = () => {
  navigator.sendBeacon(`${urls.release}?ajax=1&token=${token}`);
};
let releaseArmed = false;
const addBeforeUnload = () => {
  releaseArmed = true;
  window.addEventListener('beforeunload', handleBeforeUnload);
};
const removeBeforeUnload = () => {
  releaseArmed = false;
  window.removeEventListener('beforeunload', handleBeforeUnload);
};

/** native submit of #form; step 1 re-enables disabled fields first so they are posted */
const submitForm = (enableDisabled = false) => {
  const form = document.getElementById('form');
  if (enableDisabled) {
    form.querySelectorAll(':disabled').forEach((control) => { control.disabled = false; });
  }
  form.submit();
};

/** Step 1 submit: validates the target on the server (`checkTarget`); "OK" submits the form, otherwise the message is shown. Returns false (the real submit happens afterwards). */
const checkTarget = () => {
  if (!validateTarget({ config, texts, field })) {
    field('galaxy').closest('form').querySelector('[aria-invalid="true"]')?.focus();
    return false;
  }
  removeBeforeUnload();
  const kolo = (typeof data.ships[208] === 'object') ? 1 : 0;
  const query = new URLSearchParams({
    galaxy: field('galaxy').value,
    system: field('system').value,
    planet: field('planet').value,
    planet_type: field('type').value,
    lang: env.lang,
    kolo,
    mission: document.querySelector('#form input[name="target_mission"]')?.value ?? -1,
  });

  getJSON(`${urls.checkTarget}?${query}`).then((answer) => {
    if (answer === 'OK') {
      submitForm(true);
    } else {
      addBeforeUnload();
      NotifyBox(answer);
    }
  });
  return false;
};

/** swap the submit row for the "please wait" row and back */
const showWait = () => {
  hide(document.getElementById('submit'));
  show(document.getElementById('wait'));
};

const showSubmit = () => {
  hide(document.getElementById('wait'));
  show(document.getElementById('submit'));
};

/** Step 2 submit: validates cargo, mission and trade fields on the server (`checkResources`); "OK" submits, an error object ends the dispatch with a dialog (back to the fleet table), other text is shown as notice. Returns false. */
const checkResources = () => {
  removeBeforeUnload();
  const query = new URLSearchParams({
    metal: field('metal').value,
    crystal: field('crystal').value,
    deuterium: field('deuterium').value,
    mission: document.querySelector('input[name="mission"]:checked').value,
    markettype: field('markettype')?.value ?? 0,
    resEx: field('resEx')?.value ?? 0,
    exchange: field('exchange')?.value ?? 0,
    token: field('token').value,
  });

  getJSON(`${urls.checkResources}?${query}`).then((answer) => {
    if (answer === 'OK') {
      submitForm();
    } else if (typeof answer.error !== 'undefined' && answer.error) {
      addBeforeUnload();
      Dialog.alert(answer.message, () => {
        visit(urls.fleetTable);
      });
    } else {
      addBeforeUnload();
      showSubmit();
      NotifyBox(answer);
    }
  });
  return false;
};

// ---------------------------------------------------------------------------------------- shortcuts

/** Appends an empty shortcut entry cloned from the template row, numbering its field names `shortcut[<n>-new]`. */
const addShortcut = () => {
  const children = Array.from(document.querySelector('.shortcut-new td').cloneNode(true).children);
  const count = document.querySelectorAll('.shortcut-link').length;
  for (const child of children) {
    child.querySelectorAll('input, select').forEach((control) => {
      control.name = control.name.replace('shortcut[]', `shortcut[${count}-new]`);
    });
  }

  const newShortcut = document.createElement('div');
  newShortcut.className = 'shortcut-colum shortcut-isset';
  newShortcut.append(...children);
  document.querySelector('.shortcut-container').append(newShortcut);
  document.querySelectorAll('.shortcut-none').forEach((el) => el.remove());
  document.querySelector('.shortcut-row').hidden = false;
};

/** Switches the shortcut list into edit mode (adds an empty entry when there is none yet). */
const editShortcuts = () => {
  qsa('.shortcut-link').forEach(hide);
  // the stylesheet hides .shortcut-edit, so the display value has to be set explicitly
  qsa('.shortcut-edit:not(.shortcut-new)').forEach((el) => show(el, el.tagName === 'TR' ? 'table-row' : 'block'));
  if (document.querySelectorAll('.shortcut-isset').length === 0) {
    addShortcut();
  }
};

/** Saves the shortcut fields (ajax POST `saveShortcuts`) and reloads the page. */
const saveShortcuts = () => {
  post(`${urls.saveShortcuts}?ajax=1`, serialize(qsa('.shortcut-row input, .shortcut-row select'))).then(() => {
    qsa('.shortcut-link').forEach((el) => show(el));
    qsa('.shortcut-edit').forEach(hide);

    reload();
  });
};

on(document, 'click', '.shortcut-delete', (event, button) => {
  button.closest('.shortcut-colum')?.remove();
});

/** Shows the stay-time selector only for missions with a hold time (5, 15, 16, 17 and -1). */
const checkHold = (mission) => {
  const display = [5, 15, 16, 17, -1].includes(mission) ? 'initial' : 'none';
  for (const id of ['stay_head', 'stay']) {
    const el = document.getElementById(id);
    if (el) {
      el.style.display = display;
    }
  }
};

/**
 * Send button of step 2: shows the wait row; for missions with a warning text (`questionList`) the click is cancelled
 * (returns false), the question asked in the modal and, when accepted, the form submitted (requestSubmit, with the
 * button as submitter); declined restores the button row.
 */
const sendFleet = (button) => {
  const mission = document.querySelector('input[name="mission"]:checked').value;
  const message = questionList[parseInt(mission)] || null;
  showWait();
  if (message) {
    Dialog.confirm(message).then((ok) => {
      if (ok) {
        rememberFleet(mission);
        button.form.requestSubmit(button);
      } else showSubmit();
    });
    return false;
  }
  rememberFleet(mission);
  return true;
};

/** Remembers the fleet being sent (ships, target, mission name) in localStorage for the "last mission" chip of the fleet page. */
const rememberFleet = (mission) => {
  try {
    const label = document.querySelector(`label[for="radio_${mission}"]`)?.textContent.trim() ?? '';
    localStorage.setItem('last_fleet', JSON.stringify({ ships: fleetPage.fleet, target: fleetPage.target, mission: Number(mission), label }));
  } catch (error) {
    // storage disabled or full: the chip is a convenience only
  }
};

const coords = (link) => [link.dataset.galaxy, link.dataset.system, link.dataset.planet, link.dataset.type];

registerActions({
  'set-target': (link) => { setTarget(...coords(link)); updateVars(); },
  'set-acs-target': (link) => setACSTarget(...coords(link), link.dataset.acs),
  'update-vars': () => updateVars(),
  'update-vars-speed': () => updateVars(false),
  'check-target': () => checkTarget(),
  'edit-shortcuts': () => editShortcuts(),
  'save-shortcuts': () => saveShortcuts(),
  'add-shortcut': () => addShortcut(),
  'check-resources': () => checkResources(),
  'tpl-save': () => saveTemplate(),
  'tpl-apply': (link) => applyTemplate(link),
  'tpl-delete': (button) => deleteTemplate(button),
  'fleet-save': () => findFleetSave(),
  'fleet-save-use': (link) => useFleetSave(link),
  'arrive-at': () => updateArriveAt(),
  'arrive-apply': () => applyArriveSpeed(),
  'step2-speed': (select) => applyStep2Speed(select.value),
  'step2-speed-pick': (button) => applyStep2Speed(button.dataset.speedStep),
  'check-hold': (radio) => { checkHold(Number(radio.dataset.mission)); showMissionInSummary(radio); refreshSendGate(); },
  'calc-capacity': () => { calculateTransportCapacity(); },
  'max-trade-offer': () => trade.maxTradeOffer(),
  'max-resource': (link) => maxResource(link.dataset.resource),
  'max-resources': () => maxResources(),
  'clear-step2-resources': () => clearStep2Resources(),
  'selected-resources': () => selectedResources(),
  'send-fleet': (button) => sendFleet(button),
  'max-ship': (link) => maxShip(link.dataset.ship),
  'no-ship': (link) => noShip(link.dataset.ship),
  'max-ships': () => maxShips(),
  'no-ships': () => noShips(),
  'cargo-preset': (span) => {
    const d = span.dataset;
    const n = (key) => Number(d[key]);
    setCargoPreset(n('type'), n('galaxy'), n('system'), n('planet'), n('planetType'), n('metal'), n('crystal'), n('deuterium'), n('total'),
      n('ship202'), n('ship203'), n('needed202'), n('needed203'), n('capacity202'), n('capacity203'));
  },
});

onPage(import.meta.url, () => {
  // the server's numbers of this page (read again for every visit)
  fleetPage = pageData('fleet-data');
  ({ data, honorboost, config, token, questionList = {}, tradeMarket, urls = {}, texts = {} } = fleetPage);
  dataFlyDistance = 0;
  dataFlyTime = 0;
  dataFlyConsumption = 0;
  dataFlyCargoSpace = 0;
  arriveStep = null;
  const intervals = [];

  refreshSendGate();
  for (const name of ['metal', 'crystal', 'deuterium']) {
    field(name)?.addEventListener('input', refreshSendGate);
  }
  if (document.getElementById('arr_time')) {
    updateArrival();
    intervals.push(setVisibleInterval(updateArrival, 1000));
  }

  if (fleetPage.step === 1) {
    renderTemplates(fleetPage.templates ?? []);
    addBeforeUnload();
    updateVars(false);
    fleetTime();
    intervals.push(setVisibleInterval(fleetTime, 1000));
  } else if (fleetPage.step === 2) {
    addBeforeUnload();
    const restoredCargo = restoreStep2Cargo();
    calculateTransportCapacity();
    checkHold(Number(fleetPage.targetMission));
    trade.initTradeMarket();
    const selectedMission = Number(document.querySelector('input[name="mission"]:checked')?.value ?? fleetPage.targetMission);
    const resRow = document.getElementById('selectedResRow');
    if (!restoredCargo && resRow && !resRow.hidden && [3, 4, 5].includes(selectedMission)) {
      selectedResources();
    }
  }

  return () => {
    intervals.forEach(clearVisibleInterval);
    // left through a Turbo visit while the fleet is still reserved: release it as the old page unload did
    if (releaseArmed) handleBeforeUnload();
    removeBeforeUnload();
  };
});
