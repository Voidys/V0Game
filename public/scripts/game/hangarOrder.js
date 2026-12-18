/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { onPage } from '../app/page.js';
import { qsa, pageData, now, getRestTimeFormat, getFormatedDate, pretty_number } from '../app/core.js';
import { env } from '../app/env.js';

/**
 * Shipyard / defense unified order form: "max" button, "build up to" mode, per-card live preview,
 * combined multi-unit total bar (M/C/D cost, total build time and finish time), URL prefill (?prefill_212=N),
 * and client-saved presets in localStorage per kind (shipyard / defense).
 * The server recomputes everything on submit (fields fmenge[<id>] and orderModeUpto[]).
 * Data island #hangar-order-data: {kind, queueTime, umode, names, preview, current, texts}.
 */
const MAX_PRESETS = 12;

/** the island's values, read on every page init (set before any form event can fire) */
let kind, queueTime, umode, names, preview, current, texts = {};

/** localStorage key for the current page kind (shipyard or defense). */
const presetStorageKey = () => `v0game_hangar_presets_${kind || 'shipyard'}`;

/** Reads saved presets from localStorage (returns [] on missing/invalid data). */
function loadPresets() {
    try {
        const raw = window.localStorage.getItem(presetStorageKey());
        const parsed = raw ? JSON.parse(raw) : [];
        return Array.isArray(parsed) ? parsed.filter((p) => p && typeof p.name === 'string' && Array.isArray(p.items)) : [];
    } catch {
        return [];
    }
}

/** Persists presets to localStorage (silently ignored if storage is unavailable). */
function savePresets(presets) {
    try {
        window.localStorage.setItem(presetStorageKey(), JSON.stringify(presets.slice(0, MAX_PRESETS)));
    } catch {
        // storage quota or privacy mode
    }
}

/** Seconds of the running queue still left now (it was rendered at page load). */
function queueLeft() {
    if (Number(umode) === 1) {
        return Number(queueTime);
    }
    return Math.max(Number(queueTime) - (now().getTime() - env.startTime) / 1000, 0);
}

/** Units the current input actually orders: the amount itself, or target minus owned and queued in "up to" mode (never below 0, not above max). */
function ordered(card, input) {
    const typed = Math.max(Math.floor(Number(input.value) || 0), 0);
    const max = Number(card.dataset.max) || 0;
    let amount = typed;
    if (card.querySelector('[data-hangar-upto]').checked) {
        amount = Math.max(typed - Number(card.dataset.owned || 0) - Number(card.dataset.queued || 0), 0);
    }
    return Math.min(amount, max);
}

/** Formats the finish clock string for a total duration in seconds from now. */
function finishClock(totalSeconds) {
    const end = now().getTime() + totalSeconds * 1000;
    const sameDay = getFormatedDate(end, '[Y][m][d]') === getFormatedDate(now().getTime(), '[Y][m][d]');
    return getFormatedDate(end, sameDay ? '[H]:[i]' : '[d].[m]. [H]:[i]');
}

/** Fills the line under one card with the cost, duration and end time of its order (hidden for 0 units). */
function update(card) {
    const input = card.querySelector('input[type="number"]');
    const line = card.querySelector('[data-hangar-preview]');
    const n = ordered(card, input);
    if (n <= 0) {
        line.hidden = true;
        return;
    }
    const cost = JSON.parse(card.dataset.cost || '{}');
    const parts = Object.keys(cost).filter((id) => Number(cost[id]) > 0).map((id) => pretty_number(Number(cost[id]) * n) + ' ' + (names[id] ?? id));
    const seconds = Number(card.dataset.unitTime) * n;
    const total = queueLeft() + seconds;
    const clock = finishClock(total);
    let text = preview.replace('%cost%', parts.join(', ')).replace('%time%', getRestTimeFormat(seconds, true)).replace('%at%', clock).replace('%in%', getRestTimeFormat(total, true));
    if (card.querySelector('[data-hangar-upto]').checked) {
        text = current.replace('%n%', pretty_number(n)).replace('%target%', pretty_number(Number(input.value) || 0)) + ' | ' + text;
    }
    line.textContent = text;
    line.hidden = false;
}

/** Collects all non-zero typed quantities and their "up to" flags across cards. */
function collectCurrentItems() {
    const items = [];
    qsa('[data-hangar-order]').forEach((card) => {
        const input = card.querySelector('input[type="number"]');
        const qty = Math.max(Math.floor(Number(input.value) || 0), 0);
        if (qty > 0) {
            items.push({
                id: String(card.dataset.elementId),
                qty,
                upto: Boolean(card.querySelector('[data-hangar-upto]')?.checked),
            });
        }
    });
    return items;
}

/** Updates the sticky combined order summary bar and the "Save preset" button enabled state. */
function updateSummary() {
    const saveBtn = document.getElementById('hangar-preset-save');
    if (saveBtn) {
        saveBtn.disabled = collectCurrentItems().length === 0;
    }

    const bar = document.getElementById('hangar-order-bar');
    const summary = document.getElementById('hangar-order-summary');
    if (!bar || !summary) {
        return;
    }
    const totals = { 901: 0, 902: 0, 903: 0 };
    let totalSeconds = 0;
    let totalUnits = 0;

    qsa('[data-hangar-order]').forEach((card) => {
        const input = card.querySelector('input[type="number"]');
        const n = ordered(card, input);
        if (n <= 0) {
            return;
        }
        totalUnits += n;
        totalSeconds += Number(card.dataset.unitTime) * n;
        const cost = JSON.parse(card.dataset.cost || '{}');
        for (const id of ['901', '902', '903']) {
            if (Number(cost[id]) > 0) {
                totals[id] += Number(cost[id]) * n;
            }
        }
    });

    if (totalUnits <= 0) {
        bar.hidden = true;
        return;
    }

    const parts = ['901', '902', '903']
        .filter((id) => totals[id] > 0)
        .map((id) => pretty_number(totals[id]) + ' ' + (names[id] ?? id));
    const totalWithQueue = queueLeft() + totalSeconds;
    const clock = finishClock(totalWithQueue);
    summary.textContent = preview
        .replace('%cost%', parts.join(', '))
        .replace('%time%', getRestTimeFormat(totalSeconds, true))
        .replace('%at%', clock)
        .replace('%in%', getRestTimeFormat(totalWithQueue, true));
    bar.hidden = false;
}

/** Applies a saved preset to the order form (supports both "Build N" and "Build up to N"). */
function applyPreset(preset) {
    const byId = new Map(preset.items.map((item) => [String(item.id), item]));
    qsa('[data-hangar-order]').forEach((card) => {
        const input = card.querySelector('input[type="number"]');
        const upto = card.querySelector('[data-hangar-upto]');
        const match = byId.get(String(card.dataset.elementId));
        input.value = match ? String(match.qty) : '0';
        if (upto) {
            upto.checked = match ? Boolean(match.upto) : false;
        }
        update(card);
    });
    updateSummary();
}

/** Renders the saved preset chips with apply click and × delete action. */
function renderPresets() {
    const list = document.getElementById('hangar-preset-list');
    if (!list) {
        return;
    }
    const presets = loadPresets();
    list.replaceChildren();
    list.hidden = presets.length === 0;

    presets.forEach((preset, index) => {
        const chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'hangar-ship-filter';
        chip.title = preset.items.map((it) => `${it.upto ? '≤' : ''}${pretty_number(it.qty)}`).join(', ');
        chip.append(document.createTextNode(preset.name + ' '));

        const del = document.createElement('span');
        del.className = 'hangar-filter-remove';
        del.setAttribute('role', 'button');
        del.setAttribute('aria-label', (texts.deletePreset ?? 'Delete %s').replace('%s', preset.name));
        del.textContent = '×';
        del.addEventListener('click', (event) => {
            event.stopPropagation();
            const next = loadPresets().filter((_, i) => i !== index);
            savePresets(next);
            renderPresets();
        });

        chip.addEventListener('click', () => applyPreset(preset));
        chip.append(del);
        list.append(chip);
    });
}

const UPTO_KEY = 'v0game_hangar_upto_all';

/** The global "build up to total" toggle of the page header: remembered, and applied to every card's (hidden) per-card checkbox. */
function setupUptoAll() {
    const all = document.getElementById('hangar-upto-all');
    if (!all) {
        return;
    }
    try {
        all.checked = window.localStorage.getItem(UPTO_KEY) === '1';
    } catch {
        all.checked = false;
    }
    const apply = () => {
        qsa('[data-hangar-upto]').forEach((box) => {
            box.checked = all.checked;
        });
        qsa('[data-hangar-order]').forEach(update);
        updateSummary();
    };
    all.addEventListener('change', () => {
        try {
            window.localStorage.setItem(UPTO_KEY, all.checked ? '1' : '0');
        } catch {
            // storage unavailable: the toggle still works for this page
        }
        apply();
    });
    apply();
}

/** Prefills Solar Satellites (#input_212) when ?prefill_212=N is present in the URL query. */
function applyQueryPrefill() {
    const prefill = Math.floor(Number(new URLSearchParams(window.location.search).get('prefill_212')) || 0);
    if (prefill <= 0) {
        return;
    }
    const input = document.getElementById('input_212');
    const card = input?.closest('[data-hangar-order]');
    if (!input || !card) {
        return;
    }
    input.value = String(prefill);
    update(card);
    updateSummary();
}

onPage(import.meta.url, () => {
    ({ kind, queueTime, umode, names, preview, current, texts = {} } = pageData('hangar-order-data'));
    qsa('[data-hangar-order]').forEach((card) => {
        const input = card.querySelector('input[type="number"]');
        const upto = card.querySelector('[data-hangar-upto]');
        card.querySelector('[data-hangar-max]').addEventListener('click', () => {
            const max = Number(card.dataset.max) || 0;
            input.value = upto.checked ? String(max + Number(card.dataset.owned || 0) + Number(card.dataset.queued || 0)) : String(max);
            update(card);
            updateSummary();
        });
        input.addEventListener('input', () => {
            update(card);
            updateSummary();
        });
        upto.addEventListener('change', () => {
            update(card);
            updateSummary();
        });
    });

    setupUptoAll();

    const saveBtn = document.getElementById('hangar-preset-save');
    if (saveBtn) {
        saveBtn.addEventListener('click', () => {
            const items = collectCurrentItems();
            if (items.length === 0) {
                return;
            }
            const existing = loadPresets();
            const rawName = window.prompt(texts.presetName ?? 'Preset name:', (texts.presetDefault ?? 'Preset %d').replace('%d', String(existing.length + 1)));
            const name = rawName ? rawName.trim().slice(0, 32) : '';
            if (!name) {
                return;
            }
            const filtered = existing.filter((p) => p.name.toLowerCase() !== name.toLowerCase());
            filtered.push({ name, items });
            savePresets(filtered);
            renderPresets();
        });
    }

    renderPresets();
    applyQueryPrefill();
    updateSummary();
});
