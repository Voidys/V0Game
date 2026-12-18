<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Controller\Game\FleetTableController;
use App\Game\Core\FleetLauncher;
use App\Game\Core\FlyingFleetsTable;
use App\Game\Core\Language;
use App\Game\Core\LiveEventsPayload;
use App\Game\Enum\Mission;
use App\Tests\Support\GameTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Recall from the overview event list: the event table flags a fleet as recallable only for its owner while it is on
 * the way out (the rule of FleetLauncher::sendFleetBack() and the fleet table), the live feed carries the flag, and
 * the recall action with back=overview turns the fleet around and returns to the overview.
 */
final class FleetOverviewRecallTest extends GameTestCase
{
    /** @var list<int> */
    private array $fleetIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $lng = new Language($this->configs, 'en');
        $lng->includeData(['L18N', 'INGAME', 'TECH', 'FLEET', 'CUSTOM']);
        $this->state->LNG = $lng;
    }

    protected function tearDown(): void
    {
        foreach ($this->fleetIds as $id) {
            foreach (['FLEETS_EVENT' => 'fleetID', 'LOG_FLEETS' => 'id', 'FLEETS' => 'id'] as $table => $column) {
                $this->db->delete("DELETE FROM %%$table%% WHERE $column = :id;", [':id' => $id]);
            }
        }
        parent::tearDown();
    }

    /**
     * Sends a transport (5 small cargos, nothing arrived yet) from a fresh player to another fresh player.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: int} sender, target player, fleet id
     */
    private function sendTransport(): array
    {
        [$user, $planet] = $this->createPlayer([], ['small_ship_cargo' => 20, 'deuterium' => 10000]);
        [$targetUser, $target] = $this->createPlayer();
        $now = $this->state->runtime->timestamp;
        $id = (new FleetLauncher($this->db, $this->configs, $this->state))->sendFleet(
            [202 => 5],
            Mission::Transport->value,
            (int) $user['id'],
            (int) $planet['id'],
            (int) $planet['galaxy'],
            (int) $planet['system'],
            (int) $planet['planet'],
            1,
            (int) $targetUser['id'],
            (int) $target['id'],
            (int) $target['galaxy'],
            (int) $target['system'],
            (int) $target['planet'],
            1,
            [901 => 0, 902 => 0, 903 => 0],
            $now + 600,
            0,
            $now + 1200,
        );
        $this->fleetIds[] = $id;

        return [$user, $targetUser, $id];
    }

    /**
     * @param array<string, mixed> $viewer
     * @return array<string, array<string, mixed>> event table of the viewer
     */
    private function events(array $viewer): array
    {
        $this->state->USER = $viewer;
        $table = new FlyingFleetsTable($this->db, $this->configs, $this->state);
        $table->setUser((int) $viewer['id']);
        $table->setPlanet(0);

        return $table->renderTable();
    }

    public function testOnlyTheOwnersOutboundFleetIsRecallable(): void
    {
        [$sender, $receiver, $fleetId] = $this->sendTransport();

        $own = $this->events($sender);
        $this->assertCount(2, $own, 'arrival and return event of the own fleet');
        $byReturning = [];
        foreach ($own as $event) {
            $byReturning[(int) $event['returning']] = $event;
        }
        $this->assertTrue($byReturning[0]['recallable'], 'the outward leg of an own fleet can be recalled');
        $this->assertFalse($byReturning[1]['recallable'], 'the return event is no recall target');

        $foreign = $this->events($receiver);
        $this->assertCount(1, $foreign);
        $this->assertFalse(array_values($foreign)[0]['recallable'], 'a fleet of someone else is never recallable');

        $payload = LiveEventsPayload::build($own);
        $flags = array_column($payload['events'], 'recallable', 'returning');
        $this->assertTrue($flags[0]);
        $this->assertSame($fleetId, $payload['events'][0]['id']);
    }

    public function testAReturningOrLockedFleetIsNotRecallable(): void
    {
        [$sender, , $fleetId] = $this->sendTransport();
        $this->db->update('UPDATE %%FLEETS%% SET start_time = :t WHERE id = :id;', [
            ':t'  => $this->state->runtime->timestamp - 100,
            ':id' => $fleetId,
        ]);
        $this->assertTrue((new FleetLauncher($this->db, $this->configs, $this->state))->sendFleetBack($sender, $fleetId));
        $returning = array_values($this->events($sender));
        $this->assertNotEmpty($returning);
        foreach ($returning as $event) {
            $this->assertFalse($event['recallable'], 'a returning fleet has no recall action');
        }

        [$locked] = $this->sendTransport();
        $this->db->update('UPDATE %%FLEETS%% SET `cannotCancel` = 1 WHERE `owner` = :o;', [':o' => $locked['id']]);
        foreach ($this->events($locked) as $event) {
            $this->assertFalse($event['recallable'], 'a non-cancellable fleet (expedition) is not recallable');
        }
    }

    public function testRecallFromTheOverviewTurnsTheFleetAndReturnsToTheOverview(): void
    {
        [$sender, , $fleetId] = $this->sendTransport();
        $this->state->USER = $sender;
        $this->state->requestServer['REQUEST_METHOD'] = 'POST';
        $this->state->requestInput = ['fleetID' => (string) $fleetId, 'back' => 'overview'];
        $controller = (new FleetTableController())->withGameServices($this->db, $this->configs, $this->state);
        $controller->setSecurityServices(self::container()->get(\App\Security\AuthRateLimits::class), self::container()->get(\App\Runtime\CanonicalUrl::class));
        $controller->setRouter(self::container()->get('router'));

        $response = $controller->recall();

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertStringEndsWith('/game', rtrim(explode('?', $response->getTargetUrl())[0], '/'));
        $this->assertSame(FLEET_RETURN, (int) $this->db->selectSingle('SELECT `status` FROM %%FLEETS%% WHERE id = :id;', [':id' => $fleetId], 'status'));
    }
}
