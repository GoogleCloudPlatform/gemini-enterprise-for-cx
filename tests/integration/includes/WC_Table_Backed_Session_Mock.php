<?php
/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Table-backed WC_Session_Handler test double that leaves get_session() and
 * save_data() declared on WC_Session_Handler so Cart_Binding::is_table_backed()
 * recognises it while still recording cookie and timestamp calls.
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

use WC_Session_Handler;

class WC_Table_Backed_Session_Mock extends WC_Session_Handler {

	public int $cookie_set_calls = 0;
	public int $session_expiration_calls = 0;

	/**
	 * Recorded session timestamp updates.
	 *
	 * @var array<int, array{0: mixed, 1: mixed}>
	 */
	public array $session_timestamp_updates = [];

	public function __construct() {
		parent::__construct();
		$this->_customer_id = 't_guest_session_123';
	}

	public function set_customer_id( string $id ): void {
		$this->_customer_id = $id;
	}

	public function set_customer_session_cookie( $set ): void {
		if ( $set ) {
			$this->cookie_set_calls++;
		}
	}

	public function set_session_expiration(): void {
		$this->session_expiration_calls++;
		$this->_session_expiration = time() + 2 * DAY_IN_SECONDS;
	}

	public function update_session_timestamp( $customer_id, $timestamp ): void {
		$this->session_timestamp_updates[] = [ $customer_id, $timestamp ];
	}

	/**
	 * Exposes session data for tests.
	 *
	 * @return array<string, mixed>
	 */
	public function get_session_data_for_test(): array {
		return $this->_data;
	}

	public function get_session_expiration_for_test(): int {
		return $this->_session_expiration ?? 0;
	}

	/**
	 * Gets session cookie.
	 *
	 * @return array<int, string>|false
	 */
	public function get_session_cookie() {
		foreach ( $_COOKIE as $name => $value ) {
			if ( 0 !== strpos( (string) $name, 'wp_woocommerce_session_' ) || ! is_string( $value ) ) {
				continue;
			}
			$parts = explode( '||', $value );
			if ( 4 !== count( $parts ) || '' === $parts[0] || '' === $parts[3] || 'forged' === $parts[3] ) {
				return false;
			}
			return $parts;
		}
		return false;
	}
}
