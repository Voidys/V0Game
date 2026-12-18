<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Faq;

use App\Game\Core\ConfigRegistry;
use App\Game\Cache\Resource\PhpArrayFile;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Game\Core\ViewHelpers;

/**
 * The FAQ for the running request: the article catalog of the player's language (English fills the gaps) with gating by
 * universe settings and modules and live `{v:...}` values, the slug resolver, the help-link lookups and the start page
 * data (beginner check and first-week checklist). The pure parts are FaqCatalog, FaqGate, FaqTokens and FaqChecklist.
 */
final class FaqService
{
    /** @var array<mixed>|null */
    private ?array $questions = null;
    /** @var array<string, array{category: int, id: int, audience: string}>|null */
    private ?array $slugs = null;
    /** @var list<array<string, mixed>>|null */
    private ?array $catalog = null;

    public function __construct(
        private readonly Database       $db,
        private readonly ConfigRegistry $configs,
        private readonly Singleton      $state,
    ) {}

    /**
     * The visible articles by slug without their bodies (cheap; used by help links). The slug index of the English texts
     * (slug, position and `requires` live there only) is cached in the game cache, so normal pages never load the FAQ texts;
     * it is rebuilt when the language pack it came from changes or the cache is cleared.
     *
     * @return array<string, array{category: int, id: int, audience: string}>
     */
    private function slugs(): array
    {
        return $this->slugs ??= FaqCatalog::gateIndex($this->rawIndex(), $this->gate()->allows(...));
    }

    /** @return array<string, array{category: int, id: int, audience: string, requires: mixed}> */
    private function rawIndex(): array
    {
        $cache = $this->state->runtime->cachePath;
        $pack = $cache . 'languages/en-FAQ';
        $stamp = (int) @filemtime($pack) . ':' . (int) @filesize($pack);
        $file = $cache . 'faq-slugs';
        $stored = PhpArrayFile::read($file);
        if ($stored !== null && ($stored['stamp'] ?? null) === $stamp && is_array($stored['index'] ?? null)) {
            return $stored['index'];
        }
        $english = PhpArrayFile::read($pack)['questions'] ?? null;
        if (!is_array($english)) {
            $this->questions();
            $english = PhpArrayFile::read($pack)['questions'] ?? $this->questions();
        }
        $index = FaqCatalog::rawIndex($english);
        $stamp = (int) @filemtime($pack) . ':' . (int) @filesize($pack);
        PhpArrayFile::write($file, ['stamp' => $stamp, 'index' => $index]);

        return $index;
    }

    /**
     * Where a slug lives: category and article id; null when the article does not exist or is hidden in this universe.
     *
     * @return array{category: int, id: int}|null
     */
    public function resolve(string $slug): ?array
    {
        $found = $this->slugs()[$slug] ?? null;

        return $found === null ? null : ['category' => $found['category'], 'id' => $found['id']];
    }

    /**
     * The article behind a page of the game (help icon): slug and anchor, null when unmapped or the article is not available.
     *
     * @return array{slug: string, anchor: ?string}|null
     */
    public function helpFor(string $route, ?string $kind = null): ?array
    {
        $map = FaqLinks::forRoute($route, $kind);

        return $map !== null && $this->resolve($map[0]) !== null ? [
            'slug'   => $map[0],
            'anchor' => $map[1] ?? null,
        ] : null;
    }

    /** Slug of the article for a tutorial step, null when unmapped or not available. */
    public function tutorialSlug(string $stepKey): ?string
    {
        $slug = FaqLinks::TUTORIAL[$stepKey] ?? null;

        return $slug !== null && $this->resolve($slug) !== null ? $slug : null;
    }

    /** Slug of the article for a L0RA topic, null when unmapped or not available. */
    public function l0raSlug(string $topic): ?string
    {
        $slug = FaqLinks::L0RA[$topic] ?? null;

        return $slug !== null && $this->resolve($slug) !== null ? $slug : null;
    }

    /**
     * A text of the always-loaded INGAME domain (help link labels), with a fallback; never loads the FAQ.
     */
    public function label(string $key, string $fallback): string
    {
        $value = $this->state->LNG[$key];

        return is_string($value) && $value !== $key ? $value : $fallback;
    }

    /**
     * A translated FAQ text (loads the FAQ domain); null while the key does not exist (content may land after the engine).
     */
    public function text(string $key): ?string
    {
        $this->questions();
        $value = $this->state->LNG[$key];

        return is_string($value) && $value !== $key ? $value : null;
    }

    /**
     * The full catalog (categories with the visible articles, tokens replaced).
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->catalog ??= FaqCatalog::build($this->questions(), $this->gate()->allows(...), $this->tokens()->replace(...));
    }

    /**
     * The `questions` tree: the player's language over English.
     *
     * @return array<mixed>
     */
    private function questions(): array
    {
        if ($this->questions === null) {
            $LNG = $this->state->LNG;
            $LNG->includeData(['FAQ']);
            $questions = $LNG['questions'];
            $this->questions = is_array($questions) ? $questions : [];
        }

        return $this->questions;
    }

    /** Gate over the current universe's settings and modules. */
    public function gate(): FaqGate
    {
        $config = $this->configs->get();

        return new FaqGate(
            static fn(string $key): mixed => $config->$key ?? null,
            static fn(string $name): ?int => defined($name) && is_int(constant($name)) ? constant($name) : null,
            static fn(int $id): bool => (int) (($config->moduls ?? [])[$id] ?? 0) === 1,
        );
    }

    /** Token replacer over the current universe, numbers in the player's notation. */
    public function tokens(): FaqTokens
    {
        $config = $this->configs->get();
        $helpers = new ViewHelpers($this->db, $this->configs, $this->state);

        return new FaqTokens(
            static fn(string $key): mixed => $config->$key ?? null,
            static fn(float $value, int $decimals): string => (string) $helpers->prettyNumber($value, $decimals),
        );
    }

    /** Whether the start page opens by default: newbie protection still holds or the account is younger than a week. */
    public function isBeginner(): bool
    {
        $user = $this->state->USER;
        $config = $this->configs->get();

        return FaqChecklist::isBeginner(
            $this->state->runtime->timestamp,
            (int) ($user['register_time'] ?? 0),
            (int) $this->db->selectSingle('SELECT `total_points` FROM %%STATPOINTS%% WHERE `id_owner` = :owner AND `stat_type` = 1;', [':owner' => (int) ($user['id'] ?? 0)], 'total_points'),
            !empty($config->noob_protection),
            (int) ($config->noob_protection_time ?? 0),
        );
    }

    /**
     * The first-week checklist with the state of the player's main planet and account.
     *
     * @return list<array{key: string, done: bool, have: int, need: int}>
     */
    public function checklist(): array
    {
        $user = $this->state->USER;
        $elements = $this->state->elementCatalog;
        $planet = $this->db->selectSingle('SELECT * FROM %%PLANETS%% WHERE `id` = :id AND `id_owner` = :owner;', [
            ':id'    => (int) ($user['id_planet'] ?? 0),
            ':owner' => (int) ($user['id'] ?? 0),
        ]);
        $planet = is_array($planet) ? $planet : [];
        $levels = [];
        foreach (FaqChecklist::elementIds() as $id) {
            if ($elements->has($id)) {
                $column = $elements->column($id);
                $levels[$id] = (int) ($planet[$column] ?? $user[$column] ?? 0);
            }
        }
        $planets = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS n FROM %%PLANETS%% WHERE `id_owner` = :owner AND `planet_type` = 1 AND `destruyed` = 0;',
            [':owner' => (int) ($user['id'] ?? 0)],
            'n',
        );

        return FaqChecklist::evaluate($levels, $planets, (int) ($user['ally_id'] ?? 0) > 0);
    }
}
