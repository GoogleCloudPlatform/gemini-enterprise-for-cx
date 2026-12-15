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
 * @fileoverview Floating offset avoidance, fixed-element chat shifting, and
 *     floating launcher centering/close-transition coordination.
 */

import { isChatOpen, isOwnElement, queryEach } from './dom.js';

/** Known bars themes fix to the bottom of the viewport. */
const BOTTOM_BAR_SELECTORS = [
  '.storefront-handheld-footer-bar',
  '.ast-sticky-add-to-cart',
  '.sticky-add-to-cart',
  '[class*="sticky-add-to-cart"]',
  '.wd-toolbar',
  '.elementor-sticky--active',
].join(', ');

/** Fixed third-party corner widgets that sit at the bottom edge of the viewport. */
const CORNER_WIDGET_SELECTORS = [
  '#podium-bubble',
  '#podium-website-widget [style*="fixed"]',
  '#intercom-container',
  '.intercom-lightweight-app-launcher',
  '#tidio-chat',
  '#tidio-chat-iframe',
  '.crisp-client',
  '#hubspot-messages-iframe-container',
  '#gorgias-chat-container',
  '#launcher',
  '#chat-widget-container',
  '#google-merchantwidget-iframe-wrapper',
].join(', ');

/** Every known bar and corner widget the offset pass checks by selector. */
export const FIXED_CANDIDATE_SELECTORS = `${BOTTOM_BAR_SELECTORS}, ${CORNER_WIDGET_SELECTORS}`;

const FLOATING_OFFSET_DEBOUNCE_MS = 100;
const FLOATING_OFFSET_MAX_WAIT_MS = 300;
const CHAT_CLOSE_SETTLE_MS = 450;

const watchedFixedElements = new WeakSet();
const handledCenteringEvents = new WeakSet();

/** @type {number | undefined} */
let floatingOffsetTimer;
let floatingOffsetPendingSince = 0;
/** @type {ResizeObserver | null} */
let fixedResizeObserver = null;
/** @type {number | undefined} */
let centeringFollowUp;
let chatWasOpenForLauncher = isChatOpen();
let chatCloseSettledAt = 0;
/** @type {number | undefined} */
let launcherCloseSettleTimer;

/**
 * Whether ResizeObserver is available for watching fixed elements.
 *
 * @return {boolean}
 */
export function canWatchSize() {
  return typeof ResizeObserver !== 'undefined';
}

/**
 * Whether an element is currently tracked as a watched fixed element.
 *
 * @param {Element} el Element to check.
 * @return {boolean}
 */
export function isWatchedFixedElement(el) {
  return watchedFixedElements.has(el);
}

/**
 * Stops observing a removed fixed element.
 *
 * @param {Element} el Removed element.
 */
export function unwatchFixedElement(el) {
  fixedResizeObserver?.unobserve(el);
  watchedFixedElements.delete(el);
}

/**
 * Re-measures the floating offset shortly, coalescing bursts of changes while
 * guaranteeing a measurement within FLOATING_OFFSET_MAX_WAIT_MS.
 */
export function scheduleFloatingOffset() {
  const now = Date.now();
  if (!floatingOffsetPendingSince) {
    floatingOffsetPendingSince = now;
  }
  clearTimeout(floatingOffsetTimer);
  const untilMaxWait = floatingOffsetPendingSince + FLOATING_OFFSET_MAX_WAIT_MS - now;
  floatingOffsetTimer = setTimeout(() => {
    floatingOffsetTimer = undefined;
    floatingOffsetPendingSince = 0;
    updateFloatingOffset();
  }, Math.max(0, Math.min(FLOATING_OFFSET_DEBOUNCE_MS, untilMaxWait)));
}

/**
 * Watches a fixed element for size changes so late-sizing widgets (such as the
 * Google Merchant Center store widget) trigger an offset re-measure.
 *
 * @param {Element} el Fixed element to observe.
 */
function watchFixedElementSize(el) {
  if (watchedFixedElements.has(el)) {
    return;
  }
  watchedFixedElements.add(el);
  if (!canWatchSize()) {
    return;
  }
  if (!fixedResizeObserver) {
    fixedResizeObserver = new ResizeObserver((entries) => {
      for (const entry of entries) {
        if (!entry.target.isConnected) {
          unwatchFixedElement(entry.target);
        }
      }
      scheduleFloatingOffset();
    });
  }
  fixedResizeObserver.observe(el);
}

/**
 * Lifts floating launchers above fixed bottom bars and corner widgets via
 * `--gecx-floating-offset` on the document root.
 */
export function updateFloatingOffset() {
  if (!document.body || !document.documentElement || typeof window.getComputedStyle !== 'function') {
    return;
  }
  const viewportHeight = window.innerHeight || 0;
  const viewportWidth = window.innerWidth || 0;
  if (!viewportHeight || !viewportWidth) {
    return;
  }

  let hasCornerLauncher = false;
  let cornerLeft = 0;
  let cornerRight = 0;
  queryEach(
    '.gecx-floating-button-container--bottom-right, .gecx-floating-button-container--bottom-left, .gecx-launcher-fallback',
    (launcher) => {
      if (hasCornerLauncher || window.getComputedStyle(launcher).display === 'none') {
        return;
      }
      hasCornerLauncher = true;
      const isLeft =
        launcher.classList.contains('gecx-floating-button-container--bottom-left') ||
        (launcher.classList.contains('gecx-launcher-fallback') &&
          document.body.classList.contains('rtl'));
      cornerLeft = isLeft ? 0 : Math.max(0, viewportWidth - 200);
      cornerRight = isLeft ? Math.min(viewportWidth, 200) : viewportWidth;
      if (typeof launcher.getBoundingClientRect === 'function') {
        const r = launcher.getBoundingClientRect();
        if (r.width > 0) {
          cornerLeft = Math.min(cornerLeft, r.left);
          cornerRight = Math.max(cornerRight, r.right);
        }
      }
    }
  );

  let offset = 0;
  /** @param {Element} el */
  const consider = (el) => {
    if (isOwnElement(el) || typeof el.getBoundingClientRect !== 'function') {
      return;
    }
    const style = window.getComputedStyle(el);
    if (style.position !== 'fixed') {
      return;
    }
    // Watch before size checks so 0x0 or hidden widgets re-measure once sized.
    watchFixedElementSize(el);
    if (style.display === 'none' || style.visibility === 'hidden') {
      return;
    }
    const rect = el.getBoundingClientRect();
    if (
      rect.height > 0 &&
      rect.height < viewportHeight * 0.4 &&
      (rect.width > viewportWidth * 0.5 || el.classList.contains('gecx-shifted-for-chat')) &&
      rect.bottom >= viewportHeight - 2 &&
      rect.top > viewportHeight * 0.5
    ) {
      offset = Math.max(offset, Math.ceil(viewportHeight - rect.top));
    } else if (
      hasCornerLauncher &&
      rect.height > 0 &&
      rect.height <= 140 &&
      rect.width > 0 &&
      rect.width <= 260 &&
      rect.bottom >= viewportHeight - 32 &&
      rect.top >= viewportHeight - 160 &&
      rect.left < cornerRight &&
      rect.right > cornerLeft
    ) {
      offset = Math.max(offset, Math.ceil(viewportHeight - rect.top));
    }
  };

  for (const child of document.body.children || []) {
    consider(child);
    if (child.firstElementChild) {
      consider(child.firstElementChild);
    }
  }
  queryEach(FIXED_CANDIDATE_SELECTORS, consider);

  if (offset > 0) {
    document.documentElement.style.setProperty('--gecx-floating-offset', `${offset}px`);
  } else {
    document.documentElement.style.removeProperty('--gecx-floating-offset');
  }
}

/**
 * Fixed full-width headers and bars that ignore body padding when the chat
 * panel slides in.
 *
 * @return {HTMLElement[]}
 */
function findFixedFullWidthElements() {
  /** @type {HTMLElement[]} */
  const found = [];
  if (typeof window.getComputedStyle !== 'function') {
    return found;
  }
  const viewportWidth = window.innerWidth || 0;
  /** @param {Element} el */
  const consider = (el) => {
    const htmlEl = /** @type {HTMLElement} */ (el);
    // Keep #wpadminbar full width because the chat panel starts below it.
    if (
      found.includes(htmlEl) ||
      isOwnElement(htmlEl) ||
      typeof htmlEl.getBoundingClientRect !== 'function' ||
      htmlEl.id === 'wpadminbar' ||
      htmlEl.closest?.('#wpadminbar')
    ) {
      return;
    }
    if (window.getComputedStyle(htmlEl).position !== 'fixed') {
      return;
    }
    if (htmlEl.getBoundingClientRect().width >= viewportWidth * 0.9) {
      found.push(htmlEl);
    }
  };

  for (const child of document.body?.children || []) {
    consider(child);
  }
  queryEach(
    `header, .site-header, #masthead, .sticky-header, [class*="sticky-header"], .elementor-sticky--active, ${BOTTOM_BAR_SELECTORS}`,
    consider
  );
  return found;
}

/**
 * Narrows fixed full-width headers and bars while the chat panel pushes the
 * page aside, and restores them when it closes.
 *
 * @param {number} pushWidth Body padding added by the panel, or 0 when closed.
 */
function shiftFixedElementsForChat(pushWidth) {
  queryEach('.gecx-shifted-for-chat', (el) => {
    const htmlEl = /** @type {HTMLElement} */ (el);
    htmlEl.style.right = htmlEl.getAttribute('data-gecx-right') || '';
    htmlEl.style.maxWidth = htmlEl.getAttribute('data-gecx-max-width') || '';
    htmlEl.removeAttribute('data-gecx-right');
    htmlEl.removeAttribute('data-gecx-max-width');
    htmlEl.classList.remove('gecx-shifted-for-chat');
  });
  if (pushWidth <= 0) {
    return;
  }
  for (const el of findFixedFullWidthElements()) {
    el.setAttribute('data-gecx-right', el.style.right || '');
    el.setAttribute('data-gecx-max-width', el.style.maxWidth || '');
    el.classList.add('gecx-shifted-for-chat');
    el.style.right = `${pushWidth}px`;
    el.style.maxWidth = `calc(100% - ${pushWidth}px)`;
  }
}

/**
 * Records that the chat panel is open so close transitions suppress fallback
 * flashing while body padding unwinds.
 */
export function markChatOpenForLauncher() {
  chatWasOpenForLauncher = true;
}

/**
 * Whether a slide-in close transition is still padding the body so fallback
 * launcher injection should wait until padding clears or the deadline expires.
 *
 * @return {boolean}
 */
export function isFallbackSuppressedDuringClose() {
  if (chatCloseSettledAt <= 0) {
    return false;
  }
  const remainingPadding =
    typeof window.getComputedStyle === 'function'
      ? parseFloat(window.getComputedStyle(document.body).paddingRight) || 0
      : 0;
  if (remainingPadding === 0 || Date.now() >= chatCloseSettledAt) {
    chatCloseSettledAt = 0;
    return false;
  }
  return true;
}

/**
 * Keeps the floating button centered relative to remaining page content when
 * the chat panel opens, shifts fixed full-width bars, and coordinates fallback
 * launcher re-evaluation on close.
 *
 * @param {boolean|Event} [isFollowUp] True for scheduled follow-up, an Event
 *     from `chat-messenger-visibility-changed`, or omitted on direct calls.
 * @param {function(): void} [onEnsureVisibleLauncher] Callback to re-evaluate
 *     fallback launcher visibility after the panel closes.
 */
export function updateFloatingWidgetCentering(isFollowUp, onEnsureVisibleLauncher) {
  if (!document.body || !document.documentElement) {
    return;
  }
  const eventArg = isFollowUp && typeof isFollowUp === 'object' ? isFollowUp : null;
  if (eventArg) {
    if (handledCenteringEvents.has(eventArg)) {
      return;
    }
    handledCenteringEvents.add(eventArg);
  }

  // The widget stylesheet animates body padding over 0.4s, so measure again
  // once the transition finishes.
  if (isFollowUp !== true) {
    clearTimeout(centeringFollowUp);
    centeringFollowUp = setTimeout(() => {
      centeringFollowUp = undefined;
      updateFloatingWidgetCentering(true, onEnsureVisibleLauncher);
    }, CHAT_CLOSE_SETTLE_MS);
  }

  const detail = /** @type {?CustomEvent<{hidden?: boolean}>} */ (eventArg)?.detail;
  const isClosingEvent = Boolean(typeof detail?.hidden === 'boolean' && detail.hidden);
  const chatOpen =
    !isClosingEvent &&
    (document.body.classList.contains('gecx-chat-open') ||
      Boolean(document.querySelector('chat-messenger:not(.messenger-hidden)')));
  const bodyPadding =
    typeof window.getComputedStyle === 'function'
      ? parseFloat(window.getComputedStyle(document.body).paddingRight) || 0
      : 0;

  if (!chatOpen) {
    document.documentElement.style.removeProperty('--gecx-chat-panel-width');
    shiftFixedElementsForChat(0);
    if (!isChatOpen() && chatWasOpenForLauncher) {
      chatWasOpenForLauncher = false;
      if (bodyPadding > 0) {
        if (!chatCloseSettledAt) {
          chatCloseSettledAt = Date.now() + CHAT_CLOSE_SETTLE_MS;
        }
        if (launcherCloseSettleTimer === undefined) {
          launcherCloseSettleTimer = setTimeout(() => {
            launcherCloseSettleTimer = undefined;
            chatCloseSettledAt = 0;
            if (!isChatOpen()) {
              onEnsureVisibleLauncher?.();
            }
          }, CHAT_CLOSE_SETTLE_MS);
        }
      } else {
        clearTimeout(launcherCloseSettleTimer);
        launcherCloseSettleTimer = undefined;
        chatCloseSettledAt = 0;
      }
      onEnsureVisibleLauncher?.();
    }
    return;
  }

  if (isChatOpen()) {
    chatWasOpenForLauncher = true;
    clearTimeout(launcherCloseSettleTimer);
    launcherCloseSettleTimer = undefined;
    chatCloseSettledAt = 0;
  }

  const chatMessenger = document.querySelector('chat-messenger');
  let panelWidth = 0;
  if (chatMessenger?.offsetWidth) {
    panelWidth = chatMessenger.offsetWidth;
  } else if (bodyPadding > 0) {
    panelWidth = bodyPadding;
  }

  if (panelWidth > 0 && panelWidth < window.innerWidth) {
    document.documentElement.style.setProperty('--gecx-chat-panel-width', `${panelWidth}px`);
  }
  shiftFixedElementsForChat(bodyPadding > 0 && bodyPadding < window.innerWidth ? bodyPadding : 0);
}
