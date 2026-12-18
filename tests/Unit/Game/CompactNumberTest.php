<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Game\Core\ViewHelpers;
use PHPUnit\Framework\TestCase;

/** The one compact number format of Empire and the build cards (compact_number): full below 100,000, then K/M/B-style units. */
final class CompactNumberTest extends TestCase
{
    /** @param array<string, mixed> $user */
    private function helpers(array $user): ViewHelpers
    {
        $state = (new \ReflectionClass(Singleton::class))->newInstanceWithoutConstructor();
        $state->USER = $user + ['lang' => 'en', 'decimal_separator' => 1, 'number_format' => 0];

        return new ViewHelpers(
            (new \ReflectionClass(Database::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(ConfigRegistry::class))->newInstanceWithoutConstructor(),
            $state,
        );
    }

    public function testSmallNumbersStayExact(): void
    {
        $view = $this->helpers([]);
        $this->assertSame('0', $view->compactNumber(0));
        $this->assertSame('99,999', $view->compactNumber(99999));
        $this->assertSame('-915', $view->compactNumber(-915));
    }

    public function testLargeNumbersGetUnitsAndAtMostTwoDecimals(): void
    {
        $view = $this->helpers([]);
        $this->assertSame('100K', $view->compactNumber(100000));
        $this->assertSame('125K', $view->compactNumber(125000));
        $this->assertSame('1.63M', $view->compactNumber(1634000));
        $this->assertSame('25M', $view->compactNumber(25000000));
        $this->assertSame('18.12B', $view->compactNumber(18129487085));
    }

    public function testDecimalSeparatorFollowsTheSetting(): void
    {
        $this->assertSame('1,63M', $this->helpers(['decimal_separator' => 0])->compactNumber(1634000));
    }

    public function testNumberFormatSettingAbbreviatesFromAThousand(): void
    {
        $this->assertSame('1.5K', $this->helpers(['number_format' => 1])->compactNumber(1500));
    }
}
