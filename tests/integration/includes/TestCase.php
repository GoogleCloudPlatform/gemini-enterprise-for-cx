<?php
/**
 * Base integration test case for Gemini Enterprise for CX.
 *
 * @package Google\Gemini_Enterprise_For_CX
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

use Google\Gemini_Enterprise_For_CX\Auth;
use Google\Gemini_Enterprise_For_CX\REST\Console_API;
use Yoast\WPTestUtils\WPIntegration\TestCase as PolyfilledTestCase;

/**
 * Base TestCase class extending Yoast WPTestUtils integration test case.
 */
abstract class TestCase extends PolyfilledTestCase {
	use CartTokenMinting;

	/**
	 * Last redirect caught during test.
	 */
	protected ?string $last_redirect = null;

	/**
	 * Last redirect status caught during test.
	 */
	protected ?int $last_redirect_status = null;

	/**
	 * Recorded HTTP requests.
	 *
	 * @var array<int, array{url: string, args: array<string, mixed>}>
	 */
	protected array $http_requests = [];

	/**
	 * Queued mock HTTP responses.
	 *
	 * @var array<int, array<string, mixed>|\WP_Error>
	 */
	protected array $http_responses = [];

	/**
	 * Captured WooCommerce cookies.
	 *
	 * @var array<string, array{value: string, expire: int, secure: bool}>
	 */
	protected array $cookies = [];

	/**
	 * Captured WooCommerce logger messages.
	 *
	 * @var array<int, array{level: string, message: string}>
	 */
	protected array $logs = [];

	/**
	 * Set up before each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->last_redirect        = null;
		$this->last_redirect_status = null;
		$this->http_requests        = [];
		$this->http_responses       = [];
		$this->cookies              = [];
		$this->logs                 = [];

		$this->set_permalink_structure( '/%postname%/' );
		$_SERVER['REQUEST_METHOD'] = 'GET';

		self::reset_cart_token_state();
		Console_API::reset_wc_auth_state();

		if ( function_exists( 'WC' ) ) {
			remove_all_actions( 'woocommerce_set_cart_cookies' );
			WC()->session = new WC_Session_Mock();
			WC()->cart    = new WC_Cart_Mock();
		}

		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}woocommerce_sessions" );
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'gecx_%' OR option_name LIKE '_transient_gecx_%' OR option_name LIKE '_transient_timeout_gecx_%'" );
			wp_cache_flush();
		}

		add_filter( 'pre_http_request', [ $this, 'mock_http_request_handler' ], 10, 3 );
		add_filter( 'woocommerce_set_cookie_enabled', [ $this, 'capture_wc_cookies' ], 10, 5 );
		add_filter( 'woocommerce_logging_class', [ $this, 'get_mock_logger' ] );

		add_filter( 'wp_redirect', [ $this, 'catch_redirect' ], 1, 2 );
	}

	/**
	 * Returns the active WC_Session_Mock instance installed by set_up().
	 */
	protected function session_mock(): WC_Session_Mock {
		$session = WC()->session;
		$this->assertInstanceOf( WC_Session_Mock::class, $session );
		return $session;
	}

	/**
	 * Returns the active WC_Cart_Mock instance installed by set_up().
	 */
	protected function cart_mock(): WC_Cart_Mock {
		$cart = WC()->cart;
		$this->assertInstanceOf( WC_Cart_Mock::class, $cart );
		return $cart;
	}

	/**
	 * Creates a WooCommerce order and asserts creation succeeded.
	 */
	protected function create_wc_order(): \WC_Order {
		$order = wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		return $order;
	}

	/**
	 * Returns a REST response payload after asserting it is an array.
	 *
	 * @return array<int|string, mixed>
	 */
	protected function rest_data( \WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );
		return $data;
	}

	/**
	 * Returns the HTTP status code stored in a WP_Error's error data.
	 */
	protected function error_status( \WP_Error $error ): int {
		$data = $error->get_error_data();
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'status', $data );
		$this->assertIsInt( $data['status'] );
		return $data['status'];
	}

	/**
	 * Returns an option value cast to int after asserting it is scalar.
	 */
	protected function int_option( string $option ): int {
		$value = get_option( $option );
		$this->assertTrue( is_scalar( $value ) );
		return (int) $value;
	}

	/**
	 * Returns the headers map from a recorded HTTP request.
	 *
	 * @param array{url: string, args: array<string, mixed>} $request Recorded HTTP request.
	 * @return array<string, string>
	 */
	protected function request_headers( array $request ): array {
		$raw = $request['args']['headers'] ?? null;
		$this->assertIsArray( $raw );
		$headers = [];
		foreach ( $raw as $key => $value ) {
			$this->assertIsString( $key );
			$this->assertTrue( is_scalar( $value ) );
			$headers[ $key ] = (string) $value;
		}
		return $headers;
	}

	/**
	 * Decodes the JSON body of a recorded HTTP request.
	 *
	 * @param array{url: string, args: array<string, mixed>} $request Recorded HTTP request.
	 * @return array<int|string, mixed>
	 */
	protected function request_json_body( array $request ): array {
		$body = $request['args']['body'] ?? null;
		$this->assertIsString( $body );
		$decoded = json_decode( $body, true );
		$this->assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * Clears captured WooCommerce cookies mid-test.
	 */
	protected function clear_cookies(): void {
		$this->cookies = [];
	}

	/**
	 * Returns recorded HTTP requests captured via the pre_http_request filter.
	 *
	 * @return array<int, array{url: string, args: array<string, mixed>}>
	 */
	protected function get_http_requests(): array {
		return $this->http_requests;
	}

	/**
	 * Tear down after each test.
	 */
	public function tear_down(): void {
		$this->http_requests  = [];
		$this->http_responses = [];
		$this->cookies        = [];
		$this->logs           = [];

		$this->disable_ajax();
		self::reset_cart_token_state();
		Console_API::reset_wc_auth_state();

		// Clean up custom server headers, superglobals, cookies, and settings errors.
		$_GET                           = [];
		$_POST                          = [];
		$_REQUEST                       = [];
		$_COOKIE                        = [];
		$_SERVER['REQUEST_METHOD']      = 'GET';
		$GLOBALS['wp_settings_errors'] = [];
		unset( $_SERVER['HTTP_CART_TOKEN'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_FETCH_SITE'] );

		parent::tear_down();
	}

	/**
	 * Resets the request-scoped Cart-Token authentication state on Auth.
	 */
	protected static function reset_cart_token_state(): void {
		$defaults = [
			'authenticated_via_cart_token' => false,
			'cart_token_user_id'           => 0,
			'resolving_cart_token'         => false,
		];
		foreach ( $defaults as $property => $value ) {
			$ref = new \ReflectionProperty( Auth::class, $property );
			if ( PHP_VERSION_ID < 80100 ) {
				$ref->setAccessible( true );
			}
			$ref->setValue( null, $value );
		}
	}

	/**
	 * Reads a session from the real woocommerce_sessions table.
	 *
	 * @param string $session_key Session key.
	 * @return array<int|string, mixed>|null Unserialized session array or null.
	 */
	protected function get_wc_session( string $session_key ): ?array {
		global $wpdb;
		$val = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
				$session_key
			)
		);
		if ( null === $val ) {
			return null;
		}
		$data = maybe_unserialize( $val );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Sets a session in the real woocommerce_sessions table.
	 *
	 * @param string               $session_key Session key.
	 * @param array<string, mixed> $data        Session data.
	 * @param int|null             $expiry      Session expiry timestamp.
	 */
	protected function set_wc_session( string $session_key, array $data, ?int $expiry = null ): void {
		global $wpdb;
		$wpdb->replace(
			"{$wpdb->prefix}woocommerce_sessions",
			[
				'session_key'    => $session_key,
				'session_value'  => serialize( $data ),
				'session_expiry' => $expiry ?? ( time() + 2 * DAY_IN_SECONDS ),
			]
		);
	}

	/**
	 * Intercepts WooCommerce cookies to record them and prevent header output during tests.
	 *
	 * @param bool   $enabled Whether setting cookie is enabled.
	 * @param string $name    Cookie name.
	 * @param string $value   Cookie value.
	 * @param int    $expire  Expiry timestamp.
	 * @param bool   $secure  Whether cookie is HTTPS only.
	 * @return bool Always false to prevent header sending in tests.
	 */
	public function capture_wc_cookies( $enabled, $name, $value, $expire = 0, $secure = false ): bool {
		$this->cookies[ $name ] = [
			'value'  => $value,
			'expire' => $expire,
			'secure' => $secure,
		];
		return false;
	}

	/**
	 * Returns a mock WooCommerce logger that records log messages into $this->logs.
	 *
	 * @return object
	 */
	public function get_mock_logger(): object {
		$logs = &$this->logs;
		return new class( $logs ) extends \WC_Logger {
			/**
			 * Recorded log entries.
			 *
			 * @var array<int, array{level: string, message: string}>
			 */
			private array $logs;

			/**
			 * Constructor.
			 *
			 * @param array<int, array{level: string, message: string}> $logs Log entries by reference.
			 */
			public function __construct( array &$logs ) {
				parent::__construct( [] );
				$this->logs = &$logs;
			}

			/**
			 * Records a log entry.
			 *
			 * @param string       $level   Log level.
			 * @param string       $message Log message.
			 * @param array<mixed> $context Optional context.
			 */
			public function log( $level, $message, $context = [] ): void {
				$this->logs[] = [
					'level'   => $level,
					'message' => $message,
				];
			}
		};
	}

	/**
	 * Ensures a user with a specific ID exists (used for tests with fixed token subjects).
	 *
	 * @param int    $id    User ID.
	 * @param string $login Username.
	 * @param string $role  Role name.
	 * @param string $email Optional email.
	 * @return \WP_User User instance.
	 */
	protected function ensure_user_with_id( int $id, string $login, string $role = 'customer', string $email = '' ): \WP_User {
		$user = get_userdata( $id );
		if ( $user instanceof \WP_User ) {
			return $user;
		}

		global $wpdb;
		$user_email = empty( $email ) ? "{$login}@example.org" : $email;
		$wpdb->insert(
			$wpdb->users,
			[
				'ID'              => $id,
				'user_login'      => $login,
				'user_pass'       => 'password',
				'user_nicename'   => $login,
				'user_email'      => $user_email,
				'user_registered' => current_time( 'mysql' ),
				'user_status'     => 0,
				'display_name'    => $login,
			]
		);
		clean_user_cache( $id );
		$new_user = new \WP_User( $id );
		$new_user->set_role( $role );
		if ( is_multisite() ) {
			add_user_to_blog( get_current_blog_id(), $id, $role );
		}
		return $new_user;
	}

	/**
	 * Intercepts wp_redirect calls and throws RedirectException.
	 *
	 * @param string $location Redirect URL.
	 * @param int    $status   HTTP status.
	 * @return string
	 * @throws RedirectException Always throws to halt execution.
	 */
	public function catch_redirect( $location, $status = 302 ) {
		$this->last_redirect        = $location;
		$this->last_redirect_status = $status;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test exception stores raw redirect URL and status for assertions.
		throw new RedirectException( $location, $status );
	}

	/**
	 * Enable AJAX mode for simulating wp-ajax requests.
	 */
	public function enable_ajax(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
	}

	/**
	 * Disable AJAX mode.
	 */
	public function disable_ajax(): void {
		remove_filter( 'wp_doing_ajax', '__return_true' );
	}

	/**
	 * Handler for pre_http_request to simulate HTTP requests.
	 *
	 * @param mixed                $preempt     Existing preempt response.
	 * @param array<string, mixed> $parsed_args Request arguments.
	 * @param string               $url         Target URL.
	 * @return array<string, mixed>|\WP_Error Mock response.
	 */
	public function mock_http_request_handler( $preempt, array $parsed_args, string $url ) {
		$this->http_requests[] = [
			'url'  => $url,
			'args' => $parsed_args,
		];

		if ( ! empty( $this->http_responses ) ) {
			return array_shift( $this->http_responses );
		}

		return [
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'headers'  => [],
			'body'     => '',
			'cookies'  => [],
		];
	}

	/**
	 * Queues a mock HTTP response.
	 *
	 * @param int                   $status_code HTTP status code.
	 * @param string|array<mixed>   $body        Response body.
	 * @param array<string, string> $headers     Response headers.
	 * @return array{response: array{code: int, message: string}, headers: array<string, string>, body: string, cookies: array<int, mixed>} WP HTTP response array.
	 */
	protected function mock_http_response( int $status_code, $body = '', array $headers = [] ): array {
		$response = [
			'response' => [
				'code'    => $status_code,
				'message' => 'OK',
			],
			'headers'  => $headers,
			'body'     => is_array( $body ) ? (string) wp_json_encode( $body ) : $body,
			'cookies'  => [],
		];
		$this->http_responses[] = $response;
		return $response;
	}

	/**
	 * Subscribes to HTTP requests made via WP HTTP.
	 *
	 * @param \Closure   $listener Callback.
	 * @param mixed|null $response Mock response object.
	 * @return \Closure Unsubscribe function.
	 */
	protected function subscribe_to_wp_http_requests( \Closure $listener, $response = null ): \Closure {
		$capture_callback = static function ( $_, $args, $url ) use ( $listener, $response ) {
			$listener( $url, $args );
			return null !== $response ? $response : $_;
		};

		add_filter( 'pre_http_request', $capture_callback, 0, 3 );

		return static function () use ( $capture_callback ) {
			remove_filter( 'pre_http_request', $capture_callback, 0 );
		};
	}

	/**
	 * URL-safe base64 decode helper.
	 */
	protected function base64_url_decode( string $data ): string {
		$remainder = strlen( $data ) % 4;
		if ( 0 !== $remainder ) {
			$data .= str_repeat( '=', 4 - $remainder );
		}
		$decoded = base64_decode( strtr( $data, '-_', '+/' ), true );
		return false === $decoded ? '' : $decoded;
	}

	/**
	 * Decodes JWT payload segment to an array.
	 *
	 * @param string $jwt JWT string.
	 * @return array<int|string, mixed>|null
	 */
	protected function decode_jwt_payload( string $jwt ): ?array {
		$parts = explode( '.', $jwt );
		if ( count( $parts ) !== 3 ) {
			return null;
		}
		$decoded = json_decode( $this->base64_url_decode( $parts[1] ), true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Verifies HMAC SHA-256 JWT signature.
	 */
	protected function verify_jwt_signature( string $jwt, string $secret ): bool {
		$parts = explode( '.', $jwt );
		if ( count( $parts ) !== 3 ) {
			return false;
		}
		$expected_sig   = hash_hmac( 'sha256', $parts[0] . '.' . $parts[1], $secret, true );
		$to_base_64_url = static function ( string $data ) {
			return str_replace( [ '+', '/', '=' ], [ '-', '_', '' ], base64_encode( $data ) );
		};
		return hash_equals( $to_base_64_url( $expected_sig ), $parts[2] );
	}

	/**
	 * Verifies RS256 JWT signature against PEM public key.
	 */
	protected function verify_rs256_jwt( string $jwt, string $public_key_pem ): bool {
		$parts = explode( '.', $jwt );
		if ( count( $parts ) !== 3 ) {
			return false;
		}
		$signing_input = $parts[0] . '.' . $parts[1];
		$signature     = $this->base64_url_decode( $parts[2] );
		$pub_key_res   = openssl_pkey_get_public( $public_key_pem );
		if ( false === $pub_key_res ) {
			return false;
		}
		return 1 === openssl_verify( $signing_input, $signature, $pub_key_res, OPENSSL_ALGO_SHA256 );
	}

	/**
	 * Sets up a dummy block theme directory so tests can switch to a block theme.
	 */
	public function set_up_block_theme(): void {
		$theme_root = sys_get_temp_dir() . '/gecx-test-themes/block-theme';
		if ( ! is_dir( $theme_root . '/templates' ) ) {
			wp_mkdir_p( $theme_root . '/templates' );
			file_put_contents( $theme_root . '/style.css', "/*\nTheme Name: Block Theme\n*/\n" );
			touch( $theme_root . '/templates/index.html' );
		}
		register_theme_directory( sys_get_temp_dir() . '/gecx-test-themes' );
	}

	/**
	 * Switches theme to a block theme or back to the default classic theme.
	 *
	 * @param bool $is_block True for block theme, false for classic.
	 */
	protected function set_block_theme( bool $is_block ): void {
		if ( $is_block ) {
			$this->set_up_block_theme();
			switch_theme( 'block-theme' );
		} else {
			switch_theme( 'default' );
		}
	}

	/**
	 * Retrieves localized script data from wp_scripts.
	 *
	 * @param string $handle      Script handle.
	 * @param string $object_name JavaScript variable name.
	 * @return array<string, mixed> Decoded data array or empty array.
	 */
	protected function get_localized_script( string $handle, string $object_name ): array {
		$data = wp_scripts()->get_data( $handle, 'data' );
		if ( ! is_string( $data ) || '' === $data ) {
			return [];
		}
		if ( 1 === preg_match( '/var\s+' . preg_quote( $object_name, '/' ) . '\s*=\s*(.+?);\s*$/s', $data, $matches ) ) {
			$decoded = json_decode( $matches[1], true );
			return is_array( $decoded ) ? $decoded : [];
		}
		return [];
	}

	/**
	 * Retrieves inline styles added to a style handle.
	 *
	 * @param string $handle Style handle.
	 * @return string Concatenated inline styles.
	 */
	protected function get_inline_styles( string $handle ): string {
		$after = wp_styles()->get_data( $handle, 'after' );
		return is_array( $after ) ? implode( "\n", array_filter( $after, 'is_string' ) ) : '';
	}

	/**
	 * Generates a mock HTTP response array for tests.
	 *
	 * @param int                   $status_code HTTP response status code.
	 * @param string|array<mixed>   $body        Response body.
	 * @param array<string, string> $headers     Response headers.
	 * @return array{response: array{code: int, message: string}, headers: array<string, string>, body: string, cookies: array<int, mixed>} WP HTTP response array.
	 */
	protected function gecx_test_http_response( int $status_code, $body = '', array $headers = [] ): array {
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
