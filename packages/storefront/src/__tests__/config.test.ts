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
      markup: {
        button: '<gecx-agent-button></gecx-agent-button>',
      },
    };
    const mod = await loadConfigModule(raw);

    expect(Object.isFrozen(raw)).toBe(true);
    expect(Object.isFrozen(raw.markup)).toBe(true);

    // Reassigning the window global after module evaluation must not alter the snapshot.
    window.gecxStorefrontConfig = {
      cartRestUrl: 'https://evil.example/cart',
      markup: { button: '<script>alert(1)</script>' },
    };

    const cfg = mod.getStorefrontConfig();
    expect(cfg).not.toBeNull();
    if (!cfg) {
      throw new Error('Expected storefront config');
    }
    expect(cfg.cartRestUrl).toBe('/wp-json/wc/store/v1/cart');
    expect(mod.getConfigMarkup(cfg, 'button')).toBe('<gecx-agent-button></gecx-agent-button>');
    expect(mod.getConfigMarkup(cfg, 'prompts')).toBe('');
    expect(mod.getConfigMarkup(null as unknown as GecxStorefrontConfig, 'button')).toBe('');
  });

  it('derives REST endpoints from explicit config or authContextUrl fallbacks', async () => {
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

    const defaultsMod = await loadConfigModule({});
    expect(defaultsMod.getSessionRestUrl()).toBe('/wp-json/gecx/v1/session');
    expect(defaultsMod.getCartSessionRestUrl()).toBe('/wp-json/gecx/v1/cart-session');
    expect(defaultsMod.getAuthContextRestUrl()).toBe('');
    expect(defaultsMod.getRefreshTokenRestUrl()).toBe('');
  });

  it('appends _nocache with ? for pretty permalinks and & for plain permalinks', async () => {
    const prettyMod = await loadConfigModule({
      cartRestUrl: '/wp-json/wc/store/v1/cart',
    });
    expect(prettyMod.getUncachedCartRestUrl()).toMatch(
      /^\/wp-json\/wc\/store\/v1\/cart\?_nocache=[a-z0-9]+$/
    );

    const plainMod = await loadConfigModule({
      cartRestUrl: '/?rest_route=/wc/store/v1/cart',
    });
    expect(plainMod.getUncachedCartRestUrl()).toMatch(
      /^\/\?rest_route=\/wc\/store\/v1\/cart&_nocache=[a-z0-9]+$/
    );
  });

  it('checks same-origin URLs and rejects cross-origin or malformed inputs', async () => {
    const mod = await loadConfigModule({});
    const origin = window.location.origin;

    expect(mod.isSameOriginUrl('/wp-json/gecx/v1/session')).toBe(true);
    expect(mod.isSameOriginUrl(`${origin}/wp-json/gecx/v1/session`)).toBe(true);
    expect(mod.isSameOriginUrl('https://other-origin.example/wp-json/gecx/v1/session')).toBe(false);
    expect(mod.isSameOriginUrl('//other-origin.example/wp-json/gecx/v1/session')).toBe(false);
    expect(mod.isSameOriginUrl('')).toBe(false);
    expect(mod.isSameOriginUrl(null as unknown as string)).toBe(false);
  });

  it('matches target endpoints for pretty permalinks, subpaths, plain rest_route, and regex fallback', async () => {
    const mod = await loadConfigModule({});
    const fallback = /\/wc\/store\/v\d+\/cart(\b|\/|$)/;

    // Pretty permalinks: exact, trailing slash, and subpath.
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

    // Plain permalinks via rest_route query parameter.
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

    // Cross-origin URLs are always rejected even if the path matches.
    expect(
      mod.isTargetEndpoint(
        'https://other.example/wp-json/wc/store/v1/cart',
        '/wp-json/wc/store/v1/cart',
        fallback
      )
    ).toBe(false);
  });

  it('evaluates cart and checkout flags from config first, then pathname fallback', async () => {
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
    const defaultsMod = await loadConfigModule({});
    expect(defaultsMod.getCartRefreshConfig()).toEqual({
      nativeEvents: true,
      legacyEvents: false,
      badgeSelectors: ['.wc-block-mini-cart__badge', '.wc-block-components-mini-cart__badge'],
    });

    const customMod = await loadConfigModule({
      cartRefresh: {
        nativeEvents: false,
        legacyEvents: true,
        badgeSelectors: ['.custom-badge', '', null, 42, '.second-badge'] as unknown as string[],
      },
    });
    expect(customMod.getCartRefreshConfig()).toEqual({
      nativeEvents: false,
      legacyEvents: true,
      badgeSelectors: ['.custom-badge', '.second-badge'],
    });
  });

  it('detects SPA navigation away from the rendered page and checks PDP DOM signals', async () => {
    window.history.replaceState({}, '', '/product/widget-a/');
    const mod = await loadConfigModule({ isPdp: true });
    const cfg = mod.getStorefrontConfig();
    expect(cfg).not.toBeNull();
    if (!cfg) {
      throw new Error('Expected storefront config');
    }

    expect(mod.isOnRenderedPage()).toBe(true);
    expect(mod.pageShowsProduct(cfg)).toBe(true);

    // Hash change stays on the rendered page.
    window.history.replaceState({}, '', '/product/widget-a/#reviews');
    expect(mod.isOnRenderedPage()).toBe(true);

    // SPA navigation invalidates cfg.isPdp.
    window.history.pushState({}, '', '/shop/');
    expect(mod.isOnRenderedPage()).toBe(false);
    expect(mod.pageShowsProduct(cfg)).toBe(false);

    // DOM markers still identify a product page after SPA navigation.
    document.body.classList.add('single-product');
    expect(mod.pageShowsProduct(cfg)).toBe(true);
  });
});
