/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { pretty_number, pageData } from '../app/core.js';
import { registerActions } from '../app/actions.js';
import { onPage } from '../app/page.js';

/**
 * Fleet dealer: shows the price of the chosen ship type (with the dealer's discount), the sum for the
 * typed amount, and an inline storage-overflow warning when proceeds exceed remaining storage capacity.
 * costInfo (per ship: [max amount, name, {resource: price}]), charge (discount in percent), shipImg,
 * storageFree ({901, 902, 903}) and resNames come from the data island #fleet-dealer-data.
 */
let CostInfo = {};
let Charge = 0;
let ShipImg = {};
let StorageFree = {};
let ResNames = {};
const el = (id) => document.getElementById(id);

/** Shows image, name and discounted per-ship price of the selected ship type (price * (1 - charge/100)) and resets the amount. */
function updateVars()
{
	let shipID 	= el('shipID').value;
	const img = el('img');
	img.setAttribute('src', ShipImg[shipID]);
	el('metal').textContent = pretty_number(CostInfo[shipID][2][901] * (1 - Charge / 100));
	el('crystal').textContent = pretty_number(CostInfo[shipID][2][902] * (1 - Charge / 100));
	el('deuterium').textContent = pretty_number(CostInfo[shipID][2][903] * (1 - Charge / 100));
	Reset();
}

/** Fills the amount with the maximum available for the selected ship type and updates the total. */
function MaxShips()
{
	let shipID 	= el('shipID').value;
	el('count').value = CostInfo[shipID][0];
	Total();
}

/** Shows or hides the inline storage-overflow warning when expected proceeds exceed remaining capacity. */
function updateStorageWarning(proceeds)
{
	const warning = el('trader-storage-warning');
	if (!warning) {
		return;
	}
	const overflowing = [];
	for (const id of [901, 902, 903]) {
		const free = Number(StorageFree[id]);
		if (Number.isFinite(free) && proceeds[id] > free) {
			const excess = Math.ceil(proceeds[id] - free);
			overflowing.push(`${ResNames[id] ?? id} (+${pretty_number(excess)})`);
		}
	}
	if (overflowing.length > 0) {
		warning.textContent = `Storage overflow warning: proceeds exceed free capacity for ${overflowing.join(', ')}.`;
		warning.hidden = false;
	} else {
		warning.textContent = '';
		warning.hidden = true;
	}
}

/** Total payout for the typed amount (invalid or negative input becomes 0), discount applied; Send stays disabled at 0. */
function Total()
{
	let Count	= el('count').value;

	if(isNaN(Count) || Count < 0) {
		el('count').value = 0;
		Count = 0;
	}

	let shipID 	= el('shipID').value;
	const factor = 1 - Charge / 100;
	const proceeds = {
		901: CostInfo[shipID][2][901] * Count * factor,
		902: CostInfo[shipID][2][902] * Count * factor,
		903: CostInfo[shipID][2][903] * Count * factor,
	};
	el('total_metal').textContent = pretty_number(proceeds[901]);
	el('total_crystal').textContent = pretty_number(proceeds[902]);
	el('total_deuterium').textContent = pretty_number(proceeds[903]);
	el('trader-submit').disabled = !(Count > 0);
	updateStorageWarning(proceeds);
}

/** Clears amount and totals. */
function Reset()
{
	el('count').value = 0;
	el('total_metal').textContent = 0;
	el('total_crystal').textContent = 0;
	el('total_deuterium').textContent = 0;
	el('trader-submit').disabled = true;
	const warning = el('trader-storage-warning');
	if (warning) {
		warning.textContent = '';
		warning.hidden = true;
	}
}

registerActions({
	'trader-update': () => updateVars(),
	'trader-total': () => Total(),
	'trader-max': () => { MaxShips(); return false; },
});

onPage(import.meta.url, () => {
	({ costInfo: CostInfo, charge: Charge, shipImg: ShipImg, storageFree: StorageFree = {}, resNames: ResNames = {} } = pageData('fleet-dealer-data'));
	updateVars();
});
