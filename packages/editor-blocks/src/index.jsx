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
 * @fileoverview Editor side of the gecx/agent-button, gecx/suggested-prompts
 * and gecx/price-history-link blocks. All are rendered on the server; the
 * editor shows placeholders because the launcher, prompts and link are custom
 * elements from the Google-hosted widget bundle, which the editor does not
 * load.
 */
import { registerBlockType } from '@wordpress/blocks';
import '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import agentButtonMetadata from '../../../includes/blocks/agent-button/block.json';
import suggestedPromptsMetadata from '../../../includes/blocks/suggested-prompts/block.json';
import priceHistoryLinkMetadata from '../../../includes/blocks/price-history-link/block.json';

/**
 * A dashed placeholder standing in for storefront-only markup.
 * @param {Object} props
 * @param {string} props.label
 * @return {JSX.Element}
 */
function Placeholder({ label }) {
  const blockProps = useBlockProps({
    style: {
      display: 'inline-flex',
      alignItems: 'center',
      padding: '6px 14px',
      border: '1px dashed currentColor',
      borderRadius: '999px',
      fontSize: '14px',
    },
  });

  return (
    <span {...blockProps}>
      {label}
    </span>
  );
}

registerBlockType(agentButtonMetadata, {
  edit: function() {
    return <Placeholder label={__('AI shopping agent', 'gemini-enterprise-for-cx')} />;
  },
  save: function() {
    return null;
  }
});

registerBlockType(suggestedPromptsMetadata, {
  /**
   * @param {{ attributes: { productId?: number }, setAttributes: (attrs: { productId: number }) => void }} props
   */
  edit: function(props) {
    const productId = props.attributes.productId || 0;
    const label = productId > 0 ?
        sprintf(
            /* translators: %d: Product ID. */
            __('Suggested prompts for product #%d', 'gemini-enterprise-for-cx'),
            productId
        ) :
        __('Suggested prompts', 'gemini-enterprise-for-cx');

    return (
      <>
        <InspectorControls>
          <PanelBody title={__('Product', 'gemini-enterprise-for-cx')}>
            <TextControl
              label={__('Product ID (optional)', 'gemini-enterprise-for-cx')}
              help={__(
                  'Leave empty to use the product being viewed.',
                  'gemini-enterprise-for-cx')}
              type="number"
              value={productId > 0 ? String(productId) : ''}
              onChange={function(/** @type {string} */ value) {
                const id = parseInt(value, 10);
                props.setAttributes({productId: id > 0 ? id : 0});
              }}
            />
          </PanelBody>
        </InspectorControls>
        <Placeholder label={label} />
      </>
    );
  },
  save: function() {
    return null;
  }
});

registerBlockType(priceHistoryLinkMetadata, {
  edit: function() {
    return <Placeholder label={__('Price history', 'gemini-enterprise-for-cx')} />;
  },
  save: function() {
    return null;
  }
});
