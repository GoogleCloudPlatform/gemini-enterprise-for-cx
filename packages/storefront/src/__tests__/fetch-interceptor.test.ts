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

import { afterEach, beforeEach, describe, expect, it, vi, type Mock } from 'vitest';

function makeJwt(payload: Record<string, unknown>): string {
  const encode = (obj: Record<string, unknown>): string =>
    btoa(JSON.stringify(obj)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return `${encode({ alg: 'HS256' })}.${encode(payload)}.sig`;
}

describe('fetch-interceptor', () => {
  const originalWindowFetch = window.fetch;
  let mockBaseFetch: Mock<typeof window.fetch>;
  let cartTokenMod: typeof import('../cart-token.js');

  beforeEach(async () => {
    vi.resetModules();
    window.gecxStorefrontConfig = {
      cartRestUrl: '/wp-json/wc/store/v1/cart',
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      sessionUrl: '/wp-json/gecx/v1/session',
    };
    mockBaseFetch = vi.fn<typeof window.fetch>().mockResolvedValue(new Response(null));
    window.fetch = mockBaseFetch;

    cartTokenMod = await import('../cart-token.js');
    const interceptorMod = await import('../fetch-interceptor.js');
    interceptorMod.installFetchInterceptor();
  });

  afterEach(() => {
    window.fetch = originalWindowFetch;
    delete window.gecxStorefrontConfig;
  });

  it('sets referrerPolicy same-origin on GECX REST endpoints without overriding caller policy', async () => {
    await window.fetch('/wp-json/gecx/v1/session', { method: 'POST' });
    await window.fetch(new URL('/wp-json/gecx/v1/auth-context', window.location.origin), {
      method: 'POST',
    });
    await window.fetch('/wp-json/gecx/v1/refresh-token', { method: 'POST' });
    await window.fetch('/wp-json/gecx/v1/session', {
      method: 'POST',
      referrerPolicy: 'strict-origin',
    });
    await window.fetch('/wp-json/wp/v2/posts', { method: 'GET' });
    await window.fetch('https://other.example/wp-json/gecx/v1/session', { method: 'POST' });

    expect(mockBaseFetch.mock.calls[0]?.[1]?.referrerPolicy).toBe('same-origin');
    expect(mockBaseFetch.mock.calls[1]?.[1]?.referrerPolicy).toBe('same-origin');
    expect(mockBaseFetch.mock.calls[2]?.[1]?.referrerPolicy).toBe('same-origin');
    expect(mockBaseFetch.mock.calls[3]?.[1]?.referrerPolicy).toBe('strict-origin');
    expect(mockBaseFetch.mock.calls[4]?.[1]).toEqual({ method: 'GET' });
    expect(mockBaseFetch.mock.calls[5]?.[1]).toEqual({ method: 'POST' });
  });

  it('forwards latest Cart-Token on session requests without overwriting an explicit header', async () => {
    const latest = makeJwt({ user_id: 'u1' });
    const explicit = makeJwt({ user_id: 'u2' });
    cartTokenMod.setLatestCartToken(latest);

    await window.fetch('/wp-json/gecx/v1/session', { method: 'POST' });
    await window.fetch('/wp-json/gecx/v1/session', {
      method: 'POST',
      headers: { 'cart-token': explicit },
    });
    await window.fetch('/wp-json/gecx/v1/auth-context', { method: 'POST' });

    expect(new Headers(mockBaseFetch.mock.calls[0]?.[1]?.headers).get('Cart-Token')).toBe(latest);
    expect(new Headers(mockBaseFetch.mock.calls[1]?.[1]?.headers).get('Cart-Token')).toBe(explicit);
    expect(mockBaseFetch.mock.calls[2]?.[1]?.headers).toBeUndefined();
  });

  it('captures valid Cart-Token from same-origin Store API cart responses and notifies observers', async () => {
    const observed = vi.fn();
    cartTokenMod.onCartTokenObserved(observed);
    const token = makeJwt({ user_id: 'guest_99' });

    mockBaseFetch.mockResolvedValueOnce(
      new Response(null, { headers: { 'Cart-Token': token } })
    );

    await window.fetch('/wp-json/wc/store/v1/cart/add-item', {
      method: 'POST',
      credentials: 'include',
    });

    expect(cartTokenMod.getLatestCartToken()).toBe(token);
    expect(observed).toHaveBeenCalledTimes(1);
  });

  it('ignores Cart-Token on credentials omit, invalid tokens, cross-origin URLs, and header errors', async () => {
    const token = makeJwt({ user_id: 'guest_omit' });

    mockBaseFetch
      .mockResolvedValueOnce(new Response(null, { headers: { 'Cart-Token': token } }))
      .mockResolvedValueOnce(new Response(null, { headers: { 'Cart-Token': 'not-a-jwt' } }))
      .mockResolvedValueOnce(new Response(null, { headers: { 'Cart-Token': token } }))
      .mockResolvedValueOnce({
        ok: true,
        headers: {
          get() {
            throw new Error('opaque header error');
          },
        },
      } as unknown as Response);

    await window.fetch('/wp-json/wc/store/v1/cart', { credentials: 'omit' });
    await window.fetch('/wp-json/wc/store/v1/cart');
    await window.fetch('https://other.example/wp-json/wc/store/v1/cart');
    await expect(window.fetch('/wp-json/wc/store/v1/cart')).resolves.toBeDefined();

    expect(cartTokenMod.getLatestCartToken()).toBe('');
  });
});
