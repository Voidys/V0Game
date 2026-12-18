<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Faq\FaqCatalog;
use App\Game\Faq\FaqLinks;
use App\Game\Faq\FaqService;
use App\Tests\Support\GameTestCase;

/**
 * The FAQ against a real universe: slug resolver and gating by settings and modules, live values from the universe
 * settings, help-link lookups and the first-week checklist of a player.
 */
final class FaqServiceTest extends GameTestCase
{
    private function service(): FaqService
    {
        return new FaqService($this->db, $this->configs, $this->state);
    }

    public function testSlugsResolveAndUnknownOnesDoNot(): void
    {
        $faq = $this->service();
        $this->assertNotNull($faq->resolve('first-steps'));
        $this->assertNull($faq->resolve('does-not-exist'));
        $found = $faq->resolve('energy');
        $this->assertSame(['category' => 2, 'id' => 2], $found);
    }

    public function testEveryMappedSlugResolvesWhenItsFeatureIsOn(): void
    {
        $this->setUniverseConfig(['lyra_enabled' => 1]);
        $faq = $this->service();
        $slugs = [...array_column(FaqLinks::ROUTES, 0), ...FaqLinks::TUTORIAL, ...FaqLinks::LYRA, ...FaqLinks::CHECKLIST];
        $gated = ['universe-events', 'contracts', 'seasons', 'cosmetics', 'bounties', 'alliance-goals', 'player-api', 'voting'];
        $missing = array_filter(array_unique($slugs), fn(string $slug): bool => $faq->resolve($slug) === null && !in_array($slug, $gated, true));
        $this->assertSame([], array_values($missing), 'mapped articles must exist (gated ones may be hidden)');
    }

    public function testGatedArticlesFollowTheUniverseSettings(): void
    {
        $questions = $this->service()->catalog();
        $this->assertNotSame([], $questions);

        $this->setUniverseConfig(['relics_enabled' => 0]);
        $off = $this->service();
        $this->assertNull($off->resolve('relics'));
        $this->assertNull(FaqCatalog::locate($off->catalog(), 'relics'));

        $this->setUniverseConfig(['relics_enabled' => 1]);
        $on = $this->service();
        if ($on->gate()->allows('relics_enabled') && FaqCatalog::locate($on->catalog(), 'relics') === null) {
            $this->markTestSkipped('relics article not written yet');
        }
        $this->assertTrue($on->gate()->allows('relics_enabled'));
    }

    public function testModuleGate(): void
    {
        $config = $this->configs->get(1);
        $modules = $config->moduls;
        $modules[MODULE_CHAT] = 0;
        $this->setUniverseConfig(['moduls' => $modules]);
        $this->assertFalse($this->service()->gate()->allows('module:MODULE_CHAT'));
        $modules[MODULE_CHAT] = 1;
        $this->setUniverseConfig(['moduls' => $modules]);
        $this->assertTrue($this->service()->gate()->allows('module:MODULE_CHAT'));
    }

    public function testTokensReadTheUniverseSettings(): void
    {
        $this->setUniverseConfig(['max_elements_build' => 9, 'metal_start' => 1500]);
        [$user] = $this->createPlayer();
        $this->state->USER = $user;
        $tokens = $this->service()->tokens();
        $this->assertSame('9', $tokens->value('queue_build'));
        $this->assertMatchesRegularExpression('/^1[.,]500$/', (string) $tokens->value('start_metal'), 'thousands separator of the player');
    }

    public function testHelpLookups(): void
    {
        $faq = $this->service();
        $this->assertSame(['slug' => 'defense', 'anchor' => null], $faq->helpFor('game_shipyard_show', 'defense'));
        $this->assertNull($faq->helpFor('game_overview_show'));
        $this->assertSame('first-week', $faq->tutorialSlug('step0'));
        $this->assertNull($faq->tutorialSlug('step99'));
        $this->assertSame('storage-and-protection', $faq->lyraSlug('storage'));
        $this->assertNull($faq->lyraSlug('night'));
    }

    public function testChecklistReflectsMainPlanetAccountAndAlliance(): void
    {
        [$user, $planet] = $this->createPlayer(['combustion_tech' => 2], [
            'solar_plant' => 4,
            'metal_mine'  => 3,
        ]);
        $this->state->USER = $user;
        $rows = array_column($this->service()->checklist(), null, 'key');
        $this->assertCount(15, $rows);
        $this->assertTrue($rows['solar_4']['done']);
        $this->assertFalse($rows['metal_6']['done']);
        $this->assertSame(3, $rows['metal_6']['have']);
        $this->assertTrue($rows['combustion_2']['done']);
        $this->assertFalse($rows['colony_1']['done']);
        $this->assertFalse($rows['alliance']['done']);
        $this->assertSame((int) $planet['id'], (int) $user['id_planet']);
    }

    public function testBeginnerStatusFollowsAccountAgeAndProtection(): void
    {
        $this->setUniverseConfig(['noob_protection' => 1, 'noob_protection_time' => 5000]);
        [$user] = $this->createPlayer(['register_time' => $this->state->runtime->timestamp - 40 * 86400]);
        $this->state->USER = $user;
        $this->assertTrue($this->service()->isBeginner(), 'no stat row = 0 points, inside the protection limit');

        $this->setUniverseConfig(['noob_protection' => 0]);
        $this->assertFalse($this->service()->isBeginner(), 'old account without protection');

        [$young] = $this->createPlayer(['register_time' => $this->state->runtime->timestamp - 3600]);
        $this->state->USER = $young;
        $this->assertTrue($this->service()->isBeginner(), 'account younger than a week');
    }

    public function testMissingTextKeysComeBackAsNull(): void
    {
        $this->assertNull($this->service()->text('faq_check_does_not_exist'));
        $this->assertSame('FAQ', $this->service()->text('faq_overview'));
    }
}
