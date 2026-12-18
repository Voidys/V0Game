<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Lyra;

use App\Game\Lyra\LyraCategories;
use PHPUnit\Framework\TestCase;

/** Category bit flags, the presets and the shapes of the settings form. */
final class LyraCategoriesTest extends TestCase
{
    public function testBitsAreDistinctPowersOfTwo(): void
    {
        $bits = array_values(LyraCategories::all());
        $this->assertCount(12, $bits);
        $this->assertSame($bits, array_values(array_unique($bits)));
        foreach ($bits as $bit) {
            $this->assertSame(0, $bit & ($bit - 1));
        }
        $this->assertSame(4095, LyraCategories::everything());
    }

    public function testPresetsFollowTheContract(): void
    {
        $presets = LyraCategories::presets();
        $this->assertSame(0, $presets['off']);
        $this->assertSame(2559, $presets['balanced']);
        $this->assertSame(LyraCategories::MASK_BALANCED, $presets['balanced']);
        $this->assertSame(1 | 2 | 4 | 8 | 16 | 32 | 64 | 2048, $presets['informative']);
        $this->assertSame(1 | 2 | 128 | 256 | 512 | 1024, $presets['chatty']);
        $this->assertSame(4095, $presets['everything']);
    }

    public function testPresetOfAMaskAndCustom(): void
    {
        $this->assertSame('balanced', LyraCategories::presetOf(2559));
        $this->assertSame('off', LyraCategories::presetOf(0));
        $this->assertSame('custom', LyraCategories::presetOf(3));
    }

    public function testMaskFromTickedKeysIgnoresUnknownOnes(): void
    {
        $this->assertSame(1 | 128, LyraCategories::maskOf(['threats', 'reactions', 'bogus', '']));
        $this->assertSame(0, LyraCategories::maskOf([]));
    }

    public function testCleanDropsUnknownBits(): void
    {
        $this->assertSame(4095, LyraCategories::clean(0xFFFF));
        $this->assertTrue(LyraCategories::has(2559, 'combat'));
        $this->assertFalse(LyraCategories::has(2559, 'random'));
        $this->assertFalse(LyraCategories::has(2559, 'bogus'));
    }

    public function testGapMustBeOneOfTheChoices(): void
    {
        $this->assertSame(20, LyraCategories::cleanGap(20));
        $this->assertSame(10, LyraCategories::cleanGap(7));
        $this->assertSame(10, LyraCategories::cleanGap(0));
    }

    public function testSettingsVarShape(): void
    {
        $var = LyraCategories::settingsVar(2559, 30);
        $this->assertSame(['mask', 'gap', 'preset', 'presets', 'groups', 'gaps'], array_keys($var));
        $this->assertSame('balanced', $var['preset']);
        $this->assertSame(30, $var['gap']);
        $this->assertSame([2, 5, 10, 20, 30, 60], $var['gaps']);
        $this->assertSame(['off', 'informative', 'balanced', 'chatty', 'everything'], array_keys($var['presets']));
        $this->assertSame(['info', 'chatter'], array_keys($var['groups']));
        $this->assertSame(['key' => 'threats', 'bit' => 1, 'checked' => true], $var['groups']['info'][0]);
        $this->assertSame(['reactions', 'smalltalk', 'random', 'idle'], array_column($var['groups']['chatter'], 'key'));
        $this->assertSame([true, true, false, false], array_column($var['groups']['chatter'], 'checked'));
    }
}
