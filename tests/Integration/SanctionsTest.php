<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Account\DataExport;
use App\Controller\Admin\BanController;
use App\Controller\Game\AppealController;
use App\Controller\Game\MessagesController;
use App\Game\Admin\AdminAudit;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Language;
use App\Game\Core\SessionManager;
use App\Game\Core\SupportTickets;
use App\Game\Enum\AuthLevel;
use App\Game\Enum\Mission;
use App\Game\Fleet\FleetDispatch;
use App\Game\Fleet\FleetDispatchRefused;
use App\Game\Sanctions\Sanction;
use App\Game\Sanctions\SanctionAppeals;
use App\Game\Sanctions\SanctionGuard;
use App\Game\Sanctions\SanctionHistory;
use App\Game\Sanctions\SanctionService;
use App\Runtime\CanonicalUrl;
use App\Security\AuthRateLimits;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Graduated sanctions: the ban history is never overwritten, unbanning ends the running row, restrictions block their
 * action with a clear message and expire, warnings count as strikes, an account ban reaches the account's players in
 * every universe, the banned player's appeal is allowed once per sanction, every sanction sends a notice and writes an
 * audit row, and the data export carries the public reason but not the internal note.
 */
final class SanctionsTest extends GameTestCase
{
    /** @var array<string, mixed> */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'ADMIN', 'TECH', 'FLEET', 'CUSTOM']);
        $this->state->LNG = $lng;
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::container()->get('request_stack')->push($request);
        $this->state->request = $request;
        $this->state->time = [
            'start'      => microtime(true),
            'end_common' => microtime(true),
            'db'         => 0,
        ];
        [$this->admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $this->state->USER = $this->admin;
        $this->state->universeEmulated = 1;
    }

    private function service(): SanctionService
    {
        return new SanctionService($this->db, $this->configs, $this->state);
    }

    private function guard(): SanctionGuard
    {
        return new SanctionGuard($this->db, $this->configs, $this->state);
    }

    /** The ticket limiters live in the cache and outlive the rolled back test data: start every test with a full budget. */
    private function resetTicketLimits(int $id): void
    {
        foreach (['limiter.ticket_hour', 'limiter.ticket_day'] as $limiter) {
            self::container()->get($limiter)->create((string) $id)->reset();
        }
    }

    private function now(): int
    {
        return $this->state->runtime->timestamp;
    }

    /**
     * @param array<mixed> $post
     * @param array<mixed> $query
     */
    private function call(string $class, string $method, array $post, array $query = []): mixed
    {
        $controller = (new $class())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));
        $controller->setSecurityServices(self::container()->get(AuthRateLimits::class), self::container()->get(CanonicalUrl::class));
        $this->state->requestPost = $post;
        $this->state->requestQuery = $query;
        $this->state->requestInput = $post + $query;
        try {
            return $controller->{$method}();
        } catch (EndOfRequest) {
            return null;
        }
    }

    public function testReBanKeepsTheHistoryAndTheLongestBanCounts(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $form = [
            'bannow'        => 1,
            'ban_id'        => $uid,
            'category'      => 'pushing',
            'why'           => 'first',
            'internal_note' => 'secret',
            'days'          => 1,
        ];

        $this->call(BanController::class, 'playersAct', $form);
        $this->call(BanController::class, 'playersAct', ['why' => 'second', 'days' => 2] + $form);

        $rows = $this->db->select('SELECT * FROM %%SANCTIONS%% WHERE user_id = :u ORDER BY id;', [':u' => $uid]);
        $this->assertCount(2, $rows);
        $this->assertSame('first', $rows[0]['public_reason']);
        $this->assertSame('second', $rows[1]['public_reason']);
        $this->assertSame('pushing', $rows[1]['category']);
        $this->assertSame('secret', $rows[1]['internal_note']);
        // the second ban extends the running one: 1 day left + 2 days
        $this->assertGreaterThan((int) $rows[0]['ends'] + 86400, (int) $rows[1]['ends']);
        $this->assertCount(2, $this->db->select('SELECT * FROM %%USERS_BANNED%% WHERE user_id = :u;', [':u' => $uid]));
        $this->assertSame((int) $rows[1]['ends'], (int) $this->loadUser($uid)['banaday']);
        $this->assertCount(2, (new SanctionHistory($this->db, $this->configs, $this->state))->forPlayer($uid));
    }

    public function testUnbanEndsTheRunningRowsInsteadOfDeletingThem(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $this->service()->issue($uid, Sanction::BAN, 'insult', 'rude', '', $this->now() + 5000, 'staff');
        $this->service()->issue($uid, Sanction::BAN, 'insult', 'rude again', '', $this->now() + 9000, 'staff');

        $this->service()->unbanPlayer($uid, 'staff2');

        $rows = $this->db->select('SELECT * FROM %%SANCTIONS%% WHERE user_id = :u ORDER BY id;', [':u' => $uid]);
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertLessThanOrEqual($this->now(), (int) $row['ends']);
            $this->assertSame('staff2', $row['lifted_by']);
            $this->assertNotNull($row['lifted_at']);
        }
        foreach ($this->db->select('SELECT * FROM %%USERS_BANNED%% WHERE user_id = :u;', [':u' => $uid]) as $record) {
            $this->assertLessThanOrEqual($this->now(), (int) $record['longer']);
        }
        $loaded = $this->loadUser($uid);
        $this->assertSame(0, (int) $loaded['bana']);
        $this->assertSame(0, (int) $loaded['banaday']);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%LOG%% WHERE `mode` = :m AND `action` = :a AND `target` = :t;', [
            ':m' => AdminAudit::MODE,
            ':a' => AdminAudit::UNBAN,
            ':t' => $uid,
        ], 'c'));
    }

    public function testEachRestrictionBlocksWithAMessageAndExpires(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $this->state->USER = $user + ['timezone' => 'UTC'];
        $types = [Sanction::RESTRICT_TRADE, Sanction::RESTRICT_TRANSPORT, Sanction::RESTRICT_MESSAGES];

        foreach ($types as $type) {
            $this->assertNull($this->guard()->refusal($uid, $type), $type . ' is free before the sanction');
            $this->service()->issue($uid, $type, 'other', 'because', '', $this->now() + 3600, 'staff', null, true, false);
            $message = $this->guard()->refusal($uid, $type);
            $this->assertIsString($message);
            $this->assertStringContainsString('because', $message);
            $this->assertStringNotContainsString('san_blocked', $message);
        }
        // an expired restriction no longer blocks
        $this->db->update('UPDATE %%SANCTIONS%% SET ends = :e WHERE user_id = :u;', [
            ':e' => $this->now() - 10,
            ':u' => $uid,
        ]);
        foreach ($types as $type) {
            $this->assertNull($this->guard()->refusal($uid, $type), $type . ' expired');
        }
    }

    public function testChatMuteSetsAndLiftingResetsTheChatMute(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $id = $this->service()->issue($uid, Sanction::MUTE_CHAT, 'insult', 'rude', '', $this->now() + 3600, 'staff', null, true, false);
        $this->assertSame($this->now() + 3600, (int) $this->loadUser($uid)['chat_muted_until']);

        $this->assertTrue($this->service()->lift($id, 'staff'));
        $this->assertSame(0, (int) $this->loadUser($uid)['chat_muted_until']);
        $this->assertFalse($this->service()->lift($id, 'staff'), 'a lifted sanction cannot be lifted again');
    }

    public function testMessageRestrictionBlocksPrivateMessages(): void
    {
        [$sender] = $this->createPlayer();
        [$receiver] = $this->createPlayer();
        $this->state->USER = $sender + ['timezone' => 'UTC'];
        $this->service()->issue((int) $sender['id'], Sanction::RESTRICT_MESSAGES, 'insult', 'no pm', '', $this->now() + 3600, 'staff', null, true, false);

        $response = $this->call(MessagesController::class, 'send', [
            'to'      => [$receiver['username']],
            'subject' => 'hi',
            'text'    => 'hello',
        ]);

        $this->assertStringContainsString('no pm', (string) $response->getContent());
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%MESSAGES%% WHERE message_sender = :s AND message_type = 1;', [':s' => $sender['id']], 'c'));
    }

    public function testTradeRestrictionRefusesTheMarketOfferDispatch(): void
    {
        $resource = $this->elements()->columnMap();
        [$user, $planet] = $this->createPlayer([], [
            $resource[202] => 10,
            'metal'        => 1e6,
            'crystal'      => 1e6,
            'deuterium'    => 1e6,
        ]);
        $this->state->USER = $user;
        $this->state->PLANET = $planet;
        $this->service()->issue((int) $user['id'], Sanction::RESTRICT_TRADE, 'pushing', 'no trading', '', $this->now() + 3600, 'staff', null, true, false);
        $marketSlot = $this->configs->get(1)->max_planets + 2;
        $session = (new SessionManager($this->db, $this->configs, $this->state))->load();
        $session->fleet = ['tok' => [
            'time'         => time(), 'distance' => 1000, 'targetGalaxy' => $planet['galaxy'], 'targetSystem' => $planet['system'],
            'targetPlanet' => $marketSlot, 'targetType' => 1, 'fleetGroup' => 0, 'fleet' => [202 => 10], 'fleetRoom' => 50000,
            'fleetSpeed'   => 10, 'ownPlanet' => $planet['id'],
        ]];
        $session->save();
        $this->state->requestInput = [
            'token'    => 'tok', 'mission' => Mission::Trade->value, 'markettype' => 0, 'resEx' => 3, 'exchange' => 100,
            'staytime' => 1, 'visibility' => 0, 'maxFlightTime' => 0, 'metal' => 100,
        ];

        try {
            (new FleetDispatch($this->db, $this->configs, $this->state))->dispatch();
            $this->fail('the dispatch should be refused');
        } catch (FleetDispatchRefused $refused) {
            $this->assertStringContainsString('no trading', $refused->getMessage());
        }
    }

    public function testWarningsCountAsStrikesUntilLifted(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $history = new SanctionHistory($this->db, $this->configs, $this->state);
        $this->assertSame(0, $history->strikes($uid));

        $first = $this->service()->issue($uid, Sanction::WARNING, 'bashing', 'stop it', '', null, 'staff', null, true, false);
        $this->service()->issue($uid, Sanction::WARNING, 'bashing', 'stop it again', '', 12345, 'staff', null, true, false);

        $this->assertSame(2, $history->strikes($uid));
        $this->assertSame([$uid => 2], $history->strikesFor([$uid]));
        $this->assertNull($this->db->selectSingle('SELECT ends FROM %%SANCTIONS%% WHERE id = :i;', [':i' => $first], 'ends'), 'a warning has no end');
        $this->assertSame(0, (int) $this->loadUser($uid)['bana'], 'a warning does not ban');
        $this->service()->lift($first, 'staff');
        $this->assertSame(1, $history->strikes($uid));
    }

    public function testAccountBanReachesThePlayersOfEveryUniverseOnlyWhenAsked(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $accountId = (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $uid], 'account_id');
        // a second player of the same account in another universe
        $this->db->insert("INSERT INTO %%USERS%% SET username = 'other-uni-player', universe = 2, authlevel = 0;");
        $otherId = (int) $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%ACCOUNTS_TO_USERS%% SET account_id = :a, user_id = :u;', [
            ':a' => $accountId,
            ':u' => $otherId,
        ]);

        $this->service()->banAccount($accountId, 'multi', 'multi accounts', '', $this->now() + 3600, 'staff', false, 1);
        $this->assertSame(1, (int) $this->loadUser($uid)['bana']);
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT bana FROM %%USERS%% WHERE id = :u;', [':u' => $otherId], 'bana'), 'without the checkbox only this universe');
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT bana FROM %%ACCOUNTS%% WHERE id = :a;', [':a' => $accountId], 'bana'));

        $this->service()->unbanAccount($accountId, 'staff');
        $this->assertSame(0, (int) $this->loadUser($uid)['bana']);

        $this->service()->banAccount($accountId, 'multi', 'multi accounts', '', $this->now() + 3600, 'staff', true, 1);
        $this->assertSame(1, (int) $this->loadUser($uid)['bana']);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT bana FROM %%USERS%% WHERE id = :u;', [':u' => $otherId], 'bana'));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT bana FROM %%ACCOUNTS%% WHERE id = :a;', [':a' => $accountId], 'bana'));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%SANCTIONS%% WHERE user_id = :u AND account_id = :a;', [
            ':u' => $otherId,
            ':a' => $accountId,
        ], 'c'));

        $this->service()->unbanAccount($accountId, 'staff');
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT bana FROM %%USERS%% WHERE id = :u;', [':u' => $otherId], 'bana'));
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT bana FROM %%ACCOUNTS%% WHERE id = :a;', [':a' => $accountId], 'bana'));
        $this->db->delete('DELETE FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $otherId]);
        $this->db->delete('DELETE FROM %%USERS%% WHERE id = :u;', [':u' => $otherId]);
    }

    public function testBannedPlayerCanAppealExactlyOncePerSanction(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $this->state->USER = $this->loadUser($uid) + ['timezone' => 'UTC'];
        $first = $this->service()->issue($uid, Sanction::BAN, 'other', 'banned', '', $this->now() + 3600, 'staff', null, true, false);
        $second = $this->service()->issue($uid, Sanction::WARNING, 'other', 'warned', '', null, 'staff', null, true, false);
        $this->assertSame(1, (int) $this->loadUser($uid)['bana']);

        $this->resetTicketLimits($uid);
        $this->call(AppealController::class, 'send', ['id' => $first, 'message' => 'I did nothing']);
        $this->call(AppealController::class, 'send', ['id' => $first, 'message' => 'a second try']);

        $tickets = $this->db->select('SELECT * FROM %%TICKETS%% WHERE sanction_id = :s;', [':s' => $first]);
        $this->assertCount(1, $tickets, 'one appeal ticket per sanction');
        $this->assertSame($uid, (int) $tickets[0]['ownerID']);
        $answers = (new SupportTickets($this->db, $this->configs, $this->state))->playerThread((int) $tickets[0]['ticketID'], $uid);
        $this->assertCount(2, $answers, 'the second message is an answer in the same thread');
        $this->assertSame('exists', (new SanctionAppeals($this->db, $this->configs, $this->state))->open($uid, 'x', $first, 's', 'm'));
        // another sanction has its own appeal; foreign sanctions have none
        $this->assertIsInt((new SanctionAppeals($this->db, $this->configs, $this->state))->open($uid, 'x', $second, 's', 'm'));
        [$other] = $this->createPlayer();
        $this->assertSame('not_found', (new SanctionAppeals($this->db, $this->configs, $this->state))->open((int) $other['id'], 'y', $first, 's', 'm'));
        // the ticket is shown on the sanction
        $history = (new SanctionHistory($this->db, $this->configs, $this->state))->forPlayer($uid);
        $byId = array_column($history, 'appeal_ticket', 'id');
        $this->assertSame((int) $tickets[0]['ticketID'], (int) $byId[$first]);
    }

    public function testAccountBannedUserFilesExactlyOneAppealWithoutEnteringAUniverse(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $accountId = (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $uid], 'account_id');
        $this->service()->banAccount($accountId, 'multi', 'multi accounts', '', $this->now() + 3600, 'staff', true, 1);
        $this->state->ACCOUNT = $this->db->selectSingle('SELECT * FROM %%ACCOUNTS%% WHERE `id` = :id;', [':id' => $accountId]) + [
            'timezone'     => 'UTC',
            'signalColors' => [],
            'colors'       => [],
        ];

        $this->resetTicketLimits($accountId);
        $send = function (string $message): ?\Symfony\Component\HttpFoundation\Response {
            $controller = (new \App\Controller\Account\AppealController())->withGameServices($this->db, $this->configs, $this->state);
            $controller->setRouter(self::container()->get('router'));
            $controller->setSecurityServices(self::container()->get(AuthRateLimits::class), self::container()->get(CanonicalUrl::class));
            $controller->setAppealLimits(self::container()->get(AuthRateLimits::class));
            $this->state->requestPost = $this->state->requestInput = ['message' => $message];
            try {
                return $controller->send();
            } catch (EndOfRequest) {
                return null;
            }
        };

        $first = $send('I was not multi-accounting');
        $this->assertStringContainsString($this->state->LNG['san_appeal_sent'], (string) $first?->getContent());
        $second = $send('a second try');
        $this->assertStringContainsString($this->state->LNG['san_appeal_received'], (string) $second?->getContent());

        $tickets = $this->db->select('SELECT t.* FROM %%TICKETS%% t INNER JOIN %%SANCTIONS%% s ON s.`id` = t.`sanction_id` WHERE s.`account_id` = :a;', [':a' => $accountId]);
        $this->assertCount(1, $tickets);
        $this->assertSame($uid, (int) $tickets[0]['ownerID']);
        $this->assertCount(1, (new SupportTickets($this->db, $this->configs, $this->state))->playerThread((int) $tickets[0]['ticketID'], $uid));
    }

    public function testEverySanctionSendsANoticeAndWritesAnAuditRow(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];

        $id = $this->service()->issue($uid, Sanction::WARNING, 'cheating', 'no tools please', 'internal only', null, 'staff');

        $message = $this->db->selectSingle('SELECT * FROM %%MESSAGES%% WHERE message_owner = :u AND message_type = 4 ORDER BY message_id DESC LIMIT 1;', [':u' => $uid]);
        $this->assertNotEmpty($message, 'the player got a system message');
        $this->assertStringContainsString('no tools please', $message['message_text']);
        $this->assertStringContainsString('Cheating', $message['message_text']);
        $this->assertStringContainsString('/game/appeal/' . $id, $message['message_text']);
        $this->assertStringNotContainsString('internal only', $message['message_text']);

        $rows = $this->db->select('SELECT * FROM %%LOG%% WHERE `mode` = :m AND `action` = :a AND `target` = :t;', [
            ':m' => AdminAudit::MODE,
            ':a' => AdminAudit::SANCTION_WARN,
            ':t' => $uid,
        ]);
        $this->assertCount(1, $rows);

        $this->service()->lift($id, 'staff');
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT COUNT(*) AS c FROM %%LOG%% WHERE `mode` = :m AND `action` = :a AND `target` = :t;', [
            ':m' => AdminAudit::MODE,
            ':a' => AdminAudit::SANCTION_LIFT,
            ':t' => $uid,
        ], 'c'));
    }

    public function testDataExportCarriesThePublicReasonButNeitherNoteNorAuthor(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $accountId = (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $uid], 'account_id');
        $this->service()->issue($uid, Sanction::BAN, 'multi', 'public-reason-text', 'INTERNAL-NOTE-TEXT', $this->now() + 3600, 'secret-staff-name', null, true, false);

        $json = json_encode(self::container()->get(DataExport::class)->build($accountId, 1700000000), JSON_THROW_ON_ERROR);

        $this->assertStringContainsString('sanction_records', $json);
        $this->assertStringContainsString('public-reason-text', $json);
        $this->assertStringNotContainsString('INTERNAL-NOTE-TEXT', $json);
        $this->assertStringNotContainsString('secret-staff-name', $json);
    }
}
