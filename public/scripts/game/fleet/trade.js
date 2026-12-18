/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

import { qsa, pretty_number } from '../../app/core.js';

const TRADE_KEYS = { 1: 'metal', 2: 'crystal', 3: 'deuterium' };

/** Positive whole number from an input value, else 0. */
export const parseTradeAmount = (value) => {
  const amount = parseInt(value, 10);
  return Number.isFinite(amount) && amount > 0 ? amount : 0;
};

export const tradeResourceKey = (resourceId) => TRADE_KEYS[resourceId];

/** Value of an amount in deuterium with the market `rates` (metal/crystal rate = amount per deuterium), rounded up; 0 when invalid. */
export const convertTradeAmountToDeut = (amount, resourceId, rates) => {
  const key = tradeResourceKey(resourceId);
  if (!key || amount <= 0 || !rates) {
    return 0;
  }
  if (key === 'deuterium') {
    return Math.ceil(amount);
  }
  const rate = parseFloat(rates[key]);
  if (!Number.isFinite(rate) || rate <= 0) {
    return 0;
  }
  return Math.ceil(amount / rate);
};

const otherTradeResource = (resourceId) => (resourceId === 1 ? 2 : 1);

const setTradeOptionsDisabled = (selectEl, disabledId) => {
  if (!selectEl) {
    return;
  }
  for (const option of selectEl.options) {
    option.disabled = parseInt(option.value, 10) === disabledId;
  }
};

/**
 * Self-contained trade mission controller for fleet step 2 (ratio display, cargo sync,
 * market type switching, offer/demand exclusivity, max offer, and input bindings).
 */
export const createTradeController = ({ field, getTradeMarket, calculateTransportCapacity, maxResource }) => {
  const tradeReferenceDecimals = () => {
    const tradeMarket = getTradeMarket();
    return tradeMarket?.decimals ? tradeMarket.decimals : 2;
  };

  const setTradeRatioDisplay = (ratio) => {
    const ratioEl = document.getElementById('tradeRelativeRatio');
    if (!ratioEl) {
      return;
    }
    if (!Number.isFinite(ratio) || ratio <= 0) {
      ratioEl.textContent = '-';
      ratioEl.className = '';
      return;
    }
    ratioEl.textContent = pretty_number(ratio, tradeReferenceDecimals());
    ratioEl.className = ratio < 1 ? 'colorNegative' : 'colorPositive';
  };

  /** The resources with an amount above 0 in the cargo fields, as [{id: 1 metal | 2 crystal | 3 deuterium, amount}]. */
  const getLoadedTradeResources = () => [
    { id: 1, amount: parseTradeAmount(field('metal')?.value) },
    { id: 2, amount: parseTradeAmount(field('crystal')?.value) },
    { id: 3, amount: parseTradeAmount(field('deuterium')?.value) },
  ].filter((res) => res.amount > 0);

  const getTradeElement = (name) => field(name) || null;

  const getTradeResourceId = (name) => {
    const el = getTradeElement(name);
    return el ? parseInt(el.value, 10) : 0;
  };

  const isFleetMarket = () => getTradeResourceId('markettype') === 1;

  const setTradeCargo = (metal, crystal, deuterium) => {
    for (const [name, value] of [['metal', metal], ['crystal', crystal], ['deuterium', deuterium]]) {
      const el = getTradeElement(name);
      if (el) {
        el.value = value;
      }
    }
  };

  /** Trade mission: offered and requested resource must differ (the requested one is switched and the offered one disabled in the other list); fleet market offers may not be "nothing". */
  const ensureTradePairExclusive = () => {
    const offerEl = getTradeElement('resOffer');
    const askEl = getTradeElement('resEx');
    if (!offerEl || !askEl) {
      return;
    }
    setTradeOptionsDisabled(offerEl, 0);
    if (isFleetMarket()) {
      setTradeOptionsDisabled(askEl, 0);
      return;
    }
    const offerId = parseInt(offerEl.value, 10);
    if (offerId === parseInt(askEl.value, 10)) {
      askEl.value = String(otherTradeResource(offerId));
    }
    setTradeOptionsDisabled(askEl, offerId);
  };

  /** Trade mission: puts the offered amount into the cargo field of the offered resource and zeroes the others (no cargo for the fleet market type). */
  const syncTradeOfferToCargo = () => {
    if (isFleetMarket()) {
      setTradeCargo(0, 0, 0);
      return;
    }
    const amountEl = document.getElementById('tradeOfferAmount');
    if (!amountEl) {
      return;
    }
    const offerId = getTradeResourceId('resOffer');
    const amount = parseTradeAmount(amountEl.value);
    setTradeCargo(offerId === 1 ? amount : 0, offerId === 2 ? amount : 0, offerId === 3 ? amount : 0);
  };

  /** Shows the offered/requested value ratio (both converted to deuterium with the market rates), red below 1; for fleet offers the fleet's deuterium value is used. */
  const updateTradeRatio = () => {
    const tradeMarket = getTradeMarket();
    if (!tradeMarket) {
      return;
    }
    const markettypeEl = field('markettype');
    const resExEl = field('resEx');
    const exchangeEl = field('exchange');
    if (!markettypeEl || !resExEl || !exchangeEl) {
      return;
    }

    const markettype = parseInt(markettypeEl.value, 10) || 0;
    const askId = parseInt(resExEl.value, 10);
    const askAmount = parseTradeAmount(exchangeEl.value);
    const rates = tradeMarket.rates;

    if (markettype === 1) {
      const fleetAskDeut = convertTradeAmountToDeut(askAmount, askId, rates);
      setTradeRatioDisplay(fleetAskDeut > 0 ? tradeMarket.fleetDeut / fleetAskDeut : 0);
      return;
    }

    const loaded = getLoadedTradeResources();
    if (loaded.length !== 1 || loaded[0].id === askId) {
      setTradeRatioDisplay(0);
      return;
    }

    const [offer] = loaded;
    const offerDeut = convertTradeAmountToDeut(offer.amount, offer.id, rates);
    const askDeut = convertTradeAmountToDeut(askAmount, askId, rates);
    setTradeRatioDisplay(askDeut > 0 ? offerDeut / askDeut : 0);
  };

  /** Switches the form between resource market and fleet market offer (hides the offer rows for fleets) and syncs cargo and capacity. */
  const applyTradeMarketType = () => {
    const isFleet = isFleetMarket();
    const offerRow = document.getElementById('tradeOfferRow');
    const selectedResRow = document.getElementById('selectedResRow');
    if (offerRow) {
      offerRow.style.display = isFleet ? 'none' : '';
    }
    if (selectedResRow && getTradeElement('resOffer')) {
      selectedResRow.style.display = isFleet ? 'none' : '';
    }
    if (isFleet) {
      const amountEl = document.getElementById('tradeOfferAmount');
      if (amountEl) {
        amountEl.value = '';
      }
    }
    ensureTradePairExclusive();
    syncTradeOfferToCargo();
    calculateTransportCapacity();
  };

  /** "Max" for the offered amount: the largest amount of the offered resource that fits into the cargo space. */
  const maxTradeOffer = () => {
    if (isFleetMarket()) {
      return;
    }
    const key = tradeResourceKey(getTradeResourceId('resOffer'));
    if (!key || !getTradeElement(key)) {
      return;
    }
    for (const name of ['metal', 'crystal', 'deuterium']) {
      if (name !== key && getTradeElement(name)) {
        getTradeElement(name).value = 0;
      }
    }
    maxResource(key);
    const amountEl = document.getElementById('tradeOfferAmount');
    if (amountEl) {
      amountEl.value = getTradeElement(key).value;
    }
  };

  const onTradeOfferChanged = () => {
    ensureTradePairExclusive();
    syncTradeOfferToCargo();
    calculateTransportCapacity();
  };

  const onTradeAskChanged = () => {
    ensureTradePairExclusive();
    updateTradeRatio();
  };

  /** Takes a preselected single resource as the trade offer (first loaded resource), otherwise clears the offer. */
  const applySelectedResourcesToTrade = () => {
    if (!getTradeElement('resOffer')) {
      return;
    }
    if (isFleetMarket()) {
      syncTradeOfferToCargo();
      calculateTransportCapacity();
      return;
    }
    const amountEl = document.getElementById('tradeOfferAmount');
    const loaded = getLoadedTradeResources();
    if (!amountEl || loaded.length === 0) {
      if (amountEl) {
        amountEl.value = '';
      }
      syncTradeOfferToCargo();
      calculateTransportCapacity();
      return;
    }
    getTradeElement('resOffer').value = String(loaded[0].id);
    amountEl.value = loaded[0].amount;
    ensureTradePairExclusive();
    syncTradeOfferToCargo();
    calculateTransportCapacity();
  };

  /** Hooks the trade fields (market type, offered and requested resource, amounts) to their update handlers and applies the current state. */
  const initTradeMarket = () => {
    if (!getTradeMarket()) {
      return;
    }
    const handler = (event) => {
      const control = event.currentTarget;
      if (control.name === 'markettype') {
        applyTradeMarketType();
      } else if (control.name === 'resOffer' || control.id === 'tradeOfferAmount') {
        onTradeOfferChanged();
      } else if (control.name === 'resEx') {
        onTradeAskChanged();
      } else {
        updateTradeRatio();
      }
    };
    for (const control of qsa('#tradeOfferAmount, input[name=exchange], select[name=resOffer], select[name=resEx], select[name=markettype]')) {
      control.addEventListener('input', handler);
      control.addEventListener('change', handler);
    }
    applyTradeMarketType();
  };

  return {
    initTradeMarket,
    updateTradeRatio,
    applySelectedResourcesToTrade,
    maxTradeOffer,
  };
};
