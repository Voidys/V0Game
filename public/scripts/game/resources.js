/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

/**
 * Resources page: "Ramp up" / "Shut down" set every production selector (prod[<id>], 0..10 in steps of 10 %)
 * to 100 % resp. 0 % and submit the normal settings form.
 */
import { onPage } from '../app/page.js';

/** Binds the form of the page now on screen. */
onPage(import.meta.url, () => {
	const form = document.querySelector('form.prod-form');
	if (!form) return;

	form.addEventListener('click', (event) => {
		const button = event.target.closest('[data-prod-all]');
		if (!button) return;
		const value = button.dataset.prodAll;
		form.querySelectorAll('select[name^="prod["]').forEach((select) => { select.value = value; });
		form.requestSubmit();
	});

	// a changed selector marks "Save changes" so unsaved settings are visible
	form.addEventListener('change', (event) => {
		if (event.target.matches('select[name^="prod["]')) document.getElementById('prod-save')?.classList.add('is-dirty');
	});
});
