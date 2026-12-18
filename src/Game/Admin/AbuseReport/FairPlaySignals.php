<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Admin\AbuseReport;

use App\Game\Core\Database;
use App\Game\Core\FleetMissionRules;
use App\Game\Enum\Mission;

/**
 * Extra fair-play signals of the abuse report (read-only evidence for the human review queue, never an automatic
 * action): crash-fleet / debris pushing and moon-shot patterns, young accounts that feed an older one, two-hop value
 * chains (A -> B -> C) and the absolute market volume of a pair. All look back over the window given by the caller
 * (the report uses AbuseReportQuery::GRAPH_DAYS) and every query is capped.
 *
 * - push: fights of one attacker against one victim (table battle_pair_log) where the victim lost at least PUSH_MIN_LOSS
 *   (metal + crystal value) and the attacker at most PUSH_ATTACKER_SHARE of that, PUSH_MIN_FIGHTS times, or where a tiny
 *   fleet (at most MOONSHOT_MAX_SHIPS ships) made at least MOONSHOT_MIN_DEBRIS debris that often (a moon chance for the
 *   victim). Recycled counts the fights whose debris field was harvested within RECYCLE_WINDOW seconds by the attacker or
 *   a linked account.
 * - young: a giver registered at most YOUNG_DAYS ago whose voluntary outflow (transports, holds, transfers, market) to one
 *   receiver registered at least YOUNG_GAP_DAYS earlier is at least YOUNG_MIN_SHARE of what the giver produced (outflow
 *   plus the value it spent, 1000 per statistics point).
 * - chains: A -> B -> C where both legs are one-sided voluntary flows of at least CHAIN_MIN_LEG and B passes on at least
 *   CHAIN_FORWARD_SHARE of what it got. ACS co-participation and alliance depot supplies (hold fleets that stay longer than
 *   a plain hold allows) between the three are shown as cooperation evidence.
 * - volume: value traded between a pair over all market offer types (resource and fleet offers), from VOLUME_MIN.
 */
final class FairPlaySignals
{
    public const PUSH_MIN_LOSS = 10000;
    public const PUSH_ATTACKER_SHARE = 0.1;
    public const PUSH_MIN_FIGHTS = 3;
    public const MOONSHOT_MAX_SHIPS = 20;
    public const MOONSHOT_MIN_DEBRIS = 100000;
    public const RECYCLE_WINDOW = 172800;

    public const YOUNG_DAYS = 14;
    public const YOUNG_GAP_DAYS = 7;
    public const YOUNG_MIN_VALUE = 5000;
    public const YOUNG_MIN_SHARE = 0.5;
    /** value of one statistics point in metal units (spent resources / 1000) */
    public const POINT_VALUE = 1000;

    public const CHAIN_MIN_LEG = 3000;
    public const CHAIN_FORWARD_SHARE = 0.5;
    public const MAX_CHAINS = 50;

    public const VOLUME_MIN = 50000;
    public const VOLUME_FULL = 500000;

    private const LIMIT = AbuseReportQuery::LIMIT;
    private const MAX_ROWS = 20000;

    /**
     * @param \Closure(string): float $shipValue build cost of a fleet string in metal units
     */
    public function __construct(private readonly Database $db, private readonly \Closure $shipValue) {}

    /**
     * The limits above in the units the report page shows (percent as whole numbers).
     *
     * @return array<string, int>
     */
    public static function thresholds(): array
    {
        return [
            'pushMinLoss'  => self::PUSH_MIN_LOSS,
            'pushShare'    => (int) round(self::PUSH_ATTACKER_SHARE * 100),
            'pushFights'   => self::PUSH_MIN_FIGHTS,
            'moonShips'    => self::MOONSHOT_MAX_SHIPS,
            'moonDebris'   => self::MOONSHOT_MIN_DEBRIS,
            'youngDays'    => self::YOUNG_DAYS,
            'youngGap'     => self::YOUNG_GAP_DAYS,
            'youngShare'   => (int) round(self::YOUNG_MIN_SHARE * 100),
            'youngMin'     => self::YOUNG_MIN_VALUE,
            'chainMin'     => self::CHAIN_MIN_LEG,
            'chainForward' => (int) round(self::CHAIN_FORWARD_SHARE * 100),
            'volumeMin'    => self::VOLUME_MIN,
        ];
    }

    /**
     * All new signals of the window.
     *
     * @param array{metal: float, crystal: float, deuterium: float} $weights
     * @param array<int, array<int, array{0: int, 1: float, 2: float}>> $edges voluntary value edges edge[lo][hi] = [flows, lo -> hi, hi -> lo]
     * @param \Closure(list<array<string, mixed>>, string, string): list<array<string, mixed>> $withLinks adds names and link flags to rows
     * @param \Closure(int, int): bool $linked whether two players are linked (same IP, device or an unknown multi group)
     * @return array{push: list<array<string, mixed>>, young: list<array<string, mixed>>, chains: list<array<string, mixed>>, volume: list<array<string, mixed>>}
     */
    public function collect(int $universe, int $since, int $now, array $weights, array $edges, \Closure $withLinks, \Closure $linked): array
    {
        return [
            'push'   => $withLinks($this->push($universe, $since, $linked), 'giver', 'receiver'),
            'young'  => $withLinks($this->young($universe, $now, $edges), 'giver', 'receiver'),
            'chains' => $this->chains($universe, $since, $edges, $withLinks),
            'volume' => $withLinks($this->volume($universe, $since, $weights), 'giver', 'receiver'),
        ];
    }

    /**
     * Crash-fleet / debris-pushing and moon-shot pairs (victim = giver, attacker = receiver), biggest victim loss first.
     *
     * @param \Closure(int, int): bool $linked
     * @return list<array<string, mixed>>
     */
    private function push(int $universe, int $since, \Closure $linked): array
    {
        $crash = 'p.`defender_lost` >= :minLoss AND p.`attacker_lost` <= p.`defender_lost` * :share';
        $shot = 'p.`attacker_ships` <= :maxShips AND p.`debris_metal` + p.`debris_crystal` >= :minDebris';
        $rows = $this->db->select(
            "SELECT p.`attacker` AS receiver, p.`defender` AS giver, COUNT(*) AS fights, SUM($crash) AS crash, SUM($shot) AS moonShots,
                SUM(p.`defender_lost`) AS victimLost, SUM(p.`attacker_lost`) AS attackerLost, MAX(p.`time`) AS last
            FROM %%BATTLE_PAIR_LOG%% p
            WHERE p.`universe` = :universe AND p.`time` >= :since AND p.`attacker` <> p.`defender`
            GROUP BY p.`attacker`, p.`defender` HAVING crash >= :minFights OR moonShots >= :minFights
            ORDER BY victimLost DESC LIMIT " . self::LIMIT . ';',
            [
                ':universe'  => $universe,
                ':since'     => $since,
                ':minLoss'   => self::PUSH_MIN_LOSS,
                ':share'     => self::PUSH_ATTACKER_SHARE,
                ':maxShips'  => self::MOONSHOT_MAX_SHIPS,
                ':minDebris' => self::MOONSHOT_MIN_DEBRIS,
                ':minFights' => self::PUSH_MIN_FIGHTS,
            ],
        );
        if ($rows === []) {
            return [];
        }
        $recycled = $this->recycledFights($universe, $since, $rows, $linked);
        foreach ($rows as &$row) {
            $row['giver'] = (int) $row['giver'];
            $row['receiver'] = (int) $row['receiver'];
            $row['recycled'] = $recycled[$row['receiver'] . ':' . $row['giver']] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * Number of crash / moon-shot fights per "attacker:defender" whose debris field was recycled in time by the attacker
     * or an account linked to the attacker.
     *
     * @param list<array<string, mixed>> $pairs push rows (receiver = attacker, giver = defender)
     * @param \Closure(int, int): bool $linked
     * @return array<string, int>
     */
    private function recycledFights(int $universe, int $since, array $pairs, \Closure $linked): array
    {
        $attackers = implode(',', array_unique(array_map(static fn(array $r): int => (int) $r['receiver'], $pairs)));
        $victims = implode(',', array_unique(array_map(static fn(array $r): int => (int) $r['giver'], $pairs)));
        $found = $this->db->select(
            "SELECT DISTINCT p.`id`, p.`attacker`, p.`defender`, r.`owner` AS recycler
            FROM %%BATTLE_PAIR_LOG%% p
            JOIN %%LOG_FLEETS%% r ON r.`mission` = :recycle AND r.`universe` = p.`universe` AND r.`end_galaxy` = p.`galaxy`
                AND r.`end_system` = p.`system` AND r.`end_planet` = p.`planet` AND r.`hasCanceled` = 0 AND r.`owner` <> p.`defender`
                AND r.`start_time` >= p.`time` AND r.`start_time` <= p.`time` + " . self::RECYCLE_WINDOW . "
            WHERE p.`universe` = :universe AND p.`time` >= :since AND p.`attacker` IN ($attackers) AND p.`defender` IN ($victims)
                AND ((p.`defender_lost` >= :minLoss AND p.`attacker_lost` <= p.`defender_lost` * :share)
                    OR (p.`attacker_ships` <= :maxShips AND p.`debris_metal` + p.`debris_crystal` >= :minDebris))
            LIMIT " . self::MAX_ROWS . ';',
            [
                ':recycle'   => Mission::Recycling->value,
                ':universe'  => $universe,
                ':since'     => $since,
                ':minLoss'   => self::PUSH_MIN_LOSS,
                ':share'     => self::PUSH_ATTACKER_SHARE,
                ':maxShips'  => self::MOONSHOT_MAX_SHIPS,
                ':minDebris' => self::MOONSHOT_MIN_DEBRIS,
            ],
        );
        $count = [];
        $linkCache = [];
        foreach ($found as $row) {
            $attacker = (int) $row['attacker'];
            $recycler = (int) $row['recycler'];
            $linkCache[$attacker . ':' . $recycler] ??= $recycler === $attacker || $linked($attacker, $recycler);
            if ($linkCache[$attacker . ':' . $recycler]) {
                $key = $attacker . ':' . $row['defender'];
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
        }

        return $count;
    }

    /**
     * Young accounts whose outflow to one older account is a large share of what they produced.
     *
     * @param array<int, array<int, array{0: int, 1: float, 2: float}>> $edges
     * @return list<array<string, mixed>>
     */
    private function young(int $universe, int $now, array $edges): array
    {
        $out = $this->directed($edges);
        $total = array_map('array_sum', $out);
        $total = array_filter($total, static fn(float $value): bool => $value >= self::YOUNG_MIN_VALUE);
        arsort($total);
        $givers = array_slice(array_keys($total), 0, 500);
        if ($givers === []) {
            return [];
        }

        $registered = $this->registered($universe, $givers, $now - self::YOUNG_DAYS * 86400);
        $best = [];
        foreach (array_keys($registered) as $giver) {
            arsort($out[$giver]);
            $best[$giver] = [(int) array_key_first($out[$giver]), (float) array_first($out[$giver])];
        }
        if ($best === []) {
            return [];
        }
        $receivers = $this->registered($universe, array_unique(array_column($best, 0)), 0);
        $points = $this->points($universe, array_keys($best));

        $rows = [];
        foreach ($best as $giver => [$receiver, $value]) {
            $gap = ($registered[$giver] - ($receivers[$receiver] ?? $registered[$giver])) / 86400;
            $share = $value / ($total[$giver] + ($points[$giver] ?? 0.0) * self::POINT_VALUE);
            if ($value >= self::YOUNG_MIN_VALUE && $gap >= self::YOUNG_GAP_DAYS && $share >= self::YOUNG_MIN_SHARE) {
                $rows[] = [
                    'giver'     => $giver, 'receiver' => $receiver, 'value' => $value, 'share' => $share,
                    'giverDays' => (int) floor(($now - $registered[$giver]) / 86400), 'receiverDays' => (int) floor(($now - $receivers[$receiver]) / 86400),
                    'points'    => $points[$giver] ?? 0.0,
                ];
            }
        }
        usort($rows, static fn(array $x, array $y): int => $y['value'] <=> $x['value']);

        return array_slice($rows, 0, self::LIMIT);
    }

    /**
     * Registration time of the given players of the universe registered at or after $minRegistered.
     *
     * @param list<int> $ids
     * @return array<int, int> id => register_time
     */
    private function registered(int $universe, array $ids, int $minRegistered): array
    {
        $in = implode(',', array_map('intval', $ids));
        $registered = [];
        foreach ($this->db->select(
            "SELECT `id`, `register_time` FROM %%USERS%% WHERE `universe` = :universe AND `id` IN ($in) AND `register_time` >= :min;",
            [':universe' => $universe, ':min' => $minRegistered],
        ) as $row) {
            $registered[(int) $row['id']] = (int) $row['register_time'];
        }

        return $registered;
    }

    /**
     * Total statistics points of the given players.
     *
     * @param list<int> $ids
     * @return array<int, float>
     */
    private function points(int $universe, array $ids): array
    {
        $in = implode(',', array_map('intval', $ids));
        $points = [];
        foreach ($this->db->select(
            "SELECT `id_owner`, `total_points` FROM %%STATPOINTS%% WHERE `stat_type` = 1 AND `universe` = :universe AND `id_owner` IN ($in);",
            [':universe' => $universe],
        ) as $row) {
            $points[(int) $row['id_owner']] = (float) $row['total_points'];
        }

        return $points;
    }

    /**
     * Directed value map out[from][to] of the undirected edge list (only positive values).
     *
     * @param array<int, array<int, array{0: int, 1: float, 2: float}> > $edges
     * @return array<int, array<int, float>>
     */
    private function directed(array $edges): array
    {
        $out = [];
        foreach ($edges as $lo => $targets) {
            foreach ($targets as $hi => [, $forward, $backward]) {
                if ($forward > 0.0) {
                    $out[$lo][$hi] = $forward;
                }
                if ($backward > 0.0) {
                    $out[$hi][$lo] = $backward;
                }
            }
        }

        return $out;
    }

    /**
     * Two-hop chains A -> B -> C of voluntary one-sided flows, biggest weakest leg first, with names, link flags per
     * pair (legs) and the ACS / depot cooperation counts between the three.
     *
     * @param array<int, array<int, array{0: int, 1: float, 2: float}>> $edges
     * @param \Closure(list<array<string, mixed>>, string, string): list<array<string, mixed>> $withLinks
     * @return list<array<string, mixed>>
     */
    private function chains(int $universe, int $since, array $edges, \Closure $withLinks): array
    {
        $out = $this->directed($edges);
        $chains = [];
        foreach ($out as $a => $first) {
            foreach ($first as $b => $legAb) {
                foreach ($out[$b] ?? [] as $c => $legBc) {
                    if ($c === $a || !$this->isChain($out, $a, $b, $c, $legAb, $legBc)) {
                        continue;
                    }
                    $chains[] = [
                        'a'       => $a,
                        'b'       => $b,
                        'c'       => $c,
                        'legAB'   => $legAb,
                        'legBC'   => $legBc,
                        'weakest' => min($legAb, $legBc),
                    ];
                }
            }
        }
        usort($chains, static fn(array $x, array $y): int => $y['weakest'] <=> $x['weakest']);
        $chains = array_slice($chains, 0, self::MAX_CHAINS);
        if ($chains === []) {
            return [];
        }

        return $this->describeChains($chains, $this->cooperation($universe, $since), $withLinks);
    }

    /**
     * Whether A -> B -> C is a relay chain: both legs one-sided and big enough, B passes on enough of what it got.
     *
     * @param array<int, array<int, float>> $out
     */
    private function isChain(array $out, int $a, int $b, int $c, float $legAb, float $legBc): bool
    {
        $oneSided = static fn(int $from, int $to, float $value): bool => $value >= self::CHAIN_MIN_LEG
            && ($out[$to][$from] ?? 0.0) <= $value * AbuseReportQuery::MAX_RETURN_SHARE;

        return $oneSided($a, $b, $legAb) && $oneSided($b, $c, $legBc) && $legBc >= $legAb * self::CHAIN_FORWARD_SHARE;
    }

    /**
     * Adds the pair rows (names, link flags) and the cooperation counts to the chains.
     *
     * @param list<array<string, mixed>> $chains
     * @param array{acs: array<string, int>, depot: array<string, int>} $coop
     * @param \Closure(list<array<string, mixed>>, string, string): list<array<string, mixed>> $withLinks
     * @return list<array<string, mixed>>
     */
    private function describeChains(array $chains, array $coop, \Closure $withLinks): array
    {
        $legs = [];
        foreach ($chains as $index => $chain) {
            foreach ([[$chain['a'], $chain['b']], [$chain['b'], $chain['c']], [$chain['a'], $chain['c']]] as [$x, $y]) {
                $legs[] = ['x' => $x, 'y' => $y, 'chain' => $index];
            }
        }
        $legs = $withLinks($legs, 'x', 'y');
        foreach ($chains as $index => $chain) {
            $chains[$index] += [
                'legs'  => [],
                'acs'   => 0,
                'depot' => 0,
            ];
        }
        foreach ($legs as $leg) {
            $key = min($leg['x'], $leg['y']) . ':' . max($leg['x'], $leg['y']);
            $chain = &$chains[$leg['chain']];
            $chain['legs'][] = $leg;
            $chain['names'][$leg['x']] = $leg['xName'];
            $chain['names'][$leg['y']] = $leg['yName'];
            $chain['acs'] += $coop['acs'][$key] ?? 0;
            $chain['depot'] += $coop['depot'][$key] ?? 0;
            unset($chain);
        }
        foreach ($chains as &$chain) {
            $chain['aName'] = $chain['names'][$chain['a']];
            $chain['bName'] = $chain['names'][$chain['b']];
            $chain['cName'] = $chain['names'][$chain['c']];
        }
        unset($chain);

        return $chains;
    }

    /**
     * Cooperation evidence between players: joint ACS groups and alliance depot supplies (a hold that stays longer than
     * the longest plain hold) by unordered pair "lo:hi".
     *
     * @return array{acs: array<string, int>, depot: array<string, int>}
     */
    private function cooperation(int $universe, int $since): array
    {
        $acs = [];
        foreach ($this->db->select(
            "SELECT GROUP_CONCAT(DISTINCT `owner`) AS owners FROM %%LOG_FLEETS%%
            WHERE `universe` = :universe AND `mission` = :acs AND `start_time` >= :since AND `group` NOT IN ('', '0')
            GROUP BY `group` HAVING COUNT(DISTINCT `owner`) > 1 LIMIT " . self::MAX_ROWS . ';',
            [':universe' => $universe, ':acs' => Mission::Acs->value, ':since' => $since],
        ) as $row) {
            $owners = array_map('intval', explode(',', (string) $row['owners']));
            sort($owners);
            foreach ($owners as $i => $x) {
                foreach (array_slice($owners, $i + 1) as $y) {
                    $acs[$x . ':' . $y] = ($acs[$x . ':' . $y] ?? 0) + 1;
                }
            }
        }

        $depot = [];
        foreach ($this->db->select(
            'SELECT `owner`, `target_owner`, COUNT(*) AS n FROM %%LOG_FLEETS%%
            WHERE `universe` = :universe AND `mission` = :hold AND `owner` <> `target_owner` AND `target_owner` > 0 AND `hasCanceled` = 0
                AND `start_time` >= :since AND `stay_time` - `arrival_time` > :maxStay
            GROUP BY `owner`, `target_owner` LIMIT ' . self::MAX_ROWS . ';',
            [
                ':universe' => $universe,
                ':hold'     => Mission::Hold->value,
                ':since'    => $since,
                ':maxStay'  => max(FleetMissionRules::HOLD_STAY_HOURS) * 3600,
            ],
        ) as $row) {
            $key = min((int) $row['owner'], (int) $row['target_owner']) . ':' . max((int) $row['owner'], (int) $row['target_owner']);
            $depot[$key] = ($depot[$key] ?? 0) + (int) $row['n'];
        }

        return ['acs' => $acs, 'depot' => $depot];
    }

    /**
     * Market volume per pair over all offer types: the larger side of every completed trade (resource offers: offered or
     * wanted value, fleet offers: ships at build cost or wanted value), summed per pair, from VOLUME_MIN, biggest first.
     * giver = the side that gave more value in total.
     *
     * @param array{metal: float, crystal: float, deuterium: float} $weights
     * @return list<array<string, mixed>>
     */
    private function volume(int $universe, int $since, array $weights): array
    {
        $rows = $this->db->select(
            'SELECT s.`owner` AS seller, b.`owner` AS buyer, t.`transaction_type` AS type, t.`resource_type`, t.`resource_amount`,
                t.`ex_resource_type`, t.`ex_resource_amount`, s.`ships`, UNIX_TIMESTAMP(t.`buy_time`) AS buyTime
            FROM %%TRADES%% t
            JOIN %%LOG_FLEETS%% s ON s.`id` = t.`seller_fleet_id`
            JOIN %%LOG_FLEETS%% b ON b.`id` = t.`buyer_fleet_id`
            WHERE t.`buy_time` >= :since AND s.`universe` = :universe AND s.`owner` <> b.`owner`
            ORDER BY t.`buy_time` DESC LIMIT ' . self::MAX_ROWS . ';',
            [':since' => $this->db->formatDate($since), ':universe' => $universe],
        );
        $unit = [1 => 1.0, 2 => $weights['crystal'], 3 => $weights['deuterium']];
        $pairs = [];
        foreach ($rows as $row) {
            $offered = (int) $row['type'] === 1
                ? ($this->shipValue)((string) $row['ships'])
                : (float) $row['resource_amount'] * ($unit[(int) $row['resource_type']] ?? 0.0);
            $wanted = (float) $row['ex_resource_amount'] * ($unit[(int) $row['ex_resource_type']] ?? 0.0);
            $seller = (int) $row['seller'];
            $buyer = (int) $row['buyer'];
            $key = min($seller, $buyer) . ':' . max($seller, $buyer);
            $pairs[$key] ??= [
                'gave'   => [$seller => 0.0, $buyer => 0.0],
                'volume' => 0.0,
                'count'  => 0,
                'last'   => 0,
            ];
            $pairs[$key]['gave'][$seller] += $offered;
            $pairs[$key]['gave'][$buyer] += $wanted;
            $pairs[$key]['volume'] += max($offered, $wanted);
            ++$pairs[$key]['count'];
            $pairs[$key]['last'] = max($pairs[$key]['last'], (int) $row['buyTime']);
        }

        return $this->volumeRows($pairs);
    }

    /**
     * Turns the per-pair sums into report rows (giver = the bigger giver), at or above VOLUME_MIN, biggest first.
     *
     * @param array<string, array{gave: array<int, float>, volume: float, count: int, last: int}> $pairs
     * @return list<array<string, mixed>>
     */
    private function volumeRows(array $pairs): array
    {
        $out = [];
        foreach ($pairs as $pair) {
            if ($pair['volume'] < self::VOLUME_MIN) {
                continue;
            }
            arsort($pair['gave']);
            [$giver, $receiver] = array_keys($pair['gave']);
            $out[] = [
                'giver'    => $giver,
                'receiver' => $receiver,
                'volume'   => $pair['volume'],
                'count'    => $pair['count'],
                'last'     => $pair['last'],
            ];
        }
        usort($out, static fn(array $x, array $y): int => $y['volume'] <=> $x['volume']);

        return array_slice($out, 0, self::LIMIT);
    }
}
