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
 * @fileoverview Store API Cart-Token validation, JWT payload parsing, and state.
 */

let latestCartToken = '';
/** @type {(() => void) | null} */
let cartTokenObservedCallback = null;

/**
 * Registers a callback invoked when a Cart-Token is observed from a response.
 *
 * @param {function(): void} callback Listener invoked on token observation.
 */
export function onCartTokenObserved(callback) {
  cartTokenObservedCallback = callback;
}

/**
 * Returns the latest observed Store API Cart-Token.
 *
 * @return {string}
 */
export function getLatestCartToken() {
  return latestCartToken;
}

/**
 * Updates the latest observed Store API Cart-Token.
 *
 * @param {string} token Validated Cart-Token string.
 * @param {Object} [options] Options.
 * @param {boolean} [options.notify=false] Whether to notify token observers.
 */
export function setLatestCartToken(token, { notify = false } = {}) {
  latestCartToken = token;
  if (notify && cartTokenObservedCallback) {
    cartTokenObservedCallback();
  }
}

/**
 * Checks whether a candidate Cart-Token is a syntactically valid 3-part JWT.
 *
 * @param {unknown} token Candidate token.
 * @return {token is string}
 */
export function isValidCartTokenFormat(token) {
  return (
    typeof token === 'string' &&
    token.length <= 4096 &&
    /^[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+$/.test(token)
  );
}

/**
 * Decodes the unverified claims in a Cart-Token payload, or null when unreadable.
 *
 * Used only to skip an expired remembered token and to identify which cart
 * session a token belongs to.
 *
 * @param {string} token Cart-Token JWT.
 * @return {?{user_id?: string | number, exp?: number}}
 */
export function getCartTokenClaims(token) {
  if (!isValidCartTokenFormat(token) || typeof atob !== 'function') {
    return null;
  }
  try {
    const payload = token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
    const claims = JSON.parse(atob(payload + '==='.slice((payload.length + 3) % 4)));
    return claims && typeof claims === 'object' ? claims : null;
  } catch {
    return null;
  }
}

/**
 * The cart session a Cart-Token belongs to: its user_id claim, or the token
 * itself when unreadable.
 *
 * @param {string} token Cart-Token JWT.
 * @return {string}
 */
export function getCartTokenSession(token) {
  const claims = getCartTokenClaims(token);
  const session = claims?.user_id ?? null;
  if ((typeof session === 'string' || typeof session === 'number') && session !== '') {
    return `session:${session}`;
  }
  return `token:${token}`;
}

/**
 * Whether a Cart-Token's exp claim has passed.
 *
 * @param {string} token Cart-Token JWT.
 * @return {boolean}
 */
export function isExpiredCartToken(token) {
  const claims = getCartTokenClaims(token);
  return Boolean(claims && typeof claims.exp === 'number' && claims.exp * 1000 <= Date.now());
}

/**
 * The cart token the chat widget resumed for the current chat session from
 * localStorage, or ''.
 *
 * @return {string}
 */
export function getResumedAgentCartToken() {
  try {
    const sessionId = window.localStorage.getItem('gecx_session_id');
    const remembered = JSON.parse(window.localStorage.getItem('gecx_session_cart') || 'null');
    if (
      sessionId &&
      remembered?.sessionId === sessionId &&
      isValidCartTokenFormat(remembered.cartId) &&
      !isExpiredCartToken(remembered.cartId)
    ) {
      return remembered.cartId;
    }
  } catch {
    // Unavailable or malformed storage: fall back to the observed token.
  }
  return '';
}
