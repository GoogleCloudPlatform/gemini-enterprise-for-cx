<?php
/**
 * Integration test helper functions.
 *
 * @package Google\Gemini_Enterprise_For_CX
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

if ( ! function_exists( __NAMESPACE__ . '\gecx_test_http_response' ) ) {
	/**
	 * Generates a mock HTTP response array for tests.
	 *
	 * @param int                   $status_code HTTP response status code.
	 * @param string|array<mixed>   $body        Response body.
	 * @param array<string, string> $headers     Response headers.
	 * @return array{response: array{code: int, message: string}, headers: array<string, string>, body: string, cookies: array<int, mixed>} WP HTTP response array.
	 */
	function gecx_test_http_response( int $status_code, $body = '', array $headers = [] ): array {
		return [
			'response' => [
				'code'    => $status_code,
				'message' => 'OK',
			],
			'headers'  => $headers,
			'body'     => is_array( $body ) ? (string) wp_json_encode( $body ) : $body,
			'cookies'  => [],
		];
	}
}
