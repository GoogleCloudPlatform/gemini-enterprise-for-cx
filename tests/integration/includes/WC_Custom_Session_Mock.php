<?php
/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Minimal non-SQL WC_Session test double for custom session handler tests.
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

class WC_Custom_Session_Mock extends \WC_Session {

	/**
	 * Number of times save_data() was called.
	 */
	public int $save_data_calls = 0;

	public function __construct( string $customer_id ) {
		$this->_customer_id = $customer_id;
	}

	public function save_data(): void {
		$this->save_data_calls++;
	}
}
