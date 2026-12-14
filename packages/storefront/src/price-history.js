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
 * @fileoverview Syncs `<gecx-price-history-link>` with WooCommerce variation selection.
 */

import { PDP_EXCLUDED_CONTAINERS, queryEach } from './dom.js';

let jqueryVariationListenersBound = false;
const priceHistoryLinksSeen = new WeakSet();

/**
 * The product ID a variations form belongs to.
 *
 * @param {?Element} form Variation form element.
 * @return {string}
 */
function getVariationFormProductId(form) {
  if (!form || typeof form.getAttribute !== 'function') {
    return '';
  }
  const fromData = form.getAttribute('data-product_id');
  if (fromData) {
    return fromData;
  }
  const input = /** @type {?HTMLInputElement} */ (form.querySelector('input[name="product_id"]'));
  return input?.value || '';
}

/**
 * Updates `variant-id` on `<gecx-price-history-link>` elements matching the
 * variation form's product ID.
 *
 * @param {?Element} form Variation form element.
 * @param {unknown} rawVariationId Selected variation ID or empty.
 */
function syncPriceHistoryVariant(form, rawVariationId) {
  const parsed = Number(rawVariationId);
  const variantId = !Number.isNaN(parsed) && parsed > 0 ? String(Math.floor(parsed)) : '';
  const formProductId = getVariationFormProductId(form);

  queryEach('gecx-price-history-link', (link) => {
    if (formProductId && link.getAttribute('product-id') !== formProductId) {
      return;
    }
    if (variantId) {
      if (link.getAttribute('variant-id') !== variantId) {
        link.setAttribute('variant-id', variantId);
      }
    } else if (link.hasAttribute('variant-id')) {
      link.removeAttribute('variant-id');
    }
  });
}

/**
 * Whether a variations form belongs to the main product rather than a sticky
 * bar, quick view, or product list.
 *
 * @param {?Element} form Variation form element.
 * @return {boolean}
 */
function isMainVariationForm(form) {
  return Boolean(form && !form.closest?.(PDP_EXCLUDED_CONTAINERS));
}

/**
 * Syncs `<gecx-price-history-link>` with WooCommerce variation selection.
 *
 * WooCommerce's `add-to-cart-variation.js` fires `found_variation`,
 * `reset_data`, and `hide_variation` via jQuery `.trigger()`, which does not
 * dispatch native DOM events, so those listeners must bind through jQuery when
 * present.
 */
export function initPriceHistoryVariationSync() {
  if (!document.querySelector('gecx-price-history-link')) {
    return;
  }

  let justBound = false;
  const $doc = window.jQuery?.(document);
  if (!jqueryVariationListenersBound && typeof $doc?.on === 'function') {
    jqueryVariationListenersBound = true;
    justBound = true;

    // Bound to document rather than <body>, which pjax-style navigation can replace.
    $doc.on('found_variation.gecx', 'form.variations_form', function (_event, variation) {
      if (!isMainVariationForm(this)) {
        return;
      }
      const variationId =
        variation && typeof variation === 'object' && 'variation_id' in variation
          ? variation.variation_id
          : '';
      syncPriceHistoryVariant(this, variationId || '');
    });

    // hide_variation is triggered on .single_variation and bubbles to the form.
    $doc.on('reset_data.gecx hide_variation.gecx', 'form.variations_form', function () {
      if (!isMainVariationForm(this)) {
        return;
      }
      syncPriceHistoryVariant(this, '');
    });
  }

  // When jQuery arrives after this script, WooCommerce can select the default
  // variation before the handlers above exist, so re-read once they are bound.
  queryEach('gecx-price-history-link', (link) => {
    if (priceHistoryLinksSeen.has(link) && !justBound) {
      return;
    }
    priceHistoryLinksSeen.add(link);
    const productId = link.getAttribute('product-id');
    for (const form of document.querySelectorAll('form.variations_form')) {
      if (!isMainVariationForm(form) || getVariationFormProductId(form) !== productId) {
        continue;
      }
      const input = /** @type {?HTMLInputElement} */ (
        form.querySelector('input[name="variation_id"]')
      );
      if (input && Number(input.value) > 0) {
        syncPriceHistoryVariant(form, input.value);
        break;
      }
    }
  });
}
