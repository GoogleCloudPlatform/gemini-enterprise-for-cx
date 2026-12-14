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
 * @fileoverview Shared DOM, visibility, and logging helpers for storefront JS.
 */

/** Containers that are site footers. */
export const FOOTER_SELECTOR =
  'footer, [role="contentinfo"], .site-footer, #colophon, .elementor-location-footer, [data-elementor-type="footer"]';

/**
 * Containers whose add-to-cart forms belong to something other than the main
 * product: sticky add-to-cart bars, quick views, related products, loops and
 * mini-carts.
 */
export const PDP_EXCLUDED_CONTAINERS = [
  '.sticky-add-to-cart',
  '[class*="sticky-add-to-cart"]',
  '[class*="sticky_add_to_cart"]',
  '[id*="sticky-add-to-cart"]',
  '.owp-floating-bar',
  '[class*="quick-view"]',
  '[class*="quickview"]',
  '.related',
  '.upsells',
  '.up-sells',
  '.cross-sells',
  'ul.products',
  '.woocommerce-mini-cart',
].join(', ');

/**
 * Reports a failure that would otherwise be invisible.
 *
 * @param {string} context What was being attempted.
 * @param {unknown} err The rejection value.
 */
export function reportError(context, err) {
  window.console?.warn?.(`[gecx] ${context} failed:`, err);
}

/**
 * Calls fn for each element matching a selector, skipping invalid selectors.
 *
 * @param {string} selector CSS selector.
 * @param {function(Element): void} fn Callback per matched element.
 * @param {Document|Element} [root=document] Query root.
 */
export function queryEach(selector, fn, root = document) {
  let matches;
  try {
    matches = root.querySelectorAll(selector);
  } catch {
    return;
  }
  for (const el of matches) {
    fn(el);
  }
}

/**
 * Dispatches a bubbling, cancelable CustomEvent on document.body.
 *
 * @param {string} name Event name.
 * @param {Object} detail Event detail payload.
 */
export function dispatchBodyEvent(name, detail) {
  if (typeof CustomEvent !== 'function' || !document.body) {
    return;
  }
  document.body.dispatchEvent(
    new CustomEvent(name, {
      bubbles: true,
      cancelable: true,
      detail,
    })
  );
}

/**
 * Whether the chat panel is open, by the gecx-chat-open class the widget puts
 * on document.body from its own visibility state.
 *
 * The chat-messenger element is not a reliable signal here: it can be in the
 * page without its messenger-hidden class while the widget is still starting,
 * and binding then would set a session cookie for a visitor who never opened
 * the chat.
 *
 * @return {boolean}
 */
export function isChatOpen() {
  return Boolean(document.body?.classList.contains('gecx-chat-open'));
}

/**
 * Whether an element belongs to this plugin or the chat widget.
 *
 * @param {Element} el Candidate element.
 * @return {boolean}
 */
export function isOwnElement(el) {
  const tag = (el.tagName || '').toLowerCase();
  if (tag === 'chat-messenger' || tag.startsWith('gecx-')) {
    return true;
  }
  const className = typeof el.className === 'string' ? el.className : '';
  return /(^|\s)gecx-(nav-menu-item|mobile-header-button|floating-button-container|agent-button-slot)(\s|$)/.test(
    className
  );
}

/**
 * Whether an element is visible in the viewport layout.
 *
 * @param {?Element} el Candidate element.
 * @return {boolean}
 */
export function isElementVisible(el) {
  if (!el || typeof window.getComputedStyle !== 'function') {
    return false;
  }
  const style = window.getComputedStyle(el);
  if (style.display === 'none' || style.visibility === 'hidden') {
    return false;
  }
  const hasLayoutBox = el instanceof HTMLElement && Boolean(el.offsetWidth || el.offsetHeight);
  return hasLayoutBox || el.getClientRects().length > 0;
}

/**
 * Whether an ancestor that clips its overflow hides the element entirely,
 * as collapsed menus do (Storefront's handheld menu is `max-height: 0;
 * overflow: hidden`).
 *
 * @param {Element} el Candidate element.
 * @return {boolean}
 */
export function isClippedAway(el) {
  const box = el.getBoundingClientRect();
  let ancestor = el.parentElement;
  for (let depth = 0; ancestor && ancestor !== document.body && depth < 12; depth++) {
    const style = window.getComputedStyle(ancestor);
    if (style.overflowX !== 'visible' || style.overflowY !== 'visible') {
      const clip = ancestor.getBoundingClientRect();
      if (
        box.right <= clip.left ||
        box.left >= clip.right ||
        box.bottom <= clip.top ||
        box.top >= clip.bottom
      ) {
        return true;
      }
    }
    ancestor = ancestor.parentElement;
  }
  return false;
}

/**
 * Whether an element is laid out, not visibility:hidden, and at least partly
 * inside the viewport horizontally.
 *
 * @param {?Element} el Candidate element.
 * @param {boolean} [ignoreOwnVisibility=false] Judge visibility by the parent,
 *     so a launcher not yet revealed still counts when the page around it is visible.
 * @return {boolean}
 */
export function isOnScreen(el, ignoreOwnVisibility = false) {
  if (
    !el ||
    typeof el.getClientRects !== 'function' ||
    typeof window.getComputedStyle !== 'function'
  ) {
    return false;
  }
  const rects = el.getClientRects();
  if (!rects?.length) {
    return false;
  }
  const style = window.getComputedStyle(el);
  if (style.display === 'none') {
    return false;
  }
  const visibilityStyle =
    ignoreOwnVisibility && el.parentElement
      ? window.getComputedStyle(el.parentElement)
      : style;
  if (visibilityStyle.visibility === 'hidden') {
    return false;
  }
  const viewportWidth = window.innerWidth || document.documentElement?.clientWidth || 0;
  let onScreen = false;
  for (const rect of rects) {
    if (rect.right > 0 && (!viewportWidth || rect.left < viewportWidth)) {
      onScreen = true;
      break;
    }
  }
  return onScreen && !isClippedAway(el);
}

/**
 * Safely parses localized widget HTML into a freshly constructed custom element
 * matching expectedTagName, copying only non-event-handler attributes and
 * rejecting markup with unexpected tags or child elements.
 *
 * @param {string} html Localized markup string.
 * @param {string} expectedTagName Expected custom element tag name.
 * @return {?Element}
 */
export function createSafeWidgetElement(html, expectedTagName) {
  if (!html || typeof html !== 'string' || !expectedTagName) {
    return null;
  }
  const tpl = document.createElement('template');
  let rootSearch;
  if (tpl?.content) {
    tpl.innerHTML = html;
    rootSearch = tpl.content;
  } else {
    const scratch = document.createElement('div');
    scratch.innerHTML = html;
    rootSearch = scratch;
  }
  if (!rootSearch || typeof rootSearch.querySelector !== 'function') {
    return null;
  }
  if (rootSearch.querySelector('script, iframe, object, embed, svg, img, link, style')) {
    return null;
  }
  const tagLower = expectedTagName.toLowerCase();
  const parsed = rootSearch.querySelector(tagLower);
  if (!parsed || parsed.children?.length > 0) {
    return null;
  }
  const safeEl = document.createElement(tagLower);
  for (const attr of parsed.attributes || []) {
    if (!attr?.name) {
      continue;
    }
    const nameLower = attr.name.toLowerCase();
    if (nameLower.startsWith('on') || !/^[a-z0-9-]+$/.test(nameLower)) {
      continue;
    }
    safeEl.setAttribute(nameLower, attr.value);
  }
  return safeEl;
}
