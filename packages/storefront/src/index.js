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
 * @fileoverview Gemini Enterprise for CX Storefront JS entry point.
 */

import { handleCartUpdate, handleChatVisibilityForCart } from './cart-sync.js';
import { isOwnElement } from './dom.js';
import { installFetchInterceptor } from './fetch-interceptor.js';
import {
  FIXED_CANDIDATE_SELECTORS,
  canWatchSize,
  isWatchedFixedElement,
  scheduleFloatingOffset,
  unwatchFixedElement,
  updateFloatingOffset,
  updateFloatingWidgetCentering,
} from './layout.js';
import {
  ensureVisibleLauncher,
  initMobileHeaderPlacement,
  initNavPlacement,
  initPdpPlacement,
  removeFooterNavItems,
} from './placement.js';
import { initPriceHistoryVariationSync } from './price-history.js';
import { initDeferredWidgetListeners, initWidgetLoaderEvents } from './widget-loader.js';

const SPA_NAVIGATION_EVENTS = [
  'swup:contentReplaced',
  'swup:page:view',
  'pjax:complete',
  'pjax:end',
  'turbo:load',
  'turbolinks:load',
];

const OWN_CONTAINER_SELECTOR =
  '.gecx-nav-menu-item, .gecx-mobile-header-button, .gecx-floating-button-container';

// Must run synchronously on script load before any Store API / GECX fetch calls.
installFetchInterceptor();
initWidgetLoaderEvents();

/**
 * @param {Event} event
 */
const handleCenteringChange = (event) => {
  updateFloatingWidgetCentering(event, ensureVisibleLauncher);
};

/**
 * Places or updates the launcher, prompts, price history sync, and layout
 * offsets. Idempotent so resize, SPA navigation, and observers can re-run it.
 */
function placeAll() {
  removeFooterNavItems();
  initNavPlacement();
  initMobileHeaderPlacement();
  initPdpPlacement();
  initPriceHistoryVariationSync();
  updateFloatingOffset();
  updateFloatingWidgetCentering(undefined, ensureVisibleLauncher);
}

function initStorefront() {
  placeAll();
  initDeferredWidgetListeners();
}

// Public hook for themes that replace DOM without a full page load.
window.gecxInit = placeAll;

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initStorefront);
} else {
  initStorefront();
}

/** @type {number | undefined} */
let resizeTimer;
window.addEventListener('resize', () => {
  clearTimeout(resizeTimer);
  resizeTimer = setTimeout(placeAll, 150);
});

/** @type {number | undefined} */
let reinitTimer;
function scheduleReinit() {
  clearTimeout(reinitTimer);
  reinitTimer = setTimeout(placeAll, 250);
}

for (const eventName of SPA_NAVIGATION_EVENTS) {
  document.addEventListener(eventName, scheduleReinit);
}

// Listen on both window and document because widget events may or may not
// bubble; handlers deduplicate via WeakSet.
window.addEventListener('chat-messenger-update-cart', handleCartUpdate);
document.addEventListener('chat-messenger-update-cart', handleCartUpdate);

window.addEventListener('chat-messenger-visibility-changed', handleCenteringChange);
document.addEventListener('chat-messenger-visibility-changed', handleCenteringChange);
window.addEventListener('chat-messenger-visibility-changed', handleChatVisibilityForCart);
document.addEventListener('chat-messenger-visibility-changed', handleChatVisibilityForCart);

if (typeof MutationObserver !== 'undefined' && document.body) {
  const chatObserver = new MutationObserver((mutations) => {
    for (const mutation of mutations) {
      if (mutation.attributeName === 'class') {
        updateFloatingWidgetCentering(undefined, ensureVisibleLauncher);
        handleChatVisibilityForCart();
        break;
      }
    }
  });
  chatObserver.observe(document.body, { attributes: true, attributeFilter: ['class'] });

  // Content added after load: late headers, quick views, infinite scroll, and
  // page transitions that fire no event. Own insertions are ignored.
  const contentObserver = new MutationObserver((mutations) => {
    for (const mutation of mutations) {
      if (mutation.type === 'attributes') {
        const target = /** @type {Element} */ (mutation.target);
        if (target.tagName === 'GECX-AGENT-BUTTON') {
          scheduleReinit();
          return;
        }
        if (
          !isOwnElement(target) &&
          (target.parentElement === document.body ||
            isWatchedFixedElement(target) ||
            target.matches?.(FIXED_CANDIDATE_SELECTORS))
        ) {
          scheduleFloatingOffset();
        }
        continue;
      }

      for (const node of mutation.removedNodes || []) {
        if (node.nodeType !== 1) {
          continue;
        }
        const removedEl = /** @type {Element} */ (node);
        if (isOwnElement(removedEl)) {
          continue;
        }
        const watched = isWatchedFixedElement(removedEl);
        if (watched) {
          unwatchFixedElement(removedEl);
        }
        if (watched || mutation.target === document.body || !canWatchSize()) {
          scheduleFloatingOffset();
        }
      }

      for (const node of mutation.addedNodes || []) {
        if (node.nodeType !== 1) {
          continue;
        }
        const addedEl = /** @type {Element} */ (node);
        if (!isOwnElement(addedEl) && !addedEl.closest?.(OWN_CONTAINER_SELECTOR)) {
          scheduleReinit();
          return;
        }
      }
    }
  });
  contentObserver.observe(document.body, {
    childList: true,
    subtree: true,
    attributes: true,
    attributeFilter: ['hidden', 'class', 'style'],
  });
}
