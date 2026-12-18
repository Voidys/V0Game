<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Unit\Game\Faq;

use App\Game\Faq\FaqCatalog;
use App\Game\Faq\FaqGate;
use PHPUnit\Framework\TestCase;

/** Slugs, gating by `requires`, the catalog shape (toc, plain text, audience) and the slug lookup. */
final class FaqCatalogTest extends TestCase
{
    /** @return array<mixed> */
    private function tree(): array
    {
        return [
            '1' => [
                'category' => 'Start',
                'icon'     => 'rocket',
                '1'        => [
                    'title'    => 'First',
                    'body'     => '<h2 id="a">Alpha</h2><p>Hello {v:x}</p>',
                    'slug'     => 'first-week',
                    'audience' => 'beginner',
                ],
                '2' => ['title' => 'Second', 'body' => '<p>Body</p>'],
                '3' => [
                    'title'    => 'Relics',
                    'body'     => '<p>R</p>',
                    'slug'     => 'relics',
                    'requires' => 'relics_enabled',
                ],
            ],
            '2' => [
                'category' => 'Only hidden',
                'icon'     => 'x y',
                '1'        => [
                    'title'    => 'Chat',
                    'body'     => '<p>C</p>',
                    'slug'     => 'chat',
                    'requires' => 'module:MODULE_CHAT',
                ],
            ],
            'junk' => 'x',
        ];
    }

    private function gate(bool $relics, bool $chat): FaqGate
    {
        return new FaqGate(
            static fn(string $key): mixed => $key === 'relics_enabled' ? ($relics ? '1' : '0') : null,
            static fn(string $name): ?int => $name === 'MODULE_CHAT' ? 7 : null,
            static fn(int $id): bool => $id === 7 && $chat,
        );
    }

    public function testSlugFieldWinsOverTheDefaultAndInvalidSlugsAreDropped(): void
    {
        $this->assertSame('first-week', FaqCatalog::slugOf(1, 1, ['slug' => 'first-week']));
        $this->assertSame('first-steps', FaqCatalog::slugOf(1, 1, []), 'default for the known position');
        $this->assertNull(FaqCatalog::slugOf(99, 1, []));
        $this->assertNull(FaqCatalog::slugOf(1, 1, ['slug' => 'Bad Slug!']));
    }

    public function testIndexListsOnlyArticlesThatPassTheGate(): void
    {
        $open = FaqCatalog::slugIndex($this->tree(), $this->gate(true, true)->allows(...));
        $this->assertSame(['first-week', 'where-to-find-what', 'relics', 'chat'], array_keys($open));
        $this->assertSame(['category' => 1, 'id' => 1, 'audience' => 'beginner'], $open['first-week']);

        $closed = FaqCatalog::slugIndex($this->tree(), $this->gate(false, false)->allows(...));
        $this->assertSame(['first-week', 'where-to-find-what'], array_keys($closed), 'hidden articles are not linkable; 1/2 has its default slug');
    }

    public function testBuildDropsHiddenArticlesAndEmptyCategories(): void
    {
        $catalog = FaqCatalog::build($this->tree(), $this->gate(false, false)->allows(...), static fn(string $t): string => str_replace('{v:x}', '42', $t));
        $this->assertCount(1, $catalog);
        $this->assertSame([1, 2], array_column($catalog[0]['entries'], 'id'));
        $first = $catalog[0]['entries'][0];
        $this->assertSame('first-week', $first['slug']);
        $this->assertSame('beginner', $first['audience']);
        $this->assertStringContainsString('Hello 42', $first['body']);
        $this->assertSame('Alpha Hello 42', $first['text']);
        $this->assertSame([['id' => 'a', 'title' => 'Alpha']], $first['toc']);

        $full = FaqCatalog::build($this->tree(), $this->gate(true, true)->allows(...), static fn(string $t): string => $t);
        $this->assertSame(['circle-help'], [$full[1]['icon']], 'an invalid icon falls back');
        $this->assertSame(['category' => 1, 'id' => 3], FaqCatalog::locate($full, 'relics'));
        $this->assertNull(FaqCatalog::locate($catalog, 'relics'), 'direct URL of a hidden article does not resolve');
    }

    public function testEveryDefaultSlugIsUniqueAndValid(): void
    {
        $slugs = array_values(FaqCatalog::DEFAULT_SLUGS);
        $this->assertSame($slugs, array_values(array_unique($slugs)));
        foreach ($slugs as $slug) {
            $this->assertMatchesRegularExpression('/^' . FaqCatalog::SLUG_PATTERN . '$/', $slug);
        }
    }
}
