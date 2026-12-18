<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

/**
 * Pure helpers on the FAQ tree (`questions.<categoryId>.{category, icon, <articleId>: {title, body, slug?, requires?, audience?}}`):
 * slug lookup, gating and the catalog the pages render. No game state in here, so it is unit-testable; FaqService feeds it
 * with the translations, the config gate and the token replacer.
 */
final class FaqCatalog
{
    /**
     * Slugs of the articles that have no `slug` in the translation file (`<category>/<article>` => slug); a `slug` in the file wins.
     * Link targets (help icons, tutorial, L0RA) use these names, so they keep working while the content is being moved.
     */
    public const DEFAULT_SLUGS = [
        '1/1'  => 'first-steps', '1/2' => 'where-to-find-what', '1/3' => 'tutorial-and-achievements', '1/4' => 'other-players-and-bots',
        '2/1'  => 'resources-and-production', '2/2' => 'energy', '2/3' => 'storage-and-protection', '2/4' => 'constructing-buildings',
        '2/5'  => 'planet-fields', '2/6' => 'colonies',
        '3/1'  => 'research', '3/2' => 'technologies',
        '4/1'  => 'sending-a-fleet', '4/2' => 'flight-time-and-fuel', '4/3' => 'missions', '4/4' => 'debris-and-recycling',
        '4/5'  => 'recalling-fleets', '4/6' => 'trader-and-marketplace',
        '5/1'  => 'battles', '5/2' => 'loot', '5/3' => 'wrecks-and-repair-dock', '5/4' => 'defense', '5/5' => 'missiles',
        '5/6'  => 'simulator-and-reports', '5/7' => 'honor-points',
        '6/1'  => 'espionage', '6/2' => 'incoming-fleets',
        '7/1'  => 'moons', '7/2' => 'moon-buildings', '7/3' => 'phalanx', '7/4' => 'jumpgate', '7/5' => 'destroying-moons',
        '8/1'  => 'expeditions', '8/2' => 'expedition-finds',
        '9/1'  => 'alliances', '9/2' => 'alliance-diplomacy', '9/3' => 'acs', '9/4' => 'hold-and-depot', '9/5' => 'buddies',
        '10/1' => 'newbie-protection', '10/2' => 'bash-limit', '10/3' => 'rebuild-protection', '10/4' => 'vacation-mode',
        '10/5' => 'pushing-and-trade-limits',
        '11/1' => 'account-settings', '11/2' => 'inactivity', '11/3' => 'statistics-and-points', '11/4' => 'more-help',
    ];

    /** Characters a slug may consist of (also the route requirement of `/game/faq/{slug}`). */
    public const SLUG_PATTERN = '[a-z][a-z0-9-]*';

    /**
     * The slug of an article: its `slug` field, else the default for its position, else null.
     *
     * @param array<string, mixed> $entry
     */
    public static function slugOf(int $categoryId, int $articleId, array $entry): ?string
    {
        $slug = $entry['slug'] ?? self::DEFAULT_SLUGS[$categoryId . '/' . $articleId] ?? null;

        return is_string($slug) && preg_match('/^' . self::SLUG_PATTERN . '$/', $slug) === 1 ? $slug : null;
    }

    /**
     * Light index of all linkable articles, without bodies and without gating: slug => position and metadata. This is what
     * FaqService caches per language build, so pages outside the FAQ never load the article texts.
     *
     * @param array<mixed> $questions the `questions` tree
     * @return array<string, array{category: int, id: int, audience: string, requires: mixed}>
     */
    public static function rawIndex(array $questions): array
    {
        $index = [];
        foreach (self::articles($questions) as [$categoryId, $articleId, $entry]) {
            $slug = self::slugOf($categoryId, $articleId, $entry);
            if ($slug !== null && !isset($index[$slug])) {
                $index[$slug] = [
                    'category' => $categoryId,
                    'id'       => $articleId,
                    'audience' => (string) ($entry['audience'] ?? ''),
                    'requires' => $entry['requires'] ?? null,
                ];
            }
        }

        return $index;
    }

    /**
     * The articles of a raw index that pass the gate.
     *
     * @param array<string, array{category: int, id: int, audience: string, requires: mixed}> $raw
     * @param callable(mixed): bool $allowed gate for a `requires` value
     * @return array<string, array{category: int, id: int, audience: string}>
     */
    public static function gateIndex(array $raw, callable $allowed): array
    {
        $index = [];
        foreach ($raw as $slug => $info) {
            if ($allowed($info['requires'])) {
                $index[$slug] = [
                    'category' => $info['category'],
                    'id'       => $info['id'],
                    'audience' => $info['audience'],
                ];
            }
        }

        return $index;
    }

    /**
     * Light index of all visible articles, without bodies: slug => position and metadata.
     *
     * @param array<mixed> $questions the `questions` tree
     * @param callable(mixed): bool $allowed gate for a `requires` value
     * @return array<string, array{category: int, id: int, audience: string}>
     */
    public static function slugIndex(array $questions, callable $allowed): array
    {
        return self::gateIndex(self::rawIndex($questions), $allowed);
    }

    /**
     * Ordered list of categories with their visible articles.
     *
     * @param array<mixed> $questions the `questions` tree
     * @param callable(mixed): bool $allowed gate for a `requires` value
     * @param callable(string): string $render token replacer applied to titles and bodies
     * @return list<array{id: int, name: string, icon: string, entries: list<array{id: int, slug: ?string, audience: string, title: string, body: string, text: string, toc: list<array{id: string, title: string}>}>}>
     */
    public static function build(array $questions, callable $allowed, callable $render): array
    {
        $catalog = [];
        foreach ($questions as $categoryId => $category) {
            if (!is_numeric($categoryId) || !is_array($category)) {
                continue;
            }
            $entries = [];
            foreach ($category as $articleId => $entry) {
                if (!self::isArticle($articleId, $entry) || !$allowed($entry['requires'] ?? null)) {
                    continue;
                }
                $entries[(int) $articleId] = self::entryData((int) $categoryId, (int) $articleId, $entry, $render);
            }
            if ($entries === []) {
                continue;
            }
            ksort($entries);
            $icon = (string) ($category['icon'] ?? '');
            $catalog[(int) $categoryId] = [
                'id'      => (int) $categoryId,
                'name'    => (string) ($category['category'] ?? ''),
                'icon'    => preg_match('/^[a-z0-9-]+$/', $icon) ? $icon : 'circle-help',
                'entries' => array_values($entries),
            ];
        }
        ksort($catalog);

        return array_values($catalog);
    }

    /**
     * Position of an article by slug in a built catalog.
     *
     * @param list<array{id: int, entries: list<array{id: int, slug: ?string}>}> $catalog
     * @return array{category: int, id: int}|null
     */
    public static function locate(array $catalog, string $slug): ?array
    {
        foreach ($catalog as $category) {
            foreach ($category['entries'] as $entry) {
                if ($entry['slug'] === $slug) {
                    return ['category' => $category['id'], 'id' => $entry['id']];
                }
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $questions
     * @return \Generator<int, array{0: int, 1: int, 2: array<string, mixed>}>
     */
    private static function articles(array $questions): \Generator
    {
        foreach ($questions as $categoryId => $category) {
            if (!is_numeric($categoryId) || !is_array($category)) {
                continue;
            }
            foreach ($category as $articleId => $entry) {
                if (self::isArticle($articleId, $entry)) {
                    yield [(int) $categoryId, (int) $articleId, $entry];
                }
            }
        }
    }

    /** @phpstan-assert-if-true array<string, mixed> $entry */
    private static function isArticle(mixed $articleId, mixed $entry): bool
    {
        return is_numeric($articleId) && is_array($entry) && isset($entry['title'], $entry['body']);
    }

    /**
     * One article with its table of contents (h2 headings) and a plain-text copy for the search.
     *
     * @param array<string, mixed> $entry
     * @param callable(string): string $render
     * @return array{id: int, slug: ?string, audience: string, title: string, body: string, text: string, toc: list<array{id: string, title: string}>}
     */
    private static function entryData(int $categoryId, int $articleId, array $entry, callable $render): array
    {
        $body = $render((string) $entry['body']);
        $toc = [];
        if (preg_match_all('~<h2 id="([A-Za-z0-9_-]+)">(.*?)</h2>~s', $body, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $toc[] = [
                    'id'    => $match[1],
                    'title' => trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
                ];
            }
        }
        $text = str_replace(['</p>', '</li>', '</h2>', '</tr>', '</td>', '</th>', '<br>', '<br />'], ' ', $body);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return [
            'id'       => $articleId,
            'slug'     => self::slugOf($categoryId, $articleId, $entry),
            'audience' => (string) ($entry['audience'] ?? ''),
            'title'    => $render((string) $entry['title']),
            'body'     => $body,
            'text'     => trim((string) preg_replace('/\s+/u', ' ', $text)),
            'toc'      => $toc,
        ];
    }
}
