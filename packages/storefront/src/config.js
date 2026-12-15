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
 * @fileoverview Frozen storefront configuration snapshot and URL/page helpers.
 */

const DEFAULT_BADGE_SELECTORS = [
  '.wc-block-mini-cart__badge',
  '.wc-block-components-mini-cart__badge',
];

/**
 * Frozen snapshot of window.gecxStorefrontConfig captured at script evaluation
 * time so post-load mutations to the global object cannot alter REST URLs or
 * widget markup injected on DOMContentLoaded / resize.
 */
const initialStorefrontConfig = (() => {
  const raw =
    typeof window !== 'undefined' && window.gecxStorefrontConfig
      ? window.gecxStorefrontConfig
      : typeof gecxStorefrontConfig !== 'undefined'
        ? gecxStorefrontConfig
        : null;
  if (!raw || typeof raw !== 'object') {
    return null;
  }
  // Copy nested markup too so post-load mutations cannot alter it.
  const copy = {
    ...raw,
    markup: raw.markup && typeof raw.markup === 'object' ? { ...raw.markup } : {},
  };
  try {
    if (raw.markup && typeof raw.markup === 'object') {
      Object.freeze(raw.markup);
    }
    Object.freeze(copy.markup);
    Object.freeze(raw);
    Object.freeze(copy);
  } catch {
    // Ignore freeze failure on non-extensible host objects.
  }
  return copy;
})();

/**
 * The URL, without its fragment, that the server rendered this page and its
 * config for.
 */
const renderedUrl =
  typeof window !== 'undefined' && window.location
    ? String(window.location.href).split('#')[0]
    : '';

const parsedTargetCache = new Map();

/**
 * Returns the frozen storefront configuration object.
 *
 * @return {?GecxStorefrontConfig}
 */
export function getStorefrontConfig() {
  if (initialStorefrontConfig) {
    return initialStorefrontConfig;
  }
  if (typeof window !== 'undefined' && window.gecxStorefrontConfig) {
    return window.gecxStorefrontConfig;
  }
  if (typeof gecxStorefrontConfig !== 'undefined') {
    return gecxStorefrontConfig;
  }
  return null;
}

/**
 * Returns a piece of widget markup from the config: 'button', 'prompts' or
 * 'productPrompts'.
 *
 * @param {?GecxStorefrontConfig} cfg Storefront config.
 * @param {string} key Markup key.
 * @return {string}
 */
export function getConfigMarkup(cfg, key) {
  const markup = cfg?.markup;
  return markup && typeof markup[key] === 'string' ? markup[key] : '';
}

/**
 * The Store API cart endpoint for this store.
 *
 * @return {string}
 */
export function getCartRestUrl() {
  return getStorefrontConfig()?.cartRestUrl || '/wp-json/wc/store/v1/cart';
}

/**
 * The Store API cart endpoint under a URL no other request uses.
 *
 * A page cache such as Batcache can answer a GET that carries no cookies from
 * a copy it cached by URL, whatever Cart-Token the request sends.
 *
 * @return {string}
 */
export function getUncachedCartRestUrl() {
  const url = getCartRestUrl();
  // Plain permalinks put the route in the query: ?rest_route=/wc/store/...
  const separator = url.includes('?') ? '&' : '?';
  const cacheBuster = Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
  return `${url}${separator}_nocache=${cacheBuster}`;
}

/**
 * The GECX session REST endpoint for this store.
 *
 * @return {string}
 */
export function getSessionRestUrl() {
  const config = getStorefrontConfig();
  if (config?.sessionUrl) {
    return config.sessionUrl;
  }
  if (config?.authContextUrl) {
    return config.authContextUrl.replace(/\/auth-context(\b|\/|$)/, '/session$1');
  }
  return '/wp-json/gecx/v1/session';
}

/**
 * The GECX cart session REST endpoint for this store.
 *
 * @return {string}
 */
export function getCartSessionRestUrl() {
  const config = getStorefrontConfig();
  if (config?.cartSessionUrl) {
    return config.cartSessionUrl;
  }
  return getSessionRestUrl().replace(/\/session(\b|\/|$)/, '/cart-session$1');
}

/**
 * The GECX auth-context REST endpoint for this store, or '' when none is set.
 *
 * @return {string}
 */
export function getAuthContextRestUrl() {
  return getStorefrontConfig()?.authContextUrl || '';
}

/**
 * The GECX refresh-token REST endpoint derived from auth-context, or ''.
 *
 * @return {string}
 */
export function getRefreshTokenRestUrl() {
  const authContextUrl = getAuthContextRestUrl();
  return authContextUrl
    ? authContextUrl.replace(/\/auth-context(\b|\/|$)/, '/refresh-token$1')
    : '';
}

/**
 * Checks whether a URL resolves to the current window's origin.
 *
 * @param {string} candidateUrl URL string to check.
 * @return {boolean}
 */
export function isSameOriginUrl(candidateUrl) {
  if (!candidateUrl || typeof candidateUrl !== 'string') {
    return false;
  }
  if (!window.location?.origin) {
    return candidateUrl.startsWith('/') && !candidateUrl.startsWith('//');
  }
  try {
    return new URL(candidateUrl, window.location.origin).origin === window.location.origin;
  } catch {
    return false;
  }
}

/**
 * Returns the lazily-parsed REST endpoint target for a configured URL string.
 *
 * @param {string} configuredUrl Configured REST URL.
 * @return {?{origin: string, route: ?string, normPath: string}}
 */
function getParsedTarget(configuredUrl) {
  if (!configuredUrl || typeof configuredUrl !== 'string') {
    return null;
  }
  if (parsedTargetCache.has(configuredUrl)) {
    return parsedTargetCache.get(configuredUrl);
  }
  try {
    const baseOrigin = window.location?.origin || 'https://localhost';
    const target = new URL(configuredUrl, baseOrigin);
    const targetRoute = target.searchParams.get('rest_route');
    const parsed = {
      origin: target.origin,
      route: targetRoute ? targetRoute.replace(/\/+$/, '') : null,
      normPath: target.pathname.replace(/\/+$/, ''),
    };
    parsedTargetCache.set(configuredUrl, parsed);
    return parsed;
  } catch {
    parsedTargetCache.set(configuredUrl, null);
    return null;
  }
}

/**
 * Checks whether a same-origin request URL targets a specific REST endpoint.
 *
 * @param {string} candidateUrl Request URL.
 * @param {string} configuredUrl Configured endpoint URL.
 * @param {RegExp} fallbackPathRegex Fallback path pattern.
 * @return {boolean}
 */
export function isTargetEndpoint(candidateUrl, configuredUrl, fallbackPathRegex) {
  if (!isSameOriginUrl(candidateUrl)) {
    return false;
  }
  try {
    const baseOrigin = window.location?.origin || 'https://localhost';
    const candidate = new URL(candidateUrl, baseOrigin);
    if (configuredUrl) {
      const target = getParsedTarget(configuredUrl);
      if (target) {
        if (candidate.origin !== target.origin) {
          return false;
        }
        if (target.route !== null) {
          const candidateRoute = candidate.searchParams.get('rest_route') || '';
          return candidateRoute.replace(/\/+$/, '') === target.route;
        }
        const normCandidate = candidate.pathname.replace(/\/+$/, '');
        if (normCandidate === target.normPath || normCandidate.startsWith(`${target.normPath}/`)) {
          return true;
        }
      }
    }
    return fallbackPathRegex.test(candidate.pathname);
  } catch {
    return false;
  }
}

/**
 * Whether the shopper is on the cart or checkout page.
 *
 * @return {boolean}
 */
export function isCartOrCheckout() {
  const config = getStorefrontConfig();
  if (config && typeof config.isCartOrCheckout !== 'undefined') {
    return Boolean(config.isCartOrCheckout);
  }
  return Boolean(
    window.location?.pathname && /(^|\/)(cart|checkout)(\/|$)/.test(window.location.pathname)
  );
}

/**
 * Whether the shopper is on the checkout page.
 *
 * @return {boolean}
 */
export function isCheckout() {
  const config = getStorefrontConfig();
  if (config && typeof config.isCheckout !== 'undefined') {
    return Boolean(config.isCheckout);
  }
  return Boolean(
    window.location?.pathname && /(^|\/)checkout(\/|$)/.test(window.location.pathname)
  );
}

/**
 * Whether the shopper is on the cart page.
 *
 * @return {boolean}
 */
export function isCart() {
  const config = getStorefrontConfig();
  if (config && typeof config.isCart !== 'undefined') {
    return Boolean(config.isCart);
  }
  return Boolean(window.location?.pathname && /(^|\/)cart(\/|$)/.test(window.location.pathname));
}

/**
 * Cart refresh settings from the localized config.
 *
 * Nested under `cartRefresh` because wp_localize_script() casts top-level
 * scalars to strings, turning `false` into `""`.
 *
 * @return {{nativeEvents: boolean, legacyEvents: boolean, badgeSelectors: string[]}}
 */
export function getCartRefreshConfig() {
  const config = getStorefrontConfig();
  const raw =
    config?.cartRefresh && typeof config.cartRefresh === 'object' ? config.cartRefresh : {};
  const badgeSelectors = Array.isArray(raw.badgeSelectors)
    ? raw.badgeSelectors.filter(
        (/** @type {unknown} */ selector) => typeof selector === 'string' && selector !== ''
      )
    : DEFAULT_BADGE_SELECTORS;
  return {
    nativeEvents: raw.nativeEvents !== false,
    legacyEvents: raw.legacyEvents === true,
    badgeSelectors,
  };
}

/**
 * Whether the page is still the one the config was rendered for.
 *
 * Themes using swup, barba, PJAX, or Turbo change the URL without a full reload,
 * making product-specific config stale once this is false.
 *
 * @return {boolean}
 */
export function isOnRenderedPage() {
  return String(window.location.href).split('#')[0] === renderedUrl;
}

/**
 * Whether the page shows a single product, including SPA transitions and
 * products embedded with [product_page].
 *
 * @param {GecxStorefrontConfig} cfg Storefront config.
 * @return {boolean}
 */
export function pageShowsProduct(cfg) {
  if (cfg.isPdp && isOnRenderedPage()) {
    return true;
  }
  return Boolean(
    document.body?.classList?.contains('single-product') ||
      document.querySelector('.wp-block-woocommerce-single-product')
  );
}
