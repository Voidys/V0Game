<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Admin\PlayerCaseController;
use App\Game\Admin\AdminAudit;
use App\Game\Admin\PlayerCase;
use App\Game\Admin\StaffNotes;
use App\Game\Core\EndOfRequest;
use App\Game\Core\Language;
use App\Game\Enum\AuthLevel;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Staff notes (append-only, edit window of the author, audited deletion) and the player case file: every tab renders for a
 * fixture player, the economy tab keeps only rows that involve the player, and a moderator without the right is refused.
 */
final class PlayerCaseFileTest extends GameTestCase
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
        self::container()->get('request_stack')->push($request);
        [$this->admin] = $this->createPlayer(['authlevel' => AuthLevel::Admin->value]);
        $this->state->USER = $this->admin;
        $this->state->universeEmulated = 1;
    }

    private function notes(): StaffNotes
    {
        return new StaffNotes($this->db, $this->configs, $this->state);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     */
    private function controller(array $query = [], array $post = []): PlayerCaseController
    {
        $this->state->requestQuery = $query;
        $this->state->requestPost = $post;
        $this->state->requestInput = $post + $query;
        $controller = (new PlayerCaseController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setRouter(self::container()->get('router'));

        return $controller;
    }

    public function testNoteIsAppendOnlyAndEditableByItsAuthorForFifteenMinutes(): void
    {
        [$player] = $this->createPlayer();
        [$other] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $uid = (int) $player['id'];
        $adminId = (int) $this->admin['id'];
        $notes = $this->notes();

        $this->assertNull($notes->add(1, $uid, $adminId, '   '), 'an empty note is refused');
        $id = (int) $notes->add(1, $uid, $adminId, 'watch the transports', 'bogus', 5);
        $row = $notes->find($id, $uid);
        $this->assertNull($row['ref_type'], 'an unknown reference type is dropped');
        $ticketId = $this->insertTicket($uid);
        $ticket = (int) $notes->add(1, $uid, $adminId, 'see ticket', StaffNotes::REF_TICKET, $ticketId);
        $this->assertSame(['ticket', $ticketId], [$notes->find($ticket, $uid)['ref_type'], (int) $notes->find($ticket, $uid)['ref_id']]);

        $this->assertFalse($notes->edit($id, $uid, (int) $other['id'], 'hijack'), 'only the author edits');
        $this->assertTrue($notes->edit($id, $uid, $adminId, 'watch the transports closely'));
        $row = $notes->find($id, $uid);
        $this->assertSame('watch the transports closely', $row['body']);
        $this->assertNotNull($row['edited']);

        // the window closes after 15 minutes
        $this->db->update('UPDATE %%STAFF_NOTES%% SET `created` = :old WHERE `id` = :id;', [
            ':old' => $this->state->runtime->timestamp - StaffNotes::EDIT_WINDOW - 5,
            ':id'  => $id,
        ]);
        $this->assertFalse($notes->edit($id, $uid, $adminId, 'too late'));
        $this->assertSame('watch the transports closely', $notes->find($id, $uid)['body']);
        $this->assertCount(2, $notes->forUser($uid));
        $this->assertSame(2, $notes->count($uid));
    }

    public function testDeletingANoteIsAudited(): void
    {
        [$player] = $this->createPlayer();
        $uid = (int) $player['id'];
        $notes = $this->notes();
        $id = (int) $notes->add(1, $uid, (int) $this->admin['id'], 'to be removed');

        $this->assertFalse($notes->delete($id, $uid + 999), 'a note of another player is not deleted');
        $this->assertTrue($notes->delete($id, $uid));
        $this->assertNull($notes->find($id, $uid));

        $rows = (new AdminAudit($this->db, $this->configs, $this->state))->forTarget($uid);
        $this->assertCount(1, $rows);
        $this->assertSame(AdminAudit::NOTE_DELETE, $rows[0]['action']);
        $this->assertSame((int) $this->admin['id'], (int) $rows[0]['admin']);
        $this->assertStringContainsString('to be removed', (string) $rows[0]['data']);
    }

    public function testCaseFileRendersEveryTabForAFixturePlayer(): void
    {
        [$player] = $this->createPlayer(['authlevel' => AuthLevel::User->value]);
        $uid = (int) $player['id'];
        $this->notes()->add(1, $uid, (int) $this->admin['id'], 'a visible note');

        foreach (PlayerCase::TABS as $tab) {
            $html = (string) $this->controller(['id' => $uid, 'tab' => $tab])->detail()->getContent();
            $this->assertStringContainsString($player['username'], $html, $tab);
            $this->assertStringNotContainsString('case_tab_', $html, "$tab: translations resolve");
            $this->assertStringContainsString('aria-current="page"', $html, $tab);
        }
        $notesHtml = (string) $this->controller(['id' => $uid, 'tab' => 'notes'])->detail()->getContent();
        $this->assertStringContainsString('a visible note', $notesHtml);

        $missing = (string) $this->controller(['id' => 987654321])->detail()->getContent();
        $this->assertStringContainsString($this->state->LNG['ac_username_doesnt'], $missing);
    }

    public function testLinkedAccountsListReasonsOnly(): void
    {
        [$a] = $this->createPlayer(['user_lastip' => '203.0.113.9']);
        [$b] = $this->createPlayer(['user_lastip' => '203.0.113.9']);
        [$c] = $this->createPlayer(['user_lastip' => '198.51.100.4']);

        $linked = (new PlayerCase($this->db))->linkedAccounts((int) $a['id'], 1);
        $ids = array_column($linked, 'id');
        $this->assertContains((int) $b['id'], $ids);
        $this->assertNotContains((int) $c['id'], $ids);
        $this->assertTrue($linked[array_search((int) $b['id'], $ids, true)]['connection']);

        $html = (string) $this->controller(['id' => (int) $a['id'], 'tab' => 'overview'])->detail()->getContent();
        $this->assertStringNotContainsString('203.0.113.9', $html, 'no raw address in the case file');
    }

    public function testEconomyKeepsOnlyRowsThatInvolveThePlayer(): void
    {
        $report = [
            'transfers' => [
                [
                    'from'     => 5,
                    'to'       => 6,
                    'fromName' => 'x',
                    'toName'   => 'y',
                ],
                [
                    'from'     => 7,
                    'to'       => 5,
                    'fromName' => 'z',
                    'toName'   => 'x',
                ],
                [
                    'from'     => 8,
                    'to'       => 9,
                    'fromName' => 'p',
                    'toName'   => 'q',
                ],
            ],
            'trades'  => [['giver' => 9, 'receiver' => 10]],
            'recalls' => [['owner' => 5, 'target_owner' => 11], [
                'owner'        => 12,
                'target_owner' => 13,
            ]],
            'graph' => [
                ['members' => [['id' => 5], ['id' => 6]]],
                ['members' => [['id' => 8], ['id' => 9]]],
            ],
            'fairplay' => ['push' => [['giver' => 5, 'receiver' => 6]], 'volume' => [[
                'giver'    => 1,
                'receiver' => 2,
            ]]],
        ];

        $economy = PlayerCase::economy($report, 5);
        $this->assertCount(2, $economy['transfers']);
        $this->assertSame([], $economy['trades']);
        $this->assertCount(1, $economy['recalls']);
        $this->assertCount(1, $economy['graph']);
        $this->assertCount(1, $economy['push']);
        $this->assertSame([], $economy['volume']);

        $capped = PlayerCase::economy($report, 5, 1);
        $this->assertCount(1, $capped['transfers']);
        $this->assertTrue($capped['more']['transfers']);
        $this->assertFalse($capped['more']['recalls']);
    }

    public function testModeratorWithoutTheRightGets403(): void
    {
        [$mod] = $this->createPlayer(['authlevel' => AuthLevel::Moderator->value]);
        $mod['rights'] = ['ShowAccountDataPage' => 1];
        $this->state->USER = $mod;

        $controller = $this->controller();
        try {
            (function (): void {
                $this->construct();
            })->call($controller);
            $this->fail('the case file must be refused without ShowPlayerCasePage');
        } catch (EndOfRequest $end) {
            $this->assertSame(403, $end->getResponse()?->getStatusCode());
        }

        $mod['rights'] = ['ShowPlayerCasePage' => 1];
        $this->state->USER = $mod;
        (function (): void {
            $this->construct();
        })->call($this->controller());
        $this->addToAssertionCount(1);
    }

    private function insertTicket(int $ownerId, int $universe = 1): int
    {
        $this->db->insert('INSERT INTO %%TICKETS%% SET `universe` = :u, `ownerID` = :o, `categoryID` = 1, `subject` = :s, `time` = :t;', [
            ':u' => $universe, ':o' => $ownerId, ':s' => 'subject', ':t' => $this->state->runtime->timestamp,
        ]);

        return (int) $this->db->lastInsertId();
    }

    public function testNoteReferencesHaveToConcernThePlayerInTheUniverse(): void
    {
        [$player] = $this->createPlayer();
        [$other] = $this->createPlayer();
        $uid = (int) $player['id'];
        $adminId = (int) $this->admin['id'];
        $notes = $this->notes();
        $now = $this->state->runtime->timestamp;

        $foreignTicket = $this->insertTicket((int) $other['id']);
        $otherUniverseTicket = $this->insertTicket($uid, 2);
        $this->db->insert('INSERT INTO %%SANCTIONS%% SET `universe` = 1, `user_id` = :u, `type` = :t, `created` = :c;', [
            ':u' => $other['id'],
            ':t' => 'warning',
            ':c' => $now,
        ]);
        $foreignSanction = (int) $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%SANCTIONS%% SET `universe` = 1, `user_id` = :u, `type` = :t, `created` = :c;', [
            ':u' => $uid,
            ':t' => 'warning',
            ':c' => $now,
        ]);
        $ownSanction = (int) $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%ABUSE_REVIEWS%% SET `universe` = 1, `user_a` = :a, `user_b` = :b, `signals` = :s, `created_at` = :t, `updated_at` = :t;', [
            ':a' => $other['id'], ':b' => $adminId, ':s' => '[]', ':t' => $now,
        ]);
        $foreignReview = (int) $this->db->lastInsertId();
        $this->db->insert('INSERT INTO %%ABUSE_REVIEWS%% SET `universe` = 1, `user_a` = :a, `user_b` = :b, `signals` = :s, `created_at` = :t, `updated_at` = :t;', [
            ':a' => $adminId, ':b' => $uid, ':s' => '[]', ':t' => $now,
        ]);
        $ownReview = (int) $this->db->lastInsertId();

        foreach ([
            [StaffNotes::REF_TICKET, $foreignTicket],
            [StaffNotes::REF_TICKET, $otherUniverseTicket],
            [StaffNotes::REF_TICKET, 999999],
            [StaffNotes::REF_SANCTION, $foreignSanction],
            [StaffNotes::REF_REVIEW, $foreignReview],
            [StaffNotes::REF_REPORT, 999999],
        ] as [$type, $refId]) {
            $id = (int) $notes->add(1, $uid, $adminId, 'bad ref', $type, $refId);
            $this->assertNull($notes->find($id, $uid)['ref_type'], $type . ' #' . $refId . ' is dropped');
        }
        $id = (int) $notes->add(1, $uid, $adminId, 'good', StaffNotes::REF_SANCTION, $ownSanction);
        $this->assertSame(['sanction', $ownSanction], [$notes->find($id, $uid)['ref_type'], (int) $notes->find($id, $uid)['ref_id']]);
        $id = (int) $notes->add(1, $uid, $adminId, 'good', StaffNotes::REF_REVIEW, $ownReview);
        $this->assertSame(['review', $ownReview], [$notes->find($id, $uid)['ref_type'], (int) $notes->find($id, $uid)['ref_id']]);
    }
}
