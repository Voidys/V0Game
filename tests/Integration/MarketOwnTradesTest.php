<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Game\Market\MarketOwnTrades;
use App\Tests\Support\GameTestCase;

/** "My trades" of the marketplace page: only the player's own completed deals of the last 30 days, rated against the reference. */
final class MarketOwnTradesTest extends GameTestCase
{
    private int $nextLogId = 910000000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state->LNG->includeData(['TECH']);
    }

    /**
     * Completed resource deal in the log: the seller offers $offer metal for $ask metal.
     *
     * @param array<string, mixed> $seller
     * @param array<string, mixed> $buyer
     */
    private function deal(array $seller, array $buyer, int $offer, int $ask, string $boughtAt = 'NOW()'): void
    {
        $sellerFleet = $this->nextLogId++;
        $buyerFleet = $this->nextLogId++;
        foreach ([[$sellerFleet, $seller, $offer], [$buyerFleet, $buyer, 0]] as [$id, $owner, $metal]) {
            $this->db->insert(
                'INSERT INTO %%LOG_FLEETS%% SET id = :id, universe = 1, owner = :o, start_id = 0, end_id = 0, resource_metal = :m;',
                [':id' => $id, ':o' => $owner['id'], ':m' => $metal],
            );
        }
        $this->db->insert(
            'INSERT INTO %%TRADES%% SET seller_fleet_id = :s, buyer_fleet_id = :b, buy_time = ' . $boughtAt . ', transaction_type = 0,'
            . ' ex_resource_type = 1, ex_resource_amount = :ask, resource_type = 1, resource_amount = :offer;',
            [
                ':s'     => $sellerFleet,
                ':b'     => $buyerFleet,
                ':ask'   => $ask,
                ':offer' => $offer,
            ],
        );
    }

    /**
     * @param array<string, mixed> $user
     * @return list<array<string, mixed>>
     */
    private function trades(array $user): array
    {
        $this->state->USER = $user;

        return (new MarketOwnTrades($this->db, $this->configs, $this->state))->trades();
    }

    public function testOnlyOwnRecentDealsAreReturnedNewestFirstWithRoleAndVerdict(): void
    {
        [$me] = $this->createPlayer();
        [$other] = $this->createPlayer();
        [$third] = $this->createPlayer();

        $this->deal($me, $other, 1000, 1100, 'NOW() - INTERVAL 2 DAY');  // sold 1000 for 1100: better
        $this->deal($other, $me, 1000, 900, 'NOW() - INTERVAL 1 DAY');   // bought 1000 for 900: better
        $this->deal($other, $me, 1000, 1100, 'NOW() - INTERVAL 3 HOUR'); // bought 1000 for 1100: worse
        $this->deal($other, $third, 1000, 900);                          // not mine
        $this->deal($me, $third, 1000, 1000, 'NOW() - INTERVAL 40 DAY'); // too old
        $this->db->insert('INSERT INTO %%LOG_FLEETS%% SET id = :id, universe = 1, owner = :o, start_id = 0, end_id = 0;', [
            ':id' => $this->nextLogId,
            ':o'  => $me['id'],
        ]);
        $this->db->insert('INSERT INTO %%TRADES%% SET seller_fleet_id = :s, transaction_type = 0, ex_resource_type = 1, ex_resource_amount = 5;', [':s' => $this->nextLogId++]); // open offer

        $trades = $this->trades($me);

        $this->assertCount(3, $trades);
        $this->assertSame(['bought', 'bought', 'sold'], array_column($trades, 'role'));
        $this->assertSame([MarketOwnTrades::WORSE, MarketOwnTrades::BETTER, MarketOwnTrades::BETTER], array_column($trades, 'verdict'));
        $this->assertSame(-9.1, $trades[0]['percent']);
        $this->assertSame(10.0, $trades[2]['percent']);
        $this->assertSame(1000.0, (float) $trades[2]['offer_amount']);
        $this->assertSame(1100.0, (float) $trades[2]['cost_amount']);
        $this->assertSame([], $this->trades($this->createPlayer()[0]));
    }
}
