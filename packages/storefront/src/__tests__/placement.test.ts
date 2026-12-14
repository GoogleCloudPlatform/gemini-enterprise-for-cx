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

function setViewport(width: number, height = 800): void {
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: width });
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: height });
}

interface MockBoxInit {
  left?: number;
  top?: number;
  width?: number;
  height?: number;
}

function mockBox(
  el: HTMLElement,
  { left = 0, top = 0, width = 100, height = 40 }: MockBoxInit = {}
): DOMRect {
  const rect: DOMRect = {
    left,
    top,
    width,
    height,
    right: left + width,
    bottom: top + height,
    x: left,
    y: top,
    toJSON() {
      return this;
    },
  };
  el.getBoundingClientRect = () => rect;
  el.getClientRects = () => (width > 0 && height > 0 ? [rect] : []) as unknown as DOMRectList;
  Object.defineProperty(el, 'offsetWidth', { configurable: true, value: width });
  Object.defineProperty(el, 'offsetHeight', { configurable: true, value: height });
  return rect;
}

async function loadPlacement(
  config: GecxStorefrontConfig
): Promise<typeof import('../placement.js')> {
  vi.resetModules();
  window.gecxStorefrontConfig = config;
  return import('../placement.js');
}

describe('storefront placement', () => {
  beforeEach(() => {
    setViewport(1200, 800);
    window.history.replaceState({}, '', '/product/alpha/');
    document.body.className = '';
    document.body.innerHTML = '';
  });

  afterEach(() => {
    delete window.gecxStorefrontConfig;
    vi.restoreAllMocks();
  });

  it('removes nav launcher items inside footers while keeping header items', async () => {
    const { removeFooterNavItems } = await loadPlacement({});
    document.body.innerHTML = `
      <header><nav><ul><li class="gecx-nav-menu-item" id="header-item"></li></ul></nav></header>
      <footer><ul><li class="gecx-nav-menu-item" id="footer-item"></li></ul></footer>
      <div id="colophon"><span class="gecx-nav-menu-item" id="colophon-item"></span></div>
    `;

    removeFooterNavItems();

    expect(document.getElementById('header-item')).not.toBeNull();
    expect(document.getElementById('footer-item')).toBeNull();
    expect(document.getElementById('colophon-item')).toBeNull();
  });

  it('places desktop nav launcher into the visible header menu list and strips unsafe attributes', async () => {
    const { initNavPlacement } = await loadPlacement({
      isWidgetEnabled: true,
      placement: 'nav_menu',
      markup: {
        button: '<gecx-agent-button entry-type="nav" onclick="alert(1)"></gecx-agent-button>',
      },
    });

    document.body.innerHTML = `
      <header>
        <nav>
          <ul id="secondary-menu"><li>Home</li></ul>
          <ul id="primary-menu">
            <li>Shop
              <ul class="sub-menu"><li>Sub 1</li><li>Sub 2</li><li>Sub 3</li></ul>
            </li>
            <li>About</li>
            <li>Contact</li>
          </ul>
        </nav>
      </header>
      <footer><nav><ul id="footer-menu"><li>1</li><li>2</li><li>3</li><li>4</li><li>5</li></ul></nav></footer>
    `;

    const primaryMenu = document.getElementById('primary-menu');
    const secondaryMenu = document.getElementById('secondary-menu');
    expect(primaryMenu).not.toBeNull();
    expect(secondaryMenu).not.toBeNull();
    mockBox(primaryMenu!, { left: 100, top: 20, width: 600, height: 40 });
    mockBox(secondaryMenu!, { left: 100, top: 0, width: 200, height: 20 });

    initNavPlacement();

    const item = primaryMenu?.querySelector(':scope > li.gecx-nav-menu-item');
    expect(item).not.toBeNull();
    const button = item?.querySelector('gecx-agent-button');
    expect(button).not.toBeNull();
    expect(button?.getAttribute('entry-type')).toBe('nav');
    expect(button?.hasAttribute('onclick')).toBe(false);

    // Calling again is idempotent.
    initNavPlacement();
    expect(document.querySelectorAll('.gecx-nav-menu-item')).toHaveLength(1);
  });

  it('creates a floating fallback launcher when no launcher is on screen and hides it when one appears', async () => {
    const { ensureVisibleLauncher } = await loadPlacement({
      isWidgetEnabled: true,
      placement: 'nav_menu',
      markup: {
        button: '<gecx-agent-button></gecx-agent-button>',
      },
    });

    // No launchers on page: creates fallback.
    ensureVisibleLauncher();
    const fallback = document.querySelector<HTMLElement>('.gecx-launcher-fallback');
    expect(fallback).not.toBeNull();
    expect(fallback?.style.display).toBe('');

    // Add an on-screen launcher elsewhere on the page: fallback is hidden.
    const navBtn = document.createElement('gecx-agent-button');
    navBtn.classList.add('visible');
    mockBox(navBtn, { left: 500, top: 20, width: 120, height: 36 });
    document.body.appendChild(navBtn);

    ensureVisibleLauncher();
    expect(fallback?.style.display).toBe('none');

    // If the launcher is hidden by the widget itself, fallback stays hidden.
    navBtn.classList.add('gecx-hidden');
    mockBox(navBtn, { left: 0, top: 0, width: 0, height: 0 });
    ensureVisibleLauncher();
    expect(fallback?.style.display).toBe('none');
  });

  it('places mobile header launcher beside toggle and moves to a centered row in narrow columns', async () => {
    setViewport(390, 844);
    const { initMobileHeaderPlacement } = await loadPlacement({
      isWidgetEnabled: true,
      placement: 'nav_menu',
      markup: {
        button: '<gecx-agent-button></gecx-agent-button>',
      },
    });

    document.body.innerHTML = `
      <header id="masthead" class="site-header">
        <div class="elementor-column" id="toggle-col">
          <button class="menu-toggle" aria-label="Open menu">Menu</button>
        </div>
        <nav><ul><li class="gecx-nav-menu-item" id="desktop-nav-item"></li></ul></nav>
      </header>
    `;

    const col = document.getElementById('toggle-col');
    const toggle = document.querySelector<HTMLElement>('.menu-toggle');
    expect(col).not.toBeNull();
    expect(toggle).not.toBeNull();
    // Wide enough column: launcher sits inline before the toggle.
    mockBox(col!, { left: 100, top: 10, width: 280, height: 48 });
    mockBox(toggle!, { left: 320, top: 14, width: 40, height: 40 });

    initMobileHeaderPlacement();

    const mobileBtn = document.querySelector<HTMLElement>('.gecx-mobile-header-button');
    expect(mobileBtn).not.toBeNull();
    expect(mobileBtn?.nextSibling).toBe(toggle);
    expect(mobileBtn?.classList.contains('gecx-mobile-header-button--row')).toBe(false);
    expect(document.getElementById('desktop-nav-item')?.style.display).toBe('none');

    // Narrow column (<50% viewport and <56px remaining width): moves to full-width header row.
    mockBox(col!, { left: 310, top: 10, width: 70, height: 48 });
    mockBox(toggle!, { left: 325, top: 14, width: 40, height: 40 });

    initMobileHeaderPlacement();

    expect(mobileBtn?.classList.contains('gecx-mobile-header-button--row')).toBe(true);
    expect(mobileBtn?.parentElement).toBe(document.getElementById('masthead'));

    // When toggle disappears (desktop viewport), mobile button hides and nav item restores.
    toggle!.style.display = 'none';
    mockBox(toggle!, { left: 0, top: 0, width: 0, height: 0 });
    initMobileHeaderPlacement();

    expect(mobileBtn?.style.display).toBe('none');
    expect(document.getElementById('desktop-nav-item')?.style.display).toBe('');
  });

  it('inserts PDP prompts after the main product form, skipping excluded containers and respecting SPA state', async () => {
    const { initPdpPlacement } = await loadPlacement({
      isWidgetEnabled: true,
      isPdp: true,
      markup: {
        prompts: '<gecx-suggested-prompts scope="generic"></gecx-suggested-prompts>',
        productPrompts: '<gecx-suggested-prompts scope="product"></gecx-suggested-prompts>',
      },
    });

    document.body.innerHTML = `
      <div class="sticky-add-to-cart">
        <form class="cart" id="sticky-form"></form>
      </div>
      <div class="product" id="product-42">
        <div class="summary entry-summary">
          <form class="cart" id="main-form"></form>
        </div>
        <section class="related">
          <form class="cart" id="related-form"></form>
        </section>
      </div>
    `;

    initPdpPlacement();

    const prompts = document.querySelector('gecx-suggested-prompts');
    expect(prompts).not.toBeNull();
    expect(prompts?.previousElementSibling).toBe(document.getElementById('main-form'));
    expect(prompts?.getAttribute('scope')).toBe('product');

    // After SPA navigation to another product, fall back to generic prompts.
    prompts?.remove();
    window.history.pushState({}, '', '/product/beta/');
    document.body.classList.add('single-product');

    initPdpPlacement();

    const spaPrompts = document.querySelector('gecx-suggested-prompts');
    expect(spaPrompts).not.toBeNull();
    expect(spaPrompts?.getAttribute('scope')).toBe('generic');
  });
});
