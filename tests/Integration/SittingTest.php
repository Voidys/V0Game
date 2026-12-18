<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Account\SittingSections;
use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\DatabaseConfig;
use App\Game\Core\Player\PlayerDeletion;
use App\Game\Core\Singleton;
use App\Game\Privacy\RetentionPolicy;
use App\Game\Sitting\SittingException;
use App\Game\Sitting\SittingGate;
use App\Game\Sitting\SittingRegistry;
use App\Game\Sitting\SittingService;
use App\Tests\Support\GameTestCase;

/**
 * Technical account sitting: granting with its limits (duration, cooldown, one sitting per player and per sitter),
 * the running/ended/revoked states, the allow-list of routes of a sitter and its log labels, the ban on interaction
 * between a sitter's own player and the sat player, retention, deletion with the player and the export sections.
 */
final class SittingTest extends GameTestCase
{
    private const NOW = 1_800_000_000;
    private const HOUR = 3600;

    private SittingService $service;
    private SittingRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new SittingService($this->db, $this->configs, $this->state);
        $this->registry = $this->service->registry();
        $this->setUniverseConfig(['sitting_max_hours' => 72, 'sitting_cooldown_hours' => 168]);
    }

    /** @return array{0: int, 1: int, 2: string} account id, player id, account name */
    private function player(): array
    {
        [$user] = $this->createPlayer();
        $accountId = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $user['id']], 'account_id');
        $name = (string) $this->db->selectSingle('SELECT `accountname` FROM %%ACCOUNTS%% WHERE `id` = :a;', [':a' => $accountId], 'accountname');

        return [$accountId, (int) $user['id'], $name];
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (SittingException $e) {
            return $e->getMessage();
        }
        $this->fail('the sitting was not refused');
    }

    public function testGrantStoresTheSittingWithLimitsAndCooldown(): void
    {
        [$owner, $player] = $this->player();
        [$sitter, , $sitterName] = $this->player();

        $id = $this->service->grant($owner, $player, $sitterName, 0, 24, 'holiday', self::NOW);

        $row = $this->registry->find($id);
        $this->assertSame($player, (int) $row['player_id']);
        $this->assertSame($owner, (int) $row['owner_account']);
        $this->assertSame($sitter, (int) $row['sitter_account']);
        $this->assertSame(self::NOW + 24 * self::HOUR, (int) $row['ends']);
        $this->assertSame(self::NOW + (24 + 168) * self::HOUR, (int) $row['cooldown_until']);
        $this->assertSame('holiday', $row['note']);
    }

    public function testDurationAndStartLimits(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        $this->setUniverseConfig(['sitting_max_hours' => 10]);

        $this->assertSame('sit_err_duration', $this->refusal(fn() => $this->service->grant($owner, $player, $sitterName, 0, 11, '', self::NOW)));
        $this->assertSame('sit_err_duration', $this->refusal(fn() => $this->service->grant($owner, $player, $sitterName, 0, 0, '', self::NOW)));
        $this->assertSame('sit_err_start', $this->refusal(fn() => $this->service->grant($owner, $player, $sitterName, 337, 5, '', self::NOW)));
        $this->assertGreaterThan(0, $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW));
    }

    public function testOnlyTheOwnerGrantsToAnExistingOtherAccountAndNeverForStaff(): void
    {
        [$owner, $player] = $this->player();
        [$other, $otherPlayer, $otherName] = $this->player();
        $ownerName = (string) $this->db->selectSingle('SELECT `accountname` FROM %%ACCOUNTS%% WHERE `id` = :a;', [':a' => $owner], 'accountname');

        $this->assertSame('sit_err_player', $this->refusal(fn() => $this->service->grant($owner, $otherPlayer, $otherName, 0, 5, '', self::NOW)));
        $this->assertSame('sit_err_sitter_unknown', $this->refusal(fn() => $this->service->grant($owner, $player, 'nobody-by-that-name', 0, 5, '', self::NOW)));
        $this->assertSame('sit_err_sitter_self', $this->refusal(fn() => $this->service->grant($owner, $player, $ownerName, 0, 5, '', self::NOW)));

        $this->db->update('UPDATE %%ACCOUNTS%% SET `bana` = 1, `banaday` = :d WHERE `id` = :a;', [
            ':d' => self::NOW + 100,
            ':a' => $other,
        ]);
        $this->assertSame('sit_err_sitter_banned', $this->refusal(fn() => $this->service->grant($owner, $player, $otherName, 0, 5, '', self::NOW)));
        $this->db->update('UPDATE %%ACCOUNTS%% SET `bana` = 0, `banaday` = 0 WHERE `id` = :a;', [':a' => $other]);

        $this->db->update('UPDATE %%USERS%% SET `authlevel` = 1 WHERE `id` = :u;', [':u' => $player]);
        $this->assertSame('sit_err_staff', $this->refusal(fn() => $this->service->grant($owner, $player, $otherName, 0, 5, '', self::NOW)));
    }

    public function testOneSittingPerPlayerAndTheCooldownAfterIt(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        [, , $otherSitter] = $this->player();
        $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);

        $this->assertSame('sit_err_active', $this->refusal(fn() => $this->service->grant($owner, $player, $otherSitter, 5, 10, '', self::NOW)));
        // after the sitting, but inside the cooldown of 168 hours
        $this->assertSame('sit_err_cooldown', $this->refusal(fn() => $this->service->grant($owner, $player, $otherSitter, 11, 10, '', self::NOW)));
        // a sitting that ends before the first one starts would run into its cooldown just the same
        $this->assertGreaterThan(0, $this->service->grant($owner, $player, $otherSitter, 10 + 168, 10, '', self::NOW));
    }

    public function testASitterSitsForOnePlayerPerUniverseAtATime(): void
    {
        [$ownerA, $playerA] = $this->player();
        [$ownerB, $playerB] = $this->player();
        [, , $sitterName] = $this->player();
        $this->service->grant($ownerA, $playerA, $sitterName, 0, 10, '', self::NOW);

        $this->assertSame('sit_err_sitter_busy', $this->refusal(fn() => $this->service->grant($ownerB, $playerB, $sitterName, 5, 10, '', self::NOW)));
        $this->assertGreaterThan(0, $this->service->grant($ownerB, $playerB, $sitterName, 10, 10, '', self::NOW));
    }

    public function testRunningPlannedEndedAndRevokedStates(): void
    {
        [$owner, $player] = $this->player();
        [$sitter, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 2, 10, '', self::NOW);
        $starts = self::NOW + 2 * self::HOUR;
        $ends = $starts + 10 * self::HOUR;

        $this->assertNull($this->registry->runningForSitter($id, $sitter, self::NOW));
        $this->assertFalse($this->registry->isSitting($player, self::NOW));
        $this->assertNotNull($this->registry->runningForSitter($id, $sitter, $starts));
        $this->assertTrue($this->registry->isSitting($player, $starts + 5));
        $this->assertNull($this->registry->runningForSitter($id, $sitter + 999, $starts + 5), 'only the sitter account');
        // automatic expiry: at `ends` the sitting no longer runs
        $this->assertNull($this->registry->runningForSitter($id, $sitter, $ends));
        $this->assertFalse($this->registry->isSitting($player, $ends));
        $this->assertCount(1, $this->registry->activeSittingsBetween($player, $ends - 10, $ends + 10));
        $this->assertCount(0, $this->registry->activeSittingsBetween($player, $ends, $ends + 10));

        // revoking ends it at once
        $this->service->revoke($owner, $id, $starts + self::HOUR);
        $this->assertNull($this->registry->runningForSitter($id, $sitter, $starts + self::HOUR + 1));
        $this->assertFalse($this->registry->isSitting($player, $starts + self::HOUR + 1));
        $this->assertTrue($this->registry->isSitting($player, $starts + self::HOUR - 1));
        $this->assertSame($starts + self::HOUR + 168 * self::HOUR, (int) $this->registry->find($id)['cooldown_until']);
    }

    public function testOnlyTheOwnerRevokesAndAPlannedSittingLeavesNoCooldown(): void
    {
        [$owner, $player] = $this->player();
        [$sitter, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 5, 10, '', self::NOW);

        $this->assertSame('sit_err_missing', $this->refusal(fn() => $this->service->revoke($sitter, $id, self::NOW)));
        $this->service->revoke($owner, $id, self::NOW);
        $this->assertSame(0, (int) $this->registry->find($id)['cooldown_until']);
        $this->assertSame('sit_err_missing', $this->refusal(fn() => $this->service->revoke($owner, $id, self::NOW)));
        // the player is free again at once
        $this->assertGreaterThan(0, $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW));
    }

    public function testASittersOwnPlayerAndTheSatPlayerStayApart(): void
    {
        [$owner, $player] = $this->player();
        [, $sitterPlayer, $sitterName] = $this->player();
        [, $stranger] = $this->player();
        $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);
        $during = self::NOW + self::HOUR;

        $this->assertTrue($this->registry->interactionBlocked($sitterPlayer, $player, $during));
        $this->assertTrue($this->registry->interactionBlocked($player, $sitterPlayer, $during));
        $this->assertFalse($this->registry->interactionBlocked($stranger, $player, $during));
        $this->assertFalse($this->registry->interactionBlocked($sitterPlayer, $stranger, $during));
        $this->assertFalse($this->registry->interactionBlocked($sitterPlayer, $player, self::NOW + 11 * self::HOUR), 'after the sitting');
    }

    public function testGateAllowsOnlyTheSitterRoutesAndAllOfThemExist(): void
    {
        $gate = new SittingGate();
        $router = self::container()->get('router');
        $allowed = (new \ReflectionClassConstant(SittingGate::class, 'ALLOWED'))->getValue();
        foreach ($allowed as $route) {
            $this->assertNotNull($router->getRouteCollection()->get($route), "$route of the allow-list is a route");
        }
        foreach ([
            'game_overview_show', 'game_buildings_show', 'game_buildings_command', 'game_research_command', 'game_shipyard_order',
            'game_resources_send', 'game_fleet_table_recall', 'game_galaxy_show', 'game_messages_send', 'game_logout_show',
        ] as $route) {
            $this->assertNotNull($router->getRouteCollection()->get($route), "$route is a route");
            $this->assertNull($gate->refusal($route), "$route is open to a sitter");
        }
        foreach ([
            'game_fleet_step1_show', 'game_fleet_step2_show', 'game_fleet_step3_show', 'game_fleet_ajax_show', 'game_fleet_step_ajax_show',
            'game_fleet_table_acs', 'game_fleet_dealer_send', 'game_fleet_missile_show', 'game_information_send_fleet', 'game_empire_run',
            'game_market_place_buy', 'game_settings_send', 'game_settings_toggle_vacation', 'game_settings_toggle_delete',
            'game_overview_delete', 'game_overview_rename', 'game_alliance_create_send', 'game_alliance_apply_send', 'game_buddy_list_send',
            'game_messages_show', 'game_messages_action', 'game_messages_delete', 'game_chat_send', 'game_ticket_send', 'game_bounties_place',
            'game_relics_equip', 'game_api_create', 'game_notes_insert', 'game_phalanx_show', 'game_repairdock_deploy', 'game_contracts_claim',
        ] as $route) {
            $this->assertNotNull($router->getRouteCollection()->get($route), "$route is a route");
            $this->assertSame('sit_blocked', $gate->refusal($route), "$route is closed to a sitter");
        }
    }

    public function testLogLabelsAreCoarse(): void
    {
        $gate = new SittingGate();

        $this->assertSame('build 14', $gate->label('game_buildings_command', [
            'cmd'      => 'insert',
            'building' => '14',
            'secret'   => 'x',
        ]));
        $this->assertSame('build-cancel 14', $gate->label('game_buildings_command', [
            'cmd'      => 'cancel',
            'building' => '14',
        ]));
        $this->assertSame('research 113', $gate->label('game_research_command', [
            'cmd'  => 'insert',
            'tech' => '113',
        ]));
        $this->assertSame('shipyard 202,203', $gate->label('game_shipyard_order', ['fmenge' => [
            202 => '5',
            203 => '1000',
        ]]));
        $this->assertSame('shipyard-cancel', $gate->label('game_shipyard_order', [
            'action' => 'delete',
            'auftr'  => [1],
        ]));
        $this->assertSame('recall', $gate->label('game_fleet_table_recall', ['fleetid' => 99]));
        $this->assertSame('resources_send', $gate->label('game_resources_send', ['metal' => 100]));
        $this->assertSame('build-hack', $gate->label('game_buildings_command', [
            'cmd'      => 'hack',
            'building' => 0,
        ]));
        $this->assertSame('build', $gate->label('game_buildings_command', [
            'cmd'      => 'in<script>',
            'building' => 0,
        ]));

        $this->assertTrue($gate->isLogged('game_buildings_command', 'POST'));
        $this->assertFalse($gate->isLogged('game_buildings_show', 'GET'));
        $this->assertTrue($gate->isLogged('game_fleet_table_recall', 'GET'));
    }

    public function testTheActionLogIsWrittenAndRead(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);

        $this->service->record($id, 'enter', self::NOW + 5);
        $this->service->record($id, 'build 14', self::NOW + 9);

        $this->assertSame(['enter', 'build 14'], array_column($this->registry->log($id), 'action'));
        $this->assertSame(2, (int) $this->registry->adminList(1, 'all', '', self::NOW)[0]['log_count']);
    }

    public function testAdminListFiltersByStatusAndName(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);
        $ids = static fn(array $rows): array => array_map(static fn(array $r): int => (int) $r['id'], $rows);

        $this->assertContains($id, $ids($this->registry->adminList(1, 'running', '', self::NOW + 10)));
        $this->assertNotContains($id, $ids($this->registry->adminList(1, 'planned', '', self::NOW + 10)));
        $this->assertNotContains($id, $ids($this->registry->adminList(1, 'ended', '', self::NOW + 10)));
        $this->assertContains($id, $ids($this->registry->adminList(1, 'ended', '', self::NOW + 11 * self::HOUR)));
        $this->assertContains($id, $ids($this->registry->adminList(1, 'all', substr($sitterName, 0, 6), self::NOW)));
        $this->assertNotContains($id, $ids($this->registry->adminList(1, 'all', 'no-such-name-anywhere', self::NOW)));
        $this->service->revoke($owner, $id, self::NOW + 10);
        $this->assertContains($id, $ids($this->registry->adminList(1, 'revoked', '', self::NOW + 20)));
    }

    public function testRetentionPurgesSittingsAndLogsNinetyDaysAfterTheEnd(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        [$owner2, $player2] = $this->player();
        $old = $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);
        $recent = $this->service->grant($owner2, $player2, $sitterName, 0, 10, '', self::NOW + 100 * 86400);
        $this->service->record($old, 'enter', self::NOW);
        $this->service->record($recent, 'enter', self::NOW + 100 * 86400);

        $policy = new RetentionPolicy($this->db, static fn(string $key): ?string => null);
        $purged = $policy->purge('sitting', self::NOW + 91 * 86400 + 10 * self::HOUR + 1);

        $this->assertSame(2, $purged, 'one sitting and its log row');
        $this->assertNull($this->registry->find($old));
        $this->assertNotNull($this->registry->find($recent));
        $this->assertCount(1, $this->registry->log($recent));
        $this->assertContains('sitting', RetentionPolicy::classKeys());
    }

    public function testDeletingThePlayerDeletesItsSittingsAndLogs(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);
        $this->service->record($id, 'enter', self::NOW);

        $this->assertTrue((new PlayerDeletion($this->db, $this->configs, $this->state))->deletePlayer($player));

        $this->assertNull($this->registry->find($id));
        $this->assertSame([], $this->registry->log($id));
    }

    public function testExportGivesTheOwnerTheLogAndTheSitterOnlyHisOwnSide(): void
    {
        [$owner, $player] = $this->player();
        [$sitter, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 0, 10, 'private note', self::NOW);
        $this->service->record($id, 'build 14', self::NOW + 5);
        $section = new SittingSections($this->db);

        $ownerData = $section->collect($owner);
        $this->assertCount(1, $ownerData['sittings_granted']);
        $this->assertSame($sitterName, $ownerData['sittings_granted'][0]['sitter']);
        $this->assertSame('private note', $ownerData['sittings_granted'][0]['note']);
        $this->assertSame('build 14', $ownerData['sittings_granted'][0]['log'][0]['action']);
        $this->assertSame([], $ownerData['sittings_performed']);

        $sitterData = $section->collect($sitter);
        $this->assertSame([], $sitterData['sittings_granted']);
        $this->assertCount(1, $sitterData['sittings_performed']);
        $performed = $sitterData['sittings_performed'][0];
        $this->assertSame('build 14', $performed['log'][0]['action']);
        $this->assertSame([], array_intersect(['player', 'note', 'owner_account', 'player_id'], array_keys($performed)), 'nothing private of the owner');
        $this->assertStringNotContainsString('private note', json_encode($sitterData, JSON_THROW_ON_ERROR));
        $this->assertSame('account', $section->scope());
    }

    /** Language with the in-game texts, as a booted request has it. */
    private function ingameLanguage(): void
    {
        $lng = new \App\Game\Core\Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'TECH', 'FLEET', 'CUSTOM']);
        $this->state->LNG = $lng;
    }

    /** The fleet dispatch rule: a sitter sends nothing, and a sitter's own player sends nothing to the sat player. */
    public function testFleetDispatchRefusesASitterAndTheSittersOwnPlayer(): void
    {
        $this->ingameLanguage();
        [$owner, $player] = $this->player();
        [, $sitterPlayer, $sitterName] = $this->player();
        [, $stranger] = $this->player();
        $this->service->grant($owner, $player, $sitterName, 0, 10, '', 0);
        $now = $this->state->runtime->timestamp;
        $this->db->update('UPDATE %%SITTINGS%% SET `starts` = :s, `ends` = :e;', [
            ':s' => $now - 60,
            ':e' => $now + 3600,
        ]);

        $probe = new class ($this->db, $this->configs, $this->state) {
            use \App\Game\Core\GameUtilities;
            use \App\Game\Fleet\FleetDispatchMissionRules;

            /** @var array<string, mixed> */
            public array $targetPlayerData = [];

            private mixed $targetMission = null;
            private mixed $targetGalaxy = null;
            private mixed $targetSystem = null;
            private mixed $targetPlanet = null;
            private mixed $targetType = null;
            private mixed $fleetGroup = null;
            private mixed $fleetArray = [];
            private mixed $fleetResource = [];
            private mixed $targetPlanetData = [];
            private mixed $availableMissions = [];
            private mixed $config = null;

            public function __construct(protected Database $db, protected ConfigRegistry $configs, protected Singleton $state) {}

            private function refuse(string $message, string $url): never
            {
                throw new \RuntimeException($message);
            }

            public function check(): void
            {
                $this->checkSittingRestrictions();
            }
        };

        // the sitter plays the sat player: no mission at all
        $this->state->sitting = ['id' => 1];
        $this->state->USER = $this->loadUser($player);
        $probe->targetPlayerData = ['id' => $stranger];
        try {
            $probe->check();
            $this->fail('a sitter must not send a fleet');
        } catch (\RuntimeException $e) {
            $this->assertSame($this->state->LNG['sit_blocked_fleet'], $e->getMessage());
        }

        // the sitter's own player towards the sat player
        $this->state->sitting = null;
        $this->state->USER = $this->loadUser($sitterPlayer);
        $probe->targetPlayerData = ['id' => $player];
        try {
            $probe->check();
            $this->fail('a sitter\'s own player must not send to the sat player');
        } catch (\RuntimeException $e) {
            $this->assertSame($this->state->LNG['sit_blocked_fleet'], $e->getMessage());
        }

        // everybody else is not affected
        $probe->targetPlayerData = ['id' => $stranger];
        $refused = false;
        try {
            $probe->check();
        } catch (\RuntimeException) {
            $refused = true;
        }
        $this->assertFalse($refused, 'a stranger target is not affected by the sitting rules');
    }

    /** The market: a sitter buys nothing. */
    public function testMarketPurchaseRefusesASitter(): void
    {
        $this->ingameLanguage();
        [$user, $planet] = $this->createPlayer();
        $this->state->USER = $user;
        $this->state->PLANET = $planet;
        $this->state->sitting = ['id' => 1];

        $result = (new \App\Game\Market\MarketPurchase($this->db, $this->configs, $this->state))->buy(1, '1');

        $this->assertSame($this->state->LNG['sit_blocked_trade'], $result);
        $this->state->sitting = null;
    }

    /** A sitter's request leaves the sat player's address, fingerprint, online time and multi-IP rows alone. */
    public function testASittersRequestDoesNotTouchTheSatPlayersIpData(): void
    {
        $ip = '203.0.113.60';
        [$other] = $this->createPlayer(['user_lastip' => $ip]);
        [$user] = $this->createPlayer(['user_lastip' => '198.51.100.9', 'onlinetime' => 5]);
        $ownerAccount = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => $user['id']], 'account_id');
        [$sitterAccount] = $this->player();
        $this->db->update('UPDATE %%USERS%% SET `onlinetime` = :t WHERE `id` = :id;', [
            ':t'  => $this->state->runtime->timestamp,
            ':id' => $other['id'],
        ]);
        $before = $this->loadUser((int) $user['id']);
        $multiBefore = (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%MULTI%%;', [], 'n');

        $request = \Symfony\Component\HttpFoundation\Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        $request->setSession(new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $session = (new \App\Game\Core\SessionManager($this->db, $this->configs, $this->state))->load();
        $session->userId = (int) $user['id'];
        $session->accountId = $sitterAccount;
        $session->universe = (int) $user['universe'];
        $session->sittingId = 1;
        $session->save(true);

        $after = $this->loadUser((int) $user['id']);
        foreach (['user_lastip', 'user_ip_hash', 'user_net_hash', 'user_ip_epoch', 'onlinetime'] as $column) {
            $this->assertSame($before[$column], $after[$column], $column);
        }
        $this->assertSame($multiBefore, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%MULTI%%;', [], 'n'));
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM %%MULTI_TO_USERS%% WHERE `userID` = :u;', [':u' => $user['id']], 'n'));
        $this->assertGreaterThan(0, $ownerAccount);
    }

    /** Deleting an account removes the sittings it granted or performed with their logs. */
    public function testDeletingAnAccountDeletesItsSittings(): void
    {
        [$owner, $player] = $this->player();
        [$sitter, , $sitterName] = $this->player();
        $id = $this->service->grant($owner, $player, $sitterName, 0, 10, '', self::NOW);
        $this->service->record($id, 'enter', self::NOW);

        $this->assertTrue((new \App\Game\Core\AccountUtil($this->db, $this->configs, $this->state))->deleteAccount($sitter));

        $this->assertNull($this->registry->find($id));
        $this->assertSame([], $this->registry->log($id));
    }

    public function testGrantChecksAndInsertRunInsideOneTransactionWithRowLocks(): void
    {
        [$owner, $player] = $this->player();
        [, , $sitterName] = $this->player();
        // the fixture rows have to be visible to the service's own transaction (START TRANSACTION commits the test one)
        $this->db->commit();

        $spy = new Database(self::container()->get(DatabaseConfig::class), $this->state, self::container()->get('doctrine.dbal.default_connection'), true);
        $this->state->queryLog = null;
        $id = (new SittingService($spy, $this->configs, $this->state))->grant($owner, $player, $sitterName, 0, 24, '', self::NOW);

        $this->assertGreaterThan(0, $id);
        /** @var list<array{sql: string}> $log */
        $log = $this->state->queryLog ?? [];
        $sql = array_map(static fn(array $q): string => trim($q['sql']), $log);
        $this->assertNotSame([], $sql);
        $position = static function (string $needle) use ($sql): int {
            foreach ($sql as $i => $statement) {
                if (str_contains($statement, $needle)) {
                    return $i;
                }
            }

            return -1;
        };
        $start = $position('START TRANSACTION');
        $playerLock = $position('FOR UPDATE OF u');
        $sitterLock = $position('FROM uni1_accounts WHERE `accountname`');
        $lastCheck = $position('FROM uni1_sittings');
        $insert = $position('INSERT INTO uni1_sittings');
        $commit = $position('COMMIT');
        $this->assertGreaterThanOrEqual(0, $start, 'grant opens a transaction');
        $this->assertGreaterThan($start, $playerLock, 'the player row is locked first');
        $this->assertGreaterThan($playerLock, $sitterLock, 'the sitter account is locked next');
        $this->assertStringContainsString('FOR UPDATE', $sql[$sitterLock]);
        $this->assertGreaterThan($sitterLock, $lastCheck, 'the overlap checks run after the locks');
        $this->assertGreaterThan($lastCheck, $insert);
        $this->assertGreaterThan($insert, $commit, 'the insert commits last');
    }
}
