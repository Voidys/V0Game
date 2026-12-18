<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Game\Core\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeAllowlistTest extends TestCase
{
    public function testUnknownAndTraversalThemesAreRefused(): void
    {
        $theme = new Theme();
        $before = $theme->getImageThemeName();

        $this->assertFalse($theme->setUserTheme('../theme/nova'));
        $this->assertFalse($theme->setUserTheme('nope'));
        $this->assertSame($before, $theme->getImageThemeName());
    }

    public function testCssDisabledThemeKeepsTheDefaultCss(): void
    {
        $theme = new Theme();
        $this->assertArrayHasKey('community', Theme::getAvailableImageThemes());
        $this->assertArrayNotHasKey('community', Theme::getAvailableCssThemes());

        $theme->setUserTheme('community', 'community');

        $this->assertSame('community', $theme->getImageThemeName());
        $this->assertSame(DEFAULT_THEME, $theme->getCssThemeName());
    }
}
