/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qs, qsa } from '../app/core.js';
import { onPage } from '../app/page.js';

/**
 * Density switch of the build pages (buildings, research, hangar, defense): cards or one compact row per item.
 * The segmented control [data-density-toggle] in the page header sets data-density="cards|list" on <main class="content">
 * (page.css reads it) and the choice is remembered in localStorage for all three pages.
 */
const KEY = 'v0game_build_density';

/** The saved mode; anything but "list" means cards. */
function saved() {
    try {
        return window.localStorage.getItem(KEY) === 'list' ? 'list' : 'cards';
    } catch {
        return 'cards';
    }
}

onPage(import.meta.url, () => {
    const toggle = qs('[data-density-toggle]');
    const scope = qs('main.content');
    if (!toggle || !scope) {
        return;
    }
    const apply = (mode) => {
        scope.dataset.density = mode;
        qsa('[data-density]', toggle).forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.density === mode));
            button.classList.toggle('selected', button.dataset.density === mode);
        });
    };
    const onClick = (event) => {
        const button = event.target instanceof Element ? event.target.closest('[data-density]') : null;
        if (!button) {
            return;
        }
        try {
            window.localStorage.setItem(KEY, button.dataset.density);
        } catch {
            // storage unavailable: the mode holds for this page only
        }
        apply(button.dataset.density);
    };
    toggle.addEventListener('click', onClick);
    apply(saved());
    return () => {
        toggle.removeEventListener('click', onClick);
        delete scope.dataset.density;
    };
});
