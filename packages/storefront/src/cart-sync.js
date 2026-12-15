/**
 * Copyright 2026 Google LLC
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * @fileoverview Cart session binding, Store API cart refresh, and WooCommerce
 *     classic + Blocks + Interactivity API cart surface synchronization.
 */

import {
  getAuthContextRestUrl,
  getCartRefreshConfig,
  getCartSessionRestUrl,
  getUncachedCartRestUrl,
  isCart,
  isCartOrCheckout,
  isCheckout,
} from './config.js';
import {
  getCartTokenSession,
  getLatestCartToken,
  getResumedAgentCartToken,
  isValidCartTokenFormat,
  onCartTokenObserved,
  setLatestCartToken,
} from './cart-token.js';
import { dispatchBodyEvent, isChatOpen, reportError } from './dom.js';

/**
 * Active /cart-session answers keyed by cart session: in flight, or settled
 * with 'agent', 'merged', or 'existing'. Failures and other answers are dropped
 * so the next chat open or agent change asks again.
 */
const cartSessionBindings = new Map();

/** Active or queued /cart-session chains keyed by cart session. */
const cartSessionInFlight = new Map();

/** Cart sessions bound directly to the browser ('agent'). */
const boundAgentSessions = new Set();

/** Events already handled across window and document listeners. */
const handledCartEvents = new WeakSet();

let cartSessionBindingUnsupported = false;
let cartSessionBindPending = false;
let chatWasOpen = false;
/** @type {Promise<string> | null} */
let restNoncePromise = null;
/** @type {number | null} */
let lastItemsCount = null;

/**
 * Resolves a REST nonce valid for this shopper.
 *
 * Fetched rather than read from cached storefront HTML, where baked-in nonces
 * go stale. Caches the in-flight Promise and clears it on failure so later
 * cart updates can retry.
 *
 * @return {Promise<string>}
 */
function resolveRestNonce() {
  if (restNoncePromise !== null) {
    return restNoncePromise;
  }

  const url = getAuthContextRestUrl();
  if (!url) {
    restNoncePromise = Promise.resolve('');
    return restNoncePromise;
  }

  restNoncePromise = fetch(url, {
    method: 'POST',
    credentials: 'include',
    referrerPolicy: 'same-origin',
    headers: { 'Content-Type': 'application/json' },
  })
    .then((res) => {
      if (!res.ok) {
        throw new Error(`auth-context responded ${res.status}`);
      }
      return res.json();
    })
    .then((data) => data?.nonce || '')
    .catch((err) => {
      reportError('nonce lookup', err);
      restNoncePromise = null;
      return '';
    });

  return restNoncePromise;
}

/**
 * Asks `/gecx/v1/cart-session` to bind or merge the agent's cart into the
 * browser's session, and announces each answer via `gecx:cart-session-bound`.
 *
 * @param {string} agentToken Cart-Token of the agent's cart.
 * @return {Promise<string>} Binding answer: 'agent', 'merged', 'existing',
 *     'deferred', or 'unsupported'.
 */
function requestCartSessionBinding(agentToken) {
  const session = getCartTokenSession(agentToken);
  if (cartSessionBindings.has(session)) {
    return cartSessionBindings.get(session);
  }

  const request = resolveRestNonce()
    .then((nonce) => {
      if (!nonce) {
        throw new Error('no REST nonce');
      }
      return fetch(getCartSessionRestUrl(), {
        method: 'POST',
        credentials: 'include',
        referrerPolicy: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-WP-Nonce': nonce,
        },
        body: JSON.stringify({ cart_token: agentToken }),
      });
    })
    .then((res) => {
      if (res.status === 401 || res.status === 403) {
        restNoncePromise = null;
      }
      if (!res.ok) {
        throw new Error(`cart-session responded ${res.status}`);
      }
      const cartToken =
        typeof res.headers?.get === 'function' ? res.headers.get('Cart-Token') || '' : '';
      return res.json().then((data) => {
        const binding = typeof data?.binding === 'string' ? data.binding : '';
        if (binding === 'agent') {
          boundAgentSessions.add(session);
          if (isValidCartTokenFormat(cartToken)) {
            setLatestCartToken(cartToken);
          }
        }
        if (binding === 'unsupported') {
          cartSessionBindingUnsupported = true;
        }
        dispatchBodyEvent('gecx:cart-session-bound', { binding });
        return binding;
      });
    });

  const forget = () => {
    if (cartSessionBindings.get(session) === request) {
      cartSessionBindings.delete(session);
    }
  };
  cartSessionBindings.set(session, request);

  if (!cartSessionInFlight.has(session)) {
    const clearInFlight = () => {
      if (cartSessionInFlight.get(session) === request) {
        cartSessionInFlight.delete(session);
      }
    };
    cartSessionInFlight.set(session, request);
    request.then(clearInFlight, clearInFlight);
  }

  request.then((binding) => {
    if (binding !== 'agent' && binding !== 'merged' && binding !== 'existing') {
      forget();
    }
  }, forget);

  return request;
}

/**
 * Binds the browser to the agent's cart when the chat opens.
 */
function bindCartSession() {
  if (cartSessionBindingUnsupported) {
    return;
  }
  const agentToken = getResumedAgentCartToken() || getLatestCartToken();
  if (!agentToken) {
    cartSessionBindPending = true;
    return;
  }
  cartSessionBindPending = false;
  const openSession = getCartTokenSession(agentToken);
  if (cartSessionBindings.has(openSession) || cartSessionInFlight.has(openSession)) {
    return;
  }

  requestCartSessionBinding(agentToken).then(
    (binding) => {
      if (binding === 'agent') {
        // The shopper only opened the chat, so nothing may open a drawer over it.
        refreshCartSurfaces(agentToken, null, null, Promise.resolve('agent'), false);
      } else if (binding === 'merged') {
        refreshCartSurfaces('', null, null, Promise.resolve('merged'), false);
      }
    },
    (err) => {
      reportError('cart session binding', err);
    }
  );
}

/**
 * Serializes binding/merging the agent's cart into the browser's cart after an
 * agent cart mutation. Never rejects so cart refresh always continues.
 *
 * @param {string} agentToken Cart-Token of the cart the agent changed, or ''.
 * @return {Promise<string>}
 */
function bindCartSessionAfterAgentChange(agentToken) {
  if (!agentToken || cartSessionBindingUnsupported) {
    return Promise.resolve('');
  }
  cartSessionBindPending = false;
  const session = getCartTokenSession(agentToken);

  const runNext = () => {
    if (cartSessionBindingUnsupported) {
      return Promise.resolve('');
    }
    if (!boundAgentSessions.has(session)) {
      cartSessionBindings.delete(session);
    }
    return requestCartSessionBinding(agentToken).catch((err) => {
      reportError('cart session binding', err);
      return '';
    });
  };

  const pending = cartSessionInFlight.get(session);
  if (pending) {
    const queued = pending.then(runNext, runNext);
    const clearQueued = () => {
      if (cartSessionInFlight.get(session) === queued) {
        cartSessionInFlight.delete(session);
      }
    };
    cartSessionInFlight.set(session, queued);
    queued.then(clearQueued, clearQueued);
    return queued;
  }

  return runNext();
}

onCartTokenObserved(() => {
  if (cartSessionBindPending && chatWasOpen) {
    bindCartSession();
  }
});

/**
 * Binds the cart when the chat transitions from closed to open.
 *
 * @param {?Event} [e] `chat-messenger-visibility-changed` event, or omitted on
 *     body class mutations.
 */
export function handleChatVisibilityForCart(e) {
  const detail = /** @type {?CustomEvent<{hidden?: boolean}>} */ (e)?.detail;
  const isOpen = typeof detail?.hidden === 'boolean' ? !detail.hidden : isChatOpen();
  const opened = isOpen && !chatWasOpen;
  chatWasOpen = isOpen;
  if (opened) {
    bindCartSession();
  } else if (!isOpen) {
    cartSessionBindPending = false;
  }
}

/**
 * Returns the `wc/store/cart` data store when WooCommerce Blocks registered it.
 *
 * @return {?{select: GecxCartStoreSelect, dispatch: GecxCartStoreDispatch}}
 */
function getCartDataStore() {
  const data = window.wp?.data;
  if (typeof data?.select !== 'function' || typeof data?.dispatch !== 'function') {
    return null;
  }
  try {
    const select = data.select('wc/store/cart');
    const dispatch = data.dispatch('wc/store/cart');
    if (!select || !dispatch || typeof dispatch.receiveCart !== 'function') {
      return null;
    }
    return { select, dispatch };
  } catch {
    return null;
  }
}

/**
 * Number of items in a Store API cart response or data store cart.
 *
 * @param {unknown} cart Cart payload.
 * @return {?number}
 */
function getCartItemsCount(cart) {
  if (!cart || typeof cart !== 'object') {
    return null;
  }
  const cartObj = /** @type {Record<string, unknown>} */ (cart);
  const raw = cartObj.items_count !== undefined ? cartObj.items_count : cartObj.itemsCount;
  if (raw === undefined || raw === null || raw === '') {
    return null;
  }
  const count = Number(raw);
  return Number.isNaN(count) ? null : count;
}

/**
 * Items count before the update being handled, or null when unknown.
 *
 * @param {?{select: GecxCartStoreSelect, dispatch: GecxCartStoreDispatch}} store WooCommerce Blocks cart store.
 * @return {?number}
 */
function getPreviousItemsCount(store) {
  if (typeof store?.select?.getCartData === 'function') {
    try {
      const count = getCartItemsCount(store.select.getCartData());
      if (count !== null) {
        return count;
      }
    } catch {
      // Fall through to the count this page last saw.
    }
  }
  return lastItemsCount;
}

/**
 * Whether a cart update added items, removed them, or left the count unchanged.
 *
 * @param {?number} previous Previous item count.
 * @param {?number} current New item count.
 * @return {string} 'added', 'removed', or 'updated'.
 */
function classifyCartChange(previous, current) {
  if (current === null) {
    return 'updated';
  }
  if (previous === null) {
    return current > 0 ? 'added' : 'removed';
  }
  if (current > previous) {
    return 'added';
  }
  if (current < previous) {
    return 'removed';
  }
  return 'updated';
}

/**
 * Fetches the shopper's cart from the Store API, retrying once with a fresh
 * nonce on 401/403.
 *
 * @param {string} cartToken Cart-Token supplied by the widget, or ''.
 * @return {Promise<Record<string, unknown>>}
 */
function fetchCart(cartToken) {
  /**
   * @param {boolean} isRetry
   * @return {Promise<Record<string, unknown>>}
   */
  const attempt = (isRetry) =>
    resolveRestNonce()
      .then((nonce) => {
        if (nonce && window.wp?.apiFetch?.nonceMiddleware) {
          window.wp.apiFetch.nonceMiddleware.nonce = nonce;
        }
        /** @type {Record<string, string>} */
        const headers = { Accept: 'application/json' };
        if (cartToken) {
          headers['Cart-Token'] = cartToken;
        }
        if (nonce) {
          headers['X-WP-Nonce'] = nonce;
        }
        return fetch(getUncachedCartRestUrl(), {
          method: 'GET',
          headers,
          credentials: 'include',
          referrerPolicy: 'same-origin',
        });
      })
      .then((res) => {
        if (!isRetry && (res.status === 401 || res.status === 403)) {
          restNoncePromise = null;
          return attempt(true);
        }
        if (!res.ok) {
          throw new Error(`cart responded ${res.status}`);
        }
        return res.json();
      });

  return attempt(false);
}

/**
 * Whether a badge element is owned by the WordPress Interactivity API
 * (WooCommerce 10.4+ Mini-Cart).
 *
 * @param {?Element} el Candidate badge element.
 * @return {boolean}
 */
function isInteractivityManagedBadge(el) {
  if (!el || typeof el.hasAttribute !== 'function') {
    return false;
  }
  if (el.hasAttribute('data-wp-text') || el.hasAttribute('data-wp-bind--hidden')) {
    return true;
  }
  return typeof el.closest === 'function' && Boolean(el.closest('[data-wp-interactive]'));
}

/**
 * Writes the items count into non-Interactivity-API cart badges when the
 * `wc/store/cart` data store is not active on the page.
 *
 * @param {?number} count New cart item count.
 */
function updateCartBadges(count) {
  if (count === null) {
    return;
  }
  /** @type {Element[]} */
  const badges = [];
  let sawInteractivityBadge = false;

  for (const selector of getCartRefreshConfig().badgeSelectors) {
    let matches;
    try {
      matches = document.querySelectorAll(selector);
    } catch {
      continue;
    }
    for (const match of matches) {
      if (isInteractivityManagedBadge(match)) {
        sawInteractivityBadge = true;
        continue;
      }
      if (!badges.includes(match)) {
        badges.push(match);
      }
    }
  }

  if (!badges.length && !sawInteractivityBadge && count > 0) {
    // The pre-Interactivity-API block mini-cart omits its badge while empty.
    const wrapper = document.querySelector(
      '.wc-block-mini-cart__quantity-badge, .wc-block-mini-cart__button, .wc-block-components-mini-cart__button, .wc-block-mini-cart button'
    );
    if (wrapper && !wrapper.closest?.('[data-wp-interactive]')) {
      const badge = document.createElement('span');
      badge.className = 'wc-block-mini-cart__badge';
      wrapper.appendChild(badge);
      badges.push(badge);
    }
  }

  for (const badge of badges) {
    const badgeEl = /** @type {HTMLElement} */ (badge);
    badgeEl.textContent = String(count);
    if (count > 0) {
      badgeEl.removeAttribute('hidden');
      badgeEl.style.display = '';
    } else {
      badgeEl.setAttribute('hidden', '');
      badgeEl.style.display = 'none';
    }
  }
}

/**
 * Notifies WooCommerce 10.4+'s Interactivity API cart store
 * (`@woocommerce/stores/woocommerce/cart`) to re-fetch `/wc/store/v1/cart`.
 */
function dispatchBlocksStoreSync() {
  if (typeof window?.dispatchEvent !== 'function' || typeof CustomEvent !== 'function') {
    return;
  }
  window.dispatchEvent(
    new CustomEvent('wc-blocks_store_sync_required', {
      detail: { type: 'from_@wordpress/data' },
    })
  );
}

/**
 * Refreshes classic server-rendered cart and checkout forms.
 *
 * WooCommerce's classic `checkout.js` and `cart.js` only listen to jQuery
 * custom events (`update_checkout`, `wc_update_cart`), which native
 * `CustomEvent` does not reach. Checkout is never reloaded so typed form
 * fields are preserved.
 *
 * @param {boolean} hasBlockStore Whether the `wc/store/cart` store received the cart.
 */
function refreshCartOrCheckoutSurface(hasBlockStore) {
  if (!isCartOrCheckout()) {
    return;
  }
  const body = window.jQuery?.(document.body);
  if (typeof body?.trigger === 'function') {
    if (isCheckout() && document.querySelector('form.checkout')) {
      body.trigger('update_checkout');
    }
    if (isCart() && document.querySelector('.woocommerce-cart-form')) {
      body.trigger('wc_update_cart');
    }
    return;
  }
  if (!hasBlockStore && isCart() && !isCheckout() && typeof window.location?.reload === 'function') {
    window.location.reload();
  }
}

/**
 * Announces a cart update via native WooCommerce Blocks events (or opt-in
 * legacy jQuery events) and `gecx:cart-updated`.
 *
 * @param {string} change 'added', 'removed', or 'updated'.
 * @param {boolean} preserveCartData Whether the data store already holds the new cart.
 * @param {?Object} cart Cart payload.
 * @param {?number} itemsCount New items count.
 * @param {?number} previousItemsCount Previous items count.
 * @param {boolean} allowOpen Whether added items may open a drawer or side cart.
 */
function announceCartChange(
  change,
  preserveCartData,
  cart,
  itemsCount,
  previousItemsCount,
  allowOpen
) {
  const settings = getCartRefreshConfig();
  const body = window.jQuery?.(document.body);
  const sendLegacy = Boolean(settings.legacyEvents && typeof body?.trigger === 'function');
  const announceAdded = allowOpen && change === 'added';

  if (sendLegacy && body?.trigger) {
    // Opt-in bridge for classic themes/side-carts bound to jQuery's event bus.
    body.trigger(announceAdded ? 'added_to_cart' : 'removed_from_cart');
  } else if (settings.nativeEvents) {
    dispatchBodyEvent(
      announceAdded ? 'wc-blocks_added_to_cart' : 'wc-blocks_removed_from_cart',
      { preserveCartData }
    );
  }

  dispatchBodyEvent('gecx:cart-updated', {
    change,
    itemsCount,
    previousItemsCount,
    cart,
  });
}

/**
 * Reads the cart once `ready` settles, updates all cart surfaces on the page,
 * and dispatches update events.
 *
 * @param {string} cartToken Cart-Token to read with, or ''.
 * @param {?Record<string, unknown>} directCart Cart payload from the widget, or null.
 * @param {?number} eventCount Item count from the widget, or null.
 * @param {Promise<string|undefined>} ready Settles with binding result.
 * @param {boolean} allowOpen Whether added items may open a drawer or side cart.
 */
function refreshCartSurfaces(cartToken, directCart, eventCount, ready, allowOpen) {
  const store = getCartDataStore();
  const previousCount = getPreviousItemsCount(store);

  if (store) {
    try {
      store.dispatch.setIsCartDataStale?.(true);
      if (directCart) {
        store.dispatch.receiveCart(directCart);
      }
    } catch (err) {
      reportError('cart store update', err);
    }
  }

  /** @param {Record<string, unknown> | null} cart */
  const finish = (cart) => {
    let storeUpdated = false;
    let blocksSynced = false;
    /** @param {Event} ev */
    const onBlocksSync = (ev) => {
      if (
        /** @type {CustomEvent<{type?: string}>} */ (ev)?.detail?.type === 'from_@wordpress/data'
      ) {
        blocksSynced = true;
      }
    };
    window?.addEventListener?.('wc-blocks_store_sync_required', onBlocksSync);

    if (store && cart) {
      try {
        window.wp?.data
          ?.dispatch?.('core/data')
          ?.invalidateResolution?.('wc/store/cart', 'getCartData', []);
        store.dispatch.receiveCart(cart);
        storeUpdated = true;
      } catch (err) {
        reportError('cart store update', err);
      }
    }
    window?.removeEventListener?.('wc-blocks_store_sync_required', onBlocksSync);

    const count = getCartItemsCount(cart) ?? getCartItemsCount(directCart) ?? eventCount;
    if (count !== null) {
      lastItemsCount = count;
    }

    if (!storeUpdated) {
      updateCartBadges(count);
    }
    if (!blocksSynced) {
      dispatchBlocksStoreSync();
    }
    // Classic headers and mini-carts render from wc-cart-fragments, which only
    // listens via jQuery's event bus.
    const body = window.jQuery?.(document.body);
    if (typeof body?.trigger === 'function') {
      body.trigger('wc_fragment_refresh');
    }
    refreshCartOrCheckoutSurface(storeUpdated);
    announceCartChange(
      classifyCartChange(previousCount, count),
      storeUpdated,
      cart || directCart,
      count,
      previousCount,
      allowOpen
    );
  };

  ready
    .then((binding) => {
      const sessionKey = cartToken ? getCartTokenSession(cartToken) : '';
      const sendToken =
        binding === 'agent' || (sessionKey !== '' && boundAgentSessions.has(sessionKey));
      return fetchCart(sendToken ? cartToken : '');
    })
    .then(finish, (err) => {
      reportError('cart refresh', err);
      finish(null);
    });
}

/**
 * Handles `chat-messenger-update-cart` events from the chat widget.
 *
 * @param {Event} e Cart update event.
 */
export function handleCartUpdate(e) {
  if (handledCartEvents.has(e)) {
    return;
  }
  handledCartEvents.add(e);

  const detail =
    /** @type {CustomEvent<Record<string, unknown>>} */ (e).detail || {};
  const rawCartId = detail.cartId || detail.cart_id || '';
  const cartId = isValidCartTokenFormat(rawCartId) ? rawCartId : '';
  if (cartId) {
    setLatestCartToken(cartId);
  }
  const directCart =
    detail.cart && typeof detail.cart === 'object'
      ? /** @type {Record<string, unknown>} */ (detail.cart)
      : null;
  const parsedCount =
    detail.totalQuantity !== undefined && detail.totalQuantity !== null
      ? Number(detail.totalQuantity)
      : NaN;
  const eventCount = Number.isNaN(parsedCount) ? null : parsedCount;

  const bound = bindCartSessionAfterAgentChange(cartId);
  refreshCartSurfaces(cartId, directCart, eventCount, bound, true);
}
