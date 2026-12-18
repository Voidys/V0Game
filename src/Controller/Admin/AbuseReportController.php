<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Game\Admin\AbuseReport\AbuseReportQuery;
use App\Game\Admin\AbuseReport\ActivitySignals;
use App\Game\Admin\AbuseReport\FairPlaySignals;
use App\Routing\GameRoute;
use Symfony\Component\HttpFoundation\Response;

/**
 * Read-only abuse report of the universe the admin acts in: one-sided transports/holds, repeated market trades with a
 * skewed value ratio, rebuild-protection grants, recalls at or after the arrival time, value-flow clusters (trade graph) and
 * the accounts with the most fleet launches in 24 h, with link markers (shared IP / device / multi group). Filter: `days` (look-back window, default 7).
 */
class AbuseReportController extends AbstractAdminController
{
    /**
     * Renders the four report sections for the last `days` days (1-90). Nothing is written.
     */
    #[GameRoute('admin', 'admin/abuse-report', 'abuseReport')]
    public function show(): Response
    {
        $LNG = $this->state->LNG;
        $now = $this->state->runtime->timestamp;
        $days = $this->input()->int('days', AbuseReportQuery::DEFAULT_DAYS);

        $universe = (int) $this->universe()->getEmulated();
        $report = (new AbuseReportQuery($this->db, $this->elements()))->report($universe, $days, $now);

        $date = fn(int $time): string => $this->viewHelpers()->formatDate($LNG['php_tdformat'], $time, $this->state->USER['timezone'] ?? null);
        foreach (['transfers', 'trades'] as $section) {
            foreach ($report[$section] as &$row) {
                $row['lastDate'] = $date((int) $row['last']);
            }
            unset($row);
        }
        foreach (['push', 'volume'] as $section) {
            foreach ($report['fairplay'][$section] as &$row) {
                $row['lastDate'] = $date((int) $row['last']);
            }
            unset($row);
        }
        foreach ($report['protections'] as &$row) {
            $row['grantedDate'] = $date($row['granted']);
        }
        unset($row);
        foreach ($report['recalls'] as &$row) {
            $row['stayDate'] = $date((int) $row['stay_time']);
            $row['arrivalDate'] = $date((int) $row['arrival_time']);
        }
        unset($row);

        return $this->render('admin/AbuseReportPage.html.twig', [
            'report'           => $report,
            'days'             => $report['days'],
            'minTransfer'      => AbuseReportQuery::MIN_TRANSFER_VALUE,
            'returnShare'      => (int) round(AbuseReportQuery::MAX_RETURN_SHARE * 100),
            'minTrades'        => AbuseReportQuery::MIN_REPEATED_TRADES,
            'outlierPercent'   => (int) round((AbuseReportQuery::TRADE_OUTLIER_RATIO - 1) * 100),
            'graphDays'        => AbuseReportQuery::GRAPH_DAYS,
            'graphMinValue'    => AbuseReportQuery::GRAPH_MIN_VALUE_FACTOR * AbuseReportQuery::MIN_TRANSFER_VALUE,
            'graphMinFlows'    => AbuseReportQuery::GRAPH_MIN_FLOWS,
            'graphMaxClusters' => AbuseReportQuery::GRAPH_MAX_CLUSTERS,
            'maxDays'          => AbuseReportQuery::MAX_DAYS,
            'fp'               => FairPlaySignals::thresholds(),
            'act'              => ActivitySignals::thresholds(),
        ]);
    }
}
