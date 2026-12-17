<?php

/**
 *  Steemnova
 *   by Adam "dotevo" Jordanek 2018
 *
 * For the full copyright and license information, please view the LICENSE
 *
 */

namespace App\Controller\Game;

use Symfony\Component\HttpFoundation\Response;
use App\Routing\GameRoute;
use App\Game\Core\MarketManager;
use App\Game\Market\MarketOfferListing;
use App\Game\Market\MarketOwnTrades;
use App\Game\Market\MarketPurchase;
use App\Game\Market\MarketRules;
use App\Game\Market\MarketTradeHistory;

/** Market place: player trade offers for resources and fleets. */
#[\App\Controller\RequireModule('MODULE_MISSION_TRADE')]
class MarketPlaceController extends AbstractGameController
{
    /**
     * Marketplace page: lists the open offers, the reference ratios and the trade histories.
     */
    #[GameRoute('game', 'game/market', 'marketPlace')]
    public function show(): Response
    {
        return $this->marketPage('');
    }

    /**
     * Buys an offer (inside a transaction; request: fleetID, shipType), then shows the marketplace page with the result message.
     */
    #[GameRoute('game', 'game/market/buy', 'marketPlace', 'buy', ['GET', 'POST'])]
    public function buy(): Response
    {
        if ($redirect = $this->redirectUnlessPost('game_market_place_show')) {
            return $redirect;
        }

        $LNG = $this->state->LNG;
        $db = $this->db;
        $rules = new MarketRules($this->db, $this->configs, $this->state);

        // MarketPurchase::buy() reduces $PLANET in memory; restore it when the purchase is rolled back
        $planetBackup = $this->state->PLANET;
        // Lock the offer row for the whole purchase, so a concurrent buyer
        // waits and then no longer finds it with fleet_mess = 2.
        $db->startTransaction();
        try {
            $purchase = new MarketPurchase($this->db, $this->configs, $this->state, $rules);
            $message = $purchase->buy($this->input()->int('fleetID'), $this->input()->string('shipType'));
            $db->commit();
            $purchase->afterCommit();
        } catch (\Throwable $e) {
            $db->rollback();
            $this->state->PLANET = $planetBackup;
            // Deadlock/contention on FOR UPDATE must not hit the generic
            // "dev was notified" error page (see PR review on #1774).
            $message = $LNG['market_p_msg_purchase_failed'];
        }

        return $this->marketPage($message);
    }

    /**
     * The marketplace page with the open offers, ratios and trade histories.
     */
    private function marketPage(string $message): Response
    {
        $rules = new MarketRules($this->db, $this->configs, $this->state);

        $pMarket = new MarketManager($this->db, $this->configs, $this->state);
        $FlyingFleetList = (new MarketOfferListing($this->db, $this->configs, $this->state, $rules))->offers($pMarket);
        $history = new MarketTradeHistory($this->db, $this->configs, $this->state, $rules);

        $deutRelative = $pMarket->getDeutRelativeRatios();
        $refrates = $deutRelative;
        $ratioBaseline = 'deuterium';
        // $refrates = $pMarket->getReferenceRatios();
        // $ratioBaseline = array_search(min($deutRelative), $deutRelative, true);
        $resourceHistory = $history->resourceTrades();
        $offerCounts = $this->decorateOfferInsights($FlyingFleetList);

        $this->addScript('marketplace.js');

        return $this->render('game/page.marketPlace.default.html.twig', [
            'message'              => $message,
            'FlyingFleetList'      => $FlyingFleetList,
            'offerCounts'          => $offerCounts,
            'referenceHistory'     => $this->recentReferenceHistory($resourceHistory),
            'resourceHistory'      => $resourceHistory,
            'fleetHistory'         => $history->fleetTrades(),
            'ownTrades'            => (new MarketOwnTrades($this->db, $this->configs, $this->state, $rules))->trades(),
            'ownTradesDays'        => MarketOwnTrades::DAYS,
            'ratio_metal'          => $this->viewHelpers()->prettyNumber($refrates['metal'], MarketManager::REFERENCE_DECIMALS),
            'ratio_crystal'        => $this->viewHelpers()->prettyNumber($refrates['crystal'], MarketManager::REFERENCE_DECIMALS),
            'ratio_deuterium'      => $this->viewHelpers()->prettyNumber($refrates['deuterium'], MarketManager::REFERENCE_DECIMALS),
            'ratio_base_metal'     => sprintf('%.12F', $deutRelative['metal']),
            'ratio_base_crystal'   => sprintf('%.12F', $deutRelative['crystal']),
            'ratio_base_deuterium' => sprintf('%.12F', $deutRelative['deuterium']),
            'ratio_baseline'       => $ratioBaseline,
        ]);
    }

    /**
     * Adds the value ratio versus the current reference rates to every open offer and counts open resource offers
     * by offered and wanted resource.
     *
     * @param list<array<string, mixed>> $offers offer rows (offer_deut/ask_deut are deuterium values at the reference)
     * @return array{offered: array<int, int>, wanted: array<int, int>}
     */
    private function decorateOfferInsights(array &$offers): array
    {
        $counts = [
            'offered' => [1 => 0, 2 => 0, 3 => 0],
            'wanted'  => [1 => 0, 2 => 0, 3 => 0],
        ];
        foreach ($offers as &$offer) {
            $ask = (float) ($offer['ask_deut'] ?? 0);
            $value = (float) ($offer['offer_deut'] ?? 0);
            $offer['value_vs_ref'] = $ask > 0 && $value > 0 ? round(($value / $ask - 1) * 100, 1) : null;
            $offeredId = (int) ($offer['offer_resource_id'] ?? 0);
            $wantedId = (int) ($offer['wanted_resource_id'] ?? 0);
            if (isset($counts['offered'][$offeredId])) {
                $counts['offered'][$offeredId]++;
            }
            if (isset($counts['wanted'][$wantedId])) {
                $counts['wanted'][$wantedId]++;
            }
        }
        unset($offer);

        return $counts;
    }

    /**
     * Last resource trades as compact amount-ratio bars (relative to the largest ratio of the slice).
     *
     * @param list<array<string, mixed>> $trades newest resource trade rows
     * @return list<array<string, mixed>>
     */
    private function recentReferenceHistory(array $trades): array
    {
        $rows = [];
        $max = 0.0;
        foreach (array_slice($trades, 0, 12) as $trade) {
            $offer = (float) ($trade['offer_amount'] ?? 0);
            $cost = (float) ($trade['cost_amount'] ?? 0);
            if ($offer <= 0 || $cost <= 0) {
                continue;
            }
            $ratio = $cost / $offer;
            $max = max($max, $ratio);
            $rows[] = $trade + ['ratio' => $ratio];
        }
        foreach ($rows as &$row) {
            $row['bar'] = $max > 0 ? (int) max(4, round($row['ratio'] / $max * 100)) : 0;
        }
        unset($row);

        return array_reverse($rows);
    }
}
