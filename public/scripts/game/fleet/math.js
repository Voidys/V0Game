/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { dezInt } from '../../app/core.js';

/** Distance along a ring (linear distance below half of `max`, else the way around), in steps. */
export const ringSteps = (from, to, max) => {
  const diff = Math.abs(from - to);
  return diff < Math.ceil(max / 2) ? diff : Math.floor(max / 2) - (diff - Math.ceil(max / 2));
};

/**
 * Calculates the distance from `origin` to `target`.
 *
 * Changes need to be done in src/Game/Core/FleetMath.php getTargetDistance() as well (and the preview in admin/pages/configUni.js).
 *
 * @returns {number}
 */
export const calculateDistance = (origin, target, config) => {
  const thisGalaxy = Number(origin.galaxy);
  const thisSystem = Number(origin.system);
  const thisPlanet = Number(origin.planet);
  const targetGalaxy = Number(target.galaxy);
  const targetSystem = Number(target.system);
  const targetPlanet = Number(target.planet);

  if (thisGalaxy !== targetGalaxy) {
    if (config.uni_type == 2) {
      return config.galaxy_distance_factor;
    }
    if (config.uni_type == 1) {
      return ringSteps(thisGalaxy, targetGalaxy, Number(config.max_galaxy)) * config.galaxy_distance_factor;
    }
    return Math.abs(thisGalaxy - targetGalaxy) * config.galaxy_distance_factor;
  }
  if (thisSystem !== targetSystem) {
    if (config.galaxy_type == 2) {
      return config.system_distance_factor + config.system_distance;
    }
    if (config.galaxy_type == 1) {
      return ringSteps(thisSystem, targetSystem, Number(config.max_system)) * config.system_distance_factor + config.system_distance;
    }
    return Math.abs(thisSystem - targetSystem) * config.system_distance_factor + config.system_distance;
  }
  if (thisPlanet !== targetPlanet) {
    return Math.abs(thisPlanet - targetPlanet) * config.planet_distance_factor + config.planet_distance;
  }
  return 5;
};

/**
 * Unrounded travel time, including fleetSpeedFactor.
 * Floored by calculateDuration(); the floored seconds feed the deuterium preview, like FleetMath::missionDurationFor().
 * Keep in sync with FleetMath::getMissionDuration().
 */
export const calculateRawDuration = (distance, speed, data) => {
  const sp = Number(speed);
  const duration = ((3500 / (sp * 0.1) * Math.pow(distance * 10 / data.maxspeed, 0.5) + 10) / data.gamespeed) * data.fleetspeedfactor;
  return Math.max(duration, data.fleetMinDuration);
};

/**
 * Whole seconds shown in the UI and stored at send.
 * Floor after the speed factor matches FleetDispatch: floor($duration) + request time.
 * Keep in sync with FleetMath::getMissionDuration() and admin/pages/configUni.js (durationFor()).
 */
export const calculateDuration = (distance, speed, data) => Math.floor(calculateRawDuration(distance, speed, data));

/** Deuterium needed for the whole fleet (sum per ship type from base consumption, distance and flight speed, times the honor boost, +1), same formula as the server. */
export const calculateConsumption = (ships, distance, flyTime, gamespeed, honorboost) => {
  let consumption = 0;
  for (const ship of Object.values(ships)) {
    const spd = 35000 / Math.max(flyTime * gamespeed - 10, 1) * Math.sqrt(distance * 10 / ship.speed);
    const basicConsumption = ship.consumption * ship.amount;
    consumption += basicConsumption * distance / 35000 * (spd / 10 + 1) * (spd / 10 + 1);
  }
  return Math.round(consumption * honorboost) + 1;
};

/** Free cargo space after the fuel is loaded (negative when the fleet cannot carry its own fuel). */
export const calculateStorage = (fleetroom, consumption) => fleetroom - consumption;

/** Flight time as h:mm:ss. */
export const formatFlightTime = (seconds) => {
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor((seconds - hours * 3600) / 60);
  return `${hours}:${dezInt(minutes, 2)}:${dezInt(seconds - hours * 3600 - minutes * 60, 2)}`;
};

/** Seconds as h:mm:ss. */
export const formatClock = (seconds) => `${Math.floor(seconds / 3600)}:${dezInt(Math.floor(seconds % 3600 / 60), 2)}:${dezInt(Math.floor(seconds % 60), 2)}`;
