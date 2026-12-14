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
 * @fileoverview Launcher (desktop nav, mobile header, floating fallback) and
 *     PDP suggested prompts placement across classic, block, and builder themes.
 */

import {
  getConfigMarkup,
  getStorefrontConfig,
  isOnRenderedPage,
  pageShowsProduct,
} from './config.js';
import {
  FOOTER_SELECTOR,
  PDP_EXCLUDED_CONTAINERS,
  createSafeWidgetElement,
  isChatOpen,
  isElementVisible,
  isOnScreen,
  queryEach,
} from './dom.js';
import { isFallbackSuppressedDuringClose, markChatOpenForLauncher } from './layout.js';

/** Mobile navigation toggles, most specific first. */
const MOBILE_TOGGLE_SELECTORS = [
  // Block themes (FSE)
  '.wp-block-navigation__responsive-container-open',
  // Accessible toggles inside semantic or builder headers
  'header button[aria-label*="menu" i]',
  'header button[aria-controls*="nav" i]',
  'header button[aria-controls*="menu" i]',
  'header a[aria-label*="menu" i]',
  'header [role="button"][aria-label*="menu" i]',
  '[data-elementor-type="header"] button[aria-label*="menu" i]',
  '.elementor-location-header button[aria-label*="menu" i]',
  '[data-elementor-type="header"] [role="button"][aria-label*="menu" i]',
  '.elementor-location-header [role="button"][aria-label*="menu" i]',
  // Frameworks and popular themes
  '.navbar-toggle',
  '.navbar-toggler',
  '.off-canvas-toggle',
  '.menu-toggle',
  '.menu-toggle-open',
  '.mobile-menu-toggle',
  '.elementor-menu-toggle',
  '.mega-menu-toggle .mega-toggle-animated',
  '.mega-menu-toggle button',
  '#et_mobile_nav_menu',
  '[data-toggle="offcanvas"]',
  // Flatsome
  '[data-open="#main-menu"]',
  // Avada
  '.awb-menu__m-toggle',
  '.fusion-mobile-nav-button',
  // OceanWP
  '.oceanwp-mobile-menu-icon a',
  // Blocksy
  '.ct-header-trigger',
  // Woodmart
  '.wd-header-mobile-nav a',
];

const MOBILE_CART_SELECTORS = [
  'header .wc-block-mini-cart',
  'header .header-cart',
  'header .cart-contents',
  '[data-elementor-type="header"] .elementor-menu-cart__toggle_button',
  '.elementor-location-header .elementor-menu-cart__toggle_button',
];

/** Top-level navigation menu lists inside semantic and page builder headers. */
const HEADER_MENU_LIST_SELECTORS = [
  'header nav ul',
  '[data-elementor-type="header"] nav ul',
  '.elementor-location-header nav ul',
  'nav.main-navigation ul',
  'nav.primary-navigation ul',
  'nav.elementor-nav-menu--main ul',
  '#site-navigation ul',
  'header .wp-block-navigation__container',
  '[data-elementor-type="header"] .wp-block-navigation__container',
  '.elementor-location-header .wp-block-navigation__container',
  'header .nav-menu',
  '[data-elementor-type="header"] .nav-menu',
  '.elementor-location-header .nav-menu',
  'header ul.menu',
  '[data-elementor-type="header"] ul.menu',
  '.elementor-location-header ul.menu',
  '.mega-menu-wrap > ul.mega-menu',
  'ul.max-mega-menu',
].join(', ');

/** Header columns that may be too narrow to hold both a toggle and pill inline. */
const MOBILE_HEADER_COLUMN_SELECTORS = '.elementor-column, .e-con, [class*="col-"]';

/** Full-width header containers that can hold a centered launcher row. */
const MOBILE_HEADER_ROW_CONTAINER_SELECTORS = [
  '.elementor-top-section',
  '.e-con-full',
  'header',
  '[data-elementor-type="header"]',
  '.elementor-location-header',
  '.site-header',
  '#masthead',
  '[role="banner"]',
].join(', ');

const NARROW_HEADER_COLUMN_MAX_VIEWPORT_RATIO = 0.5;

/** Add-to-cart forms and summaries to place PDP prompts after, most specific first. */
const PDP_TARGET_SELECTORS = [
  '.summary.entry-summary form.cart',
  '.single-product-summary form.cart',
  '.elementor-widget-woocommerce-product-add-to-cart',
  '.et_pb_wc_add_to_cart',
  '.wp-block-woocommerce-add-to-cart-form',
  '.brxe-product-add-to-cart',
  '.fusion-woo-cart',
  '.oxy-product-cart-button',
  'form.cart',
  '.summary.entry-summary',
  '.single-product-summary',
  '.wp-block-woocommerce-product-summary',
];

const PRODUCT_SCOPE_SELECTORS = [
  'div.product[id^="product-"]',
  '.wp-block-woocommerce-single-product',
  'main',
  '#main',
];

/**
 * Whether the chat widget itself is temporarily hiding a launcher.
 *
 * @param {Element} button Launcher element.
 * @return {boolean}
 */
function isHiddenByWidget(button) {
  return button.classList.contains('gecx-hidden') || button.hasAttribute('data-gecx-mobile-hidden');
}

/**
 * Whether the widget has not revealed this launcher yet.
 *
 * @param {Element} button Launcher element.
 * @return {boolean}
 */
function isAwaitingReveal(button) {
  return !button.classList.contains('visible') && button.getAttribute('entry-type') !== 'persistent';
}

/**
 * Wraps the launcher in a container element built from the localized markup.
 *
 * @param {string} tagName Container tag name.
 * @param {string} className Container class list.
 * @return {?HTMLElement}
 */
function createLauncherContainer(tagName, className) {
  const cfg = getStorefrontConfig();
  const btnEl = createSafeWidgetElement(getConfigMarkup(cfg, 'button'), 'gecx-agent-button');
  if (!btnEl) {
    return null;
  }
  const container = document.createElement(tagName);
  container.className = className;
  container.appendChild(btnEl);
  return container;
}

/**
 * Removes launcher menu items that landed inside a site footer.
 */
export function removeFooterNavItems() {
  queryEach('.gecx-nav-menu-item', (item) => {
    if (item.closest?.(FOOTER_SELECTOR)) {
      item.remove();
    }
  });
}

/**
 * Finds the header menu list most likely to be the main navigation.
 *
 * @return {?Element}
 */
function findHeaderMenuList() {
  let best = null;
  let bestScore = -1;
  queryEach(HEADER_MENU_LIST_SELECTORS, (list) => {
    if (
      list.closest('.sub-menu, .children, .dropdown-menu, .mega-sub-menu, .elementor-nav-menu--dropdown') ||
      list.parentElement?.closest('li') ||
      list.closest(FOOTER_SELECTOR)
    ) {
      return;
    }
    let items = 0;
    for (const child of list.children || []) {
      if (child.tagName === 'LI') {
        items++;
      }
    }
    const score = items + (isOnScreen(list) ? 1000 : 0);
    if (score > bestScore) {
      best = list;
      bestScore = score;
    }
  });
  return best;
}

/**
 * Client-side fallback for desktop navigation menu placement.
 */
export function initNavPlacement() {
  const cfg = getStorefrontConfig();
  if (!cfg?.isWidgetEnabled || cfg.placement !== 'nav_menu' || !getConfigMarkup(cfg, 'button')) {
    return;
  }
  if (document.querySelector('.gecx-nav-menu-item')) {
    return;
  }

  const navContainer = findHeaderMenuList();
  if (navContainer) {
    const li = createLauncherContainer('li', 'menu-item gecx-nav-menu-item wp-block-navigation-item');
    if (li) {
      navContainer.appendChild(li);
    }
  }
}

/**
 * Finds the theme's visible mobile navigation toggle or small-screen cart anchor.
 *
 * @return {?Element}
 */
function findMobileHeaderAnchor() {
  for (const selector of MOBILE_TOGGLE_SELECTORS) {
    /** @type {Element | null} */
    let found = null;
    queryEach(selector, (el) => {
      if (!found && !el.closest(FOOTER_SELECTOR) && isElementVisible(el) && isOnScreen(el)) {
        found = el;
      }
    });
    if (found) {
      return found;
    }
  }

  if (window.innerWidth < 768) {
    for (const selector of MOBILE_CART_SELECTORS) {
      /** @type {Element | null} */
      let found = null;
      queryEach(selector, (el) => {
        if (!found && isElementVisible(el)) {
          found = el;
        }
      });
      if (found) {
        return found;
      }
    }
  }

  return null;
}

/**
 * Finds a full-width header container when a narrow mobile column cannot fit
 * both the hamburger toggle and launcher pill side by side.
 *
 * @param {Element} anchor Mobile toggle anchor.
 * @return {?Element}
 */
function findMobileHeaderRowContainer(anchor) {
  if (typeof anchor.closest !== 'function') {
    return null;
  }
  const col = anchor.closest(MOBILE_HEADER_COLUMN_SELECTORS);
  if (
    !col ||
    typeof col.getBoundingClientRect !== 'function' ||
    typeof anchor.getBoundingClientRect !== 'function'
  ) {
    return null;
  }
  const viewportWidth = window.innerWidth || 0;
  const colRect = col.getBoundingClientRect();
  if (
    colRect.width <= 0 ||
    !viewportWidth ||
    colRect.width >= viewportWidth * NARROW_HEADER_COLUMN_MAX_VIEWPORT_RATIO
  ) {
    return null;
  }
  const anchorRect = anchor.getBoundingClientRect();
  if (colRect.width - anchorRect.width >= 56) {
    return null;
  }
  return anchor.closest(MOBILE_HEADER_ROW_CONTAINER_SELECTORS);
}

/**
 * Falls back to a floating launcher when no other launcher is on screen.
 */
export function ensureVisibleLauncher() {
  const cfg = getStorefrontConfig();
  if (!cfg?.isWidgetEnabled || cfg.placement !== 'nav_menu' || !document.body) {
    return;
  }
  if (isChatOpen()) {
    markChatOpenForLauncher();
    return;
  }

  let fallback = document.querySelector('.gecx-launcher-fallback');
  let visible = false;
  let hiddenByWidget = false;
  queryEach('gecx-agent-button', (button) => {
    if (fallback?.contains(button)) {
      return;
    }
    if (isHiddenByWidget(button)) {
      hiddenByWidget = true;
    } else if (!visible && isOnScreen(button, isAwaitingReveal(button))) {
      visible = true;
    }
  });

  if (visible || hiddenByWidget) {
    if (fallback) {
      /** @type {HTMLElement} */ (fallback).style.display = 'none';
    }
    return;
  }
  if (isFallbackSuppressedDuringClose()) {
    return;
  }
  if (!fallback) {
    fallback = createLauncherContainer(
      'div',
      'gecx-mobile-header-button gecx-mobile-header-button--floating gecx-launcher-fallback'
    );
    if (!fallback) {
      return;
    }
    document.body.appendChild(fallback);
  }
  /** @type {HTMLElement} */ (fallback).style.removeProperty('display');
}

/**
 * Places the launcher beside the visible mobile hamburger, or leaves it in the
 * desktop menu otherwise, then guarantees a visible fallback launcher.
 */
export function initMobileHeaderPlacement() {
  const cfg = getStorefrontConfig();
  if (!cfg?.isWidgetEnabled || cfg.placement !== 'nav_menu') {
    return;
  }

  const anchor = findMobileHeaderAnchor();
  let mobileButton = document.querySelector(
    '.gecx-mobile-header-button:not(.gecx-mobile-header-button--floating)'
  );
  const navItems = document.querySelectorAll('.gecx-nav-menu-item');

  if (anchor?.parentNode) {
    if (!mobileButton) {
      mobileButton = createLauncherContainer('div', 'gecx-mobile-header-button');
    }
    if (mobileButton) {
      const mobileButtonEl = /** @type {HTMLElement} */ (mobileButton);
      mobileButtonEl.style.removeProperty('display');
      let rowContainer = findMobileHeaderRowContainer(anchor);
      if (!rowContainer) {
        mobileButtonEl.classList.remove('gecx-mobile-header-button--row');
        if (mobileButtonEl.nextSibling !== anchor) {
          anchor.parentNode.insertBefore(mobileButtonEl, anchor);
        }
        // Move to a centered row if the rendered button still overflows a narrow column.
        const col = anchor.closest?.(MOBILE_HEADER_COLUMN_SELECTORS) ?? null;
        if (
          typeof col?.getBoundingClientRect === 'function' &&
          typeof mobileButtonEl.getBoundingClientRect === 'function'
        ) {
          const colRect = col.getBoundingClientRect();
          const btnRect = mobileButtonEl.getBoundingClientRect();
          const anchorRect = anchor.getBoundingClientRect();
          if (
            colRect.width > 0 &&
            colRect.width < (window.innerWidth || 0) * NARROW_HEADER_COLUMN_MAX_VIEWPORT_RATIO &&
            btnRect.width > 0 &&
            (Math.max(btnRect.right, anchorRect.right) > colRect.right + 4 ||
              Math.min(btnRect.left, anchorRect.left) < colRect.left - 4)
          ) {
            rowContainer = anchor.closest(MOBILE_HEADER_ROW_CONTAINER_SELECTORS);
          }
        }
      }
      if (rowContainer) {
        mobileButtonEl.classList.add('gecx-mobile-header-button--row');
        if (mobileButtonEl.parentNode !== rowContainer) {
          rowContainer.appendChild(mobileButtonEl);
        }
      }
    }
    for (const item of navItems) {
      /** @type {HTMLElement} */ (item).style.setProperty('display', 'none', 'important');
    }
  } else {
    if (mobileButton) {
      /** @type {HTMLElement} */ (mobileButton).style.display = 'none';
    }
    for (const item of navItems) {
      /** @type {HTMLElement} */ (item).style.removeProperty('display');
    }
  }

  ensureVisibleLauncher();
}

/**
 * Finds the main product container to scope PDP prompt placement.
 *
 * @return {Document|Element}
 */
function findProductScope() {
  for (const selector of PRODUCT_SCOPE_SELECTORS) {
    /** @type {Element | null} */
    let found = null;
    queryEach(selector, (el) => {
      if (!found && !el.closest(PDP_EXCLUDED_CONTAINERS)) {
        found = el;
      }
    });
    if (found) {
      return found;
    }
  }
  return document;
}

/**
 * Finds the first PDP target element matching PDP_TARGET_SELECTORS outside
 * excluded containers.
 *
 * @param {Document|Element} scope Query root.
 * @return {?Element}
 */
function findPdpTarget(scope) {
  for (const selector of PDP_TARGET_SELECTORS) {
    /** @type {Element | null} */
    let found = null;
    queryEach(
      selector,
      (el) => {
        if (!found && !el.closest(PDP_EXCLUDED_CONTAINERS)) {
          found = el;
        }
      },
      scope
    );
    if (found) {
      return found;
    }
  }
  return null;
}

/**
 * Client-side fallback for PDP suggested prompts placement on page builders
 * and non-standard templates.
 */
export function initPdpPlacement() {
  const cfg = getStorefrontConfig();
  if (!cfg?.isWidgetEnabled || !getConfigMarkup(cfg, 'prompts') || !pageShowsProduct(cfg)) {
    return;
  }
  if (document.querySelector('gecx-suggested-prompts')) {
    return;
  }

  const pdpTarget = findPdpTarget(findProductScope());
  if (!pdpTarget) {
    return;
  }

  // Product-specific prompt overrides only apply to the initially rendered page.
  const productPrompts = getConfigMarkup(cfg, 'productPrompts');
  const promptsHtml =
    productPrompts && isOnRenderedPage() ? productPrompts : getConfigMarkup(cfg, 'prompts');
  const promptsEl = createSafeWidgetElement(promptsHtml, 'gecx-suggested-prompts');
  if (promptsEl) {
    if (typeof pdpTarget.insertAdjacentElement === 'function') {
      pdpTarget.insertAdjacentElement('afterend', promptsEl);
    } else if (pdpTarget.parentNode) {
      pdpTarget.parentNode.insertBefore(promptsEl, pdpTarget.nextSibling);
    }
  }
}
