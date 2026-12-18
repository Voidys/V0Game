<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Market;

use App\Game\Core\ConfigRegistry;
use App\Game\Core\Database;
use App\Game\Core\GameUtilities;
use App\Game\Core\MarketManager;
use App\Game\Core\Singleton;

/**
 * The "my trades" history of the marketplace page: the player's own completed buys and sells of the last 30 days
 * (newest 50), each deal rated against the current reference ratios like the open offers (value versus ask). Read only.
 */
class MarketOwnTrades
{
    use GameUtilities;

    public const DAYS = 30;
    public const LIMIT = 50;
    /** Deals within this many percent of the reference value count as fair. */
    public const FAIR_BAND = 2.0;

    public const BETTER = 'better';
    public const WORSE = 'worse';
    public const FAIR = 'fair';

    public function __construct(
        protected Database       $db,
        protected ConfigRegistry $configs,
        protected Singleton      $state,
        private   ?MarketRules   $rules = null,
    ) {
        $this->rules ??= new MarketRules($db, $configs, $state);
    }

    /**
     * Result of a deal for one side in percent: how much more (positive) or less (negative) value the player received
     * than gave, at the reference ratios. The buyer receives the offer and pays the ask, the seller the other way round.
     * Null when either value is unknown.
     */
    public static function resultPercent(float $offerValue, float $askValue, bool $asSeller): ?float
    {
        if ($offerValue <= 0 || $askValue <= 0) {
            return null;
        }
        $received = $asSeller ? $askValue : $offerValue;
        $given = $asSeller ? $offerValue : $askValue;

        return round(($received / $given - 1) * 100, 1);
    }

    /** better / worse / fair (within FAIR_BAND percent) for a result percent, null when unknown. */
    public static function verdict(?float $percent): ?string
    {
        if ($percent === null) {
            return null;
        }
        if ($percent > self::FAIR_BAND) {
            return self::BETTER;
        }

        return $percent < -self::FAIR_BAND ? self::WORSE : self::FAIR;
    }

    /**
     * Completed trades of the current player in the current universe, newest first.
     *
     * @return list<array<string, mixed>> rows with time, role (sold/bought), what was given/received and the verdict
     */
    public function trades(): array
    {
        $userId = (int) $this->state->USER['id'];
        $sql = 'SELECT UNIX_TIMESTAMP(t.`buy_time`) AS time_unix, t.`transaction_type`, t.`ex_resource_type`,
				t.`ex_resource_amount`, t.`resource_type`, t.`resource_amount`, seller.`owner` AS seller_owner,
				seller.`ships` AS fleet, seller.`resource_metal` AS metal, seller.`resource_crystal` AS crystal,
				seller.`resource_deuterium` AS deuterium
			FROM %%TRADES%% t
			JOIN %%LOG_FLEETS%% seller ON seller.`id` = t.`seller_fleet_id`
			JOIN %%LOG_FLEETS%% buyer ON buyer.`id` = t.`buyer_fleet_id`
			WHERE t.`buyer_fleet_id` IS NOT NULL
			AND t.`buy_time` >= NOW() - INTERVAL ' . self::DAYS . ' DAY
			AND seller.`universe` = :universe
			AND (seller.`owner` = :user OR buyer.`owner` = :user)
			ORDER BY t.`buy_time` DESC LIMIT ' . self::LIMIT . ';';
        $rows = $this->db->select($sql, [
            ':universe' => $this->universe()->current(),
            ':user'     => $userId,
        ]);
        $market = new MarketManager($this->db, $this->configs, $this->state);

        $trades = [];
        foreach ($rows as $row) {
            $trades[] = $this->describe($row, $userId, $market);
        }

        return $trades;
    }

    /**
     * One display row of a trade.
     *
     * @param array<string, mixed> $row query row
     * @return array<string, mixed>
     */
    private function describe(array $row, int $userId, MarketManager $market): array
    {
        $LNG = $this->state->LNG;
        $names = [1 => $LNG['tech'][901], 2 => $LNG['tech'][902], 3 => $LNG['tech'][903]];
        $asSeller = (int) $row['seller_owner'] === $userId;
        $isFleet = (int) $row['transaction_type'] === 1;
        $askType = (int) $row['ex_resource_type'];
        $ask = $askType >= 1 && $askType <= 3 ? $market->convertExpResTypeToDeut($askType, (float) $row['ex_resource_amount']) : 0;
        $offer = ['id' => 0, 'amount' => 0, 'name' => ' '];
        $fleetStr = '';
        if ($isFleet) {
            $fleet = $this->fleetFunctions()->unserialize((string) $row['fleet']);
            foreach ($fleet as $ship => $amount) {
                $fleetStr .= ($LNG['shortNames'][$ship] ?? $ship) . ' x' . $amount . "\n";
            }
            $offerValue = $market->getFleetValue($fleet);
        } else {
            $offer = $this->rules->resolveOfferedResource((int) $row['resource_type'], $row['resource_amount'], $row['metal'], $row['crystal'], $row['deuterium'], $names);
            $offerValue = $offer['id'] >= 1 && $offer['id'] <= 3 ? $market->convertExpResTypeToDeut($offer['id'], (float) $offer['amount']) : 0;
        }
        $percent = self::resultPercent((float) $offerValue, (float) $ask, $asSeller);
        $timestamp = (int) ($row['time_unix'] ?? 0);

        return [
            'time_unix'    => $timestamp,
            'time'         => $timestamp > 0 ? $this->viewHelpers()->formatDate($LNG['php_tdformat'], $timestamp, $this->state->USER['timezone']) : '',
            'role'         => $asSeller ? 'sold' : 'bought',
            'is_fleet'     => $isFleet,
            'fleet_str'    => $fleetStr,
            'offer_type'   => $offer['id'],
            'offer_amount' => $offer['amount'],
            'offer_name'   => $offer['name'],
            'cost_type'    => $askType,
            'cost_amount'  => $row['ex_resource_amount'],
            'cost_name'    => $names[$askType] ?? ' ',
            'percent'      => $percent,
            'verdict'      => self::verdict($percent),
        ];
    }
}
