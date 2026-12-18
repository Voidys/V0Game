<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Fleet\FleetTemplateStore;
use App\Game\AdvancedStats\AdvancedStatsEnum;
use App\Game\Alliance\AllianceAidService;
use App\Game\Alliance\AllianceApplicationService;
use App\Game\Alliance\AllianceGrowthService;
use App\Game\Alliance\AllianceInvitationService;
use App\Game\Alliance\AllianceLibraryService;
use App\Game\Alliance\AllianceOperationsService;
use App\Game\Alliance\AllianceServices;
use App\Game\Alliance\AllianceSosService;
use App\Game\Alliance\AllianceTreasuryService;
use App\Game\Engagement\AllianceGoals\AllianceGoals;
use App\Game\Engagement\Week;
use App\Tests\Support\GameTestCase;

/**
 * The alliance hub: recruiting profile and finder filters, invitations, operations, SOS beacons, aid board, treasury
 * projects and relief, onboarding/mentorship, the shared template library and the weekly goal contribution tracking.
 */
final class AllianceHubTest extends GameTestCase
{
    /** @var list<int> */
    private array $allianceIds = [];

    protected function tearDown(): void
    {
        foreach ($this->allianceIds as $allianceId) {
            foreach (['ALLIANCE', 'ALLIANCE_RANK', 'ALLIANCE_REQUEST', 'ALLIANCE_INVITATIONS', 'ALLIANCE_OPERATIONS',
                'ALLIANCE_SOS', 'ALLIANCE_AID', 'ALLIANCE_TREASURY_LOG', 'ALLIANCE_PROJECTS', 'ALLIANCE_CONTRIBUTIONS',
                'ALLIANCE_FLEET_TEMPLATES', 'ALLIANCE_MENTORS', 'ALLIANCE_MEMBER_TASKS', 'ALLIANCE_TARGETS', 'ALLIANCE_PAGES'] as $table) {
                $column = $table === 'ALLIANCE' ? 'id' : 'alliance_id';
                if ($table === 'ALLIANCE_RANK') {
                    $column = 'allianceID';
                } elseif ($table === 'ALLIANCE_REQUEST') {
                    $column = 'allianceID';
                }
                $this->db->delete("DELETE FROM %%$table%% WHERE `$column` = :a;", [':a' => $allianceId]);
            }
            $this->db->delete('DELETE FROM %%DIPLO%% WHERE owner_1 = :a OR owner_2 = :a;', [':a' => $allianceId]);
            $this->db->delete('DELETE FROM %%ENG_ALLIANCE_GOAL_CONTRIB%% WHERE `goal_id` IN (SELECT `id` FROM %%ENG_ALLIANCE_GOALS%% WHERE `alliance_id` = :a2);', [':a2' => $allianceId]);
            $this->db->delete('DELETE FROM %%ENG_ALLIANCE_GOALS%% WHERE `alliance_id` = :a;', [':a' => $allianceId]);
        }
        $this->allianceIds = [];
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $actor
     */
    private function services(array $actor): AllianceServices
    {
        $this->state->USER = $actor;

        return new AllianceServices($this->db, $this->configs, $this->state);
    }

    /** @return array<string, mixed> */
    private function player(): array
    {
        return $this->createPlayer()[0];
    }

    /**
     * Founds an alliance with a fresh player; returns [owner row, alliance row].
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function foundAlliance(string $tag, string $name): array
    {
        $owner = $this->player();
        $this->services($owner)->membership()->found($tag, $name);
        $alliance = $this->db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE ally_tag = :tag AND ally_universe = 1;', [':tag' => $tag]);
        $this->allianceIds[] = (int) $alliance['id'];

        return [$this->loadUser((int) $owner['id']), $alliance];
    }

    /**
     * Adds a fresh player to the alliance and returns the loaded user row.
     *
     * @param array<string, mixed> $alliance
     * @param array<string, mixed>|null $player
     * @return array<string, mixed>
     */
    private function member(array $alliance, ?array $player = null): array
    {
        $player ??= $this->player();
        $this->db->update('UPDATE %%USERS%% SET ally_id = :a, ally_register_time = 1 WHERE id = :u;', [
            ':a' => $alliance['id'], ':u' => $player['id'],
        ]);
        $this->db->update('UPDATE %%ALLIANCE%% SET ally_members = (SELECT COUNT(*) FROM %%USERS%% WHERE ally_id = :a) WHERE id = :a2;', [
            ':a' => $alliance['id'], ':a2' => $alliance['id'],
        ]);

        return $this->loadUser((int) $player['id']);
    }

    /** @return array<string, mixed> */
    private function allianceNow(int $allianceId): array
    {
        return $this->db->selectSingle('SELECT * FROM %%ALLIANCE%% WHERE id = :id;', [':id' => $allianceId]);
    }

    public function testProfileSettingsAndFinderFilters(): void
    {
        [$owner, $alliance] = $this->foundAlliance('PRF', 'Profile Alliance');
        $input = [
            'owner_range'        => 'Leader',
            'web'                => '',
            'image'              => '',
            'request_notallow'   => 0,
            'ally_max_members'   => 20,
            'request_min_points' => 0,
            'stats'              => 1,
            'diplo'              => 1,
            'ally_tag'           => 'PRF',
            'ally_name'          => 'Profile Alliance',
            'tagline'            => 'Night owls welcome',
            'recruiting'         => 1,
            'newbie_friendly'    => 1,
            'style'              => 2,
            'language'           => 'de',
            'crest'              => 'radar',
            'crest_color'        => 'sky',
            'apply_questions'    => "Why us?\nHow active are you?",
            'text'               => 'x',
            'textMode'           => 'external',
        ];
        $this->services($owner)->settings()->save($alliance, $input);
        $row = $this->allianceNow((int) $alliance['id']);
        self::assertSame('Night owls welcome', $row['ally_tagline']);
        self::assertSame('radar', $row['ally_crest']);
        self::assertSame('sky', $row['ally_crest_color']);
        self::assertSame('de', $row['ally_language']);
        self::assertSame(2, (int) $row['ally_style']);
        self::assertSame("Why us?\nHow active are you?", $row['ally_apply_questions']);
        self::assertSame(['Why us?', 'How active are you?'], AllianceApplicationService::questionsFrom($row['ally_apply_questions']));

        $applications = $this->services($owner)->applications();
        $filters = [
            'recruiting' => true,
            'newbie'     => true,
            'language'   => 'de',
            'style'      => 2,
        ];
        $found = $applications->search('', $filters);
        self::assertContains((int) $alliance['id'], array_column($found, 'id'));
        $entry = array_values(array_filter($found, fn(array $r): bool => (int) $r['id'] === (int) $alliance['id']))[0];
        self::assertTrue($entry['recruiting']);
        self::assertTrue($entry['newbieFriendly']);
        self::assertSame('de', $entry['language']);
        self::assertSame('radar', $entry['crest']);
        self::assertNotContains((int) $alliance['id'], array_column($applications->search('', ['language' => 'en']), 'id'));
        self::assertNotContains((int) $alliance['id'], array_column($applications->search('', ['style' => 1]), 'id'));

        // a closed alliance disappears from the recruiting filter and refuses applications
        $input['recruiting'] = 0;
        $this->services($owner)->settings()->save($this->allianceNow((int) $alliance['id']), $input);
        self::assertNotContains((int) $alliance['id'], array_column($applications->search('', [
            'recruiting' => true,
            'language'   => 'de',
        ]), 'id'));
        $recruit = $this->player();
        $this->state->USER = $recruit;
        $this->expectException(\App\Game\Alliance\AllianceException::class);
        $applications->applicationTarget((int) $alliance['id']);
    }

    public function testInvitationsCanBeSentAcceptedAndDeclined(): void
    {
        [$owner, $alliance] = $this->foundAlliance('INV', 'Invite Alliance');
        $target = $this->player();
        $other = $this->player();
        $invitations = $this->services($owner)->invitations();

        self::assertSame(AllianceInvitationService::NOT_FOUND, $invitations->invite($alliance, (int) $owner['id'], 'nobody-here', ''));
        self::assertSame(AllianceInvitationService::SELF, $invitations->invite($alliance, (int) $owner['id'], (string) $owner['username'], ''));
        $this->db->update('UPDATE %%ALLIANCE%% SET ally_recruiting = 1 WHERE id = :a;', [':a' => $alliance['id']]);
        $alliance = $this->allianceNow((int) $alliance['id']);
        self::assertSame(AllianceInvitationService::OK, $invitations->invite($alliance, (int) $owner['id'], (string) $target['username'], 'Join us'));
        self::assertSame(AllianceInvitationService::ALREADY, $invitations->invite($alliance, (int) $owner['id'], (string) $target['username'], 'Join us'));
        self::assertCount(1, $invitations->pendingFor((int) $target['id']));
        self::assertCount(1, $invitations->listFor($alliance));

        $invite = $invitations->pendingFor((int) $target['id'])[0];
        self::assertSame(AllianceInvitationService::OK, $invitations->accept((string) $invite['id'], (int) $target['id']));
        $target = $this->loadUser((int) $target['id']);
        self::assertSame((int) $alliance['id'], (int) $target['ally_id']);
        self::assertCount(0, $invitations->pendingFor((int) $target['id']));
        self::assertSame(AllianceInvitationService::MEMBER, $invitations->invite($alliance, (int) $owner['id'], (string) $target['username'], ''));

        // decline, cooldown and manager cancel
        $alliance = $this->allianceNow((int) $alliance['id']);
        self::assertSame(AllianceInvitationService::OK, $invitations->invite($alliance, (int) $owner['id'], (string) $other['username'], ''));
        $invite = $invitations->pendingFor((int) $other['id'])[0];
        $invitations->decline((string) $invite['id'], (int) $other['id']);
        self::assertCount(0, $invitations->pendingFor((int) $other['id']));
        self::assertSame(AllianceInvitationService::COOLDOWN, $invitations->invite($alliance, (int) $owner['id'], (string) $other['username'], ''));
        self::assertSame(AllianceInvitationService::MISSING, $invitations->accept((string) $invite['id'], (int) $other['id']));

        // rights are enforced in the service and bots cannot be invited
        $plain = $this->member($alliance);
        self::assertSame(AllianceInvitationService::DENIED, $this->services($plain)->invitations()->invite($alliance, (int) $plain['id'], (string) $other['username'], ''));
        $bot = $this->player();
        $this->db->insert(
            'INSERT INTO %%BOT_PLAYERS%% (`user_id`, `universe`, `profile_id`, `personality`, `created_at`) VALUES (:u, 1, 1, \'{}\', 1);',
            [':u' => $bot['id']],
        );
        self::assertSame(AllianceInvitationService::BOT, $invitations->invite($alliance, (int) $owner['id'], (string) $bot['username'], ''));
        $this->db->delete('DELETE FROM %%BOT_PLAYERS%% WHERE `user_id` = :u;', [':u' => $bot['id']]);
    }

    public function testOperationsSignupsCloseAndRenameContributions(): void
    {
        [$owner, $alliance] = $this->foundAlliance('OPS', 'Operations Alliance');
        $member = $this->member($alliance);
        $now = $this->state->runtime->timestamp;
        $ops = $this->services($owner)->operations();

        self::assertSame(AllianceOperationsService::INVALID, $ops->create($alliance, (int) $owner['id'], [
            'type'        => 'strike', 'title' => 'Too late', 'note' => '', 'galaxy' => 1, 'system' => 1, 'planet' => 1,
            'planet_type' => 1, 'target_time' => $now - 10,
        ]));
        self::assertSame(AllianceOperationsService::OK, $ops->create($alliance, (int) $owner['id'], [
            'type'        => 'strike', 'title' => 'Big raid', 'note' => 'Bring recyclers', 'galaxy' => 1, 'system' => 2, 'planet' => 3,
            'planet_type' => 1, 'target_time' => $now + 3600,
        ]));
        $list = $ops->listFor((int) $alliance['id'], (int) $owner['id']);
        self::assertCount(1, $list['open']);
        $op = $list['open'][0];
        self::assertSame('Big raid', $op['title']);
        self::assertSame(AllianceOperationsService::OK, $ops->signup((int) $alliance['id'], (int) $op['id'], (int) $member['id'], 'recycler', true, '2 fleets'));
        $signups = $ops->signups((int) $op['id'], (int) $member['id']);
        self::assertCount(1, $signups);
        self::assertSame('recycler', $signups[0]['role']);
        self::assertSame(1, (int) $signups[0]['ready']);
        self::assertSame('ok', $this->services($member)->growth()->checklist((int) $member['id'], (int) $alliance['id'])['tasks'][4]['done'] ? 'ok' : 'missing');

        $other = $this->member($alliance);
        self::assertSame(AllianceOperationsService::DENIED, $ops->close($alliance, (int) $op['id'], (int) $other['id'], false, ''));
        // closing before the target time records the debrief but pays no contribution points
        $this->db->update('UPDATE %%ALLIANCE_OPERATIONS%% SET `target_time` = :t WHERE `id` = :id;', [
            ':t' => $now + 100, ':id' => $op['id'],
        ]);
        self::assertSame(AllianceOperationsService::OK, $ops->close($alliance, (int) $op['id'], (int) $owner['id'], false, 'Too early'));
        self::assertSame(0, (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_CONTRIBUTIONS%% WHERE `alliance_id` = :a AND `kind` = \'operations\';',
            [':a' => $alliance['id']],
            'c',
        ));
        // a second operation that really took place pays the creator and participants
        self::assertSame(AllianceOperationsService::OK, $ops->create($alliance, (int) $owner['id'], [
            'type'        => 'strike', 'title' => 'Got through', 'note' => '', 'galaxy' => 1, 'system' => 2, 'planet' => 4,
            'planet_type' => 1, 'target_time' => $now + 3600,
        ]));
        $op2 = $ops->listFor((int) $alliance['id'], (int) $owner['id'])['open'][0];
        self::assertSame(AllianceOperationsService::OK, $ops->signup((int) $alliance['id'], (int) $op2['id'], (int) $member['id'], 'attacker', true, ''));
        $this->db->update('UPDATE %%ALLIANCE_OPERATIONS%% SET `target_time` = :t WHERE `id` = :id;', [
            ':t' => $now - 10, ':id' => $op2['id'],
        ]);
        self::assertSame(AllianceOperationsService::OK, $ops->close($alliance, (int) $op2['id'], (int) $owner['id'], false, 'Target cleared'));
        $op = $op2;
        $closed = $ops->find((int) $alliance['id'], (int) $op['id']);
        self::assertSame(AllianceOperationsService::DONE, (int) $closed['status']);
        self::assertSame('Target cleared', $closed['debrief']);
        $contributions = $this->db->select(
            'SELECT `user_id`, `points` FROM %%ALLIANCE_CONTRIBUTIONS%% WHERE `alliance_id` = :a AND `kind` = \'operations\';',
            [':a' => $alliance['id']],
        );
        $points = [];
        foreach ($contributions as $row) {
            $points[(int) $row['user_id']] = (int) $row['points'];
        }
        self::assertSame(10, $points[(int) $owner['id']]);
        self::assertSame(5, $points[(int) $member['id']]);
        self::assertGreaterThan(0, (int) $this->allianceNow((int) $alliance['id'])['ally_renown']);
    }

    public function testSosRequiresAHostileFleetAndRecordsResponders(): void
    {
        [$owner, $alliance] = $this->foundAlliance('SOS', 'SOS Alliance');
        $attacker = $this->player();
        $defender = $this->member($alliance);
        $planet = $this->db->selectSingle('SELECT * FROM %%PLANETS%% WHERE id_owner = :u ORDER BY id ASC LIMIT 1;', [':u' => $defender['id']]);
        $sos = $this->services($defender)->sos();
        self::assertSame(AllianceSosService::NO_ATTACK, $sos->raise((int) $alliance['id'], (int) $defender['id'], (int) $planet['id']));

        $arrival = $this->state->runtime->timestamp + 900;
        $this->db->insert(
            'INSERT INTO %%FLEETS%% (`universe`, `mission`, `owner`, `target_owner`, `start_id`, `start_galaxy`, `start_system`,
                `start_planet`, `start_type`, `end_id`, `end_galaxy`, `end_system`, `end_planet`, `end_type`, `arrival_time`, `status`)
             VALUES (1, 1, :attacker, :defender, :startId, 1, 1, 1, 1, :endId, :g, :s, :p, 1, :arrival, 0);',
            [
                ':attacker' => $attacker['id'], ':defender' => $defender['id'], ':startId' => $attacker['id'],
                ':endId'    => $planet['id'], ':g' => $planet['galaxy'], ':s' => $planet['system'], ':p' => $planet['planet'],
                ':arrival'  => $arrival,
            ],
        );
        self::assertSame(AllianceSosService::OK, $sos->raise((int) $alliance['id'], (int) $defender['id'], (int) $planet['id']));
        self::assertSame(AllianceSosService::COOLDOWN, $sos->raise((int) $alliance['id'], (int) $defender['id'], (int) $planet['id']));
        $active = $sos->active((int) $alliance['id'], (int) $defender['id']);
        self::assertCount(1, $active);
        self::assertSame($arrival, (int) $active[0]['arrival_at']);
        $toggle = $sos->toggleResponse((int) $alliance['id'], (int) $active[0]['id'], (int) $defender['id']);
        self::assertSame('ok', $toggle);
        self::assertTrue($sos->active((int) $alliance['id'], (int) $defender['id'])[0]['responding']);
        self::assertSame(1, (int) $sos->active((int) $alliance['id'], (int) $owner['id'])[0]['responses']);
    }

    public function testAidBoardRequestHelpConfirmAndReopen(): void
    {
        [$owner, $alliance] = $this->foundAlliance('AID', 'Aid Alliance');
        $requester = $this->member($alliance);
        $helper = $this->member($alliance);
        $planet = $this->db->selectSingle('SELECT * FROM %%PLANETS%% WHERE id_owner = :u ORDER BY id ASC LIMIT 1;', [':u' => $requester['id']]);
        $aid = $this->services($requester)->aid();
        self::assertSame(AllianceAidService::NO_PLANET, $aid->create((int) $alliance['id'], (int) $requester['id'], 9999999, 'metal', 10000, ''));
        self::assertSame(AllianceAidService::INVALID, $aid->create((int) $alliance['id'], (int) $requester['id'], (int) $planet['id'], 'metal', 10, ''));
        self::assertSame(AllianceAidService::OK, $aid->create((int) $alliance['id'], (int) $requester['id'], (int) $planet['id'], 'metal', 10000, 'Need a mine'));
        self::assertSame(AllianceAidService::EXISTS, $aid->create((int) $alliance['id'], (int) $requester['id'], (int) $planet['id'], 'crystal', 10000, ''));
        $request = $aid->board((int) $alliance['id'], (int) $requester['id'])['active'][0];
        self::assertSame(AllianceAidService::OWN, $aid->help((int) $alliance['id'], (int) $request['id'], (int) $requester['id']));
        self::assertSame(AllianceAidService::OK, $aid->help((int) $alliance['id'], (int) $request['id'], (int) $helper['id']));
        self::assertSame(AllianceAidService::TAKEN, $aid->help((int) $alliance['id'], (int) $request['id'], (int) $owner['id']));
        self::assertSame(AllianceAidService::OK, $aid->reopen((int) $alliance['id'], (int) $request['id'], (int) $requester['id'], false));
        self::assertSame(AllianceAidService::OK, $aid->help((int) $alliance['id'], (int) $request['id'], (int) $helper['id']));
        self::assertSame(AllianceAidService::DENIED, $aid->confirm((int) $alliance['id'], (int) $request['id'], (int) $helper['id']));
        self::assertSame(AllianceAidService::OK, $aid->confirm((int) $alliance['id'], (int) $request['id'], (int) $requester['id']));
        self::assertSame(AllianceAidService::CLOSED, $aid->confirm((int) $alliance['id'], (int) $request['id'], (int) $requester['id']));
        $points = (int) $this->db->selectSingle(
            'SELECT COALESCE(SUM(`points`), 0) AS p FROM %%ALLIANCE_CONTRIBUTIONS%% WHERE `alliance_id` = :a AND `user_id` = :u AND `kind` = \'aid\';',
            [':a' => $alliance['id'], ':u' => $helper['id']],
            'p',
        );
        self::assertSame(10, $points);
    }

    public function testTreasuryDonationProjectsAndRelief(): void
    {
        [$owner, $alliance] = $this->foundAlliance('TRS', 'Treasury Alliance');
        [$owner, $home] = $this->createPlayerWithRichHome();
        $this->db->update('UPDATE %%USERS%% SET ally_id = :a WHERE id = :u;', [
            ':a' => $alliance['id'],
            ':u' => $owner['id'],
        ]);
        $this->db->update('UPDATE %%ALLIANCE%% SET ally_members = 1 WHERE id = :a;', [':a' => $alliance['id']]);
        $alliance = $this->allianceNow((int) $alliance['id']);
        $member = $this->member($alliance);
        $treasury = $this->services($owner)->treasury();

        self::assertSame(AllianceTreasuryService::INSUFFICIENT, $treasury->donate((int) $alliance['id'], (int) $owner['id'], (int) $home['id'], [
            'metal'     => 9999999999,
            'crystal'   => 0,
            'deuterium' => 0,
        ]));
        self::assertSame(AllianceTreasuryService::OK, $treasury->donate((int) $alliance['id'], (int) $owner['id'], (int) $home['id'], [
            'metal'     => 3500000,
            'crystal'   => 3500000,
            'deuterium' => 1000000,
        ]));
        $wallet = $treasury->wallet((int) $alliance['id']);
        self::assertSame(3500000, $wallet['metal']);
        self::assertSame(AllianceTreasuryService::OK, $treasury->buyProject((int) $alliance['id'], (int) $owner['id'], 'command_post'));
        self::assertSame(AllianceTreasuryService::EXISTS, $treasury->buyProject((int) $alliance['id'], (int) $owner['id'], 'command_post'));
        self::assertTrue($treasury->hasProject((int) $alliance['id'], 'command_post'));
        self::assertSame(AllianceOperationsService::COMMAND_MAX_ACTIVE, $this->services($owner)->operations()->maxActive((int) $alliance['id']));
        self::assertSame(AllianceTreasuryService::OK, $treasury->relief((int) $alliance['id'], (int) $owner['id'], (int) $member['id'], [
            'metal'     => 100000,
            'crystal'   => 0,
            'deuterium' => 0,
        ]));
        self::assertSame(AllianceTreasuryService::LIMIT, $treasury->relief((int) $alliance['id'], (int) $owner['id'], (int) $member['id'], [
            'metal'     => 1000,
            'crystal'   => 0,
            'deuterium' => 0,
        ]));
        $memberHome = $this->db->selectSingle('SELECT * FROM %%PLANETS%% WHERE id_owner = :u ORDER BY id ASC LIMIT 1;', [':u' => $member['id']]);
        self::assertGreaterThanOrEqual(100000, (float) $memberHome['metal']);
        self::assertNotEmpty($treasury->ledger((int) $alliance['id']));
        self::assertNotEmpty($this->services($owner)->renown()->leaderboard((int) $alliance['id']));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function createPlayerWithRichHome(): array
    {
        return $this->createPlayer([], [
            'metal'     => 12000000,
            'crystal'   => 12000000,
            'deuterium' => 12000000,
        ]);
    }

    public function testOnboardingMentorshipAndSharedLibrary(): void
    {
        [$owner, $alliance] = $this->foundAlliance('GRW', 'Growth Alliance');
        $mentor = $this->member($alliance);
        $apprentice = $this->member($alliance);
        $growth = $this->services($mentor)->growth();
        self::assertSame('ok', $growth->completeTask((int) $apprentice['id'], (int) $alliance['id'], 'intro'));
        self::assertSame(AllianceGrowthService::INVALID, $growth->completeTask((int) $apprentice['id'], (int) $alliance['id'], 'mentor'));
        $growth->setMentorOptIn((int) $mentor['id'], true);
        self::assertTrue($growth->isMentorOptIn((int) $mentor['id']));
        self::assertSame(AllianceGrowthService::OK, $this->services($apprentice)->growth()->requestMentor((int) $alliance['id'], (int) $apprentice['id'], (int) $mentor['id']));
        self::assertSame(AllianceGrowthService::EXISTS, $this->services($apprentice)->growth()->requestMentor((int) $alliance['id'], (int) $apprentice['id'], (int) $mentor['id']));
        $pair = $growth->activePairFor((int) $apprentice['id'], (int) $alliance['id']);
        self::assertNotNull($pair);
        foreach (['wiki', 'fleet_save'] as $task) {
            $this->services($apprentice)->growth()->completeTask((int) $apprentice['id'], (int) $alliance['id'], $task);
        }
        $tasks = $this->services($apprentice)->growth()->checklist((int) $apprentice['id'], (int) $alliance['id'])['tasks'];
        self::assertTrue($tasks[3]['done']);
        self::assertFalse($tasks[4]['done']);
        // operation task via signup completes the last step and awards the onboarding contribution
        $now = $this->state->runtime->timestamp;
        $ops = $this->services($mentor)->operations();
        self::assertSame(AllianceOperationsService::OK, $ops->create($alliance, (int) $mentor['id'], [
            'type'        => 'recon', 'title' => 'Scout', 'note' => '', 'galaxy' => 1, 'system' => 1, 'planet' => 2,
            'planet_type' => 1, 'target_time' => $now + 1200,
        ]));
        $op = $ops->listFor((int) $alliance['id'], (int) $mentor['id'])['open'][0];
        self::assertSame(AllianceOperationsService::OK, $ops->signup((int) $alliance['id'], (int) $op['id'], (int) $apprentice['id'], 'scout', false, ''));
        self::assertTrue($this->services($apprentice)->growth()->checklist((int) $apprentice['id'], (int) $alliance['id'])['complete']);
        $onboarding = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_CONTRIBUTIONS%% WHERE `alliance_id` = :a AND `user_id` = :u AND `kind` = \'onboarding\';',
            [':a' => $alliance['id'], ':u' => $apprentice['id']],
            'c',
        );
        self::assertSame(1, $onboarding);
        self::assertSame(AllianceGrowthService::OK, $growth->endPair((int) $alliance['id'], (int) $pair['id'], (int) $mentor['id'], false));

        $library = $this->services($owner)->library();
        self::assertSame(AllianceLibraryService::OK, $library->add((int) $alliance['id'], (int) $owner['id'], 'Probe run', [
            210 => 20,
            202 => 5,
        ]));
        $template = $library->templates((int) $alliance['id'])[0];
        self::assertSame(AllianceLibraryService::DENIED, $library->delete((int) $alliance['id'], (int) $template['id'], (int) $mentor['id'], false));
        self::assertSame(AllianceLibraryService::OK, $library->copy((int) $alliance['id'], (int) $template['id'], (int) $mentor['id']));
        self::assertCount(1, (new FleetTemplateStore($this->db))->all((int) $mentor['id']));
        self::assertSame(AllianceLibraryService::OK, $library->delete((int) $alliance['id'], (int) $template['id'], (int) $owner['id'], false));
    }

    public function testWeeklyGoalTracksMemberContributionsAndNewKinds(): void
    {
        $this->setUniverseConfig([
            'alliance_goals_enabled'        => true,
            'alliance_goals_min_members'    => 1,
            'alliance_goals_min_per_member' => 1,
        ]);
        [$owner, $alliance] = $this->foundAlliance('GOL', 'Goal Alliance');
        $member = $this->member($alliance);
        $alliance = $this->allianceNow((int) $alliance['id']);
        $now = $this->state->runtime->timestamp;
        $this->state->USER = $owner;
        $goals = new AllianceGoals($this->db, $this->configs, $this->state);
        $past = $now - 8 * 86400;
        self::assertNull($goals->setGoal(1, $alliance, (int) $owner['id'], AllianceGoals::KIND_EXPEDITIONS, 2, $past));
        $goals->onExpedition(1, (int) $member['id'], true, $past);
        $goals->onExpedition(1, (int) $member['id'], true, $past);
        $goal = $this->db->selectSingle(
            'SELECT * FROM %%ENG_ALLIANCE_GOALS%% WHERE alliance_id = :a AND week = :w;',
            [':a' => $alliance['id'], ':w' => Week::key($past)],
        );
        self::assertNotNull($goal['completed_at']);
        $contribution = (int) $this->db->selectSingle(
            'SELECT `amount` FROM %%ENG_ALLIANCE_GOAL_CONTRIB%% WHERE `goal_id` = :g AND `user_id` = :u;',
            [':g' => $goal['id'], ':u' => $member['id']],
            'amount',
        );
        self::assertSame(2, $contribution);
        $campaign = (int) $this->db->selectSingle(
            'SELECT COUNT(*) AS c FROM %%ALLIANCE_CONTRIBUTIONS%% WHERE `alliance_id` = :a AND `user_id` = :u AND `kind` = \'campaign\';',
            [':a' => $alliance['id'], ':u' => $member['id']],
            'c',
        );
        self::assertSame(1, $campaign);

        self::assertNull($goals->setGoal(1, $alliance, (int) $owner['id'], AllianceGoals::KIND_STOLEN, 20000, $now));
        $goals->onStat(1, (int) $member['id'], AdvancedStatsEnum::STOLEN_METAL, 10000);
        $panel = $goals->panel(1, $alliance, false, $now, (int) $member['id']);
        self::assertSame(AllianceGoals::KIND_STOLEN, $panel['goal']['kind']);
        self::assertSame(10000, $panel['myContribution']);
        self::assertNotEmpty($panel['contributors']);
    }
}
