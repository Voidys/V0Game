<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Faq;

use App\Game\Faq\FaqTokens;
use PHPUnit\Framework\TestCase;

/** `{v:name}` replacement: settings, the 2500 = 1x scale, derived values, defaults for missing settings, unknown names. */
final class FaqTokensTest extends TestCase
{
    /** @param array<string, mixed> $config */
    private function tokens(array $config): FaqTokens
    {
        return new FaqTokens(
            static fn(string $key): mixed => $config[$key] ?? null,
            static fn(float $value, int $decimals): string => number_format($value, $decimals, '.', ','),
        );
    }

    public function testDefaultsWhenTheUniverseHasNoSetting(): void
    {
        $tokens = $this->tokens([]);
        $this->assertSame('1', $tokens->value('game_speed'));
        $this->assertSame('500', $tokens->value('start_metal'));
        $this->assertSame('5,000', $tokens->value('noob_points'));
        $this->assertSame('0.5', $tokens->value('planets_per_tech'));
        $this->assertSame('48', $tokens->value('vmode_hours'));
        $this->assertSame('2', $tokens->value('vmode_days'));
        $this->assertSame('1,000', $tokens->value('points_per'));
    }

    public function testSettingsAreScaledAndFormatted(): void
    {
        $tokens = $this->tokens([
            'building_speed'        => 10000,
            'fleet_speed'           => 6250,
            'resource_multiplier'   => '5000',
            'max_elements_build'    => '8',
            'vmode_min_time'        => 86400,
            'noob_protection_multi' => 3.25,
        ]);
        $this->assertSame('4', $tokens->value('speed_building'));
        $this->assertSame('2.5', $tokens->value('speed_fleet'));
        $this->assertSame('2', $tokens->value('speed_resources'));
        $this->assertSame('8', $tokens->value('queue_build'));
        $this->assertSame('24', $tokens->value('vmode_hours'));
        $this->assertSame('3.25', $tokens->value('noob_multi'));
    }

    public function testDerivedValues(): void
    {
        $tokens = $this->tokens([
            'max_initial_planets'    => 1,
            'max_additional_planets' => 11,
            'planets_per_tech'       => 0.5,
        ]);
        $this->assertSame('12', $tokens->value('planets_max'));
        $this->assertSame('2', $tokens->value('astro_per_planet'), 'astrophysics levels per extra planet');
        $this->assertSame('7', $tokens->value('inactive_days'));
        $this->assertSame('28', $tokens->value('inactive_long_days'));
    }

    public function testReplaceInTextAndUnknownTokensStayVisible(): void
    {
        $tokens = $this->tokens(['metal_start' => 1000]);
        $this->assertSame('You start with 1,000 metal; {v:nope} and {x}.', $tokens->replace('You start with {v:start_metal} metal; {v:nope} and {x}.'));
        $this->assertSame('plain', $tokens->replace('plain'));
    }

    public function testEveryNameResolves(): void
    {
        $tokens = $this->tokens([]);
        foreach (FaqTokens::names() as $name) {
            $this->assertNotNull($tokens->value($name), $name);
        }
    }

    public function testTheTranslationFilesOnlyUseKnownTokens(): void
    {
        $known = FaqTokens::names();
        foreach (glob(dirname(__DIR__, 4) . '/translations/faq.*.yaml') ?: [] as $file) {
            preg_match_all('/\{v:([a-z0-9_]+)\}/', (string) file_get_contents($file), $found);
            $this->assertSame([], array_diff($found[1], $known), basename($file));
        }
    }

    public function testEveryInternalFaqLinkOfTheEnglishTextsPointsToAnArticle(): void
    {
        $tree = \Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 4) . '/translations/faq.en.yaml')['questions'];
        $index = \App\Game\Faq\FaqCatalog::rawIndex($tree);
        $text = '';
        array_walk_recursive($tree, static function ($value) use (&$text): void {
            $text .= ' ' . $value;
        });
        preg_match_all('~href="game/faq/([^"#]+)~', $text, $found);
        $this->assertNotEmpty($found[1]);
        foreach (array_unique($found[1]) as $target) {
            if (preg_match('~^(\d+)/(\d+)$~', $target, $m) === 1) {
                $this->assertArrayHasKey((int) $m[2], $tree[$m[1]] ?? [], $target);
            } else {
                $this->assertArrayHasKey($target, $index, 'dead FAQ link ' . $target);
            }
        }
    }
}
