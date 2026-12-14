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

function setViewport(width: number, height: number): void {
  Object.defineProperty(window, 'innerWidth', { configurable: true, value: width });
  Object.defineProperty(window, 'innerHeight', { configurable: true, value: height });
}

interface MockRectInit {
  left?: number;
  top?: number;
  width?: number;
  height?: number;
}

function mockRect(
  el: HTMLElement,
  { left = 0, top = 0, width = 0, height = 0 }: MockRectInit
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

describe('storefront layout', () => {
  beforeEach(() => {
    vi.resetModules();
    setViewport(1200, 800);
    document.body.className = '';
    document.body.innerHTML = '';
    document.body.style.paddingRight = '';
    document.documentElement.style.removeProperty('--gecx-floating-offset');
    document.documentElement.style.removeProperty('--gecx-chat-panel-width');
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  it('sets --gecx-floating-offset above fixed bottom bars and ignores own or non-fixed elements', async () => {
    const { updateFloatingOffset } = await import('../layout.js');

    const ownFloating = document.createElement('div');
    ownFloating.className = 'gecx-floating-button-container gecx-floating-button-container--bottom-right';
    ownFloating.style.position = 'fixed';
    mockRect(ownFloating, { left: 1000, top: 720, width: 180, height: 60 });
    document.body.appendChild(ownFloating);

    const staticBar = document.createElement('div');
    staticBar.className = 'sticky-add-to-cart';
    staticBar.style.position = 'static';
    mockRect(staticBar, { left: 0, top: 730, width: 1200, height: 70 });
    document.body.appendChild(staticBar);

    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('');

    // Fixed bottom bar occupying >50% viewport width at the bottom edge.
    const bottomBar = document.createElement('div');
    bottomBar.className = 'storefront-handheld-footer-bar';
    bottomBar.style.position = 'fixed';
    mockRect(bottomBar, { left: 0, top: 736, width: 1200, height: 64 });
    document.body.appendChild(bottomBar);

    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('64px');

    // Removing the bar clears the CSS variable.
    bottomBar.remove();
    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('');
  });

  it('lifts corner launchers only when a fixed corner widget overlaps the matching LTR or RTL corner', async () => {
    const { updateFloatingOffset } = await import('../layout.js');

    // Fallback launcher in LTR sits on the bottom-right corner.
    const fallback = document.createElement('div');
    fallback.className = 'gecx-launcher-fallback';
    mockRect(fallback, { left: 1040, top: 740, width: 140, height: 48 });
    document.body.appendChild(fallback);

    const leftWidget = document.createElement('div');
    leftWidget.id = 'intercom-container';
    leftWidget.style.position = 'fixed';
    mockRect(leftWidget, { left: 16, top: 720, width: 64, height: 64 });
    document.body.appendChild(leftWidget);

    // In LTR, a bottom-left widget does not overlap the bottom-right fallback launcher.
    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('');

    // Switching body to RTL flips the fallback launcher corner to bottom-left (0..200).
    document.body.classList.add('rtl');
    mockRect(fallback, { left: 20, top: 740, width: 140, height: 48 });
    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('80px');

    // A bottom-right widget in RTL does not add offset if it doesn't overlap the left corner.
    leftWidget.remove();
    const rightWidget = document.createElement('div');
    rightWidget.id = 'tidio-chat';
    rightWidget.style.position = 'fixed';
    mockRect(rightWidget, { left: 1110, top: 700, width: 70, height: 80 });
    document.body.appendChild(rightWidget);

    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('');

    // Explicit --bottom-right launcher overlaps the bottom-right widget even on RTL pages.
    fallback.remove();
    const explicitRight = document.createElement('div');
    explicitRight.className = 'gecx-floating-button-container--bottom-right';
    mockRect(explicitRight, { left: 1030, top: 740, width: 150, height: 48 });
    document.body.appendChild(explicitRight);

    updateFloatingOffset();
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('100px');
  });

  it('debounces scheduleFloatingOffset bursts and flushes within the max wait window', async () => {
    vi.useFakeTimers();
    const { scheduleFloatingOffset } = await import('../layout.js');

    const bottomBar = document.createElement('div');
    bottomBar.className = 'sticky-add-to-cart';
    bottomBar.style.position = 'fixed';
    mockRect(bottomBar, { left: 0, top: 750, width: 1200, height: 50 });
    document.body.appendChild(bottomBar);

    scheduleFloatingOffset();
    vi.advanceTimersByTime(80);
    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('');

    // Keep re-scheduling every 80ms; max wait (300ms) must force measurement.
    scheduleFloatingOffset();
    vi.advanceTimersByTime(80);
    scheduleFloatingOffset();
    vi.advanceTimersByTime(80);
    scheduleFloatingOffset();
    vi.advanceTimersByTime(60);

    expect(document.documentElement.style.getPropertyValue('--gecx-floating-offset')).toBe('50px');
  });

  it('shifts fixed full-width headers when chat opens, skips wpadminbar, and suppresses fallback while closing', async () => {
    vi.useFakeTimers();
    const { isFallbackSuppressedDuringClose, updateFloatingWidgetCentering } =
      await import('../layout.js');

    const header = document.createElement('header');
    header.className = 'site-header';
    header.style.position = 'fixed';
    header.style.right = '0px';
    mockRect(header, { left: 0, top: 0, width: 1200, height: 64 });
    document.body.appendChild(header);

    const adminBar = document.createElement('div');
    adminBar.id = 'wpadminbar';
    adminBar.style.position = 'fixed';
    mockRect(adminBar, { left: 0, top: 0, width: 1200, height: 32 });
    document.body.appendChild(adminBar);

    const messenger = document.createElement('chat-messenger');
    mockRect(messenger, { left: 800, top: 0, width: 400, height: 800 });
    document.body.appendChild(messenger);

    // Open chat panel with 400px body push padding.
    document.body.classList.add('gecx-chat-open');
    document.body.style.paddingRight = '400px';
    const onEnsure = vi.fn();
    updateFloatingWidgetCentering(false, onEnsure);

    expect(document.documentElement.style.getPropertyValue('--gecx-chat-panel-width')).toBe('400px');
    expect(header.classList.contains('gecx-shifted-for-chat')).toBe(true);
    expect(header.style.right).toBe('400px');
    expect(header.style.maxWidth).toBe('calc(100% - 400px)');
    expect(adminBar.classList.contains('gecx-shifted-for-chat')).toBe(false);

    // Begin closing while body padding is still unwinding.
    document.body.classList.remove('gecx-chat-open');
    const closeEvent = new CustomEvent('chat-messenger-visibility-changed', {
      detail: { hidden: true },
    });
    updateFloatingWidgetCentering(closeEvent, onEnsure);
    // Duplicate dispatch of the same event object is ignored.
    updateFloatingWidgetCentering(closeEvent, onEnsure);

    expect(document.documentElement.style.getPropertyValue('--gecx-chat-panel-width')).toBe('');
    expect(header.classList.contains('gecx-shifted-for-chat')).toBe(false);
    expect(header.style.right).toBe('0px');
    expect(header.style.maxWidth).toBe('');
    expect(isFallbackSuppressedDuringClose()).toBe(true);

    // Once the 450ms close settle timer fires, suppression ends and callback runs.
    onEnsure.mockClear();
    vi.advanceTimersByTime(450);
    expect(isFallbackSuppressedDuringClose()).toBe(false);
    expect(onEnsure).toHaveBeenCalledTimes(1);
  });
});
