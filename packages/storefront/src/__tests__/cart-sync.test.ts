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

function makeJwt(payload: Record<string, unknown>): string {
  const encode = (obj: Record<string, unknown>): string =>
    btoa(JSON.stringify(obj)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  return `${encode({ alg: 'HS256' })}.${encode(payload)}.sig`;
}

function jsonResponse(
  body: unknown,
  { status = 200, headers = {} }: { status?: number; headers?: Record<string, string> } = {}
): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json', ...headers },
  });
}

async function flushMicrotasks(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 0));
}

describe('storefront cart-sync', () => {
  const originalFetch = window.fetch;

  beforeEach(() => {
    vi.resetModules();
    document.body.className = '';
    document.body.innerHTML = '';
    window.localStorage.clear();
    delete window.wp;
    delete window.jQuery;
    delete window.gecxStorefrontConfig;
  });

  afterEach(() => {
    window.fetch = originalFetch;
    delete window.wp;
    delete window.jQuery;
    delete window.gecxStorefrontConfig;
    vi.restoreAllMocks();
  });

  it('binds agent cart session, fetches uncached cart with Cart-Token, updates badges, and dispatches events', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartSessionUrl: '/wp-json/gecx/v1/cart-session',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    const agentToken = makeJwt({ user_id: 'agent_1', exp: 2_500_000_000 });
    const fetchMock = vi.fn<typeof window.fetch>((input) => {
      const url = String(input);
      if (url === '/wp-json/gecx/v1/auth-context') {
        return Promise.resolve(jsonResponse({ nonce: 'nonce-1' }));
      }
      if (url === '/wp-json/gecx/v1/cart-session') {
        return Promise.resolve(
          jsonResponse({ binding: 'agent' }, { headers: { 'Cart-Token': agentToken } })
        );
      }
      if (url.startsWith('/wp-json/wc/store/v1/cart?_nocache=')) {
        return Promise.resolve(jsonResponse({ items_count: 3 }));
      }
      return Promise.reject(new Error(`Unexpected URL: ${url}`));
    });
    window.fetch = fetchMock;

    // Include one classic block mini-cart wrapper (no badge yet) and one Interactivity API badge.
    document.body.innerHTML = `
      <div class="wc-block-mini-cart__quantity-badge" id="classic-wrapper"></div>
      <div data-wp-interactive="woocommerce/mini-cart">
        <span class="wc-block-mini-cart__badge" data-wp-text="state.badgeText" id="iapi-badge">0</span>
      </div>
    `;

    const boundEvents: unknown[] = [];
    const addedEvents: unknown[] = [];
    const updatedEvents: unknown[] = [];
    const syncEvents: unknown[] = [];
    document.body.addEventListener('gecx:cart-session-bound', (e) =>
      boundEvents.push((e as CustomEvent).detail)
    );
    document.body.addEventListener('wc-blocks_added_to_cart', (e) =>
      addedEvents.push((e as CustomEvent).detail)
    );
    document.body.addEventListener('gecx:cart-updated', (e) =>
      updatedEvents.push((e as CustomEvent).detail)
    );
    window.addEventListener('wc-blocks_store_sync_required', (e) =>
      syncEvents.push((e as CustomEvent).detail)
    );

    const { handleCartUpdate } = await import('../cart-sync.js');
    const event = new CustomEvent('chat-messenger-update-cart', {
      detail: { cartId: agentToken, totalQuantity: 3 },
    });

    handleCartUpdate(event);
    // Duplicate dispatch of the same Event object must be ignored.
    handleCartUpdate(event);

    await flushMicrotasks();

    // Verify /cart-session received nonce and cart_token, and cart GET received Cart-Token.
    const cartSessionCall = fetchMock.mock.calls.find(
      ([u]) => u === '/wp-json/gecx/v1/cart-session'
    );
    expect(cartSessionCall).toBeDefined();
    expect(new Headers(cartSessionCall?.[1]?.headers).get('X-WP-Nonce')).toBe('nonce-1');
    expect(JSON.parse(String(cartSessionCall?.[1]?.body))).toEqual({ cart_token: agentToken });

    const cartGetCall = fetchMock.mock.calls.find(([u]) =>
      String(u).startsWith('/wp-json/wc/store/v1/cart?_nocache=')
    );
    expect(cartGetCall).toBeDefined();
    expect(new Headers(cartGetCall?.[1]?.headers).get('Cart-Token')).toBe(agentToken);

    // Interactivity API badge is untouched; classic badge was not overwritten by iapi skip logic.
    expect(document.getElementById('iapi-badge')?.textContent).toBe('0');

    expect(boundEvents).toEqual([{ binding: 'agent' }]);
    expect(addedEvents).toEqual([{ preserveCartData: false }]);
    expect(syncEvents).toEqual([{ type: 'from_@wordpress/data' }]);
    expect(updatedEvents).toEqual([
      {
        change: 'added',
        itemsCount: 3,
        previousItemsCount: null,
        cart: { items_count: 3 },
      },
    ]);
  });

  it('retries Store API cart fetch once with a fresh nonce on 403 and updates non-Interactivity badges', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    let nonceCallCount = 0;
    let cartCallCount = 0;
    window.fetch = vi.fn<typeof window.fetch>((input) => {
      const url = String(input);
      if (url === '/wp-json/gecx/v1/auth-context') {
        nonceCallCount++;
        return Promise.resolve(jsonResponse({ nonce: `nonce-${nonceCallCount}` }));
      }
      if (url.startsWith('/wp-json/wc/store/v1/cart?_nocache=')) {
        cartCallCount++;
        if (cartCallCount === 1) {
          return Promise.resolve(jsonResponse({}, { status: 403 }));
        }
        return Promise.resolve(jsonResponse({ items_count: 2 }));
      }
      return Promise.reject(new Error(`Unexpected URL: ${url}`));
    });

    document.body.innerHTML = `<div class="wc-block-mini-cart__quantity-badge"></div>`;

    const { handleCartUpdate } = await import('../cart-sync.js');
    handleCartUpdate(new CustomEvent('chat-messenger-update-cart', { detail: {} }));
    await flushMicrotasks();

    expect(nonceCallCount).toBe(2);
    expect(cartCallCount).toBe(2);
    const createdBadge = document.querySelector('.wc-block-mini-cart__badge');
    expect(createdBadge).not.toBeNull();
    expect(createdBadge?.textContent).toBe('2');
    expect(createdBadge?.hasAttribute('hidden')).toBe(false);
  });

  it('syncs wc/store/cart data store and avoids duplicate store sync events when receiveCart dispatches one', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    window.fetch = vi.fn<typeof window.fetch>((input) => {
      if (String(input) === '/wp-json/gecx/v1/auth-context') {
        return Promise.resolve(jsonResponse({ nonce: 'n1' }));
      }
      return Promise.resolve(jsonResponse({ items_count: 1 }));
    });

    const receiveCart = vi.fn(() => {
      window.dispatchEvent(
        new CustomEvent('wc-blocks_store_sync_required', {
          detail: { type: 'from_@wordpress/data' },
        })
      );
    });
    const setIsCartDataStale = vi.fn();
    const invalidateResolution = vi.fn();

    window.wp = {
      data: {
        select: (storeName) =>
          storeName === 'wc/store/cart' ? { getCartData: () => ({ itemsCount: 2 }) } : undefined,
        dispatch: (storeName) => {
          if (storeName === 'wc/store/cart') {
            return { receiveCart, setIsCartDataStale };
          }
          if (storeName === 'core/data') {
            return { receiveCart: vi.fn(), invalidateResolution };
          }
          return undefined;
        },
      },
    };

    const syncEvents: unknown[] = [];
    const removedEvents: unknown[] = [];
    window.addEventListener('wc-blocks_store_sync_required', (e) =>
      syncEvents.push((e as CustomEvent).detail)
    );
    document.body.addEventListener('wc-blocks_removed_from_cart', (e) =>
      removedEvents.push((e as CustomEvent).detail)
    );

    const { handleCartUpdate } = await import('../cart-sync.js');
    handleCartUpdate(new CustomEvent('chat-messenger-update-cart', { detail: {} }));
    await flushMicrotasks();

    expect(setIsCartDataStale).toHaveBeenCalledWith(true);
    expect(invalidateResolution).toHaveBeenCalledWith('wc/store/cart', 'getCartData', []);
    expect(receiveCart).toHaveBeenCalledWith({ items_count: 1 });
    // receiveCart already dispatched wc-blocks_store_sync_required, so cart-sync must not fire a second one.
    expect(syncEvents).toHaveLength(1);
    expect(removedEvents).toEqual([{ preserveCartData: true }]);
  });

  it('triggers legacy jQuery events and classic checkout/cart refreshes when configured', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
      isCartOrCheckout: true,
      isCheckout: true,
      isCart: false,
      cartRefresh: {
        nativeEvents: true,
        legacyEvents: true,
      },
    };

    window.fetch = vi.fn<typeof window.fetch>((input) => {
      if (String(input) === '/wp-json/gecx/v1/auth-context') {
        return Promise.resolve(jsonResponse({ nonce: 'n1' }));
      }
      return Promise.resolve(jsonResponse({ items_count: 4 }));
    });

    const triggered: string[] = [];
    const jqCollection: GecxJQueryCollection = {
      trigger(eventName: string) {
        triggered.push(eventName);
        return jqCollection;
      },
    };
    window.jQuery = () => jqCollection;
    document.body.innerHTML = '<form class="checkout"></form>';

    const { handleCartUpdate } = await import('../cart-sync.js');
    handleCartUpdate(new CustomEvent('chat-messenger-update-cart', { detail: {} }));
    await flushMicrotasks();

    expect(triggered).toEqual(['wc_fragment_refresh', 'update_checkout', 'added_to_cart']);
  });

  it('defers cart binding on chat open until a Cart-Token arrives and suppresses drawer-opening events', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartSessionUrl: '/wp-json/gecx/v1/cart-session',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    const token = makeJwt({ user_id: 'late_token', exp: 2_500_000_000 });
    const fetchMock = vi.fn<typeof window.fetch>((input) => {
      const url = String(input);
      if (url === '/wp-json/gecx/v1/auth-context') {
        return Promise.resolve(jsonResponse({ nonce: 'n1' }));
      }
      if (url === '/wp-json/gecx/v1/cart-session') {
        return Promise.resolve(jsonResponse({ binding: 'merged' }));
      }
      return Promise.resolve(jsonResponse({ items_count: 2 }));
    });
    window.fetch = fetchMock;

    const addedEvents: unknown[] = [];
    const removedEvents: unknown[] = [];
    document.body.addEventListener('wc-blocks_added_to_cart', (e) =>
      addedEvents.push((e as CustomEvent).detail)
    );
    document.body.addEventListener('wc-blocks_removed_from_cart', (e) =>
      removedEvents.push((e as CustomEvent).detail)
    );

    const cartTokenMod = await import('../cart-token.js');
    const { handleChatVisibilityForCart } = await import('../cart-sync.js');

    // Open chat before any Cart-Token exists: marks bind pending without calling fetch.
    handleChatVisibilityForCart(
      new CustomEvent('chat-messenger-visibility-changed', { detail: { hidden: false } })
    );
    expect(fetchMock).not.toHaveBeenCalled();

    // Token arrives while chat is open: triggers binding and cart refresh with allowOpen=false.
    cartTokenMod.setLatestCartToken(token, { notify: true });
    await flushMicrotasks();

    // allowOpen=false means opening chat never dispatches wc-blocks_added_to_cart (which would open a drawer).
    expect(addedEvents).toHaveLength(0);
    expect(removedEvents).toEqual([{ preserveCartData: false }]);
    // For 'merged', fetchCart must NOT send the agent Cart-Token header.
    const cartGetCall = fetchMock.mock.calls.find(([u]) =>
      String(u).startsWith('/wp-json/wc/store/v1/cart?_nocache=')
    );
    expect(cartGetCall).toBeDefined();
    expect(new Headers(cartGetCall?.[1]?.headers).get('Cart-Token')).toBeNull();
  });
});
