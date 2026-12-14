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

import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  getCartTokenClaims,
  getCartTokenSession,
  getLatestCartToken,
  getResumedAgentCartToken,
  isExpiredCartToken,
  isValidCartTokenFormat,
  onCartTokenObserved,
  setLatestCartToken,
} from '../cart-token.js';

function makeJwt(payload: Record<string, unknown>): string {
  const encode = (obj: Record<string, unknown>): string =>
    btoa(JSON.stringify(obj)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return `${encode({ alg: 'HS256', typ: 'JWT' })}.${encode(payload)}.signature_part`;
}

describe('cart-token', () => {
  beforeEach(() => {
    setLatestCartToken('');
    onCartTokenObserved(null as unknown as () => void);
    window.localStorage.clear();
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('validates 3-part base64url JWT format and enforces length cap', () => {
    const valid = makeJwt({ user_id: 'guest_123' });
    expect(isValidCartTokenFormat(valid)).toBe(true);
    expect(isValidCartTokenFormat('a.b')).toBe(false);
    expect(isValidCartTokenFormat('a.b.c.d')).toBe(false);
    expect(isValidCartTokenFormat('a.b.c+d')).toBe(false);
    expect(isValidCartTokenFormat('a.b.c=')).toBe(false);
    expect(isValidCartTokenFormat('')).toBe(false);
    expect(isValidCartTokenFormat(null as unknown as string)).toBe(false);
    expect(isValidCartTokenFormat(`a.${'x'.repeat(4096)}.c`)).toBe(false);
  });

  it('decodes base64url JWT claims and returns null for malformed payloads', () => {
    // Include characters that produce '-' and '_' in base64url.
    const token = makeJwt({ user_id: 't_abc>>>???', exp: 2000000000 });
    expect(getCartTokenClaims(token)).toEqual({
      user_id: 't_abc>>>???',
      exp: 2000000000,
    });

    expect(getCartTokenClaims('not-a-jwt')).toBeNull();
    // Valid base64url that decodes to non-JSON.
    expect(getCartTokenClaims('aaa.bm90LWpzb24.ccc')).toBeNull();
    // Valid JSON primitive rather than object.
    const primitivePayload = btoa('"just-a-string"').replace(/=+$/, '');
    expect(getCartTokenClaims(`aaa.${primitivePayload}.ccc`)).toBeNull();
  });

  it('derives session keys from user_id claim or falls back to raw token', () => {
    expect(getCartTokenSession(makeJwt({ user_id: 't_9f8e' }))).toBe('session:t_9f8e');
    expect(getCartTokenSession(makeJwt({ user_id: 42 }))).toBe('session:42');

    const emptyUser = makeJwt({ user_id: '' });
    expect(getCartTokenSession(emptyUser)).toBe(`token:${emptyUser}`);

    const noUser = makeJwt({ sub: 'abc' });
    expect(getCartTokenSession(noUser)).toBe(`token:${noUser}`);
  });

  it('checks token expiration against Date.now()', () => {
    vi.spyOn(Date, 'now').mockReturnValue(1_700_000_000_000);

    expect(isExpiredCartToken(makeJwt({ exp: 1_700_000_000 }))).toBe(true);
    expect(isExpiredCartToken(makeJwt({ exp: 1_699_999_999 }))).toBe(true);
    expect(isExpiredCartToken(makeJwt({ exp: 1_700_000_001 }))).toBe(false);
    expect(isExpiredCartToken(makeJwt({ user_id: 'no-exp' }))).toBe(false);
  });

  it('stores latest token and notifies observer only when notify is true', () => {
    const observer = vi.fn();
    onCartTokenObserved(observer);

    const tokenA = makeJwt({ user_id: 'a' });
    setLatestCartToken(tokenA);
    expect(getLatestCartToken()).toBe(tokenA);
    expect(observer).not.toHaveBeenCalled();

    const tokenB = makeJwt({ user_id: 'b' });
    setLatestCartToken(tokenB, { notify: true });
    expect(getLatestCartToken()).toBe(tokenB);
    expect(observer).toHaveBeenCalledTimes(1);
  });

  it('resumes a valid unexpired cart token from localStorage only for the active session', () => {
    vi.spyOn(Date, 'now').mockReturnValue(1_700_000_000_000);
    const activeToken = makeJwt({ user_id: 'u1', exp: 1_700_003_600 });
    const expiredToken = makeJwt({ user_id: 'u1', exp: 1_699_999_000 });

    window.localStorage.setItem('gecx_session_id', 'chat-1');
    window.localStorage.setItem(
      'gecx_session_cart',
      JSON.stringify({ sessionId: 'chat-1', cartId: activeToken })
    );
    expect(getResumedAgentCartToken()).toBe(activeToken);

    // Mismatched chat session ID.
    window.localStorage.setItem('gecx_session_id', 'chat-2');
    expect(getResumedAgentCartToken()).toBe('');

    // Expired token.
    window.localStorage.setItem('gecx_session_id', 'chat-1');
    window.localStorage.setItem(
      'gecx_session_cart',
      JSON.stringify({ sessionId: 'chat-1', cartId: expiredToken })
    );
    expect(getResumedAgentCartToken()).toBe('');

    // Malformed JSON in localStorage.
    window.localStorage.setItem('gecx_session_cart', '{bad-json');
    expect(getResumedAgentCartToken()).toBe('');
  });
});
