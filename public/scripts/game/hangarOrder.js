import { onPage } from '../app/page.js';
import { qsa, pageData, now, getRestTimeFormat, getFormatedDate, pretty_number } from '../app/core.js';
import { env } from '../app/env.js';

/**
 * Shipyard / defense unified order form: "max" button, "build up to" mode, per-card live preview,
 * combined multi-unit total bar (M/C/D cost, total build time and finish time), and URL prefill (?prefill_212=N).
 * The server recomputes everything on submit (fields fmenge[<id>] and orderModeUpto[]).
 * Data island #hangar-order-data: {queueTime, umode, names, preview, current}.
 */
/** the island's values, read on every page init (set before any form event can fire) */
let queueTime, umode, names, preview, current;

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

/** Updates the sticky combined order summary bar whenever 1+ quantities are entered across all cards. */
function updateSummary() {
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
    ({ queueTime, umode, names, preview, current } = pageData('hangar-order-data'));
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
    applyQueryPrefill();
});
