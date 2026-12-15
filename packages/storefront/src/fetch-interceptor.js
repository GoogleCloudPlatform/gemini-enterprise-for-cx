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
 * @fileoverview Fetch interceptor for same-origin Referer policy and Cart-Token capture.
 */

import {
  getAuthContextRestUrl,
  getCartRestUrl,
  getRefreshTokenRestUrl,
  getSessionRestUrl,
  isTargetEndpoint,
} from './config.js';
import {
  getLatestCartToken,
  isValidCartTokenFormat,
  setLatestCartToken,
} from './cart-token.js';

/**
 * Extracts a URL string from a Fetch input value.
 *
 * @param {RequestInfo | URL} input Fetch input (string, URL, or Request).
 * @return {string}
 */
function getRequestUrl(input) {
  if (typeof input === 'string') {
    return input;
  }
  if (typeof URL !== 'undefined' && input instanceof URL) {
    return input.href;
  }
  if (input && typeof input === 'object' && 'url' in input && typeof input.url === 'string') {
    return input.url;
  }
  return '';
}

/**
 * Attaches Cart-Token to fetch init headers if not already present.
 *
 * @param {RequestInit} init Cloned fetch init object.
 * @param {string} cartToken Validated Cart-Token.
 */
function attachCartTokenHeader(init, cartToken) {
  if (typeof Headers !== 'undefined') {
    const headers = new Headers(init.headers || {});
    if (!headers.has('Cart-Token')) {
      headers.set('Cart-Token', cartToken);
    }
    init.headers = headers;
    return;
  }

  /** @type {Record<string, string>} */
  const headers = {
    ...(init.headers && !Array.isArray(init.headers)
      ? /** @type {Record<string, string>} */ (init.headers)
      : {}),
  };
  const hasToken = Object.keys(headers).some((key) => key.toLowerCase() === 'cart-token');
  if (!hasToken) {
    headers['Cart-Token'] = cartToken;
  }
  init.headers = headers;
}

/**
 * Wraps window.fetch to ensure GECX REST calls send a same-origin Referer,
 * forward the latest Cart-Token on session annotations, and capture Cart-Token
 * headers from Store API cart responses.
 */
export function installFetchInterceptor() {
  if (typeof window === 'undefined' || typeof window.fetch !== 'function') {
    return;
  }

  const originalFetch = window.fetch;
  window.fetch = function (input, init) {
    const url = getRequestUrl(input);

    // Fast path: avoid URL parsing on requests that cannot be a GECX endpoint.
    const mayBeGecxRequest = url !== '' && (url.includes('session') || url.includes('gecx'));
    const isSessionRequest =
      mayBeGecxRequest && isTargetEndpoint(url, getSessionRestUrl(), /\/gecx\/v1\/session(\b|$)/);
    const isAuthContextRequest =
      mayBeGecxRequest &&
      !isSessionRequest &&
      isTargetEndpoint(url, getAuthContextRestUrl(), /\/gecx\/v1\/auth-context(\b|$)/);
    const isRefreshTokenRequest =
      mayBeGecxRequest &&
      !isSessionRequest &&
      !isAuthContextRequest &&
      isTargetEndpoint(url, getRefreshTokenRestUrl(), /\/gecx\/v1\/refresh-token(\b|$)/);

    // The server accepts session annotation, auth-context and refresh-token
    // requests only from the store's own pages, and on subdirectory multisite
    // distinguishes sites by the Referer path. Preserve same-origin Referer
    // unless the caller chose a policy itself.
    let nextInit = init;
    if (
      (isSessionRequest || isAuthContextRequest || isRefreshTokenRequest) &&
      !nextInit?.referrerPolicy &&
      !(input && typeof input === 'object' && 'referrerPolicy' in input && input.referrerPolicy)
    ) {
      nextInit = { ...nextInit, referrerPolicy: 'same-origin' };
    }

    const latestToken = getLatestCartToken();
    if (latestToken && isSessionRequest) {
      nextInit = { ...nextInit };
      attachCartTokenHeader(nextInit, latestToken);
    }

    const requestCredentials =
      nextInit?.credentials ||
      (input && typeof input === 'object' && 'credentials' in input && input.credentials) ||
      '';

    return originalFetch.call(this, input, nextInit).then((response) => {
      try {
        if (
          requestCredentials !== 'omit' &&
          response?.headers &&
          isTargetEndpoint(url, getCartRestUrl(), /\/wc\/store\/v\d+\/cart(\b|\/|$)/)
        ) {
          const token =
            typeof response.headers.get === 'function'
              ? response.headers.get('Cart-Token') || response.headers.get('cart-token')
              : '';
          if (isValidCartTokenFormat(token)) {
            setLatestCartToken(token, { notify: true });
          }
        }
      } catch {
        // Ignore header inspection errors on opaque responses.
      }
      return response;
    });
  };
}
