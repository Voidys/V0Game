<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\MessageListController;
use App\Game\Admin\AdminAudit;
use App\Game\Admin\SensitiveAccess;
use App\Game\Core\Language;
use App\Game\Core\StoredData;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Raw IPs, the page log and private messages are hidden until the viewer reveals them with a reason or a reference:
 * a reveal without reason is refused, a valid one writes exactly one audit row and opens a grant for 30 minutes, and
 * the message list shows only case messages by default while its full mode is for admins with a grant.
 */
final class SensitiveAccessTest extends GameTestCase
{
    /** @var array<string, mixed> */
    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'ADMIN', 'CUSTOM']);
        $this->state->LNG = $lng;
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->state->request = $request;
        self::container()->get('request_stack')->push($request);
        [$this->admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $this->state->USER = $this->admin;
        $this->state->universeEmulated = 1;
    }

    private function access(): SensitiveAccess
    {
        return new SensitiveAccess($this->db, $this->configs, $this->state);
    }

    /** @return list<array<string, mixed>> audit rows of the action */
    private function rows(string $action): array
    {
        return $this->db->select('SELECT * FROM %%LOG%% WHERE `mode` = :mode AND `action` = :action ORDER BY `id`;', [
            ':mode'   => AdminAudit::MODE,
            ':action' => $action,
        ]);
    }

    private function travel(int $seconds): void
    {
        $property = new \ReflectionProperty($this->state->runtime, 'timestamp');
        $property->setValue($this->state->runtime, $this->state->runtime->timestamp + $seconds);
    }

    public function testIpIsMaskedByDefault(): void
    {
        [$user] = $this->createPlayer();
        $access = $this->access();

        $this->assertSame('•••.•••.113.42', $access->ipFor((int) $user['id'], '203.0.113.42'));
        $this->assertSame('', $access->ipFor((int) $user['id'], ''));
        $this->assertStringEndsWith(':1234', $access->maskIp('2001:db8::1234'));
        $this->assertStringNotContainsString('db8', $access->maskIp('2001:db8::1234'));
    }

    public function testRevealWithoutReasonIsRefused(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $access = $this->access();

        $this->assertFalse($access->requireReason(SensitiveAccess::TYPE_IP, $uid, 'too short')['ok']);
        $this->assertFalse($access->requireReason(SensitiveAccess::TYPE_IP, $uid, '')['ok']);
        // a reference that does not belong to the player does not count either
        $this->assertFalse($access->requireReason(SensitiveAccess::TYPE_IP, $uid, '', 'ticket', 999999)['ok']);
        $this->assertFalse($access->hasGrant(SensitiveAccess::TYPE_IP, $uid));
        $this->assertSame('•••.•••.0.1', $access->ipFor($uid, '10.0.0.1'));
        $this->assertCount(0, $this->rows(AdminAudit::REVEAL_IP));
    }

    public function testRevealWithReasonShowsDataAndWritesOneAuditRow(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $access = $this->access();

        $result = $access->requireReason(SensitiveAccess::TYPE_IP, $uid, 'checking a multi account report');

        $this->assertTrue($result['ok']);
        $this->assertSame('10.0.0.1', $access->ipFor($uid, '10.0.0.1'));
        // the grant is bound to the player and the data type
        [$other] = $this->createPlayer();
        $this->assertFalse($access->hasGrant(SensitiveAccess::TYPE_IP, (int) $other['id']));
        $this->assertFalse($access->hasGrant(SensitiveAccess::TYPE_PAGE_LOG, $uid));
        $rows = $this->rows(AdminAudit::REVEAL_IP);
        $this->assertCount(1, $rows);
        $this->assertSame($uid, (int) $rows[0]['target']);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
        $this->assertSame('checking a multi account report', $rows[0]['reason']);
    }

    public function testReferenceOfThePlayerReplacesTheReason(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $now = $this->state->runtime->timestamp;
        $this->db->insert('INSERT INTO %%TICKETS%% SET `universe` = 1, `ownerID` = :u, `categoryID` = 1, `subject` = \'x\', `status` = 0, `time` = :t;', [
            ':u' => $uid,
            ':t' => $now,
        ]);
        $ticket = (int) $this->db->lastInsertId();

        $result = $this->access()->requireReason(SensitiveAccess::TYPE_PAGE_LOG, $uid, '', 'ticket', $ticket);

        $this->assertTrue($result['ok']);
        $rows = $this->rows(AdminAudit::READ_PAGE_LOG);
        $this->assertCount(1, $rows);
        $this->assertSame('ticket #' . $ticket, $rows[0]['reason']);
        $this->assertSame([$uid], $this->access()->grantedTargets(SensitiveAccess::TYPE_PAGE_LOG));
    }

    public function testGrantExpiresAfterThirtyMinutes(): void
    {
        [$user] = $this->createPlayer();
        $uid = (int) $user['id'];
        $access = $this->access();
        $access->requireReason(SensitiveAccess::TYPE_MESSAGES, $uid, 'reviewing a harassment report');

        $this->travel(SensitiveAccess::GRANT_SECONDS - 1);
        $this->assertTrue($access->hasGrant(SensitiveAccess::TYPE_MESSAGES, $uid));

        $this->travel(2);
        $this->assertFalse($access->hasGrant(SensitiveAccess::TYPE_MESSAGES, $uid));
        $this->assertSame([], $access->grantedTargets(SensitiveAccess::TYPE_MESSAGES));
        $this->assertSame('•••.•••.0.1', $access->ipFor($uid, '10.0.0.1'));
    }

    public function testPendingActivationIpIsRevealedPerRowWithTargetZero(): void
    {
        $access = $this->access();

        $this->assertFalse($access->requireReason(SensitiveAccess::TYPE_VALID_IP, 77, 'short')['ok']);
        $this->assertCount(0, $this->rows(AdminAudit::REVEAL_IP));
        $this->assertTrue($access->requireReason(SensitiveAccess::TYPE_VALID_IP, 77, 'checking a pending signup')['ok']);

        $this->assertTrue($access->hasGrant(SensitiveAccess::TYPE_VALID_IP, 77));
        $this->assertFalse($access->hasGrant(SensitiveAccess::TYPE_VALID_IP, 78));
        $rows = $this->rows(AdminAudit::REVEAL_IP);
        $this->assertCount(1, $rows);
        $this->assertSame(0, (int) $rows[0]['target']);
        $this->assertSame(77, StoredData::decode((string) $rows[0]['data'])['activation']);
    }

    /** @param array<string, mixed> $query */
    private function messageList(array $query): \Symfony\Component\HttpFoundation\Response
    {
        $this->state->requestQuery = $query;
        $this->state->requestPost = [];
        $this->state->requestInput = $query;
        $controller = (new MessageListController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));

        return $controller->show();
    }

    private function message(int $from, int $to, string $subject): void
    {
        $now = $this->state->runtime->timestamp;
        $this->db->insert('INSERT INTO %%MESSAGES%% SET `message_owner` = :to, `message_sender` = :from, `message_time` = :t, `message_type` = 1,
            `message_from` = \'x\', `message_subject` = :s, `message_text` = :s2, `message_universe` = 1;', [
            ':to' => $to, ':from' => $from, ':t' => $now, ':s' => $subject, ':s2' => $subject,
        ]);
        $this->db->insert('INSERT INTO %%USERS_TO_MESSAGES%% SET `message_id` = :m, `user_id` = :to, `sender_id` = :from, `created_at` = :t;', [
            ':m' => (int) $this->db->lastInsertId(), ':to' => $to, ':from' => $from, ':t' => $now,
        ]);
    }

    public function testMessageListShowsOnlyCaseMessagesByDefault(): void
    {
        [$a] = $this->createPlayer();
        [$b] = $this->createPlayer();
        [$c] = $this->createPlayer();
        $this->message((int) $a['id'], (int) $b['id'], 'subject-in-open-review');
        $this->message((int) $a['id'], (int) $c['id'], 'subject-without-case');
        $now = $this->state->runtime->timestamp;
        $this->db->insert('INSERT INTO %%ABUSE_REVIEWS%% SET `universe` = 1, `user_a` = :a, `user_b` = :b, `score` = 50, `signals` = \'{}\', `status` = \'open\', `created_at` = :t, `updated_at` = :t2;', [
            ':a' => min((int) $a['id'], (int) $b['id']), ':b' => max((int) $a['id'], (int) $b['id']), ':t' => $now, ':t2' => $now,
        ]);

        $html = (string) $this->messageList([])->getContent();

        $this->assertStringContainsString('subject-in-open-review', $html);
        $this->assertStringNotContainsString('subject-without-case', $html);
        $this->assertCount(0, $this->rows(AdminAudit::VIEW_MESSAGES));
    }

    public function testFullModeIsAdminOnlyAndNeedsAGrant(): void
    {
        [$a] = $this->createPlayer();
        [$c] = $this->createPlayer();
        $this->message((int) $a['id'], (int) $c['id'], 'subject-without-case');

        // a moderator is refused even with a grant in the session
        $this->access()->requireReason(SensitiveAccess::TYPE_MESSAGES, (int) $a['id'], 'moderator tries the full mode');
        $this->state->USER = ['authlevel' => AuthLevel::Moderator->value] + $this->admin;
        $this->assertSame(403, $this->messageList(['mode' => 'full', 'player' => (int) $a['id']])->getStatusCode());
        $this->assertCount(0, $this->rows(AdminAudit::VIEW_MESSAGES));

        // an admin without a grant sees the reveal form only
        $this->state->USER = $this->admin;
        $html = (string) $this->messageList(['mode' => 'full', 'player' => (int) $c['id']])->getContent();
        $this->assertStringNotContainsString('subject-without-case', $html);
        $this->assertStringContainsString('admin/messages/reveal', $html);
        $this->assertCount(0, $this->rows(AdminAudit::VIEW_MESSAGES));

        // with a grant the messages of that player show and every read is audited
        $html = (string) $this->messageList(['mode' => 'full', 'player' => (int) $a['id']])->getContent();
        $this->assertStringContainsString('subject-without-case', $html);
        $this->messageList(['mode' => 'full', 'player' => (int) $a['id']]);
        $this->assertCount(2, $this->rows(AdminAudit::VIEW_MESSAGES));
    }
}
