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

interface GecxStorefrontMarkup {
  button?: string;
  prompts?: string;
  productPrompts?: string;
  [key: string]: string | undefined;
}

interface GecxCartRefreshConfig {
  nativeEvents?: boolean;
  legacyEvents?: boolean;
  badgeSelectors?: string[];
}

interface GecxStorefrontConfig {
  placement?: string;
  markup?: GecxStorefrontMarkup;
  isWidgetEnabled?: boolean | string;
  widgetScriptUrl?: string;
  shouldLoadWidget?: boolean | string;
  cartRestUrl?: string;
  authContextUrl?: string;
  sessionUrl?: string;
  cartSessionUrl?: string;
  isCart?: boolean | string;
  isCheckout?: boolean | string;
  isCartOrCheckout?: boolean | string;
  isPdp?: boolean | string;
  cartRefresh?: GecxCartRefreshConfig;
}

interface GecxCartStoreSelect {
  getCartData?: () => Record<string, unknown> | null | undefined;
}

interface GecxCartStoreDispatch {
  receiveCart: (cart: Record<string, unknown>) => void;
  setIsCartDataStale?: (isStale: boolean) => void;
  invalidateResolution?: (storeName: string, selectorName: string, args: unknown[]) => void;
}

interface GecxWpGlobal {
  data?: {
    select?: (storeName: string) => GecxCartStoreSelect | undefined;
    dispatch?: (storeName: string) => GecxCartStoreDispatch | undefined;
  };
  apiFetch?: {
    nonceMiddleware?: {
      nonce: string;
    };
  };
}

interface GecxJQueryCollection {
  trigger?: (eventType: string) => GecxJQueryCollection;
  on?: (
    events: string,
    selector: string,
    handler: (this: HTMLElement, event: Event, ...extraParameters: unknown[]) => void
  ) => GecxJQueryCollection;
}

type GecxJQuery = (selector: Document | HTMLElement | Element) => GecxJQueryCollection;

declare const gecxStorefrontConfig: GecxStorefrontConfig | undefined;

interface Window {
  gecxStorefrontConfig?: GecxStorefrontConfig;
  gecxInit?: () => void;
  gecxLoadWidget?: () => Promise<void>;
  wp?: GecxWpGlobal;
  jQuery?: GecxJQuery;
}

interface HTMLElementTagNameMap {
  'gecx-agent-button': HTMLElement;
  'gecx-suggested-prompts': HTMLElement;
  'gecx-price-history-link': HTMLElement;
  'gecx-woocommerce-chat-widget': HTMLElement;
  'chat-messenger': HTMLElement;
}

declare namespace JSX {
  interface Element {
    type: unknown;
    props: Record<string, unknown>;
    key: string | number | null;
  }

  interface IntrinsicElements {
    [elemName: string]: Record<string, unknown>;
  }
}

declare module 'react/jsx-runtime' {
  export const Fragment: unique symbol;
  export function jsx(type: unknown, props: Record<string, unknown>, key?: string): JSX.Element;
  export function jsxs(type: unknown, props: Record<string, unknown>, key?: string): JSX.Element;
}

declare module '@wordpress/block-editor' {
  export function InspectorControls(props: { children?: unknown }): JSX.Element;
  export function useBlockProps(props?: Record<string, unknown>): Record<string, unknown>;
}
