<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Core\Language;
use App\Game\Enum\MessageType;
use App\Game\Enum\Mission;
use App\Game\L0ra\L0ra;
use App\Game\L0ra\L0raCategories;
use App\Game\L0ra\L0raState;
use App\Game\Settings\SettingsUpdater;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * L0RA's shell variable (null when she is off for the universe or the player), the informative items (threats with countdown and
 * link, bundled fleet returns, combat with report link, finished constructions, economy), the chatter pacing, the return briefing,
 * the reactions queued by the player's own actions, the prefetch and repeat rules and the settings save.
 */
final class L0raTest extends GameTestCase
{
    private int $now = 0;

    /** @var array<string, mixed> */
    private array $user = [];

    private ?Language $previousLng = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = $this->state->runtime->timestamp;
        $this->previousLng = $this->state->LNG;
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'TECH', 'FLEET']);
        $this->state->LNG = $lng;
    }

    protected function tearDown(): void
    {
        if ($this->previousLng !== null) {
            $this->state->LNG = $this->previousLng;
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $params */
    private function url(string $route, array $params = []): string
    {
        return '/' . $route . ($params === [] ? '' : '?' . http_build_query($params));
    }

    private function l0ra(int $mask = L0raCategories::MASK_BALANCED, bool $enabled = true): L0ra
    {
        $this->setUniverseConfig(['l0ra_enabled' => $enabled]);
        [$user, $planet] = $this->createPlayer();
        $this->db->update('UPDATE %%USERS_SETTINGS%% SET l0ra_categories = :mask WHERE user_id = :id;', [
            ':mask' => $mask,
            ':id'   => $user['id'],
        ]);
        $user = $this->loadUser((int) $user['id']);
        $user['PLANETS'] = [(int) $planet['id'] => $this->db->selectSingle('SELECT id, name, galaxy, `system`, planet, planet_type, b_building, b_building_id, b_hangar_id, id_luna, field_current, field_max, last_update, metal, crystal, deuterium, metal_max, crystal_max, deuterium_max, metal_perhour, crystal_perhour, deuterium_perhour, low_energy_since FROM %%PLANETS%% WHERE id = :id;', [':id' => $planet['id']])];
        $this->user = $user;
        $this->state->USER = $user;
        $this->state->PLANET = $planet;

        return $this->build();
    }

    private function build(): L0ra
    {
        $l0ra = new L0ra($this->db, $this->configs, $this->state);
        $l0ra->clock = fn(): int => $this->now;

        return $l0ra;
    }

    private function storedState(): L0raState
    {
        return L0raState::fromJson($this->db->selectSingle('SELECT l0ra_state FROM %%USERS_SETTINGS%% WHERE user_id = :id;', [':id' => $this->user['id']], 'l0ra_state'));
    }

    /**
     * One page view of $path (a request with its `_page`), optionally with headers.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>|null the shell variable
     */
    private function visit(L0ra $l0ra, string $path = '/game', array $headers = []): ?array
    {
        $request = Request::create($path, 'GET', [], [], [], array_combine(array_map(static fn(string $h): string => 'HTTP_' . strtoupper(str_replace('-', '_', $h)), array_keys($headers)), $headers) ?: []);
        $request->attributes->set('_page', 'overview');
        $previous = $this->state->request;
        $this->state->request = $request;
        try {
            return $l0ra->shell($this->url(...));
        } finally {
            $this->state->request = $previous;
        }
    }

    /** First page view: she only remembers what is there. */
    private function firstLook(L0ra $l0ra): void
    {
        $this->visit($l0ra, '/first');
        $this->now += 120;
    }

    /** The subject of a fleet return message in the language of the test player. */
    private function fleetBackSubject(): string
    {
        $this->state->LNG->includeData(['FLEET']);

        return (string) $this->state->LNG['sys_mess_fleetback'];
    }

    private function addMessage(int $type, string $text, string $subject = '', ?int $planetId = null): void
    {
        $this->db->insert(
            'INSERT INTO %%MESSAGES%% SET message_owner = :id, message_sender = 0, message_time = :time, message_type = :type, message_subject = :subject, message_text = :text, message_universe = 1, message_group = :group;',
            [
                ':id'      => $this->user['id'],
                ':time'    => $this->now - 20,
                ':type'    => $type,
                ':subject' => $subject,
                ':text'    => $text,
                ':group'   => 'm_' . ($planetId ?? $this->state->PLANET['id']),
            ],
        );
        $messageId = (int) $this->db->selectSingle('SELECT MAX(message_id) AS id FROM %%MESSAGES%%', [], 'id');
        $this->db->insert('INSERT INTO %%USERS_TO_MESSAGES%% SET message_id = :m, user_id = :u, created_at = :t;', [
            ':m' => $messageId,
            ':u' => $this->user['id'],
            ':t' => $this->now,
        ]);
    }

    private function addHostileFleet(int $mission, int $group = 0, int $arrivesIn = 3600): void
    {
        $this->db->insert(
            'INSERT INTO %%FLEETS%% SET universe = 1, mission = :mission, `group` = :grp, owner = 999999, target_owner = :target, start_time = :now, arrival_time = :arrival,'
            . ' start_id = 0, end_galaxy = :eg, end_system = :es, end_planet = :ep, end_type = 1, end_id = :eid, status = :outward;',
            [
                ':mission' => $mission, ':grp' => $group, ':target' => $this->user['id'], ':now' => $this->now, ':arrival' => $this->now + $arrivesIn,
                ':eg'      => $this->state->PLANET['galaxy'], ':es' => $this->state->PLANET['system'], ':ep' => $this->state->PLANET['planet'],
                ':eid'     => $this->state->PLANET['id'], ':outward' => FLEET_OUTWARD,
            ],
        );
    }

    /**
     * @param array<string, mixed>|null $shell
     * @return list<string>
     */
    private function topics(?array $shell): array
    {
        return array_column($shell['items'] ?? [], 'topic');
    }

    public function testShellVarIsNullWhenTheUniverseHasHerOff(): void
    {
        $this->assertNull($this->visit($this->l0ra(L0raCategories::MASK_BALANCED, false)));
        $this->assertNull($this->storedState()->seenMessage);
    }

    public function testShellVarIsNullWhenThePlayerHasEverythingOff(): void
    {
        $this->assertNull($this->visit($this->l0ra(0)));
    }

    public function testShellVarShape(): void
    {
        $shell = $this->visit($this->l0ra(L0raCategories::everything()));
        $this->assertSame(['face', 'items', 'briefing', 'history', 'idleUrl', 'idleAfter', 'settingsUrl'], array_keys($shell));
        $this->assertSame('/game_l0ra_idle', $shell['idleUrl']);
        $this->assertSame('/game_settings_show#tab-general', $shell['settingsUrl']);
        $this->assertSame(L0ra::IDLE_AFTER, $shell['idleAfter']);
        $this->assertSame([], $shell['history']);
        $this->assertLessThanOrEqual(L0ra::MAX_ITEMS, count($shell['items']));
        foreach ($shell['items'] as $item) {
            $this->assertSame(['topic', 'category', 'kind', 'text', 'face', 'link', 'help', 'countdown'], array_keys($item));
            $this->assertContains($item['kind'], ['info', 'chatter']);
            $this->assertSame(3, strlen($item['face']));
        }
        $this->assertSame($shell['items'][0]['face'] ?? 'o_o', $shell['face']);
    }

    public function testInfoComesBeforeChatterAndChatterIsAtMostOne(): void
    {
        $l0ra = $this->l0ra(L0raCategories::everything());
        $l0ra->react('cancelled');
        $l0ra->react('planet_renamed');
        $items = $this->visit($l0ra)['items'];
        $kinds = array_column($items, 'kind');
        $this->assertSame(array_values(array_unique($kinds)), $kinds === [] ? [] : array_values(array_unique($kinds)));
        $this->assertLessThanOrEqual(1, count(array_keys($kinds, 'chatter', true)));
        $this->assertSame(array_keys($kinds, 'info', true), array_keys(array_slice($kinds, 0, count(array_keys($kinds, 'info', true)))));
    }

    public function testAttackAndAcsAreWarnedWithCountdownAndLinkOncePerEvent(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['threats']);
        $this->firstLook($l0ra);
        $this->addHostileFleet(Mission::Attack->value, 0, 3600);
        $this->addHostileFleet(Mission::Acs->value, 77, 1800);
        $this->addHostileFleet(Mission::Acs->value, 77, 1900);
        $shell = $this->visit($l0ra, '/game/a');
        $this->assertSame(['acs_incoming', 'attack'], $this->topics($shell), 'one ACS group is one warning; threats by arrival order of priority then age');
        $acs = array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'acs_incoming'))[0];
        $this->assertContains($acs['countdown'], range(1795, 1800));
        $this->assertSame('/game_overview_show?cp=' . $this->state->PLANET['id'], $acs['link']['url']);
        $this->assertStringContainsString('[' . $this->state->PLANET['galaxy'] . ':', $acs['text']);
        $this->assertSame('threats', $acs['category']);
        $attack = array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'attack'))[0];
        $this->assertSame('/game_questions_slug?slug=fleet-saving', $attack['help']['url']);
        $this->assertNull($acs['help'], 'topics without an article have no help link');

        $this->now += 120;
        $this->assertSame([], $this->topics($this->visit($l0ra, '/game/b')), 'said once per event');
    }

    public function testMissilesHaveTheirOwnTopic(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['threats']);
        $this->firstLook($l0ra);
        $this->addHostileFleet(Mission::Missile->value);
        $this->assertSame(['missile'], $this->topics($this->visit($l0ra, '/game/a')));
    }

    public function testReturnedFleetsAreBundledIntoOneItem(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['fleets']);
        $this->firstLook($l0ra);
        foreach ([1, 2, 3] as $ignored) {
            $this->addMessage(MessageType::System->value, 'back', $this->fleetBackSubject());
        }
        $this->addMessage(MessageType::System->value, 'other news', 'Something else');
        $shell = $this->visit($l0ra, '/game/a');
        $this->assertSame(['fleets_returned'], $this->topics($shell));
        $this->assertStringContainsString('3', $shell['items'][0]['text']);
        $this->assertSame('/game_messages_show', $shell['items'][0]['link']['url']);
    }

    public function testBattleReportGetsItsLinkAndADebrisTipAtAnOwnPlanet(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['combat']);
        $this->firstLook($l0ra);
        $text = '<div class="raportMessage"><table><tr><td colspan="2"><a href="report/abc123" target="_blank"><span class="raportWin">Battle (1:2:3)</span></a></td></tr>'
            . '<tr><td>Lost</td><td><span class="raportLose">Attacker: 500</span>&nbsp;<span class="raportWin">Defender: 0</span></td></tr>'
            . '<tr><td>Debris</td><td><span class="reportDebris element901">30.000</span> <span class="reportDebris element902">9.000</span></td></tr></table></div>';
        $this->addMessage(MessageType::BattleReport->value, $text);
        $shell = $this->visit($l0ra, '/game/a');
        $topics = $this->topics($shell);
        $this->assertContains('debris_recycle', $topics);
        $this->assertContains('defense_held', $topics);
        $held = array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'defense_held'))[0];
        $this->assertSame('/game_raport_show?raport=abc123', $held['link']['url']);
        $debris = array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'debris_recycle'))[0];
        $this->assertMatchesRegularExpression('/39[.,]000/', $debris['text']);
        $this->assertStringStartsWith('/game_galaxy_show?', $debris['link']['url']);
    }

    public function testAFinishedBuildIsReportedFromTheStoredEndTime(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['construction']);
        $queue = \App\Game\Core\StoredData::encode([[1, 7, 100, $this->now + 300, 'build']]);
        $planetId = (int) $this->state->PLANET['id'];
        $this->state->USER['PLANETS'][$planetId]['b_building'] = $this->now + 300;
        $this->state->USER['PLANETS'][$planetId]['b_building_id'] = $queue;
        $this->state->PLANET['b_building'] = $this->now + 300;
        $this->state->PLANET['b_building_id'] = $queue;
        $this->visit($l0ra, '/game/a');
        $this->assertSame('b' . $planetId, array_key_first($this->storedState()->tracked));

        $this->now += 400;
        $this->state->USER['PLANETS'][$planetId]['b_building'] = $this->now - 100; // stale: not processed yet
        $this->state->PLANET['b_building'] = 0;
        $this->state->PLANET['b_building_id'] = '';
        $this->state->USER['PLANETS'][$planetId]['b_building'] = 0;
        $this->state->USER['PLANETS'][$planetId]['b_building_id'] = '';
        $shell = $this->visit($l0ra, '/game/b');
        $this->assertContains('build_done', $this->topics($shell));
        $this->assertSame('/game_buildings_show?cp=' . $planetId, array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'build_done'))[0]['link']['url']);
    }

    public function testStorageFullOverAllPlanetsLinksToTheResourcesOfThatPlanet(): void
    {
        $l0ra = $this->l0ra(L0raCategories::INFO['economy']);
        $planetId = (int) $this->state->PLANET['id'];
        $this->state->USER['PLANETS'][$planetId]['metal'] = $this->state->USER['PLANETS'][$planetId]['metal_max'];
        $this->state->PLANET['metal'] = $this->state->PLANET['metal_max'];
        $shell = $this->visit($l0ra);
        $this->assertContains('storage', $this->topics($shell));
        $item = array_values(array_filter($shell['items'], static fn(array $item): bool => $item['topic'] === 'storage'))[0];
        $this->assertSame('/game_resources_show?cp=' . $planetId, $item['link']['url']);
        $this->assertSame('/game_questions_slug?slug=storage-and-protection', $item['help']['url'], 'the tip carries its FAQ article');
        $this->assertNotSame('', $item['help']['label']);
    }

    public function testReactionsFollowTheCategoryAndAreSaidOnTheNextPage(): void
    {
        $l0ra = $this->l0ra(L0raCategories::MASK_BALANCED);
        $this->visit($l0ra, '/game');
        $l0ra->react('cancelled');
        $this->now += 10;
        $this->assertContains('cancelled', $this->topics($this->visit($l0ra, '/game/buildings')));

        $informative = $this->l0ra(L0raCategories::informative());
        $informative->react('cancelled');
        $this->assertSame([], $this->storedState()->queue, 'no reactions category, no reactions');
    }

    public function testChatterIsPacedByThePlayersGap(): void
    {
        $l0ra = $this->l0ra(L0raCategories::CHATTER['reactions']);
        $l0ra->react('planet_renamed');
        $this->assertContains('planet_renamed', $this->topics($this->visit($l0ra, '/game/a')));
        $chatterAt = $this->storedState()->chatterAt;
        $this->assertSame($this->now, $chatterAt);
    }

    public function testIdleRemarkNeedsTheIdleCategoryAndIsPaced(): void
    {
        $this->assertNull($this->l0ra(L0raCategories::MASK_BALANCED)->idle()['text']);
        $l0ra = $this->l0ra(L0raCategories::CHATTER['idle']);
        $idle = $l0ra->idle();
        $this->assertNotNull($idle['text']);
        $this->assertSame('-_-', $idle['face']);
        $this->assertNull($l0ra->idle()['text'], 'paced by l0ra_gap');
        $this->assertSame($this->now, $this->storedState()->chatterAt);
        $this->assertSame('idle', $this->storedState()->history[0]['category']);
        $this->assertNull($this->l0ra(L0raCategories::everything(), false)->idle()['text']);
    }

    public function testPrefetchedRequestsNeitherUseUpItemsNorTouchTheState(): void
    {
        $l0ra = $this->l0ra(L0raCategories::everything());
        $l0ra->react('cancelled');
        $before = $this->storedState()->toArray();
        foreach ([
            'Sec-Purpose'   => 'prefetch',
            'X-Sec-Purpose' => 'prefetch',
            'Purpose'       => 'prefetch',
        ] as $name => $value) {
            $this->assertSame([], $this->visit($l0ra, '/game', [$name => $value])['items']);
        }
        $this->assertSame($before, $this->storedState()->toArray());
        $this->assertContains('cancelled', $this->topics($this->visit($l0ra, '/game')), 'the real visit still gets it');
    }

    public function testTheSamePageRightAfterShowsTheSameItemsAgain(): void
    {
        $l0ra = $this->l0ra(L0raCategories::everything());
        $l0ra->react('cancelled');
        $first = $this->visit($l0ra, '/game');
        $this->assertNotSame([], $first['items']);
        $this->now += 5;
        $again = $this->visit($l0ra, '/game');
        $this->assertSame($this->topics($first), $this->topics($again), 'reload or Turbo re-fetch');
        $this->assertSame([], $again['history'], 'the current items are not in the history');
        $this->now += 5;
        $other = $this->visit($l0ra, '/game/buildings');
        $this->assertSame(array_column($first['items'], 'text'), array_column($other['history'], 'text') === [] ? [] : array_reverse(array_column($other['history'], 'text')), 'the first page moved to the history');
    }

    public function testTheRepeatEndsAfterTheWindow(): void
    {
        $l0ra = $this->l0ra(L0raCategories::everything());
        $l0ra->react('cancelled');
        $first = $this->visit($l0ra, '/game');
        $this->now += L0ra::REPEAT_SECONDS + 1;
        $this->assertNotSame($this->topics($first), $this->topics($this->visit($l0ra, '/game')));
    }

    public function testTheBriefingSummarisesWhatHappenedWhileAway(): void
    {
        $l0ra = $this->l0ra(L0raCategories::informative());
        $this->firstLook($l0ra);
        $state = $this->storedState();
        $state->seenAt = $this->now - 8 * 3600;
        $this->db->update('UPDATE %%USERS_SETTINGS%% SET l0ra_state = :s WHERE user_id = :id;', [
            ':s'  => $state->toJson(),
            ':id' => $this->user['id'],
        ]);
        $this->state->USER['l0ra_state'] = $state->toJson();
        $this->state->USER['PLANETS'][(int) $this->state->PLANET['id']]['metal_perhour'] = 1000;
        $this->state->PLANET['metal_perhour'] = 1000;
        $l0ra = $this->build();
        $text = '<a href="report/zz1" target="_blank"><span class="raportLose">x</span></a><span class="raportWin">A: 5</span>&nbsp;<span class="raportLose">D: 5</span>';
        $this->addMessage(MessageType::BattleReport->value, $text);
        $this->addMessage(MessageType::Expedition->value, 'expo-event--green');
        $this->addMessage(MessageType::System->value, 'back', $this->fleetBackSubject());

        $shell = $this->visit($l0ra, '/game/a');
        $this->assertNotNull($shell['briefing']);
        $this->assertSame('While you were away', $shell['briefing']['title']);
        $icons = array_column($shell['briefing']['rows'], 'icon');
        foreach (['shield-alert', 'swords', 'compass', 'rocket', 'package'] as $icon) {
            $this->assertContains($icon, $icons);
        }
        $this->assertSame([], array_intersect(['combat_crushed', 'expedition_loot', 'fleets_returned'], $this->topics($shell)), 'tallied instead of said one by one');

        $this->now += 100;
        $this->assertNull($this->visit($l0ra, '/game/b')['briefing'], 'only once');
    }

    public function testNoBriefingWhenTheCategoryIsOff(): void
    {
        $l0ra = $this->l0ra(L0raCategories::informative() & ~L0raCategories::INFO['briefing']);
        $this->firstLook($l0ra);
        $state = $this->storedState();
        $state->seenAt = $this->now - 8 * 3600;
        $this->state->USER['l0ra_state'] = $state->toJson();
        $this->assertNull($this->visit($this->build(), '/game/a')['briefing']);
    }

    public function testBotsGetNoReactions(): void
    {
        $l0ra = $this->l0ra(L0raCategories::everything());
        $this->db->insert('INSERT INTO %%BOT_PLAYERS%% SET user_id = :id, universe = 1, profile_id = 4, skill = 0.9, personality = :p, created_at = :t;', [
            ':id' => $this->user['id'],
            ':p'  => '{}',
            ':t'  => $this->now,
        ]);
        $l0ra->react('cancelled');
        $this->assertSame([], $this->storedState()->queue);
    }

    public function testAttackWithoutSpyReportGetsATipOnlyWhenUnscouted(): void
    {
        $l0ra = $this->l0ra(L0raCategories::MASK_BALANCED);
        [$other, $otherPlanet] = $this->createPlayer();
        $l0ra->launched(Mission::Attack->value, [
            'id'       => $otherPlanet['id'],
            'id_owner' => $other['id'],
        ]);
        $this->assertSame('tip_attack_unscouted', $this->storedState()->queue[0]['topic']);

        $this->db->update('UPDATE %%USERS_SETTINGS%% SET l0ra_state = NULL WHERE user_id = :id;', [':id' => $this->user['id']]);
        $again = $this->build();
        $this->state->USER['l0ra_state'] = null;
        $again->launched(Mission::Transport->value, [
            'id'       => $otherPlanet['id'],
            'id_owner' => $other['id'],
        ]);
        $this->assertSame([], $this->storedState()->queue, 'only attacks');
    }

    public function testTheSettingsFormBuildsTheMaskFromTheTickedCategories(): void
    {
        $this->l0ra();
        $this->state->requestInput = [
            'l0raForm'   => '1',
            'l0raCat'    => ['threats', 'idle', 'bogus'],
            'l0raGap'    => '30',
            'l0raPreset' => 'everything',
        ];
        $values = $this->readSettingsForm();
        $this->assertSame(1 | 1024, $values['l0ra_categories']);
        $this->assertSame(30, $values['l0ra_gap']);

        $this->state->requestInput = ['l0raForm' => '1', 'l0raGap' => '7'];
        $values = $this->readSettingsForm();
        $this->assertSame(0, $values['l0ra_categories'], 'nothing ticked is off');
        $this->assertSame(10, $values['l0ra_gap'], 'an unknown gap falls back to the default');
    }

    public function testASettingsFormWithoutTheL0raSectionKeepsTheStoredValues(): void
    {
        $this->l0ra();
        $this->state->requestInput = ['l0raCat' => ['threats']];
        $values = $this->readSettingsForm();
        $this->assertArrayNotHasKey('l0ra_categories', $values);
        $this->assertArrayNotHasKey('l0ra_gap', $values);
    }

    /** @return array<string, mixed> the users_settings values readForm() collected */
    private function readSettingsForm(): array
    {
        $updater = new SettingsUpdater($this->db, $this->configs, $this->state);
        $method = new \ReflectionMethod($updater, 'readForm');

        return $method->invoke($updater)['values'];
    }
}
