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
 * @fileoverview Gemini Enterprise for CX Admin JS
 */

import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

const BUTTON_CONFIG_INPUT_SELECTOR = '#gecx_button_label, #gecx_button_short_label';
const BUTTON_CONFIG_CHANGE_SELECTOR = [
  'input[name="gecx_button_placement"]',
  '#gecx_button_floating_position',
  '#gecx_nav_menu_target',
  '#gecx_button_display_style',
  '#gecx_button_label',
  '#gecx_button_short_label',
  '#gecx_button_enable_shimmer',
].join(', ');

const STATUS_COLOR_ACTIVE = '#46b450';
const STATUS_COLOR_INACTIVE = '#787c82';
const SAVED_INDICATOR_VISIBLE_MS = 1700;

let buttonConfigDebounceTimer = null;
let savedIndicatorTimer = null;

/**
 * Shows or hides an element by ID while preserving its CSS display value.
 *
 * @param {string} id Element ID.
 * @param {boolean} visible Whether the element should be visible.
 */
function setElementVisible(id, visible) {
  const el = document.getElementById(id);
  if (el) {
    el.style.display = visible ? '' : 'none';
  }
}

/**
 * Updates dependent settings and the status badge to reflect widget enablement.
 *
 * @param {boolean} isEnabled Whether the storefront chat widget is enabled.
 */
function updateAgentStatusUI(isEnabled) {
  for (const id of ['gecx_pdp_prompts_enabled', 'gecx_price_history_link_enabled']) {
    const input = document.getElementById(id);
    if (input) {
      input.disabled = !isEnabled;
    }
  }

  const indicator = document.getElementById('gecx-status-indicator');
  if (indicator) {
    indicator.style.backgroundColor = isEnabled ? STATUS_COLOR_ACTIVE : STATUS_COLOR_INACTIVE;
  }

  const statusText = document.getElementById('gecx-status-text');
  if (statusText) {
    statusText.textContent = isEnabled
      ? __('Connection Status: Active', 'gemini-enterprise-for-cx')
      : __('Connection Status: Inactive', 'gemini-enterprise-for-cx');
  }
}

/**
 * Renders a dismissible WordPress admin notice on the settings page.
 *
 * @param {string} type WordPress notice type (e.g. 'error', 'success').
 * @param {string} message Plain-text message to display.
 */
function showNotice(type, message) {
  const noticeEl = document.createElement('div');
  noticeEl.className = `notice notice-${type || 'error'} is-dismissible`;
  noticeEl.style.marginTop = '15px';

  const pEl = document.createElement('p');
  pEl.textContent = message;
  noticeEl.appendChild(pEl);

  const dismissBtn = document.createElement('button');
  dismissBtn.type = 'button';
  dismissBtn.className = 'notice-dismiss';
  const srText = document.createElement('span');
  srText.className = 'screen-reader-text';
  srText.textContent = __('Dismiss this notice.', 'gemini-enterprise-for-cx');
  dismissBtn.appendChild(srText);
  dismissBtn.addEventListener('click', () => noticeEl.remove());
  noticeEl.appendChild(dismissBtn);

  const container = document.getElementById('gecx-admin-notices');
  if (container) {
    container.replaceChildren(noticeEl);
  } else {
    document.querySelector('.wrap > h1')?.after(noticeEl);
  }
}

/**
 * Briefly shows the "Saved" confirmation indicator next to Launcher settings.
 */
function showSavedIndicator() {
  const indicator = document.getElementById('gecx-button-config-saved');
  if (!indicator) {
    return;
  }

  clearTimeout(savedIndicatorTimer);
  indicator.classList.add('is-visible');
  savedIndicatorTimer = setTimeout(() => {
    indicator.classList.remove('is-visible');
  }, SAVED_INDICATOR_VISIBLE_MS);
}

/**
 * Saves an integer boolean checkbox setting and reverts the checkbox on failure.
 *
 * @param {HTMLInputElement} checkbox Checkbox element that changed.
 * @param {string} settingKey REST settings key.
 * @param {string} errorMessage Notice shown if the request fails.
 * @param {string} logMessage Console error prefix.
 */
async function saveToggleSetting(checkbox, settingKey, errorMessage, logMessage) {
  const isChecked = checkbox.checked;
  try {
    await apiFetch({
      path: '/wp/v2/settings',
      method: 'POST',
      data: {
        [settingKey]: isChecked ? 1 : 0,
      },
    });
  } catch (err) {
    console.error(logMessage, err);
    checkbox.checked = !isChecked;
    showNotice('error', errorMessage);
  }
}

/**
 * Saves the Launcher Placement & Appearance settings via the WP Settings REST API.
 */
async function saveButtonConfig() {
  const placement =
    document.querySelector('input[name="gecx_button_placement"]:checked')?.value || 'nav_menu';
  const floatingPos =
    document.getElementById('gecx_button_floating_position')?.value || 'bottom_center';
  const displayStyle =
    document.getElementById('gecx_button_display_style')?.value || 'responsive';
  const label = document.getElementById('gecx_button_label')?.value || '';
  const shortLabel = document.getElementById('gecx_button_short_label')?.value || '';
  const enableShimmer = document.getElementById('gecx_button_enable_shimmer')?.checked ? 1 : 0;
  const navMenuTarget = document.getElementById('gecx_nav_menu_target')?.value || '';

  try {
    await apiFetch({
      path: '/wp/v2/settings',
      method: 'POST',
      data: {
        gecx_button_placement: placement,
        gecx_floating_position: floatingPos,
        gecx_button_display_style: displayStyle,
        gecx_button_label: label,
        gecx_button_short_label: shortLabel,
        gecx_button_enable_shimmer: enableShimmer,
        gecx_nav_menu_target: navMenuTarget,
      },
    });
    showSavedIndicator();
  } catch (err) {
    console.error('Error saving launcher button config:', err);
  }
}

/**
 * Handles the storefront chat widget toggle with optimistic UI and rollback.
 *
 * @param {HTMLInputElement} checkbox The `#gecx_agent_enabled` checkbox.
 */
async function handleAgentEnabledChange(checkbox) {
  const isChecked = checkbox.checked;
  updateAgentStatusUI(isChecked);

  try {
    await apiFetch({
      path: '/wp/v2/settings',
      method: 'POST',
      data: {
        gecx_agent_enabled: isChecked ? 1 : 0,
      },
    });
  } catch (err) {
    console.error('Error toggling GECX embed:', err);
    const revertedState = !isChecked;
    checkbox.checked = revertedState;
    updateAgentStatusUI(revertedState);
    showNotice(
      'error',
      __('Failed to update storefront chat widget status. Please try again.', 'gemini-enterprise-for-cx')
    );
  }
}

/**
 * Handles the Disconnect Agent button click.
 *
 * @param {HTMLButtonElement} button The `#gecx-unlink-agent-btn` button.
 */
async function handleUnlinkAgent(button) {
  if (
    !window.confirm(
      __('Are you sure you want to disconnect this Gemini agent from your store?', 'gemini-enterprise-for-cx')
    )
  ) {
    return;
  }

  button.disabled = true;
  button.textContent = __('Disconnecting…', 'gemini-enterprise-for-cx');

  try {
    const res = await apiFetch({
      path: '/gecx/v1/unlink-agent',
      method: 'POST',
    });

    if (res?.success) {
      window.location.href = `${window.location.pathname}?page=gemini-enterprise-for-cx`;
      return;
    }

    showNotice(
      'error',
      res?.message || __('Failed to disconnect agent. Please try again.', 'gemini-enterprise-for-cx')
    );
    button.disabled = false;
    button.textContent = __('Disconnect Agent', 'gemini-enterprise-for-cx');
  } catch (err) {
    showNotice(
      'error',
      err?.message || __('Error disconnecting agent.', 'gemini-enterprise-for-cx')
    );
    button.disabled = false;
    button.textContent = __('Disconnect Agent', 'gemini-enterprise-for-cx');
  }
}

/**
 * Handles clicks on the WordPress.org review prompt actions.
 *
 * The server stores the answer and decides whether the prompt shows again;
 * this only hides the notice once the request succeeds.
 *
 * @param {HTMLElement} button Clicked `[data-gecx-review-action]` element.
 */
async function handleReviewPromptAction(button) {
  if (button.getAttribute('aria-disabled') === 'true') {
    return;
  }

  const prompt = button.closest('#gecx-review-prompt');
  const buttons = prompt ? Array.from(prompt.querySelectorAll('[data-gecx-review-action]')) : [];

  // A "Leave a review" link opens WordPress.org in a new tab and keeps
  // working when the request fails, so the click is never cancelled.
  for (const el of buttons) {
    if ('disabled' in el) {
      el.disabled = true;
    }
    el.setAttribute('aria-disabled', 'true');
  }

  try {
    await apiFetch({
      path: '/gecx/v1/review-prompt',
      method: 'POST',
      data: {
        action: button.dataset.gecxReviewAction,
      },
    });
    prompt?.remove();
  } catch (err) {
    console.error('Error saving review prompt answer:', err);
    for (const el of buttons) {
      if ('disabled' in el) {
        el.disabled = false;
      }
      el.removeAttribute('aria-disabled');
    }
    showNotice('error', __('Failed to save your answer. Please try again.', 'gemini-enterprise-for-cx'));
  }
}

document.addEventListener('change', (event) => {
  const { target } = event;
  if (!(target instanceof Element)) {
    return;
  }

  if (target.id === 'gecx_agent_enabled') {
    handleAgentEnabledChange(target);
    return;
  }

  if (target.id === 'gecx_pdp_prompts_enabled') {
    saveToggleSetting(
      target,
      'gecx_pdp_prompts_enabled',
      __('Failed to update suggested prompts status. Please try again.', 'gemini-enterprise-for-cx'),
      'Error saving PDP prompts toggle state:'
    );
    return;
  }

  if (target.id === 'gecx_price_history_link_enabled') {
    saveToggleSetting(
      target,
      'gecx_price_history_link_enabled',
      __('Failed to update the price history link setting. Please try again.', 'gemini-enterprise-for-cx'),
      'Error saving price history link toggle state:'
    );
    return;
  }

  if (target.matches('input[name="gecx_button_placement"]')) {
    setElementVisible('gecx_floating_position_row', target.value === 'floating');
    setElementVisible('gecx_nav_menu_target_row', target.value === 'nav_menu');
    setElementVisible('gecx-manual-placement-tip', target.value === 'manual');
  }

  if (target.matches(BUTTON_CONFIG_CHANGE_SELECTOR)) {
    clearTimeout(buttonConfigDebounceTimer);
    saveButtonConfig();
  }
});

document.addEventListener('input', (event) => {
  const { target } = event;
  if (!(target instanceof Element) || !target.matches(BUTTON_CONFIG_INPUT_SELECTOR)) {
    return;
  }

  clearTimeout(buttonConfigDebounceTimer);
  buttonConfigDebounceTimer = setTimeout(saveButtonConfig, 400);
});

document.addEventListener('keydown', (event) => {
  if (event.key !== 'Escape' || !(event.target instanceof Element)) {
    return;
  }

  const infoTip = event.target.closest('.gecx-info-tip');
  if (infoTip instanceof HTMLElement) {
    infoTip.blur();
  }
});

document.addEventListener('click', (event) => {
  const { target } = event;
  if (!(target instanceof Element)) {
    return;
  }

  const unlinkBtn = target.closest('#gecx-unlink-agent-btn');
  if (unlinkBtn) {
    event.preventDefault();
    handleUnlinkAgent(unlinkBtn);
    return;
  }

  const reviewBtn = target.closest('#gecx-review-prompt [data-gecx-review-action]');
  if (reviewBtn) {
    handleReviewPromptAction(reviewBtn);
    return;
  }

  if (target.closest('.gecx-activation-notice .notice-dismiss')) {
    apiFetch({
      path: '/wp/v2/settings',
      method: 'POST',
      data: {
        gecx_dismiss_activation_notice: true,
      },
    }).catch((err) => {
      console.error('Error dismissing GECX notice:', err);
    });
  }
});
