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

interface DelegatedListener {
  event: string;
  selector: string;
  handler: (this: HTMLElement, event: Event, ...extraParameters: unknown[]) => void;
}

type JQueryStub = GecxJQuery & {
  triggerOn: (el: HTMLElement, eventName: string, ...args: unknown[]) => void;
};

/**
 * Minimal jQuery delegation stub supporting `.on(events, selector, handler)`
 * and triggering handlers against a target element.
 */
function createJQueryStub(): JQueryStub {
  const listeners: DelegatedListener[] = [];
  const jQuery = ((target: Document | HTMLElement | Element): GecxJQueryCollection => {
    const collection: GecxJQueryCollection = {
      on(eventNames, selector, handler) {
        if (target === document) {
          for (const rawName of eventNames.split(/\s+/).filter(Boolean)) {
            listeners.push({
              event: rawName.split('.')[0],
              selector,
              handler,
            });
          }
        }
        return collection;
      },
    };
    return collection;
  }) as JQueryStub;

  jQuery.triggerOn = (el: HTMLElement, eventName: string, ...args: unknown[]) => {
    for (const listener of listeners) {
      if (listener.event === eventName && el.matches(listener.selector)) {
        listener.handler.call(el, new Event(eventName), ...args);
      }
    }
  };

  return jQuery;
}

describe('price-history variation sync', () => {
  beforeEach(() => {
    vi.resetModules();
    document.body.innerHTML = '';
    delete window.jQuery;
  });

  afterEach(() => {
    delete window.jQuery;
  });

  it('syncs initial default variation from matching main form and ignores excluded containers', async () => {
    document.body.innerHTML = `
      <div class="sticky-add-to-cart">
        <form class="variations_form" data-product_id="100">
          <input name="variation_id" value="999" />
        </form>
      </div>
      <div class="product">
        <form class="variations_form" data-product_id="100">
          <input name="variation_id" value="105" />
        </form>
        <gecx-price-history-link product-id="100"></gecx-price-history-link>
        <gecx-price-history-link product-id="200"></gecx-price-history-link>
      </div>
    `;

    const { initPriceHistoryVariationSync } = await import('../price-history.js');
    initPriceHistoryVariationSync();

    const link100 = document.querySelector('gecx-price-history-link[product-id="100"]');
    const link200 = document.querySelector('gecx-price-history-link[product-id="200"]');
    expect(link100?.getAttribute('variant-id')).toBe('105');
    expect(link200?.hasAttribute('variant-id')).toBe(false);
  });

  it('updates and clears variant-id on jQuery found_variation, reset_data, and hide_variation', async () => {
    const jq = createJQueryStub();
    window.jQuery = jq;

    document.body.innerHTML = `
      <div class="product">
        <form id="main-form" class="variations_form">
          <input name="product_id" value="42" />
          <input name="variation_id" value="" />
        </form>
        <gecx-price-history-link product-id="42"></gecx-price-history-link>
        <gecx-price-history-link product-id="99"></gecx-price-history-link>
      </div>
      <div class="related">
        <form id="related-form" class="variations_form" data-product_id="42"></form>
      </div>
    `;

    const { initPriceHistoryVariationSync } = await import('../price-history.js');
    initPriceHistoryVariationSync();

    const mainForm = document.getElementById('main-form');
    const relatedForm = document.getElementById('related-form');
    const link42 = document.querySelector('gecx-price-history-link[product-id="42"]');
    const link99 = document.querySelector('gecx-price-history-link[product-id="99"]');
    expect(mainForm).not.toBeNull();
    expect(relatedForm).not.toBeNull();

    // Valid variation updates only the matching product's link.
    jq.triggerOn(mainForm!, 'found_variation', { variation_id: 501.9 });
    expect(link42?.getAttribute('variant-id')).toBe('501');
    expect(link99?.hasAttribute('variant-id')).toBe(false);

    // Events from excluded containers are ignored.
    jq.triggerOn(relatedForm!, 'found_variation', { variation_id: 777 });
    expect(link42?.getAttribute('variant-id')).toBe('501');

    // reset_data clears variant-id.
    jq.triggerOn(mainForm!, 'reset_data');
    expect(link42?.hasAttribute('variant-id')).toBe(false);

    // hide_variation also clears variant-id.
    jq.triggerOn(mainForm!, 'found_variation', { variation_id: 502 });
    expect(link42?.getAttribute('variant-id')).toBe('502');
    jq.triggerOn(mainForm!, 'hide_variation');
    expect(link42?.hasAttribute('variant-id')).toBe(false);

    // Non-positive or invalid variation IDs clear variant-id.
    jq.triggerOn(mainForm!, 'found_variation', { variation_id: 503 });
    jq.triggerOn(mainForm!, 'found_variation', { variation_id: 0 });
    expect(link42?.hasAttribute('variant-id')).toBe(false);
  });

  it('re-reads default variation when jQuery becomes available on a later init call', async () => {
    document.body.innerHTML = `
      <form class="variations_form" data-product_id="77">
        <input name="variation_id" value="" />
      </form>
      <gecx-price-history-link product-id="77"></gecx-price-history-link>
    `;

    const { initPriceHistoryVariationSync } = await import('../price-history.js');
    // First init runs before jQuery loads and before WooCommerce fills default variation_id.
    initPriceHistoryVariationSync();
    const link = document.querySelector('gecx-price-history-link');
    expect(link?.hasAttribute('variant-id')).toBe(false);

    // jQuery arrives and WooCommerce populates default variation_id.
    window.jQuery = createJQueryStub();
    const variationInput = document.querySelector<HTMLInputElement>('input[name="variation_id"]');
    expect(variationInput).not.toBeNull();
    variationInput!.value = '888';

    initPriceHistoryVariationSync();
    expect(link?.getAttribute('variant-id')).toBe('888');
  });
});
