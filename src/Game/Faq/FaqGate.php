<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

/**
 * The `requires` field of a FAQ article: a universe config flag (`relics_enabled`), a game module (`module:MODULE_CHAT`)
 * or a list of these (all must hold). The checks read through two closures, so the gate is testable without a universe.
 */
final class FaqGate
{
    /**
     * @param \Closure(string): mixed $setting reads a universe config value (null when unset)
     * @param \Closure(string): ?int $module module constant name => module id (null when no such module)
     * @param \Closure(int): bool $moduleOn module id => switched on
     */
    public function __construct(
        private readonly \Closure $setting,
        private readonly \Closure $module,
        private readonly \Closure $moduleOn,
    ) {}

    /** True when the article may be shown (no requirement, or every requirement holds). */
    public function allows(mixed $requires): bool
    {
        if ($requires === null || $requires === '' || $requires === []) {
            return true;
        }
        if (is_array($requires)) {
            foreach ($requires as $one) {
                if (!$this->allows($one)) {
                    return false;
                }
            }

            return true;
        }
        if (!is_string($requires)) {
            return false;
        }
        if (str_starts_with($requires, 'module:')) {
            $id = ($this->module)(substr($requires, 7));

            return $id !== null && ($this->moduleOn)($id);
        }
        $value = ($this->setting)($requires);

        return $value !== null && $value !== '' && $value !== '0' && $value !== 0 && $value !== false && (float) $value !== 0.0;
    }
}
