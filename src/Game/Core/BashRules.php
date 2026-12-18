<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Core;

use App\Game\Enum\Mission;

/**
 * Bash protection: decides whether the current user already attacked a target user/planet too often within
 * BASH_TIME (config bash_per_user / bash_per_planet), counting solo attacks and distinct ACS groups.
 *
 * Collaborators: Database (LOG_FLEETS, USERS, PLANETS, DIPLO), Singleton (current user, request time), FleetString.
 * Rules: inactive targets and targets in a declared, accepted war older than a day (unless attacker and target owner are linked by IP or multi group) are never bash-protected;
 * single espionage probe fleets (ship 210) do not count as attacks. Interplanetary missile attacks count like attacks
 * unless the universe setting bash_count_missiles is off.
 */
class BashRules
{
    use \App\Game\Core\GameUtilities;

    public function __construct(
        protected \App\Game\Core\Database       $db,
        protected \App\Game\Core\ConfigRegistry $configs,
        protected \App\Game\Core\Singleton      $state,
    ) {}

    /**
     * Whether attacking planet $Target with the given ACS group (0 = none) would exceed the bash limits of the
     * current user. Reads the current user from the game state.
     */
    public function checkBash(int $Target, int $fleetGroup = 0): bool
    {
        $USER = $this->state->USER;
        $config = $this->configs->get();
        $bashPerPlanet = $config->bash_per_planet;
        $bashPerUser = $config->bash_per_user;

        if ($bashPerPlanet == 0 && $bashPerUser == 0) {
            return false;
        }

        $PlanetOwner = $this->db->selectSingle('SELECT id_owner FROM %%PLANETS%% where id = :id', [
            ':id' => $Target,
        ], 'id_owner');

        $targetAllianceId = $this->db->selectSingle('SELECT ally_id FROM %%USERS%% where id = :id', [
            ':id' => $PlanetOwner,
        ], 'ally_id');

        $targetOnlineTime = $this->db->selectSingle('SELECT onlinetime FROM %%USERS%% where id = :id', [
            ':id' => $PlanetOwner,
        ], 'onlinetime');

        if ($targetOnlineTime < $this->state->runtime->timestamp - INACTIVE) {
            return false;
        }

        if ($this->isExemptByWar($config, $USER, $targetAllianceId, $PlanetOwner)) {
            return false;
        }

        $isUserBash = false;
        if ($bashPerUser != 0) {
            $userCounts = $this->userBashCheck($USER, $PlanetOwner, $fleetGroup);
            $isUserBash = ($userCounts['CountSoloAttacksOnUser'] + $userCounts['CountAcsAttacksOnUser']) >= $bashPerUser;
        }

        $isPlanetBash = false;
        if ($bashPerPlanet != 0) {
            $planetCounts = $this->planetBashCheck($USER, $Target, $fleetGroup);
            $isPlanetBash = ($planetCounts['CountSoloAttacksOnPlanet'] + $planetCounts['CountAcsAttacksOnPlanet']) >= $bashPerPlanet;
        }

        return  ($isUserBash || $isPlanetBash);
    }

    /**
     * The mission that counts as a fourth attack kind in the queries: interplanetary missiles when the universe setting
     * bash_count_missiles is on, otherwise the plain attack mission again (a repeated value in IN() changes nothing).
     */
    private function missionCountedAsMissile(): int
    {
        return $this->configs->get()->bash_count_missiles ? Mission::Missile->value : Mission::Attack->value;
    }

    /**
     * Attack counts of $USER on a target user within BASH_TIME: solo flights and distinct other ACS groups.
     *
     * @param array<string, mixed> $USER
     * @return array{CountSoloAttacksOnUser: int, CountAcsAttacksOnUser: int}
     */
    private function userBashCheck(array $USER, int $targetUser, int $fleetGroup): array
    {
        $sql = 'SELECT ships
            FROM %%LOG_FLEETS%%
            WHERE `owner` = :fleetOwner
            AND `target_owner` = :fleetEndOwner
            AND `arrival_time` > :arrivalTime
            AND `mission` IN (:att,:aks,:dest,:mis)
            AND `group` = 0
            AND `hasCanceled` = 0;';

        $log_fleets = $this->db->select($sql, [
            ':fleetOwner'    => $USER['id'],
            ':fleetEndOwner' => $targetUser,
            ':arrivalTime'   => ($this->state->runtime->timestamp - BASH_TIME),
            ':att'           => Mission::Attack->value,
            ':aks'           => Mission::Acs->value,
            ':dest'          => Mission::Destruction->value,
            ':mis'           => $this->missionCountedAsMissile(),
        ]);

        $CountSoloAttacksOnUser = $this->countNonProbeFleets($log_fleets);

        $sql = 'SELECT COUNT(DISTINCT `group`) as amount
		FROM %%LOG_FLEETS%%
		WHERE `owner` = :fleetOwner
		AND `target_owner` = :fleetEndOwner
		AND `arrival_time` > :arrivalTime
		AND `mission` IN (:att,:aks,:dest,:mis)
        AND `group` != :fleetGroup
        AND `group` != 0
        AND `hasCanceled` = 0;';

        $CountAcsAttacksOnUser = $this->db->selectSingle($sql, [
            ':fleetOwner'    => $USER['id'],
            ':fleetEndOwner' => $targetUser,
            ':arrivalTime'   => ($this->state->runtime->timestamp - BASH_TIME),
            ':att'           => Mission::Attack->value,
            ':aks'           => Mission::Acs->value,
            ':dest'          => Mission::Destruction->value,
            ':mis'           => $this->missionCountedAsMissile(),
            ':fleetGroup'    => $fleetGroup,
        ], 'amount');
        return [
            'CountSoloAttacksOnUser' => $CountSoloAttacksOnUser,
            'CountAcsAttacksOnUser'  => $CountAcsAttacksOnUser,
        ];
    }

    /**
     * Attack counts of $USER on a target planet within BASH_TIME: solo flights and distinct other ACS groups.
     *
     * @param array<string, mixed> $USER
     * @return array{CountSoloAttacksOnPlanet: int, CountAcsAttacksOnPlanet: int}
     */
    private function planetBashCheck(array $USER, int $Target, int $fleetGroup): array
    {
        $sql = 'SELECT ships
		FROM %%LOG_FLEETS%%
		WHERE `owner` = :fleetOwner
		AND `end_id` = :fleetEndId
		AND `arrival_time` > :arrivalTime
		AND `mission` IN (:att,:aks,:dest,:mis)
        AND `group` = 0
        AND `hasCanceled` = 0;';

        $log_fleets = $this->db->select($sql, [
            ':fleetOwner'  => $USER['id'],
            ':fleetEndId'  => $Target,
            ':arrivalTime' => ($this->state->runtime->timestamp - BASH_TIME),
            ':att'         => Mission::Attack->value,
            ':aks'         => Mission::Acs->value,
            ':dest'        => Mission::Destruction->value,
            ':mis'         => $this->missionCountedAsMissile(),
        ]);

        $CountSoloAttacksOnPlanet = $this->countNonProbeFleets($log_fleets);

        $sql = 'SELECT COUNT(DISTINCT `group`) as amount
		FROM %%LOG_FLEETS%%
		WHERE `owner` = :fleetOwner
		AND `end_id` = :fleetEndId
		AND `arrival_time` > :arrivalTime
		AND `mission` IN (:att,:aks,:dest,:mis)
        AND `group` != :fleetGroup
        AND `group` != 0
        AND `hasCanceled` = 0;';

        $CountAcsAttacksOnPlanet = $this->db->selectSingle($sql, [
            ':fleetOwner'  => $USER['id'],
            ':fleetEndId'  => $Target,
            ':arrivalTime' => ($this->state->runtime->timestamp - BASH_TIME),
            ':att'         => Mission::Attack->value,
            ':aks'         => Mission::Acs->value,
            ':dest'        => Mission::Destruction->value,
            ':mis'         => $this->missionCountedAsMissile(),
            ':fleetGroup'  => $fleetGroup,
        ], 'amount');
        return [
            'CountSoloAttacksOnPlanet' => $CountSoloAttacksOnPlanet,
            'CountAcsAttacksOnPlanet'  => $CountAcsAttacksOnPlanet,
        ];
    }

    /**
     * Whether the bash_war_exempt setting lifts the limits because of an accepted, day-old war between the alliances.
     *
     * @param array<string, mixed> $USER
     */
    private function isExemptByWar(object $config, array $USER, mixed $targetAllianceId, mixed $planetOwner): bool
    {
        $sql = 'SELECT accept, request_time from %%DIPLO%%
        where ((owner_1 = :allyA and owner_2 = :allyD)
        or (owner_1 = :allyD and owner_2 = :allyA))
        and level = 5';

        $War = $this->db->selectSingle($sql, [
            ':allyA' => $USER['ally_id'],
            ':allyD' => $targetAllianceId,
        ]);

        return $config->bash_war_exempt && !empty($War) && ($War['accept'] == 1 && $War['request_time'] < $this->state->runtime->timestamp - ONE_DAY)
            && !(new AccountLinks($this->db))->linked((int) $USER['id'], (int) $planetOwner, false);
    }

    /**
     * Counts the logged fleets that are not a single probe ship (id 210).
     *
     * @param array<int, array<string, mixed>> $logFleets
     */
    private function countNonProbeFleets(array $logFleets): int
    {
        $count = 0;
        foreach ($logFleets as $log_fleet) {
            $fleetArray = (new FleetString())->unserialize($log_fleet['ships']);
            if (count($fleetArray) != 1 || !array_key_exists(210, $fleetArray)) {
                $count++;
            }
        }

        return $count;
    }
}
