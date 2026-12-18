/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qsa, post, pretty_number, pageData, NotifyBox } from '../app/core.js';
import { Dialog } from '../app/dialog.js';
import { registerActions } from '../app/actions.js';
import { onPage, visit } from '../app/page.js';
import { closeTooltip, tooltipHtml } from '../app/tooltip.js';

/**
 * Galaxy page: mission buttons (spy, recycle, ...), the missile form, system navigation (buttons, keyboard,
 * coordinate input, browser history) and the local galaxy data store (sync / export / import / reset).
 * Navigation does not reload the page: the server renders one system as an HTML fragment (the `#galaxy-view` block,
 * GalaxyController::rows()) that replaces the shown one, so every shown system is requested (and charged) exactly once.
 * Server data (labels, urls) comes from the data island #galaxy-data (page.galaxy.default.html.twig), the shown
 * system from #galaxy-system inside the view (galaxy.system.html.twig); the controls are data-action markup
 * (see app/actions.js). With Turbo the module runs once per tab: everything that reads the page happens in init() (onPage),
 * the controls are delegated actions, and the document / window listeners of the page are removed again on leaving.
 */
let galaxyData;
// "galaxy:system" of the shown system and its position -> planet data (null: empty or destroyed), as stored in the local galaxy data
let galakey;
let systemdata;

/** Reads the shown system from its data island. */
const readSystem = () => {
  const system = pageData('galaxy-system');
  galakey = system.galakey;
  systemdata = {};
  for (const { position, data } of system.systemRows ?? []) systemdata[position] = data;
  systemdata.timepoint = Date.now();
};
let maxFleetSetting;
let planetlng;
let moonshortlng;
let confirmlng;

/** POSTs a mission request of the galaxy view to `fleetAjax` (JSON answer); `confirmed` repeats it after the player agreed. */
const sendMission = (missionID, planetID, confirmed = false) => {
  const query = new URLSearchParams({ ajax: 1, mission: missionID, planetID });
  if (confirmed) query.set('confirm', 1);
  return post(`${galaxyData.urls.fleetAjax}?${query}`, {}, 'json');
};

/** Runs a mission request; code 602 asks the player to confirm first (the question is the server's message), then repeats it. Resolves to the final answer, or null when declined. */
const requestMission = async (missionID, planetID) => {
  const answer = await sendMission(missionID, planetID);
  if (answer.code === 602) {
    //602 = needs confirmation
    if (!(await Dialog.confirm(answer.mess))) {
      return null;
    }
    return sendMission(missionID, planetID, true);
  }
  return answer;
};

/** sends a fleet mission (spy, recycle, ...) of the galaxy view to the server; asks first when the server wants a confirmation */
const doit = async (missionID, planetID) => {
  const answer = await requestMission(missionID, planetID);
  if (answer) handleDoIt(answer);
};

/** Shows the result of a mission request: updates free slots and ship counts, appends the server message to the status list (oldest dropped at `maxFleetSetting`), green for code 600, red otherwise. */
const handleDoIt = (data) => {
  document.getElementById('slots').textContent = data.slots;
  if (typeof data.ships !== 'undefined') {
    for (const [elementID, value] of Object.entries(data.ships)) {
      const cell = document.getElementById(`elementID${elementID}`);
      if (cell) cell.textContent = pretty_number(value);
    }
  }

  const statustable = document.getElementById('fleetstatusrow');
  const messages = statustable.querySelectorAll(':scope > div');
  if (messages.length === maxFleetSetting) {
    messages[0].remove();
  }
  const element = document.createElement('div');
  element.className = `galaxy-grid-item centered span6 ${data.code === 600 ? 'success' : 'error'}`;
  element.textContent = data.mess;
  statustable.hidden = false;
  statustable.append(element);
  // the result as a toast under the top bar; the list below the grid keeps the log
  NotifyBox(element.innerHTML, { kind: data.code === 600 ? 'success' : 'error', top: true, ms: 3500 });
};

/** Formats a duration in seconds as `h:mm:ss` (e.g. `0:03:05`). */
const formatDuration = (seconds) => {
  const total = Math.max(0, Math.floor(Number(seconds) || 0));
  const hours = Math.floor(total / 3600);
  const minutes = String(Math.floor((total % 3600) / 60)).padStart(2, '0');
  const secs = String(total % 60).padStart(2, '0');
  return `${hours}:${minutes}:${secs}`;
};

/** Fills the interplanetary missile form with the target (galaxy, system, position, planet/moon type) and flight time (seconds), shows it and focuses the amount field. Returns false (cancels the link). */
const showMissileForm = (galaxy, system, planetPos, duration, type) => {
  const form = document.getElementById('missileForm')?.closest('form');
  if (!form) return false;
  form.querySelector('input[name="galaxy"]').value = galaxy;
  form.querySelector('input[name="system"]').value = system;
  form.querySelector('input[name="planet"]').value = planetPos;
  form.querySelector('input[name="type"]').value = type;
  form.querySelector('input[name="duration"]').value = duration;
  const coords = document.getElementById('irakCoords');
  if (coords) coords.textContent = `[${galaxy}:${system}:${planetPos}]`;
  const flyTime = document.getElementById('irakFlyTime');
  if (flyTime) flyTime.textContent = formatDuration(duration);
  const table = document.getElementById('missileForm');
  if (table) {
    table.hidden = false;
    table.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
  }
  form.querySelector('input[name="SendMI"]')?.focus();
  return false;
};

/** Asks for confirmation (target coordinates, missile count and flight time) before submitting the irreversible missile launch. */
const onMissileSubmit = async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const table = document.getElementById('missileForm');
  const galaxy = form.querySelector('input[name="galaxy"]')?.value ?? '';
  const system = form.querySelector('input[name="system"]')?.value ?? '';
  const planet = form.querySelector('input[name="planet"]')?.value ?? '';
  const count = parseInt(form.querySelector('input[name="SendMI"]')?.value ?? '0', 10) || 0;
  const flyTime = formatDuration(form.querySelector('input[name="duration"]')?.value ?? 0);
  const launchLabel = table?.dataset.launchLabel ?? '';
  const flyTimeLabel = table?.dataset.flytimeLabel ?? '';
  const message = `${launchLabel} [${galaxy}:${system}:${planet}] (${pretty_number(count)}, ${flyTimeLabel}: ${flyTime})?`.trim();
  if (await Dialog.confirm(message, { danger: true })) {
    form.submit();
  }
};

/** Answer of the missile pre-check (`mission=10`): code 600 opens the form, anything else is shown as an alert. */
const handleMissileAjax = (data, galaxy, system, planetPos, duration, type) => {
  if (data.code !== 600) {
    Dialog.alert(data.mess);
    return;
  }
  showMissileForm(galaxy, system, planetPos, duration, type);
};

/** Pre-checks a missile attack on the planet via `fleetAjax` (mission 10); code 602 asks the player to confirm first (outlaw rules), then opens the form on success. Returns false (cancels the link). */
const openMissileForm = (planetID, galaxy, system, planetPos, duration, type) => {
  requestMission(10, planetID).then((answer) => {
    if (answer) handleMissileAjax(answer, galaxy, system, planetPos, duration, type);
  });
  return false;
};

const navForm = () => document.getElementById('galaxy_form');

/** Coordinates of the form fields, with `direction` (`systemLeft`, `systemRight`, `galaxyLeft`, `galaxyRight`) as the server's one-step move from them. */
const formQuery = (direction) => {
  const form = navForm();
  const query = { galaxy: form.elements.galaxy.value, system: form.elements.system.value };
  if (direction) query[direction] = 1;
  return query;
};

let loading = false;
/** the navigation asked for while one was loading (only the newest one counts): [query function, push history entry] */
let queued = null;

/**
 * Tells screen readers which system is shown now (live region #galaxy-status, no focus is taken from the buttons). When the
 * move came from the keyboard shortcuts (nothing focused), focus goes to the new view so the next Tab starts at its first row.
 */
const announceSystem = (galaxy, system) => {
  const labels = qsa('.galaxy-nav__label').map((label) => label.textContent.trim());
  const status = document.getElementById('galaxy-status');
  if (status) status.textContent = `${labels[0] ?? ''} ${galaxy}, ${labels[1] ?? ''} ${system}`;
  if (document.activeElement === document.body) document.getElementById('galaxy-view')?.focus({ preventScroll: true });
};

/** Shows the fetched `#galaxy-view`: replaces the shown one, updates the coordinate fields and the history. */
const showSystem = (next, push) => {
  closeTooltip();
  document.getElementById('galaxy-view').replaceWith(next);
  const { galaxy, system } = next.dataset;
  const form = navForm();
  form.elements.galaxy.value = galaxy;
  form.elements.system.value = system;
  readSystem();
  bindView();
  announceSystem(galaxy, system);
  document.dispatchEvent(new Event('galaxy:shown'));
  // the entry looks like a Turbo one (restoration identifier), so going back to it from another page works through Turbo
  if (push) history.pushState({ turbo: { restorationIdentifier: crypto.randomUUID() }, galaxy, system }, '', `${galaxyData.urls.galaxy}/${galaxy}/${system}`);
};

/**
 * Loads one system without a page load. `makeQuery` is evaluated when the request starts (the fields may have changed while
 * another one was running). Anything unexpected (no deuterium, rate limit, session end, network) falls back to the
 * normal page request, which shows the server's message.
 */
const navigate = async (makeQuery, push = true) => {
  if (loading) {
    queued = [makeQuery, push];
    return;
  }
  loading = true;
  const query = new URLSearchParams(makeQuery());
  try {
    const response = await fetch(`${galaxyData.urls.rows}?${query}`, { credentials: 'same-origin' });
    if (!response.ok || !response.headers.has('X-Galaxy-Fragment')) throw new Error(`galaxy: ${response.status}`);
    const holder = document.createElement('template');
    holder.innerHTML = await response.text();
    const next = holder.content.querySelector('#galaxy-view');
    if (!next) throw new Error('galaxy: no view');
    showSystem(next, push);
  } catch (error) {
    visit(`${galaxyData.urls.galaxy}?${query}`);
    return;
  } finally {
    loading = false;
  }
  if (queued) {
    const [nextQuery, nextPush] = queued;
    queued = null;
    navigate(nextQuery, nextPush);
  }
};

/** Moves the galaxy view one step: `direction` is `systemLeft`, `systemRight`, `galaxyLeft` or `galaxyRight`. */
const galaxySubmit = (direction) => navigate(() => formQuery(direction));

/** "uniN" of the current URL path (default "uni1"); prefix of the local storage keys. */
const parseUni = () => window.location.pathname.match('uni?.')?.[0] || 'uni1';

/**
 * Per-universe galaxy data store on localStorage (keys "<uniN>_<name>", JSON values).
 * The key format is unchanged so galaxy data saved by earlier versions still loads.
 * Storage errors (quota, disabled storage, corrupt JSON) fall back to the default / are ignored.
 */
const galaxyStore = {
  get(key, defaultValue) {
    try {
      const raw = localStorage.getItem(`${parseUni()}_${key}`);
      return raw === null ? defaultValue : JSON.parse(raw);
    } catch (e) {
      return defaultValue;
    }
  },
  set(key, value) {
    try {
      localStorage.setItem(`${parseUni()}_${key}`, JSON.stringify(value));
    } catch (e) {
      console.warn('galaxy data could not be saved', e);
    }
  },
};

/** Local galaxy data store: `universe` ("g:s" -> planets by position, with a timepoint), `playerids` and `allyids` (id -> name + timepoint). Entries with the newer timepoint win when data is merged. */
let universe = {};
let playerids = {};
let allyids = {};

const saveStore = () => {
  galaxyStore.set('universe', universe);
  galaxyStore.set('playerids', playerids);
  galaxyStore.set('allyids', allyids);
};

/** Offers `text` as a file download in the browser (data URL link, no server call). */
const download = (filename, text) => {
  const element = document.createElement('a');
  element.setAttribute('href', `data:text/plain;charset=utf-8,${encodeURIComponent(text)}`);
  element.setAttribute('download', filename);
  element.style.display = 'none';
  document.body.appendChild(element);
  element.click();
  document.body.removeChild(element);
};

/** Sort order of "galaxy:system" keys: numeric by galaxy, then system. */
const compareSystemKeys = (a, b) => {
  const [galaxyA, systemA] = a.split(':');
  const [galaxyB, systemB] = b.split(':');
  if (parseInt(galaxyA) < parseInt(galaxyB)) return -1;
  if (galaxyA !== galaxyB) return 1;
  if (parseInt(systemA) < parseInt(systemB)) return -1;
  if (systemA !== systemB) return 1;
  return 0;
};

/** Merges `source` into `target`: unknown keys are taken over, known ones when their timepoint is newer. */
const mergeNewer = (target, source) => {
  for (const key in source) {
    if (!(key in target) || target[key].timepoint < source[key].timepoint) {
      target[key] = source[key];
    }
  }
};

/** Reads the chosen JSON file (as written by exportJson) for onImportLoaded(). */
const onImportChange = (event) => {
  const reader = new FileReader();
  reader.onload = onImportLoaded;
  reader.readAsText(event.target.files[0]);
};

/** Merges an exported galaxy file ([universe, playerids, allyids]) into the local store; per entry the newer timepoint wins, then saves. */
const onImportLoaded = (event) => {
  const [importedUniverse, importedPlayers, importedAllies] = JSON.parse(event.target.result);
  mergeNewer(universe, importedUniverse);
  mergeNewer(playerids, importedPlayers);
  mergeNewer(allyids, importedAllies);
  saveStore();
};

/** Downloads the stored data as CSV: coordinates, moon flag, player and alliance (id in brackets), status; systems sorted by galaxy and system. */
const exportCsv = () => {
  let csv = 'coords,moon?,name,ally,status,\n';
  for (const key of Object.keys(universe).sort(compareSystemKeys)) {
    for (let position = 1; position < 16; position++) {
      const planet = universe[key][position];
      if (planet !== null) {
        csv += `${key}:${position},${planet.hasmoon ? 'X' : ''},${playerids[planet.playerid].name}(${planet.playerid}),${allyids[planet.allianceid].name}(${planet.allianceid}),${planet.special},\n`;
      }
    }
  }
  download('universe.csv', csv);
};

/** Downloads the stored data as JSON ([universe, playerids, allyids]), the format import understands. */
const exportJson = () => download('universe.json', JSON.stringify([universe, playerids, allyids]));

/** After confirmation deletes all locally stored galaxy data. */
const resetStore = async () => {
  if (!(await Dialog.confirm(confirmlng, { danger: true }))) {
    return;
  }
  for (const store of [universe, playerids, allyids]) {
    Object.keys(store).forEach((key) => delete store[key]);
  }
  saveStore();
};

const fillMemoText = (key, ...values) => values.reduce((text, value) => text.replace('%s', String(value)), String(galaxyData.memo?.[key] ?? key));

/** Lists what changed in this system between the previous saved snapshot and the current view. */
const systemChanges = (previous, next) => {
  const changes = [];
  if (!previous) {
    return null;
  }
  const positions = new Set([...Object.keys(previous), ...Object.keys(next)].filter((key) => key !== 'timepoint'));
  for (const position of [...positions].sort((a, b) => Number(a) - Number(b))) {
    const before = previous[position] ?? null;
    const after = next[position] ?? null;
    const coord = `[${galakey}:${position}]`;
    if (!before && after) {
      changes.push(fillMemoText('new', coord, `${after.planetname} (${after.name})`));
      continue;
    }
    if (before && !after) {
      changes.push(fillMemoText('gone', coord));
      continue;
    }
    if (!before || !after) {
      continue;
    }
    if (before.hasmoon !== after.hasmoon) {
      changes.push(fillMemoText('moon', coord));
    }
    if (before.playerid !== after.playerid || before.planetname !== after.planetname) {
      changes.push(fillMemoText('owner', coord, `${after.planetname} (${after.name})`));
    }
    if (before.allianceid !== after.allianceid) {
      changes.push(fillMemoText('alliance', coord, after.alliancename));
    }
    if (before.special !== after.special) {
      changes.push(fillMemoText('status', coord, after.special || '-'));
    }
  }
  return changes;
};

/** Shows the local change memo after a sync (hidden on the very first save of a system). */
const renderMemo = (changes) => {
  const box = document.getElementById('galaxy-memo');
  const list = document.getElementById('galaxy-memo-list');
  if (!box || !list || changes === null) {
    return;
  }
  list.replaceChildren(...(changes.length ? changes : [fillMemoText('none')]).map((text) => {
    const item = document.createElement('li');
    item.textContent = text;
    return item;
  }));
  box.hidden = false;
};

/** Stores the currently viewed system, with its players and alliances, in the local galaxy data. */
const syncSystem = () => {
  const previous = universe[galakey];
  renderMemo(systemChanges(previous, systemdata));
  universe[galakey] = systemdata;
  for (const position in systemdata) {
    const planet = systemdata[position];
    if (position === 'timepoint' || planet === null) {
      continue;
    }
    playerids[planet.playerid] = { name: planet.name, timepoint: systemdata.timepoint };
    allyids[planet.allianceid] = { name: planet.alliancename, timepoint: systemdata.timepoint };
  }
  saveStore();
};

const coordString = ([galaxy, system, position, moon]) => `[${galaxy}:${system}:${position}] ${moon}`.trim();

/** Appends a list of the player's known planets (from the local data, own system highlighted, links within the current galaxy emphasised) to the tooltip HTML of `element`. */
const annotateHover = (id, element) => {
  const content = tooltipHtml(element);
  if (!content) return;
  // a template's HTML comes back with its implicit <tbody>: leave that open so the added rows join the table body
  let html = content.replace('</tbody></table>', '').replace('</table>', '');
  html += `<tr><th colspan='2'>${planetlng}</th></tr>`;
  const baseurl = `${galaxyData.urls.galaxy}/`;
  const known = [];
  for (const key in universe) {
    for (let position = 1; position < 16; position++) {
      const planet = universe[key][position];
      if (planet === null) {
        continue;
      }
      if (planet.playerid == id) {
        const [galaxy, system] = key.split(':').map((part) => parseInt(part));
        known.push([galaxy, system, position, planet.hasmoon ? moonshortlng : '']);
      }
    }
  }
  known.sort();
  const [currentGalaxy, currentSystem] = galakey.split(':');
  for (const coord of known) {
    const link = `<a href='${baseurl}${coord[0]}/${coord[1]}' data-action='galaxy-go' data-galaxy='${coord[0]}' data-system='${coord[1]}'>${coordString(coord)}</a>`;
    if (coord[0] == currentGalaxy && coord[1] == currentSystem) {
      html += `<tr><td colspan='2' style='text-align: center'><span>${coordString(coord)}</span></td></tr>`;
    } else if (coord[0] == currentGalaxy) {
      html += `<tr><th colspan='2' style='text-align: center'>${link}</th></tr>`;
    } else {
      html += `<tr><td colspan='2' style='text-align: center'>${link}</td></tr>`;
    }
  }

  element.setAttribute('data-tooltip-content', `${html}</table>`);
};

/** Number of mark colours (CSS: [data-mark="1".."5"] in galaxy-fleet.css). */
const MARK_COLORS = 5;
const defaultFilters = { inactive: false, range: false, moon: false, hideVacation: false, debris: 0, hlMine: false, hlBuddies: false };
let filters = { ...defaultFilters };
/** Marked players / alliances: { p: { id: colour 1..5 }, a: { id: colour } }, per universe. */
let marks = { p: {}, a: {} };

/** Whether a row (data-flags token list, data-debris sum) passes every active filter. */
const rowMatches = (row) => {
  const flags = (row.dataset.flags ?? '').split(' ');
  if (filters.inactive && !flags.includes('inactive')) return false;
  if (filters.range && !flags.includes('range')) return false;
  if (filters.moon && !flags.includes('moon')) return false;
  if (filters.hideVacation && flags.includes('vacation')) return false;
  if (filters.debris > 0 && Number(row.dataset.debris ?? 0) < filters.debris) return false;
  return true;
};

/** Shows the number of active filters and highlights in the summary of the filter box (it may be folded on phones). */
const updateFilterCount = () => {
  const badge = document.getElementById('galaxy-filter-count');
  if (!badge) return;
  const count = ['inactive', 'range', 'moon', 'hideVacation', 'hlMine', 'hlBuddies'].filter((key) => filters[key]).length + (filters.debris > 0 ? 1 : 0);
  badge.textContent = String(count);
  badge.hidden = count === 0;
};

/** Dims the non-matching rows (they stay in place) and applies the marks and the alliance / buddy highlight of the shown system. */
const applyView = () => {
  updateFilterCount();
  const anyFilter = filters.inactive || filters.range || filters.moon || filters.hideVacation || filters.debris > 0;
  for (const row of qsa('#galaxy-view tr[data-filterable]')) {
    row.classList.toggle('is-dim', anyFilter && !rowMatches(row));
    const flags = (row.dataset.flags ?? '').split(' ');
    row.classList.toggle('is-hl', (filters.hlMine && flags.includes('mine')) || (filters.hlBuddies && flags.includes('buddy')));
    const player = row.querySelector('.galaxy-player');
    const ally = row.querySelector('.galaxy-alliance-cell');
    if (player) player.dataset.mark = marks.p[row.dataset.player] ?? '';
    if (ally) ally.dataset.mark = marks.a[row.dataset.ally] ?? '';
  }
};

/** Writes the filter controls from the stored state (the controls sit outside the swapped view). */
const syncFilterControls = () => {
  for (const input of qsa('#galaxy-filters [data-filter]')) {
    const key = input.dataset.filter;
    if (input.type === 'checkbox') input.checked = !!filters[key];
    else input.value = filters[key] > 0 ? filters[key] : '';
  }
};

const initFilters = () => {
  const bar = document.getElementById('galaxy-filters');
  if (!bar) return;
  syncFilterControls();
  const box = document.getElementById('galaxy-filter-box');
  if (box && window.matchMedia('(max-width: 40rem)').matches) box.open = false;
  bar.addEventListener('input', (event) => {
    const input = event.target.closest('[data-filter]');
    if (!input) return;
    filters[input.dataset.filter] = input.type === 'checkbox' ? input.checked : Math.max(0, parseInt(input.value, 10) || 0);
    galaxyStore.set('filters', filters);
    applyView();
  });
  applyView();
};

/** Cycles the mark colour of a player / alliance: none, 1 .. MARK_COLORS, none. */
const cycleMark = (kind, id) => {
  const next = ((marks[kind][id] ?? 0) + 1) % (MARK_COLORS + 1);
  if (next) marks[kind][id] = next;
  else delete marks[kind][id];
  galaxyStore.set('marks', marks);
  applyView();
};

/** Number of systems kept in the "recent systems" chip row. */
const RECENT_MAX = 8;

/** Puts the shown system first in the stored list of recently visited systems ("g:s", newest first, RECENT_MAX long) and redraws the chip row. */
const recordRecent = () => {
  const stored = galaxyStore.get('recent', []);
  const recent = [galakey, ...(Array.isArray(stored) ? stored : []).filter((key) => key !== galakey)].slice(0, RECENT_MAX);
  galaxyStore.set('recent', recent);
  const box = document.getElementById('galaxy-recent');
  const list = document.getElementById('galaxy-recent-list');
  if (!box || !list) return;
  const base = galaxyData.urls.galaxy;
  list.replaceChildren(...recent.map((key) => {
    const [galaxy, system] = key.split(':');
    const chip = document.createElement('a');
    chip.className = 'galaxy-chip';
    chip.href = `${base}/${galaxy}/${system}`;
    chip.dataset.action = 'galaxy-go';
    chip.dataset.galaxy = galaxy;
    chip.dataset.system = system;
    chip.textContent = `${galaxy}:${system}`;
    if (key === galakey) chip.setAttribute('aria-current', 'true');
    return chip;
  }));
  box.hidden = recent.length < 2;
};

/** Smallest run of consecutive free (colonizable) positions that is folded into one row. */
const FREE_RUN_MIN = 3;

/** Folds the rows of one run of free positions behind a summary row with a toggle button (the rows stay in the table, so the colonize tooltips remain reachable). */
const foldFreeRun = (run) => {
  const label = (galaxyData.freeLng ?? '%s').replace('%s', String(run.length));
  const first = run[0].querySelector('.galaxy-pos')?.textContent.trim();
  const last = run[run.length - 1].querySelector('.galaxy-pos')?.textContent.trim();
  const summary = document.createElement('tr');
  summary.className = 'is-empty galaxy-free-run';
  summary.innerHTML = '<td class="ctr galaxy-pos galaxy-pos--free"></td><td colspan="6"><button type="button" class="galaxy-free-toggle" aria-expanded="false"></button></td>';
  summary.firstElementChild.textContent = '…';
  const button = summary.querySelector('button');
  button.textContent = `${label} (${first}–${last})`;
  for (const row of run) row.classList.add('is-folded');
  button.addEventListener('click', () => {
    const open = button.getAttribute('aria-expanded') !== 'true';
    button.setAttribute('aria-expanded', String(open));
    for (const row of run) row.classList.toggle('is-folded', !open);
  });
  run[0].before(summary);
};

/** Collapses every run of at least FREE_RUN_MIN consecutive free positions of the shown system into one expandable row. */
const collapseFreeRuns = () => {
  let run = [];
  const flush = () => {
    if (run.length >= FREE_RUN_MIN) foldFreeRun(run);
    run = [];
  };
  for (const row of qsa('#galaxy-view .galaxy-table tbody > tr')) {
    if (row.hasAttribute('data-free')) run.push(row);
    else if (!row.classList.contains('galaxy-free-run')) flush();
  }
  flush();
};

/** Adds the stored positions to the player tooltips of the shown system and hooks its sync / export / import / reset buttons. */
const bindView = () => {
  recordRecent();
  collapseFreeRuns();
  // legend / totals / import-export fold: closed by default, the open state is remembered per universe
  const tools = document.getElementById('galaxy-tools');
  tools.open = galaxyStore.get('tools', false) === true;
  tools.addEventListener('toggle', () => galaxyStore.set('tools', tools.open));
  document.getElementById('gala_upload').addEventListener('change', onImportChange);
  document.getElementById('gala_exportjson').addEventListener('click', exportJson);
  document.getElementById('gala_exportcsv').addEventListener('click', exportCsv);
  document.getElementById('gala_reset').addEventListener('click', resetStore);
  document.getElementById('missileForm')?.closest('form')?.addEventListener('submit', onMissileSubmit);

  // adds the known planet locations to the tooltip of every player name on the page
  for (const username of qsa('.galaxy-username')) {
    annotateHover(username.getAttribute('playerid'), username.parentElement);
  }
  applyView();
};

/** Page setup: reads the page data and the stored galaxy data, hooks the sync button (it sits in the navigation form, outside the swapped view), the form submit, history and keys. Returns the cleanup. */
const init = () => {
  galaxyData = pageData('galaxy-data');
  maxFleetSetting = galaxyData.maxFleetSetting;
  planetlng = galaxyData.planetLng;
  moonshortlng = galaxyData.moonShortLng;
  confirmlng = galaxyData.confirmLng;
  readSystem();
  universe = galaxyStore.get('universe', {});
  playerids = galaxyStore.get('playerids', {});
  allyids = galaxyStore.get('allyids', {});
  filters = { ...defaultFilters, ...galaxyStore.get('filters', {}) };
  marks = { p: {}, a: {}, ...galaxyStore.get('marks', {}) };
  loading = false;
  queued = null;

  const ac = new AbortController();
  const { signal } = ac;
  const syncButton = document.getElementById('gala_sync');
  const syncLabel = syncButton.value;
  syncButton.addEventListener('click', () => {
    syncSystem();
    syncButton.value = 'Synced';
  });
  navForm().addEventListener('submit', (event) => {
    event.preventDefault();
    navigate(() => formQuery());
  });
  document.addEventListener('galaxy:shown', () => { syncButton.value = syncLabel; }, { signal });
  // the first entry knows its system, so going back to it needs no page load (the Turbo state of the entry is kept)
  const { galaxy, system } = document.getElementById('galaxy-view').dataset;
  history.replaceState({ ...history.state, galaxy, system }, '');
  // capture phase: entries of the galaxy view are answered here, not by Turbo (which would fetch the whole page)
  window.addEventListener('popstate', (event) => {
    if (!event.state?.galaxy) return;
    event.stopImmediatePropagation();
    navigate(() => ({ galaxy: event.state.galaxy, system: event.state.system }), false);
  }, { capture: true, signal });
  document.addEventListener('keydown', onKeydown, { signal });
  bindView();
  initFilters();
  return () => ac.abort();
};

/** Keyboard navigation of the galaxy view: A / D or left / right arrows change the system, W / S or up / down the galaxy (not while focus is in a text, number or select field). */
const KEY_DIRECTIONS = {
  a: 'systemLeft',
  ArrowLeft: 'systemLeft',
  d: 'systemRight',
  ArrowRight: 'systemRight',
  w: 'galaxyLeft',
  ArrowUp: 'galaxyLeft',
  s: 'galaxyRight',
  ArrowDown: 'galaxyRight',
};

/** true while the player types text (message dialogs, search fields): the letters are not navigation then */
const isTyping = (target) => target instanceof Element
  && (target.closest('textarea, select, [contenteditable]') !== null
    || (target instanceof HTMLInputElement && !['button', 'submit', 'checkbox', 'radio'].includes(target.type)));

const onKeydown = (event) => {
  const direction = event.repeat || event.ctrlKey || event.metaKey || event.altKey || isTyping(event.target) ? undefined : KEY_DIRECTIONS[event.key];
  if (direction) galaxySubmit(direction);
};

registerActions({
  'galaxy-submit': (button) => galaxySubmit(button.dataset.direction),
  /** a coordinate link of a player tooltip: open that system in place */
  'galaxy-go': (link) => {
    document.getElementById('galaxy_form').elements.galaxy.value = link.dataset.galaxy;
    document.getElementById('galaxy_form').elements.system.value = link.dataset.system;
    navigate(() => formQuery());
    return false;
  },
  'galaxy-mark': (button) => cycleMark(button.dataset.kind, button.dataset.id),
  'galaxy-marks-clear': () => {
    marks.p = {};
    marks.a = {};
    galaxyStore.set('marks', marks);
    applyView();
  },
  'galaxy-filter-reset': () => {
    filters = { ...defaultFilters, hlMine: filters.hlMine, hlBuddies: filters.hlBuddies };
    galaxyStore.set('filters', filters);
    syncFilterControls();
    applyView();
  },
  'galaxy-mission': (link) => doit(link.dataset.mission, link.dataset.planet),
  'missile-form': (link) => {
    const { planet, galaxy, system, position, duration, type } = link.dataset;
    return openMissileForm(planet, galaxy, system, position, duration, type);
  },
  /** "max" next to the missile count: all available missiles */
  'missiles-max': () => {
    document.getElementsByName('SendMI')[0].value = document.getElementById('missiles').textContent.replace(/\D/g, '');
  },
});

// last: init() uses the keyboard handler above and may run at once
onPage(import.meta.url, init);
