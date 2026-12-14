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
 * @fileoverview Consent-gated and interaction-deferred chat widget loader.
 */

import { getStorefrontConfig } from './config.js';
import { reportError } from './dom.js';

const DEFERRED_TRIGGER_SELECTOR = [
  'gecx-agent-button',
  'gecx-suggested-prompts',
  '.gecx-floating-button-container',
  '.gecx-nav-menu-item',
  '.gecx-mobile-header-button',
].join(', ');

/** @type {Promise<void> | null} */
let widgetScriptPromise = null;

/**
 * Dynamically loads the Google-hosted chat widget bundle when deferred by
 * consent gating (`gecx_should_load_widget` filter) or interaction-triggered
 * loading (`gecx_defer_widget_until_interaction` option).
 *
 * @return {Promise<void>}
 */
export function loadWidget() {
  if (widgetScriptPromise) {
    return widgetScriptPromise;
  }
  if (window.customElements?.get('gecx-woocommerce-chat-widget')) {
    widgetScriptPromise = Promise.resolve();
    return widgetScriptPromise;
  }
  const scriptUrl = getStorefrontConfig()?.widgetScriptUrl || '';
  if (!scriptUrl) {
    widgetScriptPromise = Promise.resolve();
    return widgetScriptPromise;
  }

  widgetScriptPromise = /** @type {Promise<void>} */ (
    new Promise((resolve, reject) => {
      const existing =
        document.getElementById('gecx-widget-script-js') ||
        document.querySelector(`script[src="${scriptUrl}"]`);
      if (existing) {
        resolve();
        return;
      }
      const script = document.createElement('script');
      script.id = 'gecx-widget-script-js';
      script.src = scriptUrl;
      script.async = true;
      script.onload = () => resolve();
      script.onerror = (err) => {
        widgetScriptPromise = null;
        reportError('widget script load', err);
        reject(err);
      };
      document.head.appendChild(script);
    })
  );

  return widgetScriptPromise;
}

/**
 * Exposes window.gecxLoadWidget and listens for consent/load custom events.
 */
export function initWidgetLoaderEvents() {
  const handleLoadWidgetEvent = () => {
    loadWidget().catch((err) => {
      reportError('widget load', err);
    });
  };
  window.gecxLoadWidget = loadWidget;
  window.addEventListener('gecx:consent-granted', handleLoadWidgetEvent);
  document.addEventListener('gecx:consent-granted', handleLoadWidgetEvent);
  window.addEventListener('gecx-load-widget', handleLoadWidgetEvent);
  document.addEventListener('gecx-load-widget', handleLoadWidgetEvent);
}

/**
 * Defers loading the widget script until the shopper clicks or activates a
 * launcher or prompts element.
 */
export function initDeferredWidgetListeners() {
  const config = getStorefrontConfig();
  // wp_localize_script() casts top-level scalars to strings, so PHP false
  // arrives as "". Accept both, and "0", so deferred loading actually defers.
  const deferred =
    config !== null &&
    (config.shouldLoadWidget === false ||
      config.shouldLoadWidget === '' ||
      config.shouldLoadWidget === '0');
  if (!deferred) {
    return;
  }

  /** @param {Event} e */
  const onDeferredInteraction = (e) => {
    const eventTarget = /** @type {?Element} */ (e.target);
    const target = eventTarget?.closest?.(DEFERRED_TRIGGER_SELECTOR) ?? null;
    if (!target) {
      return;
    }
    if (e.type === 'keydown') {
      const keyEvent = /** @type {KeyboardEvent} */ (e);
      const isEnter = keyEvent.key === 'Enter';
      const isSpace = keyEvent.key === ' ' || keyEvent.key === 'Spacebar';
      if (!isEnter && !isSpace) {
        return;
      }
      if (isSpace) {
        e.preventDefault?.();
      }
    }
    document.removeEventListener('click', onDeferredInteraction, true);
    document.removeEventListener('keydown', onDeferredInteraction, true);
    loadWidget()
      .then(() => {
        const btn = /** @type {?HTMLElement} */ (
          target.matches('gecx-agent-button')
            ? target
            : target.querySelector('gecx-agent-button')
        );
        if (typeof btn?.click === 'function') {
          setTimeout(() => {
            btn.click();
          }, 50);
        }
      })
      .catch(() => {
        document.addEventListener('click', onDeferredInteraction, true);
        document.addEventListener('keydown', onDeferredInteraction, true);
      });
  };

  document.addEventListener('click', onDeferredInteraction, true);
  document.addEventListener('keydown', onDeferredInteraction, true);
}
