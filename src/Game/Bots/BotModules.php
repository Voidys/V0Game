<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

namespace App\Game\Bots;

use App\Game\Core\Config;

/**
 * The game modules of one universe as the bots see them: every bot subsystem asks here before it plans, so a module the admin
 * switched off is neither used nor prepared for (no probes without spying, no recyclers without recycling, no silo without missiles),
 * and the resources go into what players can still do. Built once per universe and tick from `moduls` (no further config reads);
 * an unknown module id counts as on, like ViewHelpers::isModuleAvailable().
 */
final class BotModules
{
    /**
     * @param array<int|string, mixed> $states module id => state (1 = on)
     */
    public function __construct(private readonly array $states) {}

    public static function fromConfig(Config $config): self
    {
        return new self((array) $config->moduls);
    }

    /** True when the module (MODULE_* id) is on; unknown ids count as on. */
    public function on(int $module): bool
    {
        return !isset($this->states[$module]) || (int) $this->states[$module] === 1;
    }

    public function buildings(): bool
    {
        return $this->on(MODULE_BUILDING);
    }

    public function research(): bool
    {
        return $this->on(MODULE_RESEARCH);
    }

    public function shipyard(): bool
    {
        return $this->on(MODULE_SHIPYARD_FLEET);
    }

    public function defense(): bool
    {
        return $this->on(MODULE_SHIPYARD_DEFENSIVE);
    }

    public function attack(): bool
    {
        return $this->on(MODULE_MISSION_ATTACK);
    }

    public function acs(): bool
    {
        return $this->on(MODULE_MISSION_ACS);
    }

    /** Attack or ACS: some way to fight another player's planet. */
    public function hostile(): bool
    {
        return $this->attack() || $this->acs();
    }

    /** Fleets can hit a planet (attack, ACS or moon destruction): only then are incoming fleets worth watching. */
    public function fleetsCanHit(): bool
    {
        return $this->hostile() || $this->on(MODULE_MISSION_DESTROY);
    }

    public function spy(): bool
    {
        return $this->on(MODULE_MISSION_SPY);
    }

    public function missiles(): bool
    {
        return $this->on(MODULE_MISSILEATTACK);
    }

    public function recycling(): bool
    {
        return $this->on(MODULE_MISSION_RECYCLE);
    }

    public function expeditions(): bool
    {
        return $this->on(MODULE_MISSION_EXPEDITION);
    }

    public function colonies(): bool
    {
        return $this->on(MODULE_MISSION_COLONY);
    }

    public function transport(): bool
    {
        return $this->on(MODULE_MISSION_TRANSPORT);
    }

    public function station(): bool
    {
        return $this->on(MODULE_MISSION_STATION);
    }

    public function alliance(): bool
    {
        return $this->on(MODULE_ALLIANCE);
    }

    public function buddies(): bool
    {
        return $this->on(MODULE_BUDDYLIST);
    }

    public function messages(): bool
    {
        return $this->on(MODULE_MESSAGES);
    }

    public function chat(): bool
    {
        return $this->on(MODULE_CHAT);
    }

    /** Raids need the attack mission (an ACS group is opened by an attack) and spy reports to pick targets (bots never attack blind). */
    public function raids(): bool
    {
        return $this->attack() && $this->spy();
    }

    /** Cargo ships still have a use: moving resources, raiding or expeditions. */
    public function cargoUseful(): bool
    {
        return $this->transport() || $this->raids() || $this->expeditions();
    }

    /**
     * Whether a ship / defense element is worth building for a bot in this universe (all others are). Missiles need the missile
     * module, probes spying, recyclers recycling, colony ships the colony module, cargos some use for them.
     */
    public function unitUseful(int $element): bool
    {
        return match ($element) {
            SHIP_PROBE                         => $this->spy(),
            SHIP_RECYCLER                      => $this->recycling(),
            SHIP_COLOSHIP                      => $this->colonies(),
            SHIP_SMALL_CARGO, SHIP_LARGE_CARGO => $this->cargoUseful(),
            INTERPLANETARY_MISSILE             => $this->missiles(),
            default                            => true,
        };
    }

    /**
     * Admin overview: bot behaviours that are off because of a module (behaviour key => module ids that switch it off).
     *
     * @return array<string, list<int>>
     */
    public function disabledBehaviours(): array
    {
        $checks = [
            'build'       => [MODULE_BUILDING],
            'research'    => [MODULE_RESEARCH],
            'ships'       => [MODULE_SHIPYARD_FLEET],
            'defense'     => [MODULE_SHIPYARD_DEFENSIVE],
            'raids'       => [MODULE_MISSION_ATTACK, MODULE_MISSION_SPY],
            'acs'         => [MODULE_MISSION_ACS],
            'missiles'    => [MODULE_MISSILEATTACK],
            'recycling'   => [MODULE_MISSION_RECYCLE],
            'expeditions' => [MODULE_MISSION_EXPEDITION],
            'colonies'    => [MODULE_MISSION_COLONY],
            'logistics'   => [MODULE_MISSION_TRANSPORT],
            'fleetsave'   => [MODULE_MISSION_STATION, MODULE_MISSION_TRANSPORT, MODULE_MISSION_EXPEDITION],
            'alliance'    => [MODULE_ALLIANCE],
            'messages'    => [MODULE_MESSAGES],
            'chat'        => [MODULE_CHAT],
        ];
        $out = [];
        foreach ($checks as $key => $ids) {
            $off = array_values(array_filter($ids, fn(int $id): bool => !$this->on($id)));
            $blocked = match ($key) {
                'raids'     => !$this->raids(),
                'fleetsave' => count($off) === count($ids),
                default     => $off !== [],
            };
            if ($blocked) {
                $out[$key] = $off;
            }
        }

        return $out;
    }
}
