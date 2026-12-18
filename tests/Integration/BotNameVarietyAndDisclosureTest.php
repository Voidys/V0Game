<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Community\Chat;
use App\Game\Bots\BotDisclosure;
use App\Game\Bots\BotLog;
use App\Game\Bots\BotNameGenerator;
use App\Game\Bots\BotPersona;
use App\Game\Bots\BotRelations;
use App\Game\Bots\BotSettings;
use App\Game\Bots\BotSocialChat;
use App\Game\Bots\Llm\LlmClientFactory;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\Singleton;
use App\Tests\Support\GameTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Bot planet and nickname candidates (dedupe against the universe, avoid list in the prompt) and the AI disclosure marker, with a fake LLM.
 */
final class BotNameVarietyAndDisclosureTest extends GameTestCase
{
    /**
     * @param list<string> $answers answers of consecutive ask() calls (the last one repeats)
     * @param list<string> $prompts collects system and user prompt of every ask() call
     */
    private function persona(array $answers, array &$prompts): BotPersona
    {
        $c = self::container();

        return new class ($c->get(Database::class), $c->get(ConfigRegistry::class), $c->get(Singleton::class), $c->get(LlmClientFactory::class), $c->get(BotLog::class), $c->get(BotNameGenerator::class), $answers, static function (string $p) use (&$prompts): void {
            $prompts[] = $p;
        }) extends BotPersona {
            /** @param list<string> $answers */
            public function __construct(Database $db, ConfigRegistry $configs, Singleton $state, LlmClientFactory $llm, BotLog $botLog, BotNameGenerator $names, private array $answers, private \Closure $onAsk)
            {
                parent::__construct($db, $configs, $state, $llm, $botLog, $names);
            }

            public function ask(int $universe, int $userId, string $system, string $prompt, int $maxTokens = 400): ?string
            {
                ($this->onAsk)($system . "\n" . $prompt);

                return count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? null);
            }
        };
    }

    public function testPlanetNameSkipsUsedCandidatesAndListsExistingNames(): void
    {
        [$owner] = $this->createPlayer();
        $this->db->update('UPDATE %%PLANETS%% SET name = :n WHERE id_owner = :o;', [
            ':n' => 'Nova Prime',
            ':o' => $owner['id'],
        ]);
        $prompts = [];
        $persona = $this->persona(["1. nova prime\n2. \"Bad<b>Name\"\n3. Cinder Quay\n4. Tide Gate"], $prompts);

        $name = $persona->planetName(['user_id' => 0, 'universe' => 1], [
            'tone'     => 'casual',
            'language' => 'en',
            'bio'      => 'x',
        ], true);

        $this->assertSame('Cinder Quay', $name);
        $this->assertStringContainsString('Nova Prime', $prompts[0]);
    }

    public function testPlanetNameFallbackIsNeverADuplicate(): void
    {
        $prompts = [];
        $persona = $this->persona(['nope'], $prompts);
        $reflect = new \ReflectionMethod(BotPersona::class, 'freeLocalPlanetName');
        $seen = [];
        for ($i = 0; $i < 6; ++$i) {
            $name = $reflect->invoke($persona, 1, false);
            $this->assertLessThanOrEqual(20, mb_strlen($name));
            $this->assertArrayNotHasKey(strtolower($name), $seen);
            $seen[strtolower($name)] = true;
            [$o] = $this->createPlayer();
            $this->db->update('UPDATE %%PLANETS%% SET name = :n WHERE id_owner = :o;', [
                ':n' => $name,
                ':o' => $o['id'],
            ]);
        }
    }

    public function testPersonaTakesTheFirstFreeNicknameCandidate(): void
    {
        [$taken] = $this->createPlayer(['username' => 'ShadowStrike']);
        $prompts = [];
        $json = '{"nicknames": ["ShadowStrike", "ab", "Kupferwolf", "Mosskatze"], "bio": "Ich baue Minen.", "tone": "casual", "quirks": ["x"], "age_hint": "30s"}';
        $this->setUniverseConfig(['bots_llm_enabled' => 1]);
        $persona = $this->persona([$json], $prompts);

        $result = $persona->generate(1, ['key' => 'noob']);

        $this->assertSame('Kupferwolf', $result['nickname']);
        $this->assertStringContainsString('ShadowStrike', $prompts[0]);
    }

    public function testSettingDefaultsToMarkedAndNormalizes(): void
    {
        $this->assertSame('marked', BotSettings::defaults()->aiDisclosure);
        $this->assertSame('honest', BotSettings::fromValues(['aiDisclosure' => 'honest'])->aiDisclosure);
        $this->assertSame('marked', BotSettings::fromValues(['aiDisclosure' => 'nonsense'])->aiDisclosure);
    }

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return [
            'marked' => ['marked'],
            'honest' => ['honest'],
            'human'  => ['human'],
        ];
    }

    #[DataProvider('modes')]
    public function testChatLineIsMarkedOnlyForLlmTextAndOnlyInMarkedMode(string $mode): void
    {
        $c = self::container();
        [$bot] = $this->createPlayer(['username' => 'Zorbaxx']);
        [$human] = $this->createPlayer();
        $this->db->insert('INSERT INTO %%BOT_PLAYERS%% SET user_id = :u, universe = 1, profile_id = 4, skill = 0.9, personality = :p, created_at = :t, last_chat_id = 0;', [
            ':u' => $bot['id'],
            ':p' => '{}',
            ':t' => time(),
        ]);
        $this->setUniverseConfig([
            'bots_chat_mentions'         => 1,
            'bots_llm_enabled'           => 1,
            'chat_min_account_age_hours' => 0,
        ]);
        $config = $this->configs->get(1);
        $modules = $config->moduls;
        $modules[MODULE_CHAT] = 1;
        $config->moduls = $modules;
        $ctx = [
            'bot' => (int) $bot['id'], 'uni' => 1, 'me' => $bot, 'row' => [], 'persona' => [
                'language'  => 'en',
                'typo_rate' => 0.0,
            ],
            'profile' => ['reply_chance' => 100], 'disclosure' => $mode,
        ];
        $prompts = [];
        $persona = $this->persona(['Yes, I am a computer-controlled player.'], $prompts);
        $step = new BotSocialChat($this->db, $this->configs, $this->state, $persona, $c->get(BotLog::class), $c->get(BotRelations::class), $c->get(Chat::class));
        $say = fn(string $t) => $this->db->insert('INSERT INTO %%CHAT_MESSAGES%% (`universe`, `channel`, `user_id`, `username`, `message`, `created_at`) VALUES (1, \'global\', :u, :n, :m, :t);', [
            ':u' => $human['id'],
            ':n' => $human['username'],
            ':m' => $t,
            ':t' => time(),
        ]);

        $say('init');
        $step->stepChat($ctx);
        $say('Zorbaxx, are you a bot?');
        $this->assertTrue($step->stepChat($ctx));

        $line = (string) $this->db->selectSingle('SELECT message FROM %%CHAT_MESSAGES%% WHERE user_id = :u;', [':u' => $bot['id']], 'message');
        $this->assertStringContainsString('computer-controlled player', $line);
        $this->assertSame($mode === 'marked', str_starts_with($line, BotDisclosure::MARKER), $line);
    }
}
