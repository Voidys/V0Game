<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Game\Achievements\AchievementProgress;
use App\Game\AdvancedStats\AdvancedStatsEnum;
use PHPUnit\Framework\TestCase;

/** Mapping of counter based achievements to the player's counter values. */
final class AchievementProgressTest extends TestCase
{
    public function testMissingCountersGiveZeroProgress(): void
    {
        $progress = AchievementProgress::fromStats([]);

        $this->assertSame(['current' => 0, 'target' => 1000, 'ratio' => 0.0], $progress[81]);
        $this->assertSame(1000000000, $progress[74]['target']);
    }

    public function testSumOfSeveralCountersIsCappedAtTheTarget(): void
    {
        $progress = AchievementProgress::fromStats([
            'raided_metal'     => 600000000.0,
            'raided_crystal'   => 100000000,
            'raided_deuterium' => 100000000,
        ]);
        $this->assertSame(800000000, $progress[74]['current']);
        $this->assertSame(0.8, $progress[74]['ratio']);

        $over = AchievementProgress::fromStats(['expo_count' => 5000]);
        $this->assertSame(['current' => 1000, 'target' => 1000, 'ratio' => 1.0], $over[81]);
    }

    public function testNegativeAndFractionalValuesAreClamped(): void
    {
        $progress = AchievementProgress::fromStats(['honorpoints' => -50, 'acs_wins' => 12.9]);

        $this->assertSame(0, $progress[77]['current']);
        $this->assertSame(12, $progress[79]['current']);
        $this->assertSame(0.48, $progress[79]['ratio']);
    }

    public function testFirstExpeditionMarkersAreCountedNotSummed(): void
    {
        $progress = AchievementProgress::fromStats([
            'first_expo_black_hole'    => 1700000000,
            'first_expo_nothing'       => 1700000500,
            'first_expo_pirates_small' => 0,
        ]);

        $this->assertSame(2, $progress[80]['current']);
        $this->assertSame(count(array_filter(AdvancedStatsEnum::cases(), static fn($c): bool => str_starts_with($c->name, 'FIRST_EXPO_'))), $progress[80]['target']);
    }

    public function testEveryRuleReferencesRealCounters(): void
    {
        foreach (AchievementProgress::rules() as $id => $rule) {
            $this->assertNotEmpty($rule['keys'], "achievement $id has counters");
            $this->assertGreaterThan(0, $rule['target']);
        }
    }
}
