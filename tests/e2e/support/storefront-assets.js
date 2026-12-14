/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Storefront CSS and markup fixtures for static browser placement tests.
 */
const fs = require('fs');
const path = require('path');

const ROOT = path.join(__dirname, '..', '..', '..');

const themeCss = fs.readFileSync(path.join(ROOT, 'assets/css/theme.css'), 'utf8');
const storefrontCss = fs.readFileSync(path.join(ROOT, 'assets/css/storefront.css'), 'utf8');

const buttonHtml = '<gecx-agent-button display-style="responsive" collapse-to="short-label" preset-icon="button_magic" enable-shimmer="true" hide-chat-bubble short-label="Shop"></gecx-agent-button>';

const pdpPromptsHtml = `
<!-- Start Gemini Enterprise for CX WooCommerce Suggested Prompts -->
<gecx-suggested-prompts chat-widget-selector="gecx-woocommerce-chat-widget" direction="row" show-input enable-shimmer branding="none">
</gecx-suggested-prompts>
<!-- End Gemini Enterprise for CX WooCommerce Suggested Prompts -->
`;

const floatingStyles = {
  bottom_center: 'position: fixed; bottom: calc(24px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 50%; transform: translateX(-50%); z-index: 999999;',
  bottom_left: 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 20px; z-index: 999999;',
  bottom_right: 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); right: 20px; z-index: 999999;',
  center_left: 'position: fixed; top: 50%; left: 0; transform: translateY(-50%); z-index: 999999;',
  center_right: 'position: fixed; top: 50%; right: 0; transform: translateY(-50%); z-index: 999999;',
};

module.exports = {
  css: `${themeCss}\n${storefrontCss}`,
  buttonHtml,
  pdpPromptsHtml,
  floatingStyles,
};

