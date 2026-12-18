<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Core\AccountUtil;
use App\Game\Core\Player\PlayerDeletion;
use App\Tests\Support\GameTestCase;

/**
 * Erasure coverage (Art. 17 GDPR): deleting a player (PlayerDeletion::deletePlayer) and an account
 * (AccountUtil::deleteAccount, also used by the cleaner cronjob for inactive accounts) leaves nothing personal behind.
 *
 * Coverage table, every table with a column that points at a player or an account:
 *
 *  - DELETED with the player (DELETE_ROWS below, one row per column is created and must be gone, a bystander's row must stay):
 *    users_blocklist, alliance_request, users_comments, users_analytics, users_to_achievements, users_to_acs, users_tutorial(_goal),
 *    expedition_user_deck, multi_to_users (and multi groups left without a member), shortcuts, session, records,
 *    advanced_stats(_history|_universe), statpoints(_history), phalanx_log, eng_* (cosmetics, season scores/pairs/daily/rank,
 *    mothership damage, stories, derelict, contracts, returns, catch-up, relics, wallet, log), user_devices, honor_fights,
 *    battle_pair_log, abuse_reviews (both users), chat_messages (and the reports about them or by the player), vote_log, fleet_templates,
 *    notification_watch, bot_relations, activity_buckets, timing_daily, buddy (and the request text), notes, staff_notes about the player,
 *    ticket + ticket_answer of the player's tickets, api_tokens, push_subscriptions, accounts_to_users, fleets, planets, users_settings, users,
 *    messages the player holds a copy of (users_to_messages, and the messages nobody holds anymore).
 *  - ANONYMISED, the row of the other party survives (testSharedRecordsOfOthersSurviveWithoutThePlayer):
 *    messages.message_sender / message_from and users_to_messages.sender_id / forwarder_id (foreign key SET NULL),
 *    staff_notes.author_id, abuse_reviews.reviewed_by, chat_reports.handled_by, chat_messages.deleted_by, alliance_pages.updated_by,
 *    alliance_targets.added_by / claimed_by, ticket_answer.ownerID / ownerName (staff answers), log_fleets owner_name and
 *    target_owner_name (ids stay: fleet movement audit).
 *  - ACCOUNT deletion: accounts, accounts_to_users, accounts_social, lostpassword, session deleted; board_votes deleted; board_posts
 *    and board_comments become anonymous "deleted" tombstones (replies of others stay readable).
 *  - RETAINED on purpose (Art. 17(3)(e): establishing / defending legal claims and accountability, documented in the privacy text,
 *    own retention period): sanctions, users_banned, accounts_banned (a ban survives deleting the account; purged by retention class
 *    "bans"); log (admin audit, only ids of staff and target, retention class "log"); users_to_topkb, raports (battle reports and hall
 *    of fame are shared with the opponents); fleets of other players that headed to the deleted one (recalled, id only).
 *  - NOT PERSONAL: uni_health_daily (aggregates), alliance/diplo rows (alliance ids), bot_players/bot_log (bots only, removed by
 *    BotSpawner::remove).
 *
 * Regression guard: testEveryPlayerColumnIsClassified fails when a table with a player/account column is neither covered nor
 * explicitly retained, so a new feature cannot forget its erasure.
 */
final class PlayerDeletionCoverageTest extends GameTestCase
{
    /** Rows deleted with the player: table => columns that hold a user id (a row per column is created). */
    private const DELETE_ROWS = [
        'users_blocklist'            => ['blocking_user', 'blocked_user'],
        'alliance_request'           => ['userID'],
        'users_comments'             => ['user_id'],
        'users_analytics'            => ['userID'],
        'users_to_achievements'      => ['userID'],
        'users_to_acs'               => ['userID'],
        'users_tutorial'             => ['userID'],
        'users_tutorial_goal'        => ['userID'],
        'expedition_user_deck'       => ['user_id'],
        'multi_to_users'             => ['userID'],
        'shortcuts'                  => ['ownerID'],
        'session'                    => ['userID'],
        'records'                    => ['userID'],
        'advanced_stats'             => ['userId'],
        'advanced_stats_history'     => ['userId'],
        'advanced_stats_universe'    => ['userId'],
        'phalanx_log'                => ['owner', 'target'],
        'eng_cosmetics'              => ['user_id'],
        'eng_season_scores'          => ['user_id'],
        'eng_season_pairs'           => ['user_id', 'opponent_id'],
        'eng_season_daily'           => ['user_id'],
        'eng_season_daily_rank'      => ['user_id'],
        'eng_mothership_damage'      => ['user_id'],
        'eng_stories'                => ['user_id'],
        'eng_derelict_collect'       => ['user_id'],
        'eng_contracts'              => ['user_id'],
        'eng_returns'                => ['user_id'],
        'eng_catchup'                => ['user_id'],
        'eng_relics'                 => ['user_id'],
        'eng_relic_wallet'           => ['user_id'],
        'eng_relic_log'              => ['user_id'],
        'user_devices'               => ['user_id'],
        'honor_fights'               => ['attacker', 'defender'],
        'battle_pair_log'            => ['attacker', 'defender'],
        'abuse_reviews'              => ['user_a', 'user_b'],
        'chat_messages'              => ['user_id'],
        'vote_log'                   => ['user_id'],
        'expedition_log'             => ['user_id'],
        'fleet_templates'            => ['user_id'],
        'notification_watch'         => ['user_id'],
        'bot_relations'              => ['player_id', 'bot_id'],
        'activity_buckets'           => ['user_id'],
        'timing_daily'               => ['user_id'],
        'buddy'                      => ['owner', 'sender'],
        'notes'                      => ['owner'],
        'staff_notes'                => ['user_id'],
        'ticket'                     => ['ownerID'],
        'api_tokens'                 => ['user_id'],
        'push_subscriptions'         => ['user_id'],
        'accounts_to_users'          => ['user_id'],
        'fleets'                     => ['owner'],
        'sittings'                   => ['player_id'],
        'alliance_invitations'       => ['user_id'],
        'alliance_operation_signups' => ['user_id'],
        'alliance_sos'               => ['user_id'],
        'alliance_sos_responses'     => ['user_id'],
        'alliance_aid'               => ['user_id'],
        'alliance_contributions'     => ['user_id'],
        'alliance_member_tasks'      => ['user_id'],
        'alliance_mentors'           => ['mentor_id', 'apprentice_id'],
        'eng_alliance_goal_contrib'  => ['user_id'],
    ];

    /** Extra column values some tables need to be reached by the deletion (stat_type = player). */
    private const EXTRA = [
        'advanced_stats' => [],
    ];

    /**
     * Columns that point at a player or account and are neither deleted nor anonymised on purpose, or handled by a service with
     * its own tests (the value is the reason).
     */
    private const RETAINED = [
        'sanctions.user_id'                     => 'legal claims (Art. 17(3)(e)), retention class bans',
        'sanctions.account_id'                  => 'legal claims (Art. 17(3)(e)), retention class bans',
        'users_banned.user_id'                  => 'legal claims, retention class bans',
        'accounts_banned.account_id'            => 'legal claims, retention class bans',
        'log.admin'                             => 'admin audit, ids only, retention class log',
        'log.target'                            => 'admin audit, ids only, retention class log',
        'users_to_topkb.uid'                    => 'hall of fame / battle reports shared with the opponents',
        'log_fleets.owner'                      => 'fleet movement audit, names are blanked',
        'log_fleets.target_owner'               => 'fleet movement audit, names are blanked',
        'fleets.target_owner'                   => 'fleets of others, recalled by the deletion',
        'alliance.ally_owner'                   => 'leadership handed over or alliance dissolved',
        'planets.id_owner'                      => 'deleted with the player (planets/moons/wreck fields)',
        'statpoints.id_owner'                   => 'deleted with the player',
        'statpoints_history.id_owner'           => 'deleted with the player',
        'users_settings.user_id'                => 'deleted with the player',
        'users_to_messages.user_id'             => 'copies deleted, see messages test',
        'users_to_messages.sender_id'           => 'foreign key SET NULL, see messages test',
        'users_to_messages.forwarder_id'        => 'foreign key SET NULL, see messages test',
        'messages.message_owner'                => 'copies deleted, see messages test',
        'messages.message_sender'               => 'anonymised, see shared records test',
        'staff_notes.author_id'                 => 'anonymised, see shared records test',
        'chat_reports.reporter_id'              => 'reports deleted, see shared records test',
        'ticket_answer.ownerID'                 => 'anonymised, see shared records test',
        'alliance_pages.updated_by'             => 'anonymised, see shared records test',
        'alliance_targets.added_by'             => 'anonymised, see shared records test',
        'alliance_targets.claimed_by'           => 'anonymised, see shared records test',
        'abuse_reviews.reviewed_by'             => 'anonymised, see shared records test',
        'chat_reports.handled_by'               => 'anonymised, see shared records test',
        'chat_messages.deleted_by'              => 'anonymised, see shared records test',
        'bot_players.user_id'                   => 'bots only, removed by BotSpawner::remove',
        'bot_log.user_id'                       => 'bots only, removed by BotSpawner::remove',
        'pirate_bases.id_owner'                 => 'pirate NPC, not a player',
        'pirate_bases_history.id_owner'         => 'pirate NPC, not a player',
        'accounts_social.account_id'            => 'account deletion, see account test',
        'board_posts.account_id'                => 'account deletion, see account test',
        'board_comments.account_id'             => 'account deletion, see account test',
        'board_votes.account_id'                => 'account deletion, see account test',
        'board_saves.account_id'                => 'account deletion, see account test',
        'board_reports.reporter_id'             => 'account deletion, see account test',
        'board_reports.handled_by'              => 'account deletion, see account test',
        'board_mod_log.moderator_id'            => 'account deletion, see account test',
        'lostpassword.accountID'                => 'account deletion, see account test',
        'session.accountID'                     => 'account deletion, see account test',
        'notes.owner'                           => 'deleted (DELETE_ROWS)',
        'trades.seller_fleet_id'                => 'fleet id, trades of fleets of the player are deleted',
        'scheduled_announcements.created_by'    => 'staff id of the author, ids only',
        'pages.updated_by'                      => 'staff id of the editor, ids only',
        'accounts_banned.author'                => 'staff name on a retained ban record',
        'users_banned.author'                   => 'staff name on a retained ban record',
        'sanctions.author'                      => 'staff name on a retained sanction record',
        'sanctions.lifted_by'                   => 'staff name on a retained sanction record',
        'accounts_to_users.account_id'          => 'link deleted with the player and with the account',
        'diplo.owner_1'                         => 'alliance id, not a player',
        'diplo.owner_2'                         => 'alliance id, not a player',
        'raports.attacker'                      => 'player names inside shared battle reports (retained)',
        'raports.defender'                      => 'player names inside shared battle reports (retained)',
        'expedition_findable_ships.findable_by' => 'ship ids, not a player',
        'eng_alliance_goals.created_by'         => 'anonymised, see shared records test',
        'alliance_invitations.invited_by'       => 'anonymised, see shared records test',
        'alliance_operations.created_by'        => 'anonymised, see shared records test',
        'alliance_operations.closed_by'         => 'anonymised, see shared records test',
        'alliance_treasury_log.user_id'         => 'anonymised, see shared records test',
        'alliance_projects.purchased_by'        => 'anonymised, see shared records test',
        'alliance_fleet_templates.created_by'   => 'anonymised, see shared records test',
    ];

    private static int $unique = 0;

    private function prefix(): string
    {
        return substr($this->db->table('USERS'), 0, -strlen('users'));
    }

    /**
     * Inserts a row into a table, filling every NOT NULL column that has no default with a neutral value.
     *
     * @param array<string, mixed> $values columns that matter for the test
     * @return int last insert id (0 without auto increment)
     */
    private function insertFilled(string $table, array $values): int
    {
        $columns = $this->db->select(
            'SELECT `COLUMN_NAME` AS c, `DATA_TYPE` AS t, `COLUMN_TYPE` AS ct, `IS_NULLABLE` AS n, `COLUMN_DEFAULT` AS d, `EXTRA` AS e, `COLUMN_KEY` AS k
            FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = :t;',
            [':t' => $this->prefix() . $table],
        );
        $row = $values;
        foreach ($columns as $column) {
            $name = $column['c'];
            if (array_key_exists($name, $row) || $column['n'] === 'YES' || $column['d'] !== null || str_contains((string) $column['e'], 'auto_increment') || str_contains((string) $column['e'], 'GENERATED')) {
                continue;
            }
            $row[$name] = match ($column['t']) {
                'int', 'bigint'                                                  => $column['k'] !== '' ? 900000 + ++self::$unique : 0,
                'tinyint', 'smallint', 'mediumint', 'decimal', 'double', 'float' => 0,
                'enum'                                                           => (string) (preg_match("/^enum\\('([^']*)'/", $column['ct'], $m) ? $m[1] : ''),
                'date'                                                           => '2000-01-01',
                'datetime', 'timestamp'                                          => '2000-01-01 00:00:00',
                'json'                                                           => '{}',
                default                                                          => $column['k'] !== '' ? 'f' . ++self::$unique : '',
            };
        }
        $names = array_keys($row);
        $params = [];
        foreach ($row as $name => $value) {
            $params[':' . $name] = $value;
        }
        $this->db->insert(
            'INSERT INTO `' . $this->prefix() . $table . '` (`' . implode('`, `', $names) . '`) VALUES (' . implode(', ', array_keys($params)) . ');',
            $params,
        );

        return (int) $this->db->lastInsertId();
    }

    private function rows(string $table, string $column, int $id): int
    {
        return (int) $this->db->selectSingle('SELECT COUNT(*) AS n FROM `' . $this->prefix() . $table . '` WHERE `' . $column . '` = :id;', [':id' => $id], 'n');
    }

    private function deletion(): PlayerDeletion
    {
        return new PlayerDeletion($this->db, $this->configs, $this->state);
    }

    /** @return array{0: int, 1: int, 2: string} user id, account id, name */
    private function newPlayer(): array
    {
        [$user] = $this->createPlayer();
        if ((int) $user['id'] === ROOT_USER) {
            [$user] = $this->createPlayer(); // the superuser cannot be deleted; a bare test database hands out id 1 first
        }
        $account = (int) $this->db->selectSingle('SELECT `account_id` FROM %%ACCOUNTS_TO_USERS%% WHERE `user_id` = :u;', [':u' => (int) $user['id']], 'account_id');

        return [(int) $user['id'], $account, (string) $user['username']];
    }

    public function testRowsOfEveryCoveredTableAreGoneAndBystandersStay(): void
    {
        [$a] = $this->newPlayer();
        [$b] = $this->newPlayer();
        $bystanders = [];
        foreach (self::DELETE_ROWS as $table => $columns) {
            if ($table === 'accounts_to_users') {
                continue; // the link of both players exists since createPlayer()
            }
            foreach ($columns as $column) {
                $this->insertFilled($table, [$column => $a] + (self::EXTRA[$table] ?? []));
            }
            $this->insertFilled($table, [$columns[0] => $b] + (self::EXTRA[$table] ?? []));
            $bystanders[$table] = $columns[0];
        }
        // rows the deletion reaches through other rows
        $buddy = $this->insertFilled('buddy', ['owner' => $a, 'sender' => $b]);
        $this->insertFilled('buddy_request', ['id' => $buddy, 'text' => 'hello a']);
        $multi = $this->insertFilled('multi', ['multi_ip' => 'x']);
        $this->insertFilled('multi_to_users', ['multiID' => $multi, 'userID' => $a]);

        $this->assertTrue($this->deletion()->deletePlayer($a));

        foreach (self::DELETE_ROWS as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertSame(0, $this->rows($table, $column, $a), "$table.$column still names the deleted player");
            }
        }
        foreach ($bystanders as $table => $column) {
            $this->assertGreaterThanOrEqual(1, $this->rows($table, $column, $b), "$table lost the row of another player");
        }
        foreach ([
            'users'             => 'id',
            'users_settings'    => 'user_id',
            'planets'           => 'id_owner',
            'statpoints'        => 'id_owner',
            'users_to_messages' => 'user_id',
        ] as $table => $column) {
            $this->assertSame(0, $this->rows($table, $column, $a), "$table still holds the player");
        }
        $this->assertSame(0, $this->rows('buddy_request', 'id', $buddy), 'the buddy request text is gone');
        $this->assertSame(0, $this->rows('multi', 'multiID', $multi), 'a multi group without members is gone');
    }

    public function testSharedRecordsOfOthersSurviveWithoutThePlayer(): void
    {
        [$a, , $aName] = $this->newPlayer();
        [$b] = $this->newPlayer();

        // a message a sent to b and one b sent to a
        $sent = $this->insertFilled('messages', [
            'message_owner'   => $b,
            'message_sender'  => $a,
            'message_from'    => $aName,
            'message_subject' => 'hi',
            'message_text'    => 'text for b',
        ]);
        $this->insertFilled('users_to_messages', [
            'message_id' => $sent,
            'user_id'    => $b,
            'sender_id'  => $a,
        ]);
        $received = $this->insertFilled('messages', [
            'message_owner'  => $a,
            'message_sender' => $b,
            'message_text'   => 'text for a',
        ]);
        $this->insertFilled('users_to_messages', [
            'message_id' => $received,
            'user_id'    => $a,
            'sender_id'  => $b,
        ]);

        // chat: a's message with a report by b, b's message with a report by a
        $chatA = $this->insertFilled('chat_messages', [
            'user_id'  => $a,
            'username' => $aName,
            'message'  => 'chat a',
        ]);
        $chatB = $this->insertFilled('chat_messages', [
            'user_id'    => $b,
            'message'    => 'chat b',
            'deleted_by' => $a,
        ]);
        $this->insertFilled('chat_reports', ['message_id' => $chatA, 'reporter_id' => $b]);
        $this->insertFilled('chat_reports', ['message_id' => $chatB, 'reporter_id' => $a]);
        $this->insertFilled('chat_reports', [
            'message_id'  => $chatB,
            'reporter_id' => $b,
            'handled_by'  => $a,
        ]);

        $note = $this->insertFilled('staff_notes', [
            'user_id'   => $b,
            'author_id' => $a,
            'body'      => 'note about b',
        ]);
        $review = $this->insertFilled('abuse_reviews', [
            'user_a'      => $b,
            'user_b'      => $b + 1000,
            'reviewed_by' => $a,
        ]);
        $page = $this->insertFilled('alliance_pages', [
            'alliance_id' => 999,
            'updated_by'  => $a,
            'title'       => 'page',
        ]);
        $target = $this->insertFilled('alliance_targets', [
            'alliance_id'   => 999,
            'added_by'      => $a,
            'claimed_by'    => $a,
            'claimed_until' => 5,
        ]);
        $ticket = $this->insertFilled('ticket', ['ownerID' => $b, 'subject' => 'b ticket']);
        $answer = $this->insertFilled('ticket_answer', [
            'ticketID'  => $ticket,
            'ownerID'   => $a,
            'ownerName' => $aName,
            'message'   => 'staff answer',
        ]);
        $this->insertFilled('eng_alliance_goals', ['alliance_id' => 998, 'created_by' => $a]);
        $invitation = $this->insertFilled('alliance_invitations', [
            'alliance_id' => 998,
            'user_id'     => $b,
            'invited_by'  => $a,
        ]);
        $operation = $this->insertFilled('alliance_operations', [
            'alliance_id' => 998,
            'created_by'  => $a,
            'closed_by'   => $a,
        ]);
        $treasuryLog = $this->insertFilled('alliance_treasury_log', [
            'alliance_id' => 998,
            'user_id'     => $a,
        ]);
        $project = $this->insertFilled('alliance_projects', [
            'alliance_id'  => 998,
            'project'      => 'command_post',
            'purchased_by' => $a,
        ]);
        $sharedTemplate = $this->insertFilled('alliance_fleet_templates', [
            'alliance_id' => 998,
            'created_by'  => $a,
            'name'        => 'tpl',
        ]);
        $this->insertFilled('log_fleets', [
            'id'                => 9500001,
            'owner'             => $a,
            'owner_name'        => $aName,
            'target_owner'      => $b,
            'target_owner_name' => 'name of b',
            'universe'          => 1,
        ]);

        // retained: sanction, ban, audit
        $this->insertFilled('sanctions', [
            'user_id'       => $a,
            'type'          => 'ban',
            'internal_note' => 'evidence',
        ]);
        $this->insertFilled('users_banned', ['user_id' => $a, 'who' => $aName]);
        $this->insertFilled('log', ['admin' => 1, 'target' => $a]);

        $this->assertTrue($this->deletion()->deletePlayer($a));

        $message = $this->db->selectSingle('SELECT * FROM %%MESSAGES%% WHERE message_id = :m;', [':m' => $sent]);
        $this->assertSame('text for b', $message['message_text'], 'the content b received stays');
        $this->assertSame(0, (int) $message['message_sender']);
        $this->assertSame('', (string) $message['message_from'], 'name of the sender is dropped');
        $this->assertNull($this->db->selectSingle('SELECT sender_id FROM %%USERS_TO_MESSAGES%% WHERE message_id = :m AND user_id = :u;', [
            ':m' => $sent,
            ':u' => $b,
        ], 'sender_id'));
        $this->assertEmpty($this->db->selectSingle('SELECT message_id FROM %%MESSAGES%% WHERE message_id = :m;', [':m' => $received]), 'a message nobody holds anymore is deleted');

        $this->assertSame(0, $this->rows('chat_messages', 'user_id', $a));
        $this->assertSame(1, $this->rows('chat_messages', 'user_id', $b), 'b keeps the chat message');
        $this->assertNull($this->db->selectSingle('SELECT deleted_by FROM `' . $this->prefix() . 'chat_messages` WHERE id = :i;', [':i' => $chatB], 'deleted_by'));
        $this->assertSame(0, $this->rows('chat_reports', 'message_id', $chatA), 'reports about a message of the player are gone');
        $this->assertSame(0, $this->rows('chat_reports', 'reporter_id', $a));
        $this->assertSame(1, $this->rows('chat_reports', 'reporter_id', $b), 'the report by b stays');
        $this->assertSame(0, $this->rows('chat_reports', 'handled_by', $a));

        $this->assertSame(0, $this->rows('staff_notes', 'author_id', $a));
        $this->assertSame(0, $this->rows('eng_alliance_goals', 'created_by', $a));
        $invRow = $this->db->selectSingle('SELECT id, invited_by FROM `' . $this->prefix() . 'alliance_invitations` WHERE id = :i;', [':i' => $invitation]);
        $this->assertSame(0, (int) $invRow['invited_by'], 'invitation inviter is anonymised');
        $opRow = $this->db->selectSingle('SELECT created_by, closed_by FROM `' . $this->prefix() . 'alliance_operations` WHERE id = :i;', [':i' => $operation]);
        $this->assertSame(0, (int) $opRow['created_by']);
        $this->assertSame(0, (int) $opRow['closed_by']);
        $logRow = $this->db->selectSingle('SELECT user_id FROM `' . $this->prefix() . 'alliance_treasury_log` WHERE id = :i;', [':i' => $treasuryLog]);
        $this->assertSame(0, (int) $logRow['user_id']);
        $projRow = $this->db->selectSingle('SELECT purchased_by FROM `' . $this->prefix() . 'alliance_projects` WHERE alliance_id = 998 AND project = \'command_post\';');
        $this->assertSame(0, (int) $projRow['purchased_by']);
        $tplRow = $this->db->selectSingle('SELECT created_by FROM `' . $this->prefix() . 'alliance_fleet_templates` WHERE id = :i;', [':i' => $sharedTemplate]);
        $this->assertSame(0, (int) $tplRow['created_by']);
        $this->assertSame(1, $this->rows('staff_notes', 'id', $note), 'the staff note about b stays');
        $this->assertNull($this->db->selectSingle('SELECT reviewed_by FROM %%ABUSE_REVIEWS%% WHERE id = :i;', [':i' => $review], 'reviewed_by'));
        $this->assertSame(0, (int) $this->db->selectSingle('SELECT updated_by FROM %%ALLIANCE_PAGES%% WHERE id = :i;', [':i' => $page], 'updated_by'));
        $targetRow = $this->db->selectSingle('SELECT added_by, claimed_by FROM %%ALLIANCE_TARGETS%% WHERE id = :i;', [':i' => $target]);
        $this->assertSame(0, (int) $targetRow['added_by']);
        $this->assertNull($targetRow['claimed_by']);
        $answerRow = $this->db->selectSingle('SELECT ownerID, ownerName, message FROM %%TICKETS_ANSWER%% WHERE answerID = :i;', [':i' => $answer]);
        $this->assertSame(0, (int) $answerRow['ownerID']);
        $this->assertSame('', (string) $answerRow['ownerName']);
        $this->assertSame('staff answer', $answerRow['message'], 'b keeps the answer to the ticket');

        $fleetLog = $this->db->selectSingle('SELECT owner_name, target_owner_name FROM %%LOG_FLEETS%% WHERE id = 9500001;');
        $this->assertSame('', $fleetLog['owner_name']);
        $this->assertSame('name of b', $fleetLog['target_owner_name'], 'the other party keeps its name');

        $this->assertSame(1, $this->rows('sanctions', 'user_id', $a), 'sanction record retained (legal claims)');
        $this->assertSame(1, $this->rows('users_banned', 'user_id', $a), 'ban record retained (legal claims)');
        $this->assertSame(1, $this->rows('log', 'target', $a), 'admin audit retained');
    }

    public function testAccountDeletionRemovesAccountDataAndAnonymisesTheBoard(): void
    {
        [$a, $accountId] = $this->newPlayer();
        [, $otherAccount] = $this->newPlayer();

        $this->insertFilled('accounts_social', [
            'account_id'   => $accountId,
            'provider'     => 'github',
            'provider_uid' => 'u-' . $accountId,
        ]);
        $this->insertFilled('lostpassword', ['accountID' => $accountId]);
        $this->insertFilled('session', ['accountID' => $accountId, 'sessionID' => 'sess-a']);
        $this->insertFilled('accounts_banned', ['account_id' => $accountId, 'who' => 'x']);
        $this->insertFilled('sanctions', ['account_id' => $accountId, 'type' => 'ban']);
        $post = $this->insertFilled('board_posts', [
            'account_id' => $accountId,
            'title'      => 'my title',
            'body'       => 'my body',
            'pinned'     => 1,
        ]);
        $reply = $this->insertFilled('board_comments', [
            'post_id'    => $post,
            'account_id' => $otherAccount,
            'body'       => 'reply of someone else',
        ]);
        $comment = $this->insertFilled('board_comments', [
            'post_id'    => $post,
            'account_id' => $accountId,
            'body'       => 'my comment',
        ]);
        $this->insertFilled('board_votes', [
            'account_id'  => $accountId,
            'target_type' => 1,
            'target_id'   => $post,
            'value'       => 1,
        ]);
        $this->insertFilled('board_votes', [
            'account_id'  => $otherAccount,
            'target_type' => 1,
            'target_id'   => $post,
            'value'       => 1,
        ]);
        $this->insertFilled('board_saves', ['account_id' => $accountId, 'post_id' => $post]);
        $this->insertFilled('board_reports', [
            'post_id'     => $post,
            'target_type' => 1,
            'target_id'   => $post,
            'reporter_id' => $accountId,
        ]);
        $otherReport = $this->insertFilled('board_reports', [
            'post_id'     => $post,
            'target_type' => 1,
            'target_id'   => $post,
            'reporter_id' => $otherAccount,
            'handled_by'  => $accountId,
        ]);
        $this->insertFilled('board_mod_log', [
            'moderator_id' => $accountId,
            'action'       => 'delete_post',
            'post_id'      => $post,
        ]);

        $this->assertTrue((new AccountUtil($this->db, $this->configs, $this->state))->deleteAccount($accountId));

        $this->assertSame(0, $this->rows('users', 'id', $a), 'the players of the account are deleted');
        foreach ([
            'accounts'          => 'id',
            'accounts_to_users' => 'account_id',
            'accounts_social'   => 'account_id',
            'lostpassword'      => 'accountID',
            'session'           => 'accountID',
            'board_votes'       => 'account_id',
            'board_saves'       => 'account_id',
            'board_reports'     => 'reporter_id',
            'board_mod_log'     => 'moderator_id',
        ] as $table => $column) {
            $this->assertSame(0, $this->rows($table, $column, $accountId), "$table still holds the account");
        }
        $this->assertSame(1, $this->rows('board_votes', 'account_id', $otherAccount), 'votes of others stay');
        $reportRow = $this->db->selectSingle('SELECT handled_by FROM `' . $this->prefix() . 'board_reports` WHERE id = :i;', [':i' => $otherReport], 'handled_by');
        $this->assertSame(0, (int) $reportRow, 'staff reference in a remaining report is anonymised');
        $this->assertSame(0, $this->rows('board_posts', 'account_id', $accountId));
        $this->assertSame(0, $this->rows('board_comments', 'account_id', $accountId));
        $postRow = $this->db->selectSingle('SELECT title, body, deleted, pinned FROM `' . $this->prefix() . 'board_posts` WHERE id = :i;', [':i' => $post]);
        $this->assertSame(['', '', 1, 0], [$postRow['title'], $postRow['body'], (int) $postRow['deleted'], (int) $postRow['pinned']]);
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT deleted FROM `' . $this->prefix() . 'board_comments` WHERE id = :i;', [':i' => $comment], 'deleted'));
        $this->assertSame('reply of someone else', $this->db->selectSingle('SELECT body FROM `' . $this->prefix() . 'board_comments` WHERE id = :i;', [':i' => $reply], 'body'), 'replies of others stay');
        $this->assertSame(1, $this->rows('accounts_banned', 'account_id', $accountId), 'ban record retained (legal claims)');
        $this->assertSame(1, $this->rows('sanctions', 'account_id', $accountId), 'sanction record retained (legal claims)');
    }

    /**
     * Every column that looks like a pointer to a player or an account must be classified: deleted (DELETE_ROWS) or listed
     * in RETAINED with the reason. New tables of later features fail here until their erasure is decided.
     */
    public function testEveryPlayerColumnIsClassified(): void
    {
        $prefix = $this->prefix();
        $rows = $this->db->select(
            'SELECT `TABLE_NAME` AS t, `COLUMN_NAME` AS c FROM information_schema.COLUMNS WHERE `TABLE_SCHEMA` = DATABASE()
            AND `TABLE_NAME` LIKE :p AND `COLUMN_NAME` REGEXP :re;',
            [
                ':p'  => str_replace('_', '\\_', $prefix) . '%',
                ':re' => '^(user_?id|user_[ab]|account_?id|owner(id|_[12])?|id_owner|ally_owner|sender|sender_id|forwarder_id|attacker|defender|uid|player_id|bot_id|author(_id)?|reporter_id|opponent_id|blocking_user|blocked_user|target_owner|message_owner|message_sender|[a-z]+_by)$',
            ],
        );
        $covered = [];
        foreach (self::DELETE_ROWS as $table => $columns) {
            foreach ($columns as $column) {
                $covered[strtolower($table . '.' . $column)] = true;
            }
        }
        foreach (array_keys(self::RETAINED) as $key) {
            $covered[strtolower($key)] = true;
        }
        $unclassified = [];
        foreach ($rows as $row) {
            $table = substr((string) $row['t'], strlen($prefix));
            if (isset($covered[strtolower($table . '.' . $row['c'])])) {
                continue;
            }
            $unclassified[] = $table . '.' . $row['c'];
        }
        sort($unclassified);

        $this->assertSame([], $unclassified, 'columns that point at a player or account but have no erasure rule (add to PlayerDeletion and DELETE_ROWS, or to RETAINED with a reason)');
    }
}
