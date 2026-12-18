/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { pretty_number } from '../../app/core.js';

/**
 * Spy report conclusions (shown only for reports with a "totalRes" element): for each report it computes the loot (half of
 * the resources), the capacity needed, the debris value of the ships (`recycleList` = debris per ship type, scaled by
 * the debris percentage), the number of recyclers, the market value of the resources and the value per second of a round
 * trip with small cargos from the closest own planet, then writes them into the report and colours them with the
 * thresholds of the player's settings (`stbSettings`). Input comes from the `jsthings` attribute of #stuff. Estimates
 * only, they do not use the fleet send code.
 */
export function scavengers() {
  let stuff = document.getElementById("stuff");
  if (stuff == null) {
    return;
  }

  // TODO debris values übergeben
  const recycleList = {
    "202": 4000, //KT
    "203": 12000, //GT
    "204": 4000, //LJ
    "205": 10000, //SJ
    "206": 27000, //Xer
    "207": 60000, //SS
    "208": 30000, //Colo
    "209": 16000, //Rec
    "210": 1000, //Spio
    "211": 75000, //B
    "212": 2000, //Sat
    "213": 110000, //Zer
    "214": 9000000, //RIP
    "215": 70000, //SXer
  };

  let frombody = JSON.parse(stuff.getAttribute("jsthings"));
  const impulseEngineTech = frombody.impulseEngineTech;
  const combustionEngineTech = frombody.combustionEngineTech;
  const tfpercFleet = frombody.tfpercFleet;
  const tfpercDeff = frombody.tfpercDeff;
  const marketRatios = frombody.marketRatios;
  const fleetspeed = frombody.fleetspeed;
  const stbSettings = frombody.stbSettings;
  const uniType = frombody.uniType;
  const maxGalaxy = frombody.maxGalaxy;

  /** Reads coordinates and the amount of every resource/ship/building (`data-info`) from a report element. */
  function spyReportParser(spyReportElement) {
    let spyReport = {};
    let spyReportHead = spyReportElement.querySelector(".spyRaportHead");
    let cords = spyReportHead.getAttribute('coords').split(':');
    spyReport.head = {
      galaxy: cords[0],
      system: cords[1],
      planet: cords[2],
    };

    spyReport.content = {};
    for (let id of [901, 902, 903]) {
      spyReport.content[id] = 0;
    }
    for (let field of spyReportElement.querySelectorAll('div[data-info]')) {
      // Only read the amount itself: ships in the repair dock are appended as "(+ X)" in a child span
      let amount = field.firstChild ? field.firstChild.textContent : '';
      spyReport.content[field.getAttribute("data-info").split('_')[1]] = parseInt(amount.replace(/\D/g, ''));
    }
    return spyReport;
  }

  function sumUpResources(spyReport) {
    return spyReport.content[901] + spyReport.content[902] + spyReport.content[903];
  }

  /** Cargo capacity for the loot of a raid: 0.5 * max(sum, min(0.75 * (2 * metal + crystal + deuterium), 2 * metal + deuterium)). */
  function calculateNeededCapacity(metal, crystal, deuterium) {
    return 0.5 * Math.max(metal + crystal + deuterium, Math.min(0.75 * (2 * metal + crystal + deuterium), 2 * metal + deuterium));
  }

  /** Resources converted to a single value with the market ratios (metal : crystal : deuterium), rounded up. */
  function calculateResourceMarketValue(metal, crystal, deuterium) {
    return Math.ceil(metal / marketRatios[901] + crystal / marketRatios[902] + deuterium / marketRatios[903]);
  }

  /** Estimated recyclers for a debris amount (20000 per recycler, plus one). */
  function estimateRecyclers(recycleValue) {
    return Math.ceil(recycleValue / 20000) + 1;
  }

  /**
   * Value per second of a raid with small cargos: market value of the loot divided by the round-trip time, from the active
   * planet and from the closest planet. The flight time uses a fixed 100 % speed approximation (see bestLocation()).
   * @param {Array} raidLocation [galaxy, system, planet] of the target
   */
  function raidTimeKT(met, kris, deut, raidLocation) {
    let bestPlanet,
      flytime = '',
      flytimeBestPlanet = '',
      flightSpeedKT = flightSpeed("202"),
      calculateResourceMarketValuePerSecond,
      calculateResourceMarketValuePerSecondBestPlanet,
      galaJump,
      galaJumpPlanet;

    let bestLocationForRaid = bestLocation(raidLocation);
    bestPlanet = bestLocationForRaid.bestPlanet;
    galaJump = bestLocationForRaid.galaJump;
    galaJumpPlanet = bestLocationForRaid.galaJumpPlanet;

    // Raid value estimator only — not the fleet send path (flotten.js GetDuration / getMissionDuration).
    flytime = Math.max(Math.round((3500 / (100 * 0.1) * Math.pow(bestLocationForRaid.activPlanetdistance * 10 / flightSpeedKT, 0.5) + 10) / 1 * Math.max(0, 1 + 100) * 1, 5));
    flytime = flytime / 10;

    flytimeBestPlanet = Math.max(Math.round((3500 / (100 * 0.1) * Math.pow(bestLocationForRaid.bestPlanetdistance * 10 / flightSpeedKT, 0.5) + 10) / 1 * Math.max(0, 1 + 100) * 1, 5));
    flytimeBestPlanet = flytimeBestPlanet / 10;

    calculateResourceMarketValuePerSecond = (calculateResourceMarketValue(met, kris, deut) / (flytime * 2));
    calculateResourceMarketValuePerSecond = calculateResourceMarketValuePerSecond.toFixed(2);

    calculateResourceMarketValuePerSecondBestPlanet = (calculateResourceMarketValue(met, kris, deut) / (flytimeBestPlanet * 2));
    calculateResourceMarketValuePerSecondBestPlanet = calculateResourceMarketValuePerSecondBestPlanet.toFixed(2);

    return {
      'calculateResourceMarketValuePerSecond': calculateResourceMarketValuePerSecond,
      'calculateResourceMarketValuePerSecondBestPlanet': calculateResourceMarketValuePerSecondBestPlanet,
      'bestPlanet': bestPlanet,
      'galaJumpPlanet': galaJumpPlanet,
      'galaJump': galaJump
    };
  }

  /**
   * Distance from every own planet (read from the planet selector options) to the target, with the default distance
   * constants (galaxy 20000 per step, system 95 per step + 2700, planet 5 per step + 1000), for linear and circular universes
   * (circular wraps around). Returns the active planet's and the closest planet's distance and whether the closest one needs a galaxy jump.
   * Estimate for the report only; does not read the universe's configured distance factors.
   */
  function bestLocation(raidLocation) {
    let activPlanet,
      activPlanetdistance,
      bestPlanet,
      bestPlanetdistance,
      galaJump,
      galaJumpPlanet,
      planetList,
      planetListLenght,
      bestPlanetGalaJump;

    planetList = document.getElementById("planetSelector");
    activPlanet = planetList.options[planetList.selectedIndex].text;
    planetListLenght = planetList.length;

    for (let index = 0; index < planetListLenght; index++) {
      let regexCoordinates = /\[(?<galaxy>[1-9]):(?<system>[0-9]{1,3}):(?<planet>[0-9]{1,2})\]/,
        planetCoordinates = planetList.options[index].text.match(regexCoordinates),
        tempPlananet = [planetCoordinates.groups.galaxy, planetCoordinates.groups.system, planetCoordinates.groups.planet],
        tempDiff,
        tempDistance,
        isActive = 0;

      if (activPlanet == planetList.options[index].text) {
        isActive = 1;
      }

      // 0 = Lineares
      // 1 = Ring
      // 2 = Kreis
      if (uniType == 0) {
        if (raidLocation[0] - tempPlananet[0] != 0) {
          tempDiff = Math.abs(raidLocation[0] - tempPlananet[0]);
          tempDistance = tempDiff * 20000;
          galaJump = 1;
        } else {
          if (raidLocation[1] - tempPlananet[1] != 0) {
            tempDiff = Math.abs(raidLocation[1] - tempPlananet[1]);
            tempDistance = tempDiff * 95 + 2700;
            galaJump = 0;
          } else {
            tempDiff = Math.abs(raidLocation[2] - tempPlananet[2]);
            tempDistance = tempDiff * 5 + 1000;
            galaJump = 0;
          }
        }
      } else if (uniType == 1) {
        // alert("RING SYSTEM")
        if (raidLocation[0] - tempPlananet[0] != 0) {
          const max = maxGalaxy;
          let dist = 0;

          if (Math.abs(tempPlananet[0] - raidLocation[0]) < Math.ceil(max / 2)) {
            dist = Math.abs(tempPlananet[0] - raidLocation[0]);
          } else {
            dist = Math.floor(max / 2) - (Math.abs(tempPlananet[0] - raidLocation[0]) - Math.ceil(max / 2));
          }
          dist = Math.abs(dist);
          tempDistance = dist * 20000;
          galaJump = 1;
        } else {
          if (raidLocation[1] - tempPlananet[1] != 0) {
            const max = 400;
            let dist = 0;
            if (Math.abs(tempPlananet[1] - raidLocation[1]) < Math.ceil(max / 2)) {
              dist = Math.abs(tempPlananet[1] - raidLocation[1]);
            } else {
              dist = Math.floor(max / 2) - (Math.abs(tempPlananet[1] - raidLocation[1]) - Math.ceil(max / 2));
            }
            dist = Math.abs(dist);
            tempDistance = dist * 95 + 2700;
            galaJump = 0;
          } else {
            tempDiff = Math.abs(raidLocation[2] - tempPlananet[2]);
            tempDistance = tempDiff * 5 + 1000;
            galaJump = 0;
          }
        }
      }

      if (index == 0) {
        bestPlanetdistance = tempDistance;
        bestPlanet = tempPlananet;
        if (galaJump == 1) {
          bestPlanetGalaJump = 1;
        }
      } else if (bestPlanetdistance > tempDistance) {
        bestPlanetdistance = tempDistance;
        bestPlanet = tempPlananet;
        if (galaJump == 0) {
          bestPlanetGalaJump = 0;
        }
      }

      if (isActive == 1) {
        activPlanetdistance = tempDistance;
      }

      if (bestPlanetGalaJump == 1) {
        galaJumpPlanet = "Galajump " + bestPlanet[0];
      } else {
        galaJump = 0;
      }
    }

    return {
      'galaJump': galaJump,
      'galaJumpPlanet': galaJumpPlanet,
      'activPlanetdistance': activPlanetdistance,
      'bestPlanet': bestPlanet,
      'bestPlanetdistance': bestPlanetdistance
    };
  }

  /** Speed of a small cargo (202) with the player's drive techs (combustion, or impulse from level 5) times the fleet speed factor of the universe. */
  function flightSpeed(shiptype) {
    let speed;

    if (shiptype === "202") {
      if (impulseEngineTech < 5) {
        speed = 5000 * (1 + (0.1 * combustionEngineTech));
      } else {
        speed = 10000 * (1 + (0.2 * impulseEngineTech));
      }
    }

    return fleetspeed * speed;
  }

  /** Debris the ships of the report would leave: ships * debris per ship type (`recycleList`), times the fleet debris percentage. */
  function determineRecycleValue(spyReport) {
    let summedUpRecycleValue = 0;
    Object.keys(recycleList).forEach(recycleKey => {
      let singleRecycleValue = recycleList[recycleKey];
      if (spyReport.content[recycleKey] !== undefined) {
        summedUpRecycleValue += spyReport.content[recycleKey] * singleRecycleValue;
      }
    });
    return summedUpRecycleValue * tfpercFleet / 100;
  }

  document.querySelectorAll(".spyRaport").forEach(spyReportElement => {
    if (spyReportElement.querySelector('*[name="totalRes"]') == null) {
      return;
    }

    let spyReport = spyReportParser(spyReportElement);

    let raidLocation = [spyReport.head.galaxy, spyReport.head.system, spyReport.head.planet];
    spyReport.conclusions = {};

    spyReport.conclusions.summedUpResources = sumUpResources(spyReport);
    spyReport.conclusions.potentialResources = sumUpResources(spyReport) / 2;
    spyReport.conclusions.neededCapacity = calculateNeededCapacity(
      spyReport.content[901],
      spyReport.content[902],
      spyReport.content[903]
    );
    spyReport.conclusions.recycleValue = determineRecycleValue(spyReport);
    spyReport.conclusions.recyclersNeeded = estimateRecyclers(spyReport.conclusions.recycleValue);
    spyReport.conclusions.marketValue = calculateResourceMarketValue(
      spyReport.content[901],
      spyReport.content[902],
      spyReport.content[903]
    );

    spyReport.conclusions.MarketValuePerSecond = raidTimeKT(spyReport.content[901], spyReport.content[902], spyReport.content[903], raidLocation);
    let bestrespertime = spyReport.conclusions.MarketValuePerSecond.calculateResourceMarketValuePerSecondBestPlanet;
    let bestRessPerTimeClass = "lowRess";
    if (bestrespertime > stbSettings['stb_big_time']) {
      bestRessPerTimeClass = "realHighRess";
    } else if (bestrespertime > stbSettings['stb_med_time']) {
      bestRessPerTimeClass = "highRess";
    } else if (bestrespertime > stbSettings['stb_small_time']) {
      bestRessPerTimeClass = "midRess";
    }

    let ressourcesByMarketValue = spyReport.conclusions.marketValue;
    let mkvaluetime = "lowRess";
    if (ressourcesByMarketValue > stbSettings['stb_big_ress']) {
      mkvaluetime = "realHighRess";
    } else if (ressourcesByMarketValue > stbSettings['stb_med_ress']) {
      mkvaluetime = "highRess";
    } else if (ressourcesByMarketValue > stbSettings['stb_small_ress']) {
      mkvaluetime = "midRess";
    }
    for (let d of spyReportElement.querySelectorAll('*[classadd="marketClass"]')) {
      d.classList.add(mkvaluetime);
    }

    for (let d of spyReportElement.querySelectorAll('*[classadd="timePerResClass"]')) {
      d.classList.add(bestRessPerTimeClass);
    }
    spyReportElement.querySelector('*[name="totalRes"]').innerText = pretty_number(spyReport.conclusions.summedUpResources);
    spyReportElement.querySelector('*[name="resToRaid"]').innerText = pretty_number(Math.floor(spyReport.conclusions.potentialResources));
    spyReportElement.querySelector('*[name="resToRec"]').innerText = pretty_number(spyReport.conclusions.recycleValue);
    spyReportElement.querySelector('*[name="recNeeded"]').innerText = pretty_number(spyReport.conclusions.recyclersNeeded);
    spyReportElement.querySelector('*[name="marketValue"]').innerText = pretty_number(Math.floor(spyReport.conclusions.marketValue));
    spyReportElement.querySelector('*[name="resPerSec"]').innerText = pretty_number(spyReport.conclusions.MarketValuePerSecond.calculateResourceMarketValuePerSecondBestPlanet, 2);
    spyReportElement.querySelector('*[name="bestPlanet"]').innerText = "[" + spyReport.conclusions.MarketValuePerSecond.bestPlanet.join(":") + "]";
  });
}
