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

async function loadConfigModule(
  initialConfig?: GecxStorefrontConfig
): Promise<typeof import('../config.js')> {
  vi.resetModules();
  if (initialConfig === undefined) {
    delete window.gecxStorefrontConfig;
  } else {
    window.gecxStorefrontConfig = initialConfig;
  }
  return import('../config.js');
}

describe('storefront config', () => {
  beforeEach(() => {
    window.history.replaceState({}, '', '/');
    document.body.className = '';
    document.body.innerHTML = '';
  });

  afterEach(() => {
    delete window.gecxStorefrontConfig;
  });

  it('freezes the initial config snapshot and nested markup against post-load mutation', async () => {
    const raw: GecxStorefrontConfig = {
      cartRestUrl: '/wp-json/wc/store/v1/cart',
      markup: { button: '<gecx-agent-button></gecx-agent-button>' },
    };
    const mod = await loadConfigModule(raw);

    expect(Object.isFrozen(raw)).toBe(true);
    expect(Object.isFrozen(raw.markup)).toBe(true);

    window.gecxStorefrontConfig = {
      cartRestUrl: 'https://evil.example/cart',
      markup: { button: '<script>alert(1)</script>' },
    };

    const cfg = mod.getStorefrontConfig()!;
    expect(cfg.cartRestUrl).toBe('/wp-json/wc/store/v1/cart');
    expect(mod.getConfigMarkup(cfg, 'button')).toBe('<gecx-agent-button></gecx-agent-button>');
    expect(mod.getConfigMarkup(cfg, 'prompts')).toBe('');
    expect(mod.getConfigMarkup(null, 'button')).toBe('');
  });

  it('derives REST endpoints from authContextUrl or falls back to defaults', async () => {
    const mod = await loadConfigModule({
      authContextUrl: 'https://shop.example/site/wp-json/gecx/v1/auth-context',
    });
    expect(mod.getCartRestUrl()).toBe('/wp-json/wc/store/v1/cart');
    expect(mod.getAuthContextRestUrl()).toBe(
      'https://shop.example/site/wp-json/gecx/v1/auth-context'
    );
    expect(mod.getSessionRestUrl()).toBe('https://shop.example/site/wp-json/gecx/v1/session');
    expect(mod.getCartSessionRestUrl()).toBe(
      'https://shop.example/site/wp-json/gecx/v1/cart-session'
    );
    expect(mod.getRefreshTokenRestUrl()).toBe(
      'https://shop.example/site/wp-json/gecx/v1/refresh-token'
    );

    const defaults = await loadConfigModule({});
    expect(defaults.getSessionRestUrl()).toBe('/wp-json/gecx/v1/session');
    expect(defaults.getCartSessionRestUrl()).toBe('/wp-json/gecx/v1/cart-session');
    expect(defaults.getAuthContextRestUrl()).toBe('');
    expect(defaults.getRefreshTokenRestUrl()).toBe('');
  });

  it('appends _nocache with ? for pretty permalinks and & for plain permalinks', async () => {
    const pretty = await loadConfigModule({ cartRestUrl: '/wp-json/wc/store/v1/cart' });
    expect(pretty.getUncachedCartRestUrl()).toMatch(
      /^\/wp-json\/wc\/store\/v1\/cart\?_nocache=[a-z0-9]+$/
    );

    const plain = await loadConfigModule({ cartRestUrl: '/?rest_route=/wc/store/v1/cart' });
    expect(plain.getUncachedCartRestUrl()).toMatch(
      /^\/\?rest_route=\/wc\/store\/v1\/cart&_nocache=[a-z0-9]+$/
    );
  });

  it('checks same-origin URLs and matches target endpoints across permalink styles', async () => {
    const mod = await loadConfigModule({});
    const fallback = /\/wc\/store\/v\d+\/cart(\b|\/|$)/;

    expect(mod.isSameOriginUrl('/wp-json/gecx/v1/session')).toBe(true);
    expect(mod.isSameOriginUrl(`${window.location.origin}/wp-json/gecx/v1/session`)).toBe(true);
    expect(mod.isSameOriginUrl('https://other.example/wp-json/gecx/v1/session')).toBe(false);
    expect(mod.isSameOriginUrl('//other.example/wp-json/gecx/v1/session')).toBe(false);
    expect(mod.isSameOriginUrl('')).toBe(false);

    expect(
      mod.isTargetEndpoint('/wp-json/wc/store/v1/cart/', '/wp-json/wc/store/v1/cart', fallback)
    ).toBe(true);
    expect(
      mod.isTargetEndpoint(
        '/wp-json/wc/store/v1/cart/add-item',
        '/wp-json/wc/store/v1/cart',
        fallback
      )
    ).toBe(true);
    expect(
      mod.isTargetEndpoint('/wp-json/wc/store/v1/products', '/wp-json/wc/store/v1/cart', fallback)
    ).toBe(false);
    expect(
      mod.isTargetEndpoint(
        '/?rest_route=/gecx/v1/session/',
        '/?rest_route=/gecx/v1/session',
        /\/gecx\/v1\/session(\b|$)/
      )
    ).toBe(true);
    expect(
      mod.isTargetEndpoint(
        '/?rest_route=/gecx/v1/other',
        '/?rest_route=/gecx/v1/session',
        /\/gecx\/v1\/session(\b|$)/
      )
    ).toBe(false);
    expect(
      mod.isTargetEndpoint(
        'https://other.example/wp-json/wc/store/v1/cart',
        '/wp-json/wc/store/v1/cart',
        fallback
      )
    ).toBe(false);
  });

  it('evaluates cart/checkout flags from config first, then pathname fallback', async () => {
    window.history.replaceState({}, '', '/checkout/');
    const overridden = await loadConfigModule({
      isCartOrCheckout: false,
      isCheckout: false,
      isCart: true,
    });
    expect(overridden.isCartOrCheckout()).toBe(false);
    expect(overridden.isCheckout()).toBe(false);
    expect(overridden.isCart()).toBe(true);

    const fallback = await loadConfigModule({});
    expect(fallback.isCartOrCheckout()).toBe(true);
    expect(fallback.isCheckout()).toBe(true);
    expect(fallback.isCart()).toBe(false);

    window.history.replaceState({}, '', '/shop/cart-items/');
    expect(fallback.isCart()).toBe(false);
    expect(fallback.isCartOrCheckout()).toBe(false);
  });

  it('normalizes cartRefresh settings and filters invalid badge selectors', async () => {
    const defaults = await loadConfigModule({});
    expect(defaults.getCartRefreshConfig()).toEqual({
      nativeEvents: true,
      legacyEvents: false,
      badgeSelectors: ['.wc-block-mini-cart__badge', '.wc-block-components-mini-cart__badge'],
    });

    const custom = await loadConfigModule({
      cartRefresh: {
        nativeEvents: false,
        legacyEvents: true,
        badgeSelectors: ['.custom-badge', '', null, 42, '.second-badge'] as unknown as string[],
      },
    });
    expect(custom.getCartRefreshConfig()).toEqual({
      nativeEvents: false,
      legacyEvents: true,
      badgeSelectors: ['.custom-badge', '.second-badge'],
    });
  });

  it('invalidates cfg.isPdp after SPA navigation while keeping DOM product detection', async () => {
    window.history.replaceState({}, '', '/product/widget-a/');
    const mod = await loadConfigModule({ isPdp: true });
    const cfg = mod.getStorefrontConfig()!;

    expect(mod.isOnRenderedPage()).toBe(true);
    expect(mod.pageShowsProduct(cfg)).toBe(true);

    window.history.replaceState({}, '', '/product/widget-a/#reviews');
    expect(mod.isOnRenderedPage()).toBe(true);

    window.history.pushState({}, '', '/shop/');
    expect(mod.isOnRenderedPage()).toBe(false);
    expect(mod.pageShowsProduct(cfg)).toBe(false);

    document.body.classList.add('single-product');
    expect(mod.pageShowsProduct(cfg)).toBe(true);
  });
});
