<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Bots\BotActions;
use App\Game\Bots\BotBrain;
use App\Game\Bots\BotLogistics;
use App\Game\Bots\BotPersona;
use App\Game\Bots\BotProfiles;
use App\Game\Bots\Raid\BotRaids;
use App\Game\Bots\Raid\BotRecycling;
use App\Tests\Support\GameTestCase;

/**
 * Bots and the separately switchable game modules: a module that is off is neither used (hard refusal in BotActions) nor planned
 * for (no candidates, no queries), and the units that only serve an off module (probes, recyclers, missiles, defense) are not
 * built, so the resources go where players can still compete.
 */
final class BotModulesTest extends GameTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUniverseConfig(['bots_raids_enabled' => 1, 'noob_protection' => 0]);
    }

    /** @param array<int, int> $states module id => state */
    private function modules(array $states): void
    {
        $config = $this->configs->get(1);
        $config->moduls = $states + (array) $config->moduls;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} a developed bot with a lab, shipyard, silo and full stores */
    private function bot(): array
    {
        $r = $this->elements()->columnMap();
        [$u, $p] = $this->createPlayer(
            [
                'computer_tech'      => 6,
                'spy_tech'           => 4,
                'combustion_tech'    => 4,
                'impulse_motor_tech' => 3,
                'energy_tech'        => 4,
                'laser_tech'         => 6,
                'military_tech'      => 2,
                'shield_tech'        => 2,
            ],
            [
                'galaxy'    => 7, 'system' => 40, 'planet' => 8,
                $r[1]       => 12, $r[2] => 10, $r[3] => 8, $r[4] => 14, $r[14] => 4, $r[21] => 6, $r[31] => 5, $r[SILO] => 4,
                'metal'     => 900000, 'crystal' => 900000, 'deuterium' => 400000,
                'metal_max' => 2000000, 'crystal_max' => 2000000, 'deuterium_max' => 2000000,
            ],
        );
        $this->db->insert('INSERT INTO %%BOT_PLAYERS%% SET user_id = :u, universe = 1, profile_id = 4, skill = 0.9, personality = :p, created_at = :t;', [
            ':u' => $u['id'],
            ':p' => '{}',
            ':t' => time() - 86400,
        ]);

        return [$u, $p];
    }

    /** @param array<string, mixed> $bot */
    private function ctx(array $bot): BotActions
    {
        $ctx = new BotActions(1, $this->db, $this->configs, $this->state, self::container()->get(BotPersona::class));
        $this->assertTrue($ctx->load((int) $bot['id']));

        return $ctx;
    }

    /** @return list<array<string, mixed>> every candidate BotBrain scores for the bot (private candidates(), via reflection) */
    private function candidates(BotActions $ctx): array
    {
        $settings = self::container()->get(BotProfiles::class)->defaults()['lunatic']['settings'];
        $brain = self::container()->get(BotBrain::class);

        return (new \ReflectionMethod($brain, 'candidates'))->invoke($brain, $ctx, $settings, [], 0.9);
    }

    /**
     * @param list<array<string, mixed>> $candidates
     * @return list<int>
     */
    private function elementsOf(array $candidates, string $type): array
    {
        return array_values(array_map(fn(array $c): int => (int) $c['element'], array_filter($candidates, fn(array $c): bool => $c['type'] === $type)));
    }

    public function testAllModulesOnOffersEveryKindOfCandidate(): void
    {
        [$bot] = $this->bot();
        $c = $this->candidates($this->ctx($bot));

        foreach (['build', 'research', 'ship', 'defense'] as $type) {
            $this->assertNotSame([], $this->elementsOf($c, $type), $type);
        }
        $this->assertContains(SHIP_PROBE, $this->elementsOf($c, 'ship'));
    }

    public function testSwitchedOffProductionModulesAreNeitherPlannedNorExecuted(): void
    {
        [$bot, $planet] = $this->bot();
        $this->modules([
            MODULE_BUILDING           => 0,
            MODULE_RESEARCH           => 0,
            MODULE_SHIPYARD_FLEET     => 0,
            MODULE_SHIPYARD_DEFENSIVE => 0,
        ]);
        $ctx = $this->ctx($bot);

        $this->assertSame([], $this->candidates($ctx));
        $pid = (int) $planet['id'];
        $this->assertNull($ctx->build($pid, 1));
        $this->assertNull($ctx->research($pid, 113));
        $this->assertNull($ctx->units($pid, SHIP_LARGE_CARGO, 1));
        $this->assertNull($ctx->units($pid, 401, 1));
    }

    public function testUnitsThatOnlyServeAnOffModuleAreNotBuilt(): void
    {
        [$bot] = $this->bot();
        $this->modules([
            MODULE_MISSION_SPY        => 0, MODULE_MISSION_RECYCLE => 0, MODULE_MISSILEATTACK => 0,
            MODULE_MISSION_ATTACK     => 0, MODULE_MISSION_ACS => 0, MODULE_MISSION_DESTROY => 0,
            MODULE_MISSION_EXPEDITION => 0,
        ]);
        $c = $this->candidates($this->ctx($bot));
        $ships = $this->elementsOf($c, 'ship');

        foreach ([SHIP_PROBE, SHIP_RECYCLER, INTERPLANETARY_MISSILE, 204, 205, 206, 207] as $useless) {
            $this->assertNotContains($useless, $ships, 'ship ' . $useless);
        }
        $this->assertSame([], $this->elementsOf($c, 'defense'), 'nobody can hit a planet: no defense');
        $this->assertContains(SHIP_SMALL_CARGO, $ships, 'cargos still move resources');
        $this->assertNotContains(SILO, $this->elementsOf($c, 'build'));
    }

    public function testRaidsNeedAttackAndSpyAndFleetWatchNeedsAttacks(): void
    {
        $raids = self::container()->get(BotRaids::class);
        $this->assertTrue($raids->enabled(1));
        $this->modules([MODULE_MISSION_SPY => 0]);
        $this->assertFalse($raids->enabled(1), 'no spy reports, no raids');
        $this->modules([MODULE_MISSION_SPY => 1, MODULE_MISSION_ATTACK => 0]);
        $this->assertFalse($raids->enabled(1));

        [$bot] = $this->bot();
        $this->modules([MODULE_MISSION_ACS => 0, MODULE_MISSION_DESTROY => 0]);
        $ctx = $this->ctx($bot);
        $personality = [];
        $queries = $this->db->getQueryCounter();
        $this->assertSame(0, self::container()->get(BotLogistics::class)->threats($ctx, [], $personality, time()));
        $this->assertSame($queries, $this->db->getQueryCounter(), 'no fleet queries when nobody can attack');
    }

    public function testLogisticsAndRecyclingRespectTheirMissions(): void
    {
        [$bot, $planet] = $this->bot();
        $this->modules([MODULE_MISSION_TRANSPORT => 0, MODULE_MISSION_RECYCLE => 0]);
        $ctx = $this->ctx($bot);
        $goal = ['type' => 'build', 'element' => 1, 'planet' => (int) $planet['id'], 'cost' => [
            901 => 9000000,
            902 => 0,
            903 => 0,
        ]];

        $this->assertNull(self::container()->get(BotLogistics::class)->consolidate($ctx, $goal));
        $personality = [];
        $this->assertSame(0, self::container()->get(BotRecycling::class)->play($ctx, ['recycle_chance' => 100], $personality, time()));
        $this->assertArrayNotHasKey('_rec', $personality, 'recycling is not even started');
    }
}
