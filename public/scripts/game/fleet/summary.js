/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { zoneOffset, pretty_number, pad, getFormatedDate, now } from '../../app/core.js';
import { env } from '../../app/env.js';
import { formatFlightTime } from './math.js';

/** Missions the dispatch checks against the noob protection rules (attack, ACS, hold, spy, destruction). */
export const PROTECTED_MISSIONS = [1, 2, 5, 6, 9];

const summary = (id) => document.getElementById(`sum-${id}`);

/** Puts `text` into the element as a span with the theme's positive / negative signal colour (colorPositive / colorNegative). */
export const setSignal = (element, text, signal) => {
  const span = document.createElement('span');
  span.className = signal;
  span.textContent = text;
  element.replaceChildren(span);
};

/** Keeps the summary bar (target, fuel, duration) in step with the form of the destination step. */
export const refreshSummary = ({ step, field, consumption, fuelOk = true }) => {
  if (!summary('target') || step !== 1) {
    return;
  }
  const type = field('type');
  summary('target').textContent = `[${field('galaxy').value}:${field('system').value}:${field('planet').value}] ${type.selectedOptions[0]?.textContent ?? ''}`;
  summary('fuel').textContent = pretty_number(consumption);
  summary('fuel').classList.toggle('colorNegative', !fuelOk);
  summary('duration').textContent = document.getElementById('duration').textContent;
};

/** Return time (round trip, without a stay time) in the summary bar. */
export const setSummaryReturn = (text) => {
  if (summary('return')) {
    summary('return').textContent = text;
  }
};

/** Arrival time in the summary bar. */
export const setSummaryArrival = (text) => {
  if (summary('eta')) {
    summary('eta').textContent = text;
  }
};

/** Writes duration (h:mm:ss), distance, max speed, fuel and free cargo into the step 1 form; cargo is red when negative, fuel is red when cargo space is negative or consumption exceeds planet deuterium. */
export const refreshFormData = ({ step, field, flyTime, flyDistance, maxspeed, flyConsumption, flyCargoSpace, planetDeut }) => {
  document.getElementById('duration').textContent = formatFlightTime(flyTime);
  document.getElementById('distance').textContent = pretty_number(flyDistance);
  document.getElementById('maxspeed').textContent = pretty_number(maxspeed);
  const cargoSignal = flyCargoSpace >= 0 ? 'colorPositive' : 'colorNegative';
  const fuelOk = flyCargoSpace >= 0 && (planetDeut === undefined || Number.isNaN(planetDeut) || flyConsumption <= planetDeut);
  setSignal(document.getElementById('consumption'), pretty_number(flyConsumption), fuelOk ? 'colorPositive' : 'colorNegative');
  setSignal(document.getElementById('storage'), pretty_number(flyCargoSpace), cargoSignal);
  refreshSummary({ step, field, consumption: flyConsumption, fuelOk });
};

/** Shows arrival and return time of the planned flight (now + duration, return = twice the duration without a stay). */
export const updateFleetTime = (flyTime) => {
  const endtime = flyTime + flyTime;
  document.getElementById('arrival').innerHTML = getFormatedDate(now().getTime() + 1000 * flyTime, env.tdformat);
  document.getElementById('return').innerHTML = getFormatedDate(now().getTime() + 1000 * endtime, env.tdformat);
  setSummaryArrival(document.getElementById('arrival').textContent);
  setSummaryReturn(document.getElementById('return').textContent);
};

/** Shows the chosen mission in the summary bar. */
export const showMissionInSummary = (radio) => {
  const label = document.querySelector(`label[for="${radio.id}"]`);
  if (summary('mission') && label) {
    summary('mission').textContent = label.textContent.trim();
    document.getElementById('sum-mission-item').hidden = false;
    const returnItem = document.getElementById('sum-return-item');
    if (returnItem) {
      returnItem.hidden = Number(radio.dataset.mission) === 4;
    }
  }
};

/** Live arrival time of the flight in the player's timezone (page element #arr_time, `duration` attribute in seconds), with a day prefix "nT" for more than a day. */
export const updateArrival = () => {
  const arrival = document.getElementById('arr_time');
  const timeOffset = zoneOffset(env.serverTimezone, env.localTimezone);
  const formatAt = (seconds) => {
    const nd = new Date(now().getTime() + timeOffset + seconds * 1000);
    const days = Math.floor((nd - now()) / (1000 * 60 * 60 * 24));
    const prefix = days > 0 ? `${days}T ` : '';
    return `${prefix}${nd.getHours()}:${pad(nd.getMinutes(), 2)}:${pad(nd.getSeconds(), 2)}`;
  };
  const duration = parseInt(arrival.getAttribute('duration'));
  arrival.innerText = formatAt(duration);
  setSummaryArrival(arrival.innerText);
  const back = formatAt(duration * 2);
  document.getElementById('ret_time').innerText = back;
  setSummaryReturn(back);
};

/**
 * Marks coordinates outside the universe (red field, message under the row) before the player submits; true when the target is valid.
 * Positions beyond the last planet slot are the expedition and marketplace slots (and the pirate base when its link is offered).
 */
export const validateTarget = ({ config, texts, field }) => {
  const error = document.getElementById('target-error');
  if (!error) {
    return true;
  }
  const maxPosition = Number(config.max_planets) + (document.querySelector(`[data-action="set-target"][data-planet="${Number(config.max_planets) + 3}"]`) ? 3 : 2);
  const limits = { galaxy: Number(config.max_galaxy), system: Number(config.max_system), planet: maxPosition };
  let valid = true;
  for (const [name, max] of Object.entries(limits)) {
    const value = Number(field(name).value);
    const bad = !Number.isInteger(value) || value < 1 || value > max;
    field(name).setAttribute('aria-invalid', bad ? 'true' : 'false');
    valid = valid && !bad;
  }
  error.hidden = valid;
  error.textContent = valid ? '' : String(texts.coordRange ?? '').replace('%d', limits.galaxy).replace('%d', limits.system).replace('%d', limits.planet);
  return valid;
};

/** Step 2: disables Send with an inline notice when the dispatch would be refused anyway (protected target for a hostile mission, a transport without cargo). */
export const updateSendGate = ({ step, protection, texts, field }) => {
  const radio = document.querySelector('input[name="mission"]:checked');
  const button = document.querySelector('.btn-send');
  const notice = document.getElementById('send-notice');
  if (step !== 2 || !radio || !button || !notice) return;
  const mission = Number(radio.value);
  let message = '';
  if (protection && PROTECTED_MISSIONS.includes(mission)) {
    message = protection;
  } else if (mission === 3 && ['metal', 'crystal', 'deuterium'].every((name) => !(Number(field(name)?.value) > 0))) {
    message = texts.noCargo;
  }
  button.disabled = message !== '';
  notice.textContent = message;
  notice.hidden = message === '';
};
