<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Admin\Support\TicketCannedReplies;
use App\Game\Core\SupportTickets;
use App\Tests\Support\GameTestCase;

/**
 * Support desk: the admin list shows tickets without answers, assignment and filters, staff-only notes never reach the
 * player's view or list, and canned replies can be created, edited, listed per universe and deleted.
 */
final class SupportDeskTest extends GameTestCase
{
    private function desk(): SupportTickets
    {
        return new SupportTickets($this->db, $this->configs, $this->state);
    }

    private function ticket(int $owner, string $subject, bool $answered = true): int
    {
        $id = (int) $this->desk()->createTicket($owner, 1, $subject);
        if ($answered) {
            $this->desk()->createAnswer($id, $owner, 'player', $subject, 'first message', 0);
        }

        return $id;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function ids(array $rows): array
    {
        return array_map(static fn(array $r): int => (int) $r['ticketID'], $rows);
    }

    public function testListContainsTicketsWithoutAnswers(): void
    {
        [$user] = $this->createPlayer();
        $empty = $this->ticket((int) $user['id'], 'no answer yet', false);
        $answered = $this->ticket((int) $user['id'], 'with answer');

        $ids = $this->ids($this->desk()->adminList(1));

        $this->assertContains($empty, $ids);
        $this->assertContains($answered, $ids);
        $row = array_values(array_filter($this->desk()->adminList(1), static fn(array $r): bool => (int) $r['ticketID'] === $empty))[0];
        $this->assertSame(0, (int) $row['answer']);
        $this->assertSame($user['username'], $row['username']);
    }

    public function testThreadOfUnansweredTicketHasHeaderRow(): void
    {
        [$user] = $this->createPlayer();
        $empty = $this->ticket((int) $user['id'], 'lonely', false);

        $thread = $this->desk()->adminThread($empty, 1);

        $this->assertCount(1, $thread);
        $this->assertSame('lonely', $thread[0]['subject']);
        $this->assertSame([], $this->desk()->adminThread($empty, 2));
    }

    public function testStatusCategoryAndAssigneeFilters(): void
    {
        [$user] = $this->createPlayer();
        $open = $this->ticket((int) $user['id'], 'open one');
        $closed = $this->ticket((int) $user['id'], 'closed one');
        $this->desk()->createAnswer($closed, 1, 'admin', 'RE', 'done', 2);
        $this->assertTrue($this->desk()->assign($open, 1, 1));

        $this->assertContains($open, $this->ids($this->desk()->adminList(1, 'open')));
        $this->assertNotContains($closed, $this->ids($this->desk()->adminList(1, 'open')));
        $this->assertSame([$closed], array_values(array_intersect($this->ids($this->desk()->adminList(1, 'closed')), [$open, $closed])));
        $this->assertSame([], array_intersect($this->ids($this->desk()->adminList(1, 'all', 9)), [$open, $closed]));
        $this->assertContains($open, $this->ids($this->desk()->adminList(1, 'all', 0, 1)));
        $this->assertNotContains($closed, $this->ids($this->desk()->adminList(1, 'all', 0, 1)));
        $this->assertContains($closed, $this->ids($this->desk()->adminList(1, 'all', 0, 0)));
        $this->assertNotContains($open, $this->ids($this->desk()->adminList(1, 'all', 0, 0)));
    }

    public function testOpenTicketsAreSortedOldestWaitingFirst(): void
    {
        [$user] = $this->createPlayer();
        $old = $this->ticket((int) $user['id'], 'old');
        $new = $this->ticket((int) $user['id'], 'new');
        $this->db->update('UPDATE %%TICKETS%% SET `time` = 1000 WHERE `ticketID` = :id;', [':id' => $old]);
        $this->db->update('UPDATE %%TICKETS_ANSWER%% SET `time` = 1000 WHERE `ticketID` = :id;', [':id' => $old]);
        $this->db->update('UPDATE %%TICKETS%% SET `time` = 2000 WHERE `ticketID` = :id;', [':id' => $new]);
        $this->db->update('UPDATE %%TICKETS_ANSWER%% SET `time` = 2000 WHERE `ticketID` = :id;', [':id' => $new]);

        $ids = array_values(array_intersect($this->ids($this->desk()->adminList(1, 'open')), [$old, $new]));

        $this->assertSame([$old, $new], $ids);
    }

    public function testAssignAndRelease(): void
    {
        [$user] = $this->createPlayer();
        $id = $this->ticket((int) $user['id'], 'assign me');

        $this->assertTrue($this->desk()->assign($id, 1, 1));
        $this->assertSame(1, (int) $this->db->selectSingle('SELECT `assigned_to` FROM %%TICKETS%% WHERE `ticketID` = :id;', [':id' => $id], 'assigned_to'));
        $this->assertSame(1, (int) $this->desk()->adminThread($id, 1)[0]['assigned_to']);

        $this->assertTrue($this->desk()->assign($id, 1, null));
        $this->assertNull($this->db->selectSingle('SELECT `assigned_to` FROM %%TICKETS%% WHERE `ticketID` = :id;', [':id' => $id], 'assigned_to'));

        $this->assertFalse($this->desk()->assign($id, 2, 1), 'ticket of another universe');
    }

    public function testInternalNoteIsHiddenFromThePlayer(): void
    {
        [$user] = $this->createPlayer();
        $owner = (int) $user['id'];
        $id = $this->ticket($owner, 'secret stuff');
        $this->desk()->createAnswer($id, 1, 'admin', 'RE', 'staff only text', 1, true);
        $this->desk()->createAnswer($id, 1, 'admin', 'RE', 'public answer', 1);

        $admin = array_column($this->desk()->adminThread($id, 1), 'message');
        $player = array_column($this->desk()->playerThread($id, $owner), 'message');

        $this->assertContains('staff only text', $admin);
        $this->assertSame(['first message', 'public answer'], $player);
        $this->assertSame([], $this->desk()->playerThread($id, $owner + 1), 'foreign player');

        $list = array_values(array_filter($this->desk()->playerList($owner), static fn(array $r): bool => (int) $r['ticketID'] === $id))[0];
        $this->assertSame(2, (int) $list['answer']);

        $row = $this->desk()->adminList(1, 'all');
        $mine = array_values(array_filter($row, static fn(array $r): bool => (int) $r['ticketID'] === $id))[0];
        $this->assertSame(1, (int) $mine['notes']);
        $this->assertSame(1, (int) $mine['status'], 'a note leaves the ticket status alone');
    }

    public function testInternalNoteDoesNotChangeStatus(): void
    {
        [$user] = $this->createPlayer();
        $id = $this->ticket((int) $user['id'], 'status stays');

        $this->desk()->createAnswer($id, 1, 'admin', 'RE', 'note', 2, true);

        $this->assertSame(0, (int) $this->db->selectSingle('SELECT `status` FROM %%TICKETS%% WHERE `ticketID` = :id;', [':id' => $id], 'status'));
    }

    public function testCannedReplyCrud(): void
    {
        $canned = new TicketCannedReplies($this->db);

        $this->assertTrue($canned->save(0, 1, 'en', 'Thanks', 'Thank you for your report.'));
        $this->assertTrue($canned->save(0, 0, '', 'Global', 'For everyone.'));
        $this->assertTrue($canned->save(0, 2, 'de', 'Other universe', 'Not for uni 1.'));
        $this->assertFalse($canned->save(0, 1, 'en', '   ', 'no title'));
        $this->assertFalse($canned->save(0, 1, 'en', 'no body', '  '));

        $titles = array_column($canned->forUniverse(1), 'title');
        $this->assertContains('Thanks', $titles);
        $this->assertContains('Global', $titles);
        $this->assertNotContains('Other universe', $titles);

        $id = (int) array_values(array_filter($canned->forUniverse(1), static fn(array $r): bool => $r['title'] === 'Thanks'))[0]['id'];
        $this->assertTrue($canned->save($id, 1, 'de', 'Danke', 'Vielen Dank.'));
        $this->assertSame('Danke', $canned->find($id)['title']);
        $this->assertSame('de', $canned->find($id)['lang']);
        $this->assertFalse($canned->save(987654, 1, 'de', 'x', 'y'));

        $this->assertTrue($canned->delete($id));
        $this->assertNull($canned->find($id));
        $this->assertFalse($canned->delete($id));
    }
}
