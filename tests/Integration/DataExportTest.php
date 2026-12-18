<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Account\DataExport;
use App\Account\DataExportLimit;
use App\Account\DataExportSection;
use App\Security\Social\SocialAccounts;
use App\Security\Social\SocialSettings;
use App\Controller\Account\AccountSettingsController;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Self-service data export (Art. 15/20 GDPR): the document has the expected sections, never carries password hashes,
 * secrets or other players' e-mails and IPs, leaves staff-internal ticket answers out, and is limited to one per 10 minutes.
 */
final class DataExportTest extends GameTestCase
{
    /** @return array{0: int, 1: int, 2: int, 3: string} account id, user id, other player's user id, other player's name */
    private function fixture(): array
    {
        [$user] = $this->createPlayer();
        [$other] = $this->createPlayer(['user_lastip' => '203.0.113.77']);
        $userId = (int) $user['id'];
        $otherId = (int) $other['id'];
        $accountId = (int) $this->db->selectSingle('SELECT account_id FROM %%ACCOUNTS_TO_USERS%% WHERE user_id = :u;', [':u' => $userId], 'account_id');
        $this->db->update('UPDATE %%ACCOUNTS%% SET account_lastip = \'198.51.100.5\', ip_at_reg = \'198.51.100.4\' WHERE id = :a;', [':a' => $accountId]);

        $this->db->insert('INSERT INTO %%MESSAGES%% SET message_owner = :o, message_sender = :s, message_time = 1000, message_type = 1, message_from = :f, message_subject = \'hello\', message_text = \'text-from-other\', message_unread = 1, message_universe = 1;', [
            ':o' => $userId,
            ':s' => $otherId,
            ':f' => $other['username'],
        ]);
        $messageId = $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%USERS_TO_MESSAGES%% SET message_id = :m, user_id = :u, sender_id = :s, created_at = 1000;', [
            ':m' => $messageId,
            ':u' => $userId,
            ':s' => $otherId,
        ]);
        $this->db->insert('INSERT INTO %%NOTES%% SET owner = :o, time = 5, priority = 1, title = \'my-note\', text = \'x\', universe = 1;', [':o' => $userId]);
        $this->db->insert('INSERT INTO %%USERS_BANNED%% SET user_id = :u, who = \'x\', theme = \'public-reason\', time = 7, longer = 9, author = \'staff-admin-name\', universe = 1, email = \'\';', [':u' => $userId]);
        $this->db->insert('INSERT INTO %%USER_DEVICES%% SET user_id = :u, device_hash = :h, first_seen = 1, last_seen = 2;', [
            ':u' => $userId,
            ':h' => str_repeat('ab', 16),
        ]);
        $this->db->insert('INSERT INTO %%API_TOKENS%% SET user_id = :u, universe = 1, name = \'tok\', token_hash = \'SECRET-TOKEN-HASH\', scopes = \'empire\', created_at = 1;', [':u' => $userId]);
        $this->db->insert('INSERT INTO %%PUSH_SUBSCRIPTIONS%% SET user_id = :u, endpoint = \'https://push.example.test/SECRET-ENDPOINT\', p256dh = \'SECRET-P256\', auth = \'SECRET-AUTH\', created_at = 1;', [':u' => $userId]);

        $this->db->insert('INSERT INTO %%TICKETS%% SET universe = 1, ownerID = :u, categoryID = 1, subject = \'help\', status = 1, time = 3;', [':u' => $userId]);
        $ticketId = $this->db->lastInsertId();
        $answer = 'INSERT INTO %%TICKETS_ANSWER%% SET ownerID = :o, ownerName = :n, ticketID = :t, time = 4, subject = \'re\', message = :m, internal = :i;';
        $this->db->insert($answer, [
            ':o' => $userId,
            ':n' => $user['username'],
            ':t' => $ticketId,
            ':m' => 'visible-answer',
            ':i' => 0,
        ]);
        $this->db->insert($answer, [
            ':o' => $otherId,
            ':n' => 'StaffPerson',
            ':t' => $ticketId,
            ':m' => 'internal-answer',
            ':i' => 1,
        ]);

        return [$accountId, $userId, $otherId, (string) $other['username']];
    }

    public function testExportHasTheExpectedSectionsAndNoSecrets(): void
    {
        [$accountId, , , $otherName] = $this->fixture();
        $export = self::container()->get(DataExport::class)->build($accountId, 1700000000);
        $json = json_encode($export, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $export['schema_version']);
        $this->assertSame('2023-11-14T22:13:20+00:00', $export['generated_at']);
        foreach (['account', 'sanctions', 'social_logins', 'players'] as $key) {
            $this->assertArrayHasKey($key, $export);
        }
        $this->assertSame('198.51.100.5', $export['account']['account_lastip']);
        $this->assertCount(1, $export['players']);

        $player = $export['players'][0];
        foreach (['player', 'research', 'settings', 'planets', 'messages', 'tickets', 'notes', 'buddies', 'alliance', 'achievements', 'sanctions', 'login_data', 'devices', 'votes', 'expedition_log', 'chat_messages'] as $key) {
            $this->assertArrayHasKey($key, $player, $key);
        }
        $this->assertNotEmpty($player['planets']);
        $this->assertSame('my-note', $player['notes'][0]['title']);
        $this->assertSame('public-reason', $player['sanctions'][0]['reason']);
        $this->assertSame(str_repeat('ab', 16), $player['devices'][0]['device_hash']);
        // the other party of a message is only a name
        $this->assertSame($otherName, $player['messages']['received'][0]['from']);
        $this->assertSame('text-from-other', $player['messages']['received'][0]['text']);

        $this->assertStringNotContainsString('SECRET', $json);
        $this->assertStringNotContainsString('password', $json);
        $this->assertStringNotContainsString('203.0.113.77', $json, 'IP of another player');
        $this->assertStringNotContainsString($otherName . '@example.com', $json, 'e-mail of another player');
        $this->assertStringNotContainsString('staff-admin-name', $json, 'staff author of a sanction');
        $hash = $this->db->selectSingle('SELECT password FROM %%ACCOUNTS%% WHERE id = :a;', [':a' => $accountId], 'password');
        $this->assertStringNotContainsString((string) $hash, $json);
    }

    public function testInternalTicketAnswersAreLeftOut(): void
    {
        [$accountId] = $this->fixture();
        $tickets = self::container()->get(DataExport::class)->build($accountId)['players'][0]['tickets'];

        $this->assertCount(1, $tickets);
        $this->assertCount(1, $tickets[0]['answers']);
        $this->assertSame('visible-answer', $tickets[0]['answers'][0]['message']);
        $this->assertStringNotContainsString('StaffPerson', json_encode($tickets, JSON_THROW_ON_ERROR));
    }

    public function testSectionsOfLaterPackagesAreMerged(): void
    {
        [$accountId] = $this->fixture();
        $extra = new class implements DataExportSection {
            public function scope(): string
            {
                return 'account';
            }

            public function collect(int $id): array
            {
                return ['extra' => ['id' => $id]];
            }
        };
        $export = (new DataExport($this->db, [$extra]))->build($accountId);

        $this->assertSame(['id' => $accountId], $export['extra']);
        $this->assertSame([[]], $export['players']);
    }

    public function testSecondExportWithinTenMinutesIsRefused(): void
    {
        [$accountId] = $this->fixture();
        $this->state->ACCOUNT = $this->db->selectSingle('SELECT * FROM %%ACCOUNTS%% WHERE id = :id;', [':id' => $accountId]) + ['signalColors' => []];
        // limiter state survives between runs (account ids restart with the test database)
        self::container()->get('cache.rate_limiter')->clear();
        $container = self::container();
        $request = Request::create('/account/settings/export', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $container->get('request_stack')->push($request);
        $this->state->request = $request;

        $controller = new AccountSettingsController();
        $controller->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter($container->get('router'));
        $controller->setSocialServices($container->get(SocialSettings::class), $container->get(SocialAccounts::class));
        $controller->setExportServices($container->get(DataExport::class), $container->get(DataExportLimit::class));
        try {
            $first = $controller->exportData();
            $this->assertSame(200, $first->getStatusCode());
            $this->assertStringContainsString('attachment; filename="v0game-data-', (string) $first->headers->get('Content-Disposition'));
            $this->assertJson((string) $first->getContent());

            $second = $controller->exportData();
            $this->assertStringNotContainsString('"schema_version"', (string) $second->getContent());
            $this->assertStringContainsString($this->state->LNG['exp_rate_limited'], html_entity_decode((string) $second->getContent()));
        } finally {
            $container->get('request_stack')->pop();
        }
    }
}
