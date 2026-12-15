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

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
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
  });

  it('deduplicates repeated Event objects, retries cart fetch once on 403 with a fresh nonce, and creates classic badges', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    let nonceCalls = 0;
    let cartCalls = 0;
    window.fetch = vi.fn<typeof window.fetch>((input) => {
      const url = String(input);
      if (url === '/wp-json/gecx/v1/auth-context') {
        nonceCalls++;
        return Promise.resolve(jsonResponse({ nonce: `nonce-${nonceCalls}` }));
      }
      if (url.startsWith('/wp-json/wc/store/v1/cart?_nocache=')) {
        cartCalls++;
        return Promise.resolve(
          cartCalls === 1 ? jsonResponse({}, 403) : jsonResponse({ items_count: 2 })
        );
      }
      return Promise.reject(new Error(`Unexpected URL: ${url}`));
    });

    document.body.innerHTML = '<div class="wc-block-mini-cart__quantity-badge"></div>';

    const { handleCartUpdate } = await import('../cart-sync.js');
    const event = new CustomEvent('chat-messenger-update-cart', { detail: {} });
    handleCartUpdate(event);
    handleCartUpdate(event);
    await flushMicrotasks();

    expect(nonceCalls).toBe(2);
    expect(cartCalls).toBe(2);
    const badge = document.querySelector('.wc-block-mini-cart__badge');
    expect(badge?.textContent).toBe('2');
    expect(badge?.hasAttribute('hidden')).toBe(false);
  });

  it('syncs wc/store/cart data store, skips duplicate sync events, and announces item removal', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    };

    window.fetch = vi.fn<typeof window.fetch>((input) =>
      Promise.resolve(
        String(input) === '/wp-json/gecx/v1/auth-context'
          ? jsonResponse({ nonce: 'n1' })
          : jsonResponse({ items_count: 1 })
      )
    );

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
    expect(syncEvents).toHaveLength(1);
    expect(removedEvents).toEqual([{ preserveCartData: true }]);
  });

  it('triggers legacy jQuery events and classic checkout refresh when configured', async () => {
    window.gecxStorefrontConfig = {
      authContextUrl: '/wp-json/gecx/v1/auth-context',
      cartRestUrl: '/wp-json/wc/store/v1/cart',
      isCartOrCheckout: true,
      isCheckout: true,
      isCart: false,
      cartRefresh: { nativeEvents: true, legacyEvents: true },
    };

    window.fetch = vi.fn<typeof window.fetch>((input) =>
      Promise.resolve(
        String(input) === '/wp-json/gecx/v1/auth-context'
          ? jsonResponse({ nonce: 'n1' })
          : jsonResponse({ items_count: 4 })
      )
    );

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
});
