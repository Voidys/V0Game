/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, qsa, setVisibleInterval, clearVisibleInterval, now, getRestTimeFormat, getFormatedDate, pretty_number, pageData } from '../app/core.js';
import { env } from '../app/env.js';
import { onPage } from '../app/page.js';

/**
 * Shipyard / defense queue display: replays the build queue from the page-load state plus the elapsed
 * server time (so hidden tabs cannot freeze it) and keeps the cancel list and the timers current.
 * The queue comes from the data island #shipyard-data ({data, bdOperating, bdAvailable}), read by the init of every
 * page visit (Turbo); the intervals are stopped when the page is left.
 */
let data = {};
let bdOperating = '';
let bdAvailable = '';
let queueUi = {};
let refundPercent = 0;

let umode = false;
let queueSnapshot = [];
let initialHanger = 0;
let initialAvailable = {};
let lastQueueLength = null;
let lastCompletedById = {};
let ShipyardInterval = null;

/** Seconds since the page was rendered (server time based); 0 in vacation mode, where nothing is produced. */
function pageElapsedSeconds() {
    if (umode) {
        return 0;
    }
    return (now().getTime() - env.startTime) / 1000;
}

/** Takes the queue snapshot from the data island, reads the units already available from the page, renders once and starts the 1 s refresh (not in vacation mode). */
function ShipyardInit() {
    queueSnapshot = data.Queue.map(function (item) {
        return [item[0], item[1], item[2], item[3], item[4] ?? {}];
    });
    initialHanger = data.b_hangar_id_plus;
    let timeleft = qs('#timeleft');
    if (timeleft) {
        timeleft.classList.add('timer');
        timeleft.dataset.time = data.queue_time;
    }
    umode = Number(qs('.timer')?.dataset.umode) === 1;

    for (let i = 0; i < queueSnapshot.length; i++) {
        let elementId = queueSnapshot[i][3];
        if (initialAvailable[elementId] === undefined) {
            let raw = (qs('#val_' + elementId)?.textContent ?? '').replace(/\D/g, '');
            initialAvailable[elementId] = raw === '' ? 0 : parseInt(raw, 10);
        }
    }

    BuildlistShipyard();
    if (document.getElementById('ship-queue-list') && !umode) {
        ShipyardInterval = setVisibleInterval(BuildlistShipyard, 1000);
    }
}

// Replay the hangar queue from page-load state plus elapsed server time,
// so hidden-tab ticks cannot freeze or skip finished units.
/**
 * Replays the hangar queue from the page-load state plus the work done since then (seconds), so hidden-tab ticks cannot
 * freeze or skip finished units.
 * @param {number} work production seconds available (initial progress + elapsed time)
 * @returns {{remaining: Array, completedById: Object}} entries left as [name, count, unitTime, elementId, secondsLeftForCurrentUnit, refund by resource id for cancelling the entry now],
 *          and the number of units finished per element id
 */
function consumeQueue(work) {
    let remaining = [];
    let completedById = {};

    for (let i = 0; i < queueSnapshot.length; i++) {
        let name = queueSnapshot[i][0];
        let count = Number(queueSnapshot[i][1]);
        let unitTime = Number(queueSnapshot[i][2]);
        let elementId = queueSnapshot[i][3];

        if (unitTime <= 0) {
            completedById[elementId] = (completedById[elementId] || 0) + count;
            continue;
        }

        let batchWork = count * unitTime;
        if (work >= batchWork) {
            work -= batchWork;
            completedById[elementId] = (completedById[elementId] || 0) + count;
            continue;
        }

        let finished = Math.floor(work / unitTime);
        let spentOnCurrent = work - finished * unitTime;
        if (finished > 0) {
            completedById[elementId] = (completedById[elementId] || 0) + finished;
        }
        remaining.push([name, count - finished, unitTime, elementId, unitTime - spentOnCurrent, scaleRefund(queueSnapshot[i][4], (count - finished) / count)]);
        for (let j = i + 1; j < queueSnapshot.length; j++) {
            remaining.push([
                queueSnapshot[j][0],
                queueSnapshot[j][1],
                queueSnapshot[j][2],
                queueSnapshot[j][3],
                queueSnapshot[j][2],
                scaleRefund(queueSnapshot[j][4], 1)
            ]);
        }
        break;
    }

    return { remaining: remaining, completedById: completedById };
}

/** Refund map (resource id => amount) times a share, for the running entry whose count shrinks while units finish. */
function scaleRefund(refund, share) {
    const scaled = {};
    Object.keys(refund || {}).forEach(function (id) {
        scaled[id] = Number(refund[id]) * share;
    });
    return scaled;
}

/** Updates the "(available: n)" label of each unit type that finished new units (initial count + completed since page load). */
function updateAvailableCounts(completedById) {
    for (let elementId in completedById) {
        if (!Object.prototype.hasOwnProperty.call(completedById, elementId)) {
            continue;
        }
        if (lastCompletedById[elementId] === completedById[elementId]) {
            continue;
        }
        let total = (initialAvailable[elementId] || 0) + completedById[elementId];
        let valBox = qs('#val_' + elementId);
        if (valBox) {
            valBox.textContent = ' (' + bdAvailable + pretty_number(total) + ')';
        }
        lastCompletedById[elementId] = completedById[elementId];
    }
}

/** "All done at <clock> (in <duration>)": remaining work of all entries ([name, count, unitTime, id, secondsLeftForCurrentUnit]) from now. */
function showQueueDone(remaining) {
    const line = document.getElementById('queue-done');
    if (!line || !line.dataset.template) {
        return;
    }
    let seconds = 0;
    remaining.forEach(function (entry, index) {
        seconds += index === 0 ? (entry[1] - 1) * entry[2] + entry[4] : entry[1] * entry[2];
    });
    const end = now().getTime() + seconds * 1000;
    const sameDay = getFormatedDate(end, '[Y][m][d]') === getFormatedDate(now().getTime(), '[Y][m][d]');
    const clock = getFormatedDate(end, sameDay ? '[H]:[i]' : '[d].[m]. [H]:[i]');
    line.textContent = line.dataset.template.replace('%at%', clock).replace('%in%', getRestTimeFormat(seconds, true));
}

/** "12,400 Metal · 3,100 Crystal" for a refund map (whole units, empty resources left out). */
function refundText(refund) {
    return Object.keys(refund).map(function (id) {
        return [id, Math.floor(refund[id] + 1e-9)];
    }).filter(function (pair) {
        return pair[1] > 0;
    }).map(function (pair) {
        return pretty_number(pair[1]) + ' ' + (queueUi.resNames[pair[0]] ?? pair[0]);
    }).join(' · ');
}

/** The confirmation question of the cancel button of one queue entry ([name, count, unitTime, id, secondsLeft, refund]). */
function confirmText(entry) {
    return queueUi.confirm
        .replace('%n%', pretty_number(entry[1]))
        .replace('%name%', entry[0])
        .replace('%pct%', String(refundPercent))
        .replace('%refund%', refundText(entry[5]));
}

/** Duration the entry still needs: the running one with the current unit's remaining seconds, the others complete. */
function entrySeconds(entry, index) {
    return index === 0 ? (entry[1] - 1) * entry[2] + entry[4] : entry[1] * entry[2];
}

/** One queue row: picture, "name x count", remaining time and its own cancel form (position in auftr[]). */
function buildRow(entry, index, list) {
    const li = document.createElement('li');
    li.className = 'build-queue__item' + (index === 0 ? ' is-active' : '');
    const img = document.createElement('img');
    img.className = 'build-queue__img';
    img.src = (queueUi.images.find(function (item) {
        return String(item.id) === String(entry[3]);
    }) ?? {}).url ?? '';
    img.alt = '';
    img.width = 40;
    img.height = 40;
    const main = document.createElement('div');
    main.className = 'build-queue__main';
    const name = document.createElement('span');
    name.className = 'build-queue__name';
    name.append(document.createTextNode(entry[0] + ' '));
    const count = document.createElement('span');
    count.className = 'lvl';
    name.append(count);
    const meta = document.createElement('span');
    meta.className = 'build-queue__meta';
    const time = document.createElement('span');
    time.className = 'build-queue__time';
    meta.append(time);
    main.append(name, meta);
    li.append(img, main);
    if (list.dataset.umode !== '1') {
        const box = document.createElement('div');
        box.className = 'build-queue__action control-group';
        const form = document.createElement('form');
        form.method = 'post';
        form.action = list.dataset.action;
        form.className = 'build_form';
        form.dataset.keepScroll = '';
        [['action', 'delete'], ['auftr[]', String(index)]].forEach(function (pair) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = pair[0];
            input.value = pair[1];
            form.append(input);
        });
        const button = document.createElement('button');
        button.type = 'submit';
        button.className = 'btn--danger btn--small build-queue__cancel';
        button.dataset.confirmDanger = '';
        button.title = queueUi.cancelLabel;
        button.setAttribute('aria-label', queueUi.cancelLabel);
        button.innerHTML = queueUi.iconX;
        form.append(button);
        box.append(form);
        li.append(box);
    }
    return li;
}

/** Fills the live parts of a row: count, remaining time and the cancel confirmation. */
function fillRow(li, entry, index) {
    li.querySelector('.lvl').textContent = '× ' + pretty_number(entry[1]);
    li.querySelector('.build-queue__time').textContent = getRestTimeFormat(entrySeconds(entry, index));
    const button = li.querySelector('.build-queue__cancel');
    if (button) {
        button.dataset.confirm = confirmText(entry);
    }
}

/** Rebuilds all queue rows. */
function renderRows(list, remaining) {
    list.replaceChildren();
    remaining.forEach(function (entry, index) {
        const li = buildRow(entry, index, list);
        fillRow(li, entry, index);
        list.append(li);
    });
}

/** One refresh: replays the queue for the elapsed time, updates available counts and the queue rows; shows the ready text and stops when the queue is empty. */
function BuildlistShipyard() {
    let state = consumeQueue(initialHanger + pageElapsedSeconds());
    const list = document.getElementById('ship-queue-list');

    updateAvailableCounts(state.completedById);

    if (state.remaining.length === 0) {
        if (list) {
            const li = document.createElement('li');
            li.className = 'build-queue__item build-queue__item--free';
            li.innerHTML = '<span class="empty"></span>';
            li.firstChild.textContent = env.ready;
            list.replaceChildren(li);
        }
        if (ShipyardInterval) {
            clearVisibleInterval(ShipyardInterval);
            ShipyardInterval = null;
        }
        return;
    }

    if (list) {
        if (lastQueueLength !== state.remaining.length) {
            renderRows(list, state.remaining);
            lastQueueLength = state.remaining.length;
        } else {
            fillRow(list.firstElementChild, state.remaining[0], 0);
        }
    }

    showQueueDone(state.remaining);
}

onPage(import.meta.url, function () {
    ({ data, bdOperating, bdAvailable, queueUi } = pageData('shipyard-data'));
    refundPercent = data.refundPercent ?? 0;
    umode = false;
    queueSnapshot = [];
    initialHanger = 0;
    initialAvailable = {};
    lastQueueLength = null;
    lastCompletedById = {};
    ShipyardInterval = null;
    ShipyardInit();
    const timerInterval = setVisibleInterval(function () {
        qsa('.timer').forEach(function (el) {
            let s = Number(el.dataset.time);
            if (!umode) {
                s = s - (now().getTime() - env.startTime) / 1000;
            }
            el.textContent = s <= 0 ? env.ready : getRestTimeFormat(s);
        });
    }, 1000);
    return function () {
        clearVisibleInterval(timerInterval);
        if (ShipyardInterval) {
            clearVisibleInterval(ShipyardInterval);
            ShipyardInterval = null;
        }
    };
});
