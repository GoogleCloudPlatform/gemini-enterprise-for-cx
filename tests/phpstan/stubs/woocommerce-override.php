<?php
/**
 * PHPStan stub overrides for WooCommerce classes.
 */

class WC_Cart {}

final class WooCommerce {
	/**
	 * Session instance (null on REST/CLI requests before initialization).
	 *
	 * @var WC_Session|null
	 */
	public $session = null;

	/**
	 * Cart instance (null on REST/CLI requests before initialization).
	 *
	 * @var WC_Cart|null
	 */
	public $cart = null;
}

/**
 * Proxies data-store-specific calls via __call().
 *
 * @method array<int, int>|object search_webhooks( array<string, mixed> $args )
 * @method array<int, int>        get_webhooks_ids( string $status = '' )
 */
class WC_Data_Store {}

abstract class WC_Session {
	/**
	 * Get customer ID. Can be null before initialization or int on older WooCommerce versions.
	 *
	 * @return string|int|null
	 */
	public function get_customer_id() {}
}

class WC_Session_Handler extends WC_Session {
	/**
	 * Session expiration timestamp (uninitialized null before set_session_expiration()).
	 *
	 * @var int|null
	 */
	protected $_session_expiration;
}

class WC_Product {
	/**
	 * Returns number of items available for sale. May be float when
	 * woocommerce_stock_amount is filtered for decimal stock quantities.
	 *
	 * @param string $context What the value is for. Valid values are view and edit.
	 * @return int|float|null
	 */
	public function get_stock_quantity( $context = 'view' ) {}
}

class WC_Product_Variation {
	/**
	 * Returns number of items available for sale. May be float when
	 * woocommerce_stock_amount is filtered for decimal stock quantities.
	 *
	 * @param string $context What the value is for. Valid values are view and edit.
	 * @return int|float|null
	 */
	public function get_stock_quantity( $context = 'view' ) {}
}
