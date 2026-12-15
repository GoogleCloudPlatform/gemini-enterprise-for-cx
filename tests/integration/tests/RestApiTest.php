<?php
/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * REST API Test Suite for Gemini Enterprise for Customer Experience (GECX)
 *
 * @package GECX
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

use Google\Gemini_Enterprise_For_CX\Auth;
use Google\Gemini_Enterprise_For_CX\REST\Auth_Context;
use Google\Gemini_Enterprise_For_CX\REST\Cart_Session;
use Google\Gemini_Enterprise_For_CX\REST\Console_API;
use Google\Gemini_Enterprise_For_CX\REST\Order_Webhook;
use Google\Gemini_Enterprise_For_CX\REST\REST_API;
use Google\Gemini_Enterprise_For_CX\REST\Session_Attribution;
use ReflectionMethod;
use stdClass;
use WC_Data_Store;
use WC_Order;
use WC_REST_Authentication;
use WC_Session_Handler;
use WC_Webhook;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_User;

class RestApiTest extends RestTestCase {

	public function set_up(): void {
		parent::set_up();
		$_SERVER['SCRIPT_FILENAME'] = ABSPATH . 'index.php';
		$_SERVER['SCRIPT_NAME']     = '/index.php';
		wp_set_current_user( 0 );
	}

    /**
     * The link endpoint is how the authoritative record in Google Cloud reaches
     * WordPress, and it is the only writer of gecx_agent_name.
     */
    public function test_link_handler_stores_agent_and_token_broker(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $request->set_body_params(
            [
                'agent_name'        => 'projects/123/locations/global/agents/agent-456',
                'token_broker_name' => 'projects/123/locations/global/tokenBrokers/tb-456',
            ]
        );

        $response = rest_get_server()->dispatch( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'projects/123/locations/global/agents/agent-456', get_option( 'gecx_agent_name' ) );
        $this->assertSame( 'projects/123/locations/global/tokenBrokers/tb-456', get_option( 'gecx_token_broker_name' ) );
        $this->assertSame( 1, get_option( 'gecx_agent_enabled' ) );
    }

    public function test_link_handler_leaves_token_broker_alone_when_absent(): void {
        wp_set_current_user( 1 );
        update_option( 'gecx_token_broker_name', 'projects/123/locations/global/tokenBrokers/existing' );

        $request = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $request->set_body_params(
            [
                'agent_name' => 'projects/123/locations/global/agents/agent-456',
            ]
        );

        $response = rest_get_server()->dispatch( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'projects/123/locations/global/tokenBrokers/existing', get_option( 'gecx_token_broker_name' ) );
    }

    public function test_link_handler_rejects_missing_agent_name(): void {
        wp_set_current_user( 1 );
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_missing_callback_param', $response, 400 );
        $this->assertFalse( get_option( 'gecx_agent_name' ) );
    }

    public function test_link_handler_rejects_malformed_agent_name(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $request->set_body_params(
            [
                'agent_name' => 'projects/123/agents/<script>alert(1)</script>',
            ]
        );

        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_invalid_param', $response, 400 );
        $this->assertFalse( get_option( 'gecx_agent_name' ) );
    }

    /**
     * A malformed token broker must not be written, and must not leave a
     * half-applied link behind either.
     */
    public function test_link_handler_rejects_malformed_token_broker_without_writing_agent(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $request->set_body_params(
            [
                'agent_name'        => 'projects/123/locations/global/agents/agent-456',
                'token_broker_name' => 'not a valid name!',
            ]
        );

        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_invalid_param', $response, 400 );
        $this->assertFalse( get_option( 'gecx_agent_name' ) );
    }

    /**
     * Regression guard for the same class of bug as
     * test_order_created_webhooks_handler_rejects_percent_encoded_consumer_secret:
     * sanitize_text_field() ahead of RESOURCE_NAME_PATTERN would delete the
     * "%2f" and leave "projects/123/agentsagent-456", a name that matches the
     * pattern and would be written to gecx_agent_name.
     */
    public function test_link_handler_rejects_percent_encoded_agent_name(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );
        $request->set_body_params(
            [
                'agent_name' => 'projects/123/agents%2fagent-456',
            ]
        );

        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_invalid_param', $response, 400 );
        $this->assertFalse( get_option( 'gecx_agent_name' ) );
    }

    /**
     * Without this the backend's Basic Auth call would not be recognised as a
     * WooCommerce API request and the endpoint would reject it.
     *
     * Both permalink styles are accepted because the widening reads the route
     * WordPress resolved, and both styles produce the same one.
     */
    public function test_link_route_accepts_woocommerce_key_auth_pretty_permalink(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );

        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    public function test_link_route_accepts_woocommerce_key_auth_plain_permalink(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );

        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    /**
     * A cart token authenticates a shopper, so it must never satisfy the admin
     * permission gate even when the resolved user would otherwise qualify.
     */
    public function test_admin_permissions_rejects_cart_token_authenticated_request(): void {
        $this->ensure_user_with_id( 42, 'shopper', 'customer' );
        $_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';

        // Authenticate a non-privileged shopper via cart token to raise the flag.
        $auth = new Auth();

        $_SERVER['HTTP_CART_TOKEN'] = $this->generate_jwt( 42 );
        $this->assertSame( 42, $auth->authenticate_via_cart_token( 0 ) );
        $this->assertTrue( Auth::is_cart_token_request() );

        $perm = Console_API::check_admin_permissions( new WP_REST_Request() );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_logged_in_without_nonce_fails_csrf(): void {
        $_COOKIE['wordpress_logged_in_test'] = 'cookie_session_val';
        $request                             = new WP_REST_Request();

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm instanceof WP_Error );
        $this->assertEquals( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_cookie_with_valid_nonce_succeeds(): void {
        wp_set_current_user( 1 );
        $_COOKIE['wordpress_logged_in_test'] = 'cookie_session_val';

        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

        $this->assertTrue( Console_API::check_admin_permissions( $request ) );
    }

    public function test_secret_route_check_admin_permissions_invalid_nonce_fails_without_cookie(): void {
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', 'forged' );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_custom_cookie_prefix_fails_csrf_without_nonce(): void {
        $_COOKIE['wordpress_logged_in_custom_hash'] = 'cookie_session_val';
        $request                                    = new WP_REST_Request();
        // Attacker adds dummy consumer_key parameter; cookie presence still requires nonce
        $request->set_param( 'consumer_key', 'dummy_key' );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm instanceof WP_Error );
        $this->assertEquals( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_api_key_auth_succeeds_without_nonce(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request();
        $request->set_header( 'Authorization', 'Basic Y2tfMTIzOmNzXzQ1Ng==' );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm );

        // Also succeeds with consumer_key param
        $param_request = new WP_REST_Request();
        $param_request->set_param( 'consumer_key', 'ck_12345' );
        $perm_param = Console_API::check_admin_permissions( $param_request );
        $this->assertTrue( $perm_param );
    }

    public function test_session_route_check_session_permissions_success(): void {
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

        $perm = Session_Attribution::check_session_permissions( $request );
        $this->assertTrue( $perm );
    }

    public function test_session_route_check_session_permissions_invalid_nonce(): void {
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', 'invalid_nonce' );

        $perm = Session_Attribution::check_session_permissions( $request );
        $this->assertTrue( $perm instanceof WP_Error );
        $this->assertEquals( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_session_route_is_guarded_by_the_same_origin_permission_check(): void {
        new REST_API();
        do_action( 'rest_api_init' );

        $routes   = rest_get_server()->get_routes();
        $route    = $routes['/gecx/v1/session'][0] ?? [];
        $callback = $route['permission_callback'] ?? null;
        $this->assertIsArray( $callback );
        $this->assertSame( 'check_save_session_permissions', $callback[1] );
    }

	public function test_save_session_permissions_accept_a_nonce_sent_from_the_store(): void {
		$request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Origin', 'https://example.org' );
		$request->set_header( 'Referer', 'https://example.org/shop/' );

		$this->assertTrue( Session_Attribution::check_save_session_permissions( $request ) );
	}

    /**
     * Every uncookied guest holds the same logged-out nonce, and WordPress
     * answers credentialed CORS preflights from any origin. A valid nonce
     * from a sibling subdomain must still be refused, or that page could set
     * the gecx_session_id cookie in a shopper's browser and have the
     * shopper's orders attributed to a session of its choosing.
     */
    public function test_save_session_permissions_refuse_a_valid_nonce_sent_from_a_sibling_host(): void {
        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $request->set_header( 'Sec-Fetch-Site', 'same-site' );
        $request->set_header( 'Origin', 'https://evil.example.org' );

        $perm = Session_Attribution::check_save_session_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_save_session_permissions_refuse_a_request_from_the_store_without_a_valid_nonce(): void {
        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_header( 'X-WP-Nonce', 'invalid_nonce' );
        $request->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $request->set_header( 'Origin', 'https://example.org' );

        $perm = Session_Attribution::check_save_session_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_success(): void {
        wp_set_current_user( 1 );
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm );
    }

    public function test_secret_route_check_admin_permissions_invalid_nonce(): void {
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', 'invalid_nonce' );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm instanceof WP_Error );
        $this->assertEquals( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_secret_route_check_admin_permissions_non_admin(): void {
        $customer_id = self::factory()->user->create( [ 'role' => 'customer' ] );
        wp_set_current_user( $customer_id );
        $request = new WP_REST_Request();
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

        $perm = Console_API::check_admin_permissions( $request );
        $this->assertTrue( $perm instanceof WP_Error );
        $this->assertEquals( 'rest_forbidden', $perm->get_error_code() );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_order_created_webhooks_handler_rejects_invalid_characters(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'invalid secret with spaces <script>' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_Error );
        $this->assertEquals( 'invalid_secret', $response->get_error_code() );
        $this->assertSame( 400, $this->error_status( $response ) );
    }

    /**
     * Regression guard. The consumer_secret becomes the HMAC key WooCommerce
     * signs every order delivery with, so it has to be validated exactly as
     * sent. Running sanitize_text_field() first strips the "%ab" and leaves
     * "cs_12345678", which passes is_valid_secret() and gets stored, turning a
     * 400 at registration into a signature mismatch on every later delivery.
     *
     * This only fails if the sanitize call comes back, and only because the
     * bootstrap stub reproduces core's percent-octet loop. See
     * SanitizeStubTest.
     */
    public function test_order_created_webhooks_handler_rejects_percent_encoded_consumer_secret(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'cs_1234%ab5678' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_Error );
        $this->assertEquals( 'invalid_secret', $response->get_error_code() );
        $this->assertSame( 400, $this->error_status( $response ) );
    }

    public function test_order_created_webhooks_handler_accepts_consumer_secret_at_the_length_bound(): void {
        delete_option( 'gecx_webhook_id' );
        $rest_api   = new REST_API();
        $request    = new WP_REST_Request();
        $max_secret = str_repeat( 'a', 512 );
        $request->set_param( 'consumer_secret', $max_secret );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $data = $this->rest_data( $response );
        $this->assertIsInt( $data['webhook_id'] );
        $webhook = new WC_Webhook( $data['webhook_id'] );
        $this->assertEquals( $max_secret, $webhook->get_secret() );
    }

    public function test_order_created_webhooks_handler_rejects_over_length_consumer_secret(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', str_repeat( 'c', 513 ) );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_Error );
        $this->assertEquals( 'invalid_secret', $response->get_error_code() );
        $this->assertSame( 400, $this->error_status( $response ) );
    }

    public function test_order_created_webhooks_handler_registers_webhook_with_consumer_secret(): void {
        delete_option( 'gecx_webhook_id' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'cs_test_consumer_secret_12345' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $this->assertEquals( 200, $response->get_status() );
        $this->assertFalse( get_option( 'gecx_consumer_secret' ) );

        $webhook_id = $this->int_option( 'gecx_webhook_id' );
        $this->assertGreaterThan( 0, $webhook_id );
        $webhook = new WC_Webhook( $webhook_id );
        $this->assertSame( 'order.created', $webhook->get_topic() );
        $this->assertSame( 'cs_test_consumer_secret_12345', $webhook->get_secret() );
        $this->assertSame( 'active', $webhook->get_status() );
    }

    public function test_order_created_webhooks_handler_ignores_legacy_shared_secret(): void {
        delete_option( 'gecx_webhook_id' );
        // A store upgraded from a version that stored the shared secret must not
        // have that value resurrected as the webhook's signing key.
        update_option( 'gecx_api_secret', 'legacy_api_secret' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'cs_preferred_secret' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $this->assertEquals( 200, $response->get_status() );

        $webhook_id = $this->int_option( 'gecx_webhook_id' );
        $this->assertGreaterThan( 0, $webhook_id );
        $webhook = new WC_Webhook( $webhook_id );
        $this->assertSame( 'cs_preferred_secret', $webhook->get_secret() );

        delete_option( 'gecx_api_secret' );
    }

    public function test_order_created_webhooks_handler_updates_existing_webhook_secret(): void {
        $existing_webhook = new WC_Webhook();
        $existing_webhook->set_name( 'GECX Agent Order Created' );
        $existing_webhook->set_topic( 'order.created' );
        $existing_webhook->set_delivery_url( 'https://gecx.cloud.google.com/woocommerce/webhook' );
        $existing_webhook->set_secret( 'old_legacy_secret' );
        $existing_webhook->set_status( 'active' );
        $webhook_id = $existing_webhook->save();
        update_option( 'gecx_webhook_id', $webhook_id );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'new_consumer_secret_updated' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $this->assertEquals( 200, $response->get_status() );
        $this->assertEquals( $webhook_id, get_option( 'gecx_webhook_id' ) );
        $updated_webhook = new WC_Webhook( $webhook_id );
        $this->assertSame( 'new_consumer_secret_updated', $updated_webhook->get_secret() );
    }

    public function test_get_webhook_secret_helper_reads_webhook_only(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );
        $this->assertSame( '', Order_Webhook::get_webhook_secret() );

        // The retired shared secret is never consulted, even when still present.
        update_option( 'gecx_api_secret', 'legacy_secret' );
        $this->assertSame( '', Order_Webhook::get_webhook_secret() );
        delete_option( 'gecx_api_secret' );

        $webhook = new WC_Webhook();
        $webhook->set_secret( 'webhook_consumer_secret' );
        $webhook_id = $webhook->save();
        update_option( 'gecx_webhook_id', $webhook_id );
        $this->assertSame( 'webhook_consumer_secret', Order_Webhook::get_webhook_secret() );
    }

    public function test_ensure_order_webhook_woocommerce_not_active_returns_error(): void {
        if ( class_exists( 'WC_Webhook' ) ) {
            self::markTestSkipped( 'WC_Webhook is loaded in integration environment.' );
        }
        $res = Order_Webhook::ensure_order_webhook( 'cs_test_secret' );
        $this->assertTrue( $res instanceof WP_Error );
        $this->assertEquals( 'woocommerce_not_active', $res->get_error_code() );
        $this->assertSame( 500, $this->error_status( $res ) );
    }

    public function test_ensure_order_webhook_missing_secret_returns_error(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );
        $res = Order_Webhook::ensure_order_webhook( '' );
        $this->assertTrue( $res instanceof WP_Error );
        $this->assertEquals( 'missing_secret', $res->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res ) );
    }

    public function test_ensure_order_webhook_refuses_non_https_console_url(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );
        update_option( 'gecx_console_base_url', 'http://gecx.cloud.google.com' );
        $res = Order_Webhook::ensure_order_webhook( 'cs_test_secret' );
        $this->assertTrue( $res instanceof WP_Error );
        $this->assertEquals( 'console_url_refused', $res->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res ) );
    }

    public function test_ensure_order_webhook_refuses_malformed_console_url(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );
        update_option( 'gecx_console_base_url', 'javascript:alert(1)' );
        $res = Order_Webhook::ensure_order_webhook( 'cs_test_secret' );
        $this->assertTrue( $res instanceof WP_Error );
        $this->assertEquals( 'console_url_refused', $res->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res ) );
    }

    /**
     * Regression guard. sanitize_text_field() ahead of is_valid_session_id()
     * would strip the "%2f" and leave "sessabcdef", which passes the
     * allowlist and would be written into the WooCommerce customer session as
     * if the caller had sent it.
     */
    public function test_save_session_handler_rejects_percent_encoded_session_id(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'session_id', 'sess%2fabcdef' );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertTrue( $res instanceof WP_Error );
        $this->assertEquals( 'invalid_session_id', $res->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res ) );
    }

    public function test_save_session_handler_rejects_invalid_characters_and_length(): void {
        $rest_api = new REST_API();

        // Test invalid characters
        $request1 = new WP_REST_Request();
        $request1->set_param( 'session_id', 'sess<script>alert(1)</script>' );
        $res1 = $rest_api->session_attribution->save_session_handler( $request1 );
        $this->assertTrue( $res1 instanceof WP_Error );
        $this->assertEquals( 'invalid_session_id', $res1->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res1 ) );

        // Test excessive length (>256)
        $request2 = new WP_REST_Request();
        $request2->set_param( 'session_id', str_repeat( 'a', 300 ) );
        $res2 = $rest_api->session_attribution->save_session_handler( $request2 );
        $this->assertTrue( $res2 instanceof WP_Error );
        $this->assertEquals( 'invalid_session_id', $res2->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res2 ) );

        // Test missing session ID
        $request3 = new WP_REST_Request();
        $request3->set_param( 'session_id', '' );
        $res3 = $rest_api->session_attribution->save_session_handler( $request3 );
        $this->assertTrue( $res3 instanceof WP_Error );
        $this->assertEquals( 'missing_session_id', $res3->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res3 ) );

        // Test path traversal attempt
        $request4 = new WP_REST_Request();
        $request4->set_param( 'session_id', 'projects/../../locations/global/commerceSessions/abc' );
        $res4 = $rest_api->session_attribution->save_session_handler( $request4 );
        $this->assertTrue( $res4 instanceof WP_Error );
        $this->assertEquals( 'invalid_session_id', $res4->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res4 ) );

        // Test unconstrained slashes / invalid structure
        $request5 = new WP_REST_Request();
        $request5->set_param( 'session_id', 'foo/bar/baz' );
        $res5 = $rest_api->session_attribution->save_session_handler( $request5 );
        $this->assertTrue( $res5 instanceof WP_Error );
        $this->assertEquals( 'invalid_session_id', $res5->get_error_code() );
        $this->assertSame( 400, $this->error_status( $res5 ) );
    }

    public function test_save_session_handler_accepts_resource_name_format_with_slashes(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $session_id = 'projects/123456789012/locations/global/commerceSessions/TestSessionToken0123456789abcdefghijklmnopq';
        $request->set_param( 'session_id', $session_id );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertTrue( $res instanceof WP_REST_Response );
        $this->assertEquals( 200, $res->get_status() );
        $this->assertEquals( [ 'success' => true ], $res->get_data() );

        $session = function_exists( 'WC' ) ? WC()->session : null;
        if ( null !== $session ) {
            $this->assertEquals( $session_id, $session->get( 'gecx_session_id' ) );
        }

        // Also test plain alphanumeric session token
        $request_plain = new WP_REST_Request();
        $plain_id      = 'TestSessionToken0123456789abcdefghijklmnopq';
        $request_plain->set_param( 'session_id', $plain_id );
        $res_plain = $rest_api->session_attribution->save_session_handler( $request_plain );
        $this->assertTrue( $res_plain instanceof WP_REST_Response );
        $this->assertEquals( 200, $res_plain->get_status() );
    }

    /**
     * Once the store is linked, the widget names its sessions in the linked
     * agent's project. A session ID naming any other project is stored and
     * logged, not refused: the backend refuses to attribute an order to it.
     *
     * @dataProvider session_ids_outside_the_linked_project_cases
     */
    public function test_save_session_handler_logs_a_session_outside_the_linked_project( string $session_id, string $logged ): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $session_id, $_COOKIE['gecx_session_id'] ?? null );
        $this->assertCount( 1, $this->logs );
        $this->assertSame( 'warning', $this->logs[0]['level'] );
        $this->assertStringContainsString( 'names ' . $logged . ',', $this->logs[0]['message'] );
    }

    /**
     * The backend attributes an order only to a session in the linked
     * project. Replacing one the browser already has bound with an ID outside
     * it would silently cost the shopper's next order its attribution.
     *
     * @dataProvider session_ids_outside_the_linked_project_cases
     */
    public function test_save_session_handler_keeps_a_bound_session_in_the_linked_project( string $session_id, string $logged ): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        $bound = 'projects/123/locations/global/commerceSessions/sess-own';
        $this->session_mock()->set( 'gecx_session_id', $bound );

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $bound, $this->session_mock()->get( 'gecx_session_id' ) );
        $this->assertNotSame( $session_id, $_COOKIE['gecx_session_id'] ?? null );
        $this->assertCount( 1, $this->logs );
        $this->assertSame( 'warning', $this->logs[0]['level'] );
        $this->assertStringContainsString( 'names ' . $logged . ',', $this->logs[0]['message'] );
        $this->assertStringContainsString( 'keeping the session already bound', $this->logs[0]['message'] );
    }

    /**
     * An uncookied guest who chatted before touching the cart has their
     * session only in the gecx_session_id cookie.
     */
    public function test_save_session_handler_keeps_a_cookie_bound_session_in_the_linked_project(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        $bound                      = 'projects/123/locations/global/commerceSessions/sess-own';
        $_COOKIE['gecx_session_id'] = $bound;

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'sess-bare-abc123' );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $bound, $_COOKIE['gecx_session_id'] );
        $this->assertSame( $bound, $this->session_mock()->get( 'gecx_session_id' ) );
    }

    /**
     * A bound session the backend would not attribute anyway is no reason to
     * refuse the new one.
     */
    public function test_save_session_handler_replaces_a_bound_session_outside_the_linked_project(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        $this->session_mock()->set( 'gecx_session_id', 'sess-bare-old' );
        $session_id = 'projects/987654321/locations/global/commerceSessions/sess-foreign';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $session_id, $this->session_mock()->get( 'gecx_session_id' ) );
        $this->assertSame( $session_id, $_COOKIE['gecx_session_id'] ?? null );
        $this->assertStringContainsString( 'storing it for the backend to decide', $this->logs[0]['message'] );
    }

    public function test_save_session_handler_replaces_a_bound_session_with_one_in_the_linked_project(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        $this->session_mock()->set( 'gecx_session_id', 'projects/123/locations/global/commerceSessions/sess-old' );
        $session_id = 'projects/123/locations/global/commerceSessions/sess-new';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $session_id, $this->session_mock()->get( 'gecx_session_id' ) );
        $this->assertSame( [], $this->logs );
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public function session_ids_outside_the_linked_project_cases(): array {
        return [
            'another project'               => [ 'projects/987654321/locations/global/commerceSessions/sess-foreign', 'project 987654321' ],
            'a project sharing the prefix'  => [ 'projects/1234/locations/global/omnichannelSessions/sess-foreign', 'project 1234' ],
            'a bare session ID, no project' => [ 'sess-bare-abc123', 'no project' ],
        ];
    }

    public function test_save_session_handler_accepts_a_session_in_the_linked_project(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        $session_id = 'projects/123/locations/global/omnichannelSessions/sess-own';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( $session_id, $_COOKIE['gecx_session_id'] ?? null );
        $this->assertSame( [], $this->logs );
    }

    public function test_linked_project_follows_the_active_agent_name_filter(): void {
        // The widget takes its project number from the filtered agent name,
        // so the session IDs it sends are checked against the same value.
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-456' );
        add_filter(
            'gecx_active_agent_name',
            static function () {
                return 'projects/777/locations/global/agents/agent-override';
            }
        );

        $this->assertTrue( Session_Attribution::is_in_linked_project( 'projects/777/locations/global/commerceSessions/sess' ) );
        $this->assertFalse( Session_Attribution::is_in_linked_project( 'projects/123/locations/global/commerceSessions/sess' ) );
    }

    public function test_every_session_passes_the_project_check_when_the_agent_name_carries_no_project(): void {
        $session_id = 'projects/987654321/locations/global/commerceSessions/sess';

        // Not linked.
        $this->assertTrue( Session_Attribution::is_in_linked_project( $session_id ) );

        // Linked under a name with no project number to compare against.
        update_option( 'gecx_agent_name', 'agents/agent-456' );
        $this->assertTrue( Session_Attribution::is_in_linked_project( $session_id ) );
    }

    public function test_ensure_order_webhook_success_creates_and_updates_webhook(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );

        $created = Order_Webhook::ensure_order_webhook( 'cs_created_secret' );
        $this->assertTrue( $created instanceof WC_Webhook );
        $this->assertSame( 'order.created', $created->get_topic() );
        $this->assertSame( 'https://gecx.cloud.google.com/woocommerce/webhook', $created->get_delivery_url() );
        $this->assertSame( 'cs_created_secret', $created->get_secret() );
        $this->assertSame( 'active', $created->get_status() );
        $this->assertSame( 'wp_api_v3', $created->get_api_version() );
        $created_id = $created->get_id();
        $this->assertEquals( $created_id, get_option( 'gecx_webhook_id' ) );

        // Update existing webhook
        $updated = Order_Webhook::ensure_order_webhook( 'cs_updated_secret' );
        $this->assertTrue( $updated instanceof WC_Webhook );
        $this->assertSame( $created_id, $updated->get_id() );
        $this->assertSame( 'https://gecx.cloud.google.com/woocommerce/webhook', $updated->get_delivery_url() );
        $this->assertSame( 'cs_updated_secret', $updated->get_secret() );
    }

    public function test_ensure_order_webhook_deduplicates_existing_webhook_without_saved_option(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );

        // Create pre-existing webhook directly in WC_Webhook without saving gecx_webhook_id option
        $existing = new WC_Webhook();
        $existing->set_name( 'GECX Agent Order Created' );
        $existing->set_topic( 'order.created' );
        $existing->set_delivery_url( 'https://original.com/webhook' );
        $existing->set_secret( 'cs_original_secret' );
        $existing_id = $existing->save();

        $this->assertEquals( '', get_option( 'gecx_webhook_id', '' ) );

        // Call ensure_order_webhook - should locate existing webhook and update it rather than duplicating
        $result = Order_Webhook::ensure_order_webhook( 'cs_new_secret' );
        $this->assertTrue( $result instanceof WC_Webhook );
        $this->assertSame( $existing_id, $result->get_id() );
        $this->assertEquals( $existing_id, get_option( 'gecx_webhook_id' ) );
        // A stale delivery URL is rewritten to the console webhook URL.
        $this->assertSame( 'https://gecx.cloud.google.com/woocommerce/webhook', $result->get_delivery_url() );
        $this->assertSame( 'cs_new_secret', $result->get_secret() );
        $webhooks = \WC_Data_Store::load( 'webhook' )->search_webhooks( [ 'search' => 'GECX Agent Order Created' ] );
        $this->assertIsArray( $webhooks );
        $this->assertCount( 1, $webhooks );
    }

    public function test_order_created_webhooks_handler_with_explicit_consumer_secret(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'consumer_secret', 'cs_explicit_webhooks_test_123' );

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $this->assertEquals( 200, $response->get_status() );
        $data = $this->rest_data( $response );
        $this->assertTrue( $data['success'] );
        $this->assertIsInt( $data['webhook_id'] );
        $this->assertFalse( get_option( 'gecx_consumer_secret' ) );

        $webhook = new WC_Webhook( $data['webhook_id'] );
        $this->assertSame( 'order.created', $webhook->get_topic() );
        $this->assertSame( 'cs_explicit_webhooks_test_123', $webhook->get_secret() );
        $this->assertSame( 'https://gecx.cloud.google.com/woocommerce/webhook', $webhook->get_delivery_url() );
    }

    public function test_order_created_webhooks_handler_with_existing_secret(): void {
        delete_option( 'gecx_api_secret' );
        $existing_webhook = new WC_Webhook();
        $existing_webhook->set_secret( 'cs_preexisting_secret' );
        $webhook_id = $existing_webhook->save();
        update_option( 'gecx_webhook_id', $webhook_id );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_REST_Response );
        $this->assertEquals( 200, $response->get_status() );
        $data = $this->rest_data( $response );
        $this->assertTrue( $data['success'] );
        $this->assertIsInt( $data['webhook_id'] );

        $webhook = new WC_Webhook( $data['webhook_id'] );
        $this->assertSame( 'cs_preexisting_secret', $webhook->get_secret() );
    }

    public function test_order_created_webhooks_handler_missing_secret_returns_400(): void {
        delete_option( 'gecx_api_secret' );
        delete_option( 'gecx_webhook_id' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();

        $response = $rest_api->order_webhook->order_created_webhooks_handler( $request );
        $this->assertTrue( $response instanceof WP_Error );
        $this->assertEquals( 'missing_secret', $response->get_error_code() );
        $this->assertSame( 400, $this->error_status( $response ) );
    }

    public function test_enable_wc_auth_for_custom_endpoints_returns_true_for_resolved_custom_routes(): void {
        $rest_api = new REST_API();

        $routes = [
            '/gecx/v1/webhooks/order-created',
            '/gecx/v1/webhooks/order-created/',
            '/gecx/v1/public-key',
            '/gecx/v1/public-key/',
            // WordPress hands the route over with whatever leading slashes the
            // request carried, so the match has to normalise them.
            '///gecx/v1/public-key',
            'gecx/v1/public-key',
        ];

        foreach ( $routes as $route ) {
            $request = new WP_REST_Request( 'POST', $route );
            $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ), $route );
        }
    }

    /**
     * The widening runs on 'determine_current_user'. WP::init() resolves the
     * current user immediately before WP::parse_request(), so on a front
     * controller request it always runs before WordPress has resolved a route,
     * and the only thing available to match is what the request says about
     * itself.
     *
     * Matching that is what allowed a key admitted for a plugin route to be
     * spent on a core one, so it must decline instead. WooCommerce re-offers
     * the key after parse_request() via
     * WC_REST_Authentication::authentication_fallback(), which is where the
     * routes above are matched.
     */
    public function test_enable_wc_auth_declines_before_wordpress_resolves_a_route(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/wp-json/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        $_SERVER['REQUEST_URI'] = '/index.php?rest_route=%2Fgecx%2Fv1%2Fpublic-key';
        $_GET['rest_route']     = '/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        $_GET                = [];
        $_POST['rest_route'] = '/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        // WooCommerce's own answer still passes through untouched.
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( true ) );
    }

    /**
     * An array cannot name a route, whether it arrives resolved or not.
     */
    public function test_enable_wc_auth_refuses_a_resolved_route_that_is_not_a_string(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_param( 'rest_route', [ '/gecx/v1/public-key' ] );

        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    public function test_enable_wc_auth_for_custom_endpoints_returns_original_for_other_paths(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'GET', '/gecx/v1/session' );
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( true, $request ) );

        $request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        // False positives: hypothetical subpath.
        $request = new WP_REST_Request( 'GET', '/gecx/v1/public-key-rotate' );
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        // WordPress resolved no route at all, so nothing is dispatched.
        $request = new WP_REST_Request( 'GET', '' );
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    /**
     * A double-encoded separator must not collapse into a real route.
     *
     * parse_str() decodes once, leaving the literal "%2F".
     * sanitize_text_field() used to strip that octet, turning
     * "%2Fgecx/v1/public-key" into "gecx/v1/public-key" and enabling
     * WooCommerce key authentication for a route WordPress would never
     * dispatch. The route is matched raw now, so the two agree again.
     */
    public function test_enable_wc_auth_ignores_a_double_encoded_route_separator(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/index.php?rest_route=%252Fgecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );
    }

    public function test_enable_wc_auth_for_custom_endpoints_empty_uri(): void {
        $rest_api = new REST_API();
        unset( $_SERVER['REQUEST_URI'] );
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( true ) );
    }

    /**
     * The route WordPress resolved wins over anything the request path says.
     */
    public function test_enable_wc_auth_honours_resolved_route_over_path(): void {
        $rest_api = new REST_API();

        $request                = new WP_REST_Request( 'GET', '/wp/v2/users' );
        $_SERVER['REQUEST_URI'] = '/wp-json/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        $request                = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users';
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    /**
     * A rest_route parameter redirects dispatch away from the path, so a path
     * naming an authenticated route must not enable key authentication for the
     * core route that actually runs.
     */
    public function test_enable_wc_auth_refuses_rest_route_spoofing_an_authenticated_path(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/gecx/v1/public-key?rest_route=/wp/v2/users';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        $_SERVER['REQUEST_URI'] = '/wp-json/gecx/v1/public-key';
        $_GET['rest_route']     = '/wp/v2/users';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        $_GET = [];
        $_POST['rest_route'] = '/wp/v2/users';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );
    }

    /**
     * The old path match was unanchored, so any path ending in one of these
     * route names satisfied it whether or not it was a REST request.
     */
    public function test_enable_wc_auth_refuses_authenticated_route_name_outside_the_rest_prefix(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/anything/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        // A planted second prefix resolves to a route that is not on the list.
        $_SERVER['REQUEST_URI'] = '/wp-json/x/wp-json/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );
    }

    /**
     * Off the front controller no REST route is dispatched at all, so a
     * rest_route parameter there names nothing.
     */
    public function test_enable_wc_auth_ignores_rest_route_on_admin_ajax(): void {
        $rest_api = new REST_API();

        $_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-ajax.php';
        $_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php?rest_route=/gecx/v1/public-key';
        $_GET['rest_route']     = '/gecx/v1/public-key';

        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        // A route WordPress has already resolved is honoured whatever the
        // entry point, because that is what it is going to dispatch.
        $request = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

    /**
     * rest_route[]= arrives as an array, which cannot name a route.
     */
    public function test_enable_wc_auth_refuses_array_valued_rest_route(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/index.php?rest_route[]=/gecx/v1/public-key';
        $_GET['rest_route']     = [ '/gecx/v1/public-key' ];

        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );
    }

    /**
     * Install layout used to decide this, because the widening parsed the
     * request path and had to find the home path and the REST prefix in it. It
     * reads the route WordPress resolved now, which is already relative to
     * both, so neither a subdirectory install nor a renamed prefix changes the
     * answer, and a path alone never produces one.
     */
    public function test_enable_wc_auth_is_independent_of_install_layout(): void {
        $rest_api = new REST_API();

        $_SERVER['REQUEST_URI'] = '/shop/wp-json/gecx/v1/public-key';
        $this->assertFalse( $rest_api->console->enable_wc_auth_for_custom_endpoints( false ) );

        $request = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        $_SERVER['REQUEST_URI'] = '/api/gecx/v1/public-key';
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
    }

	public function test_refresh_token_handler_success(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$user_id                   = self::factory()->user->create(
			[
				'user_email' => 'customer@example.com',
				'role'       => 'customer',
			]
		);
		wp_set_current_user( $user_id );

		$request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Origin', 'http://example.org' );
		$request->set_header( 'Referer', 'http://example.org/shop/' );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $this->rest_data( $response );
		$this->assertTrue( $data['success'] );
		$this->assertIsString( $data['customer_jwt'] );
		$this->assertNotSame( '', $data['customer_jwt'] );
		$pub_key = Auth::get_public_key();
		$this->assertNotNull( $pub_key );
		$this->assertTrue( $this->verify_rs256_jwt( $data['customer_jwt'], $pub_key ) );
	}

	public function test_refresh_token_handler_logged_out_returns_guest_jwt(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Origin', 'http://example.org' );
		$request->set_header( 'Referer', 'http://example.org/shop/' );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );

		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$data = $this->rest_data( $response );
		$this->assertTrue( $data['success'] );
		$this->assertIsString( $data['customer_jwt'] );
		$this->assertNotSame( '', $data['customer_jwt'] );
		$pub_key = Auth::get_public_key();
		$this->assertNotNull( $pub_key );
		$this->assertTrue( $this->verify_rs256_jwt( $data['customer_jwt'], $pub_key ) );
		$payload = $this->decode_jwt_payload( $data['customer_jwt'] );
		$this->assertNotNull( $payload );
		$this->assertEquals( 0, $payload['user_id'] );
	}

	public function test_refresh_token_handler_no_secret_returns_500(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		wp_set_current_user( 0 );
		delete_option( 'gecx_api_secret' );
		delete_option( 'gecx_keypair' );
		add_filter( 'salt', '__return_empty_string' );

		try {
			$request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_header( 'Origin', 'http://example.org' );
			$request->set_header( 'Referer', 'http://example.org/shop/' );
			$request->set_header( 'Sec-Fetch-Site', 'same-origin' );

            $response = rest_get_server()->dispatch( $request );
            $this->assertErrorResponse( 'jwt_generation_failed', $response, 500 );
        } finally {
            remove_filter( 'salt', '__return_empty_string' );
        }
    }

    public function test_get_public_key_handler_success(): void {
        wp_set_current_user( 1 );
        delete_option( 'gecx_keypair' );

        $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $response = rest_get_server()->dispatch( $request );

        $this->assertSame( 200, $response->get_status() );
        $data = $this->rest_data( $response );
        $this->assertIsString( $data['public_key'] );
        $this->assertStringContainsString( 'BEGIN PUBLIC KEY', $data['public_key'] );
    }

    public function test_get_public_key_handler_failure_returns_500(): void {
        wp_set_current_user( 1 );
        delete_option( 'gecx_keypair' );
        add_filter( 'salt', '__return_empty_string' );

        try {
            $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
            $response = rest_get_server()->dispatch( $request );

            $this->assertErrorResponse( 'rest_cannot_retrieve_key', $response, 500 );
        } finally {
            remove_filter( 'salt', '__return_empty_string' );
        }
    }

    public function test_public_key_route_permission_callback_admin_success(): void {
        wp_set_current_user( 1 );
        $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $response = rest_get_server()->dispatch( $request );

        $this->assertSame( 200, $response->get_status() );
    }

    public function test_public_key_route_permission_callback_non_admin_failure(): void {
        $this->ensure_user_with_id( 42, 'customer_42', 'customer' );
        wp_set_current_user( 42 );
        $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_forbidden', $response, 403 );
    }

    public function test_public_key_route_permission_callback_unauthenticated_failure(): void {
        wp_set_current_user( 0 );
        $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $response = rest_get_server()->dispatch( $request );

        $this->assertErrorResponse( 'rest_forbidden', $response, 403 );
    }

    /**
     * The batch route is not a cart route, so WooCommerce sets no Cart-Token
     * on the batch response. The token reaches the client only inside the
     * body, in each sub-response envelope. Lift it to a header so a caller
     * reading headers sees the same thing on /batch as on /cart.
     */
    public function test_batch_cart_token_is_exposed_as_a_response_header(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ] );

        $result = $rest_api->cart_session->expose_batch_cart_token_header( $response, rest_get_server(), $request );

        $this->assertSame( 'a.cart.token', $result->get_headers()['Cart-Token'] );
    }

    public function test_batch_cart_token_exposure_leaves_the_body_alone(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $payload  = [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ];
        $response = new WP_REST_Response( $payload );

        $result = $rest_api->cart_session->expose_batch_cart_token_header( $response, rest_get_server(), $request );

        $this->assertSame( $payload, $result->get_data() );
    }

    /**
     * Sub-requests run in order, so the token the last one reports is the one
     * that describes the session the batch leaves behind.
     */
    public function test_batch_cart_token_exposure_takes_the_last_token(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status' => 200,
                    'headers' => [ 'cart-token' => 'first.token' ],
                    'body' => [],
                ],
                [
                    'status' => 200,
                    'headers' => [ 'Cart-Token' => 'second.token' ],
                    'body' => [],
                ],
            ],
        ] );

        $result = $rest_api->cart_session->expose_batch_cart_token_header( $response, rest_get_server(), $request );

        $this->assertSame( 'second.token', $result->get_headers()['Cart-Token'] );
    }

    public function test_batch_cart_token_exposure_adds_nothing_when_no_sub_response_carries_one(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status' => 400,
                    'headers' => [],
                    'body' => [ 'code' => 'nope' ],
                ],
            ],
        ] );

        $result = $rest_api->cart_session->expose_batch_cart_token_header( $response, rest_get_server(), $request );

        $this->assertArrayNotHasKey( 'Cart-Token', $result->get_headers() );
    }

    /**
     * Cart routes set their own Cart-Token. Nothing to lift, nothing to touch.
     */
    public function test_cart_route_response_is_not_touched_by_batch_token_exposure(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart' );
        $response = new WP_REST_Response( [ 'items_count' => 0 ] );
        $response->header( 'Cart-Token', 'a.cart.token' );

        $result = $rest_api->cart_session->expose_batch_cart_token_header( $response, rest_get_server(), $request );

        $this->assertSame( [ 'items_count' => 0 ], $result->get_data() );
        $this->assertSame( 'a.cart.token', $result->get_headers()['Cart-Token'] );
    }

    /**
     * The tests above call the callback directly, which proves what it does
     * but not that anything calls it. Go through rest_post_dispatch so a
     * callback that is never registered, or registered under the wrong name,
     * fails here.
     *
     * Only the header is asserted. What else the plugin does to a batch
     * response on this filter is the business of the tests that cover it.
     */
    public function test_batch_cart_token_header_is_set_through_rest_post_dispatch(): void {
        new REST_API();
        $request = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ] );

        $result = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );

        $this->assertSame( 'a.cart.token', $result->get_headers()['Cart-Token'] );
    }

    public function test_batch_token_exposure_returns_non_response_values_unchanged(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $error    = new WP_Error( 'woocommerce_rest_batch_error', 'Nope.' );

        $this->assertSame( $error, $rest_api->cart_session->expose_batch_cart_token_header( $error, rest_get_server(), $request ) );
    }

    /**
     * The cart token is a bearer credential. It belongs in the Cart-Token
     * response header, which WooCommerce sets and exposes through CORS, and
     * nowhere else. A body carrying it reaches wp.data, session-replay tools,
     * HAR files and caches; a header reaches none of those.
     */
    public function test_post_dispatch_does_not_copy_the_cart_token_into_the_cart_body(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart' );
        $response = new WP_REST_Response( [
            'items' => [],
            'items_count' => 0,
        ] );
        $response->header( 'Cart-Token', 'a.cart.token' );

        $result = $rest_api->cart_session->sync_cart_session_after_dispatch( $response, rest_get_server(), $request );
        $this->assertInstanceOf( WP_REST_Response::class, $result );

        $this->assertSame( [
            'items' => [],
            'items_count' => 0,
        ], $result->get_data() );
        $this->assertSame( 'a.cart.token', $result->get_headers()['Cart-Token'] );
    }

    /**
     * The token also arrives on the request, and was copied from there
     * whenever the response header was absent.
     */
    public function test_post_dispatch_does_not_copy_a_request_cart_token_into_the_cart_body(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart' );
        $this->send_cart_token( $request, 'a.cart.token' );
        $response = new WP_REST_Response( [ 'items_count' => 0 ] );

        $result = $rest_api->cart_session->sync_cart_session_after_dispatch( $response, rest_get_server(), $request );
        $this->assertInstanceOf( WP_REST_Response::class, $result );

        $this->assertArrayNotHasKey( 'id', $this->rest_data( $result ) );
    }

    /**
     * Cart item sub-resources define their own 'id', the product ID. The
     * mirroring overwrote it, corrupting those responses.
     */
    public function test_post_dispatch_leaves_a_cart_item_id_alone(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart/items' );
        $response = new WP_REST_Response( [
            'id' => 99,
            'quantity' => 2,
        ] );
        $response->header( 'Cart-Token', 'a.cart.token' );

        $result = $rest_api->cart_session->sync_cart_session_after_dispatch( $response, rest_get_server(), $request );
        $this->assertInstanceOf( WP_REST_Response::class, $result );

        $this->assertSame( 99, $this->rest_data( $result )['id'] );
    }

    public function test_post_dispatch_does_not_copy_the_cart_token_into_batch_sub_responses(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $payload  = [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ];
        $response = new WP_REST_Response( $payload );

        $result = $rest_api->cart_session->sync_cart_session_after_dispatch( $response, rest_get_server(), $request );
        $this->assertInstanceOf( WP_REST_Response::class, $result );

        $this->assertSame( $payload, $result->get_data() );
    }

    /**
     * The filter runs on every dispatch, so it has to hand back whatever it
     * was given, including the errors and non-arrays it cannot read.
     */
    public function test_post_dispatch_returns_non_response_values_unchanged(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart' );
        $error    = new WP_Error( 'woocommerce_rest_cart_error', 'Nope.' );

        $this->assertSame( $error, $rest_api->cart_session->sync_cart_session_after_dispatch( $error, rest_get_server(), $request ) );
    }
    /**
     * The batch body repeats each sub-response's headers, so the token
     * WooCommerce issued for a cart sub-request is sitting in the payload as
     * data. It is on the response as a header by the time this runs; take the
     * body copy away.
     */
    public function test_batch_body_loses_the_cart_token(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ] );

        $result = $rest_api->cart_session->strip_cart_token_from_batch_body( $response, rest_get_server(), $request );

        $this->assertSame( [], $this->batch_responses( $result )[0]['headers'] );
    }

    /**
     * A sub-response carries headers a client legitimately reads. Only the
     * credential goes.
     */
    public function test_batch_body_keeps_every_other_sub_response_header(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [
                        'Nonce'      => 'a-nonce',
                        'CART-TOKEN' => 'a.cart.token',
                        'Cart-Hash'  => 'a-hash',
                    ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ] );

        $result = $rest_api->cart_session->strip_cart_token_from_batch_body( $response, rest_get_server(), $request );

        $this->assertSame(
            [
                'Nonce' => 'a-nonce',
                'Cart-Hash' => 'a-hash',
            ],
            $this->batch_responses( $result )[0]['headers']
        );
    }

    public function test_batch_body_stripping_leaves_sub_response_bodies_alone(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [ 'Cart-Token' => 'a.cart.token' ],
                    'body'    => [
                        'items_count' => 1,
                        'id' => 99,
                    ],
                ],
            ],
        ] );

        $result    = $rest_api->cart_session->strip_cart_token_from_batch_body( $response, rest_get_server(), $request );
        $responses = $this->batch_responses( $result );

        $this->assertSame( [
            'items_count' => 1,
            'id' => 99,
        ], $responses[0]['body'] );
        $this->assertSame( 200, $responses[0]['status'] );
    }

    public function test_batch_body_stripping_covers_every_sub_response(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status' => 200,
                    'headers' => [ 'cart-token' => 'first.token' ],
                    'body' => [],
                ],
                [
                    'status' => 200,
                    'headers' => [ 'Cart-Token' => 'second.token' ],
                    'body' => [],
                ],
            ],
        ] );

        $result    = $rest_api->cart_session->strip_cart_token_from_batch_body( $response, rest_get_server(), $request );
        $responses = $this->batch_responses( $result );

        $this->assertSame( [], $responses[0]['headers'] );
        $this->assertSame( [], $responses[1]['headers'] );
    }

    /**
     * Cart routes answer with the token in a header and nothing in the body.
     * There is nothing here to strip, and nothing to rewrite.
     */
    public function test_cart_route_body_is_not_touched_by_stripping(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/cart' );
        $payload  = [
            'items_count' => 0,
            'responses' => [ [ 'headers' => [ 'Cart-Token' => 'a.cart.token' ] ] ],
        ];
        $response = new WP_REST_Response( $payload );

        $result = $rest_api->cart_session->strip_cart_token_from_batch_body( $response, rest_get_server(), $request );

        $this->assertSame( $payload, $result->get_data() );
    }

    public function test_batch_body_stripping_returns_non_response_values_unchanged(): void {
        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $error    = new WP_Error( 'woocommerce_rest_batch_error', 'Nope.' );

        $this->assertSame( $error, $rest_api->cart_session->strip_cart_token_from_batch_body( $error, rest_get_server(), $request ) );
    }

    /**
     * The two halves have to compose: the token ends up on the response as a
     * header, and nowhere in the body. Dispatching covers the priorities that
     * order them, which calling the callbacks directly does not.
     */
    public function test_dispatching_a_batch_moves_the_cart_token_from_body_to_header(): void {
        new REST_API();
        $request = new WP_REST_Request();
        $request->set_route( '/wc/store/v1/batch' );
        $response = new WP_REST_Response( [
            'responses' => [
                [
                    'status'  => 200,
                    'headers' => [
                        'Cart-Token' => 'a.cart.token',
                        'Nonce' => 'a-nonce',
                    ],
                    'body'    => [ 'items_count' => 1 ],
                ],
            ],
        ] );

        $result = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );

        $this->assertSame( 'a.cart.token', $result->get_headers()['Cart-Token'] );
        $this->assertSame( [ 'Nonce' => 'a-nonce' ], $result->get_data()['responses'][0]['headers'] );
        $this->assertStringNotContainsString( 'a.cart.token', (string) wp_json_encode( $result->get_data() ) );
    }

    public function test_auth_context_handler_returns_fresh_nonce_and_customer_jwt_when_logged_in(): void {
        $user_id = self::factory()->user->create(
            [
                'user_email' => 'buyer@shop.test',
            ]
        );
        wp_set_current_user( $user_id );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_header( 'Referer', home_url( '/shop/' ) );

        $response = $rest_api->auth_context->auth_context_handler( $request );

        $this->assertSame( 200, $response->get_status() );

        $data = $this->rest_data( $response );
        $this->assertTrue( $data['success'] );
        $this->assertIsString( $data['nonce'] );
        $this->assertNotSame( '', $data['nonce'] );
        $this->assertTrue( (bool) wp_verify_nonce( $data['nonce'], 'wp_rest' ) );
        $this->assertIsString( $data['customer_jwt'] );
        $this->assertNotSame( '', $data['customer_jwt'] );

        $headers = $response->get_headers();
        $this->assertArrayHasKey( 'Cache-Control', $headers );
        $this->assertStringContainsString( 'no-cache', $headers['Cache-Control'] );
        $this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
        $this->assertStringContainsString( 'private', $headers['Cache-Control'] );
        $this->assertSame( 'Cookie, Origin', $headers['Vary'] );
    }

    public function test_auth_context_handler_restores_cookie_user_when_rest_cookie_check_zeroed_current_user(): void {
        // Simulate WordPress's rest_cookie_check_errors() calling wp_set_current_user( 0 )
        // when GET /wp-json/gecx/v1/auth-context is dispatched without X-WP-Nonce.
        wp_set_current_user( 0 );
        $this->ensure_user_with_id( 77, 'buyer77', 'customer', 'buyer@shop.test' );
        $cookie = wp_generate_auth_cookie( 77, time() + 3600, 'logged_in' );
        $_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();
        $request->set_header( 'Referer', home_url( '/shop/' ) );

        $response = $rest_api->auth_context->auth_context_handler( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 0, get_current_user_id() );

        $data = $this->rest_data( $response );
        $this->assertTrue( $data['success'] );
        $this->assertIsString( $data['nonce'] );
        $this->assertNotSame( '', $data['nonce'] );
        $this->assertIsString( $data['customer_jwt'] );
        $this->assertNotSame( '', $data['customer_jwt'] );

        // Verify the JWT was minted for user 77 (not guest user_id=0).
        $payload = $this->decode_jwt_payload( $data['customer_jwt'] );
        $this->assertNotNull( $payload );
        $this->assertSame( 77, $payload['user_id'] );
        $this->assertSame( 'buyer@shop.test', $payload['user_email'] );

        // Verify the nonce validates when user 77 is active on subsequent REST requests.
        wp_set_current_user( 77 );
        $this->assertTrue( (bool) wp_verify_nonce( $data['nonce'], 'wp_rest' ) );
    }

	public function test_auth_context_permissions_enforces_same_origin_and_rejects_cross_site(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();

		// Same-origin request succeeds.
		$same_origin_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$same_origin_req->set_header( 'Origin', 'https://example.org' );
		$same_origin_req->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$same_origin_req->set_header( 'Referer', 'https://example.org/shop/' );
		$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $same_origin_req ) );

		// Cross-site Fetch Metadata is rejected.
		$cross_site_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$cross_site_req->set_header( 'Sec-Fetch-Site', 'cross-site' );
		$perm = $rest_api->auth_context->check_auth_context_permissions( $cross_site_req );
		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );

		// Cross-origin Origin header is rejected.
		$cross_origin_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$cross_origin_req->set_header( 'Origin', 'https://evil.example.net' );
		$perm = $rest_api->auth_context->check_auth_context_permissions( $cross_origin_req );
		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );

		// Cross-origin Referer header (without Origin) is rejected.
		$cross_referer_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$cross_referer_req->set_header( 'Referer', 'https://evil.example.net/attack.html' );
		$perm = $rest_api->auth_context->check_auth_context_permissions( $cross_referer_req );
		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );
	}

	public function test_auth_context_permissions_rejects_a_request_carrying_no_origin_signal(): void {
		// No Sec-Fetch-Site, no Origin, no Referer: a cross-origin <script src>
		// under Referrer-Policy: no-referrer looks exactly like this, as does a
		// non-browser client replaying a stolen cookie.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );

		$perm = $rest_api->auth_context->check_auth_context_permissions( $request );

		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );
	}

	public function test_auth_context_permissions_rejects_sec_fetch_site_none(): void {
		// "none" is what a browser sends for a user-initiated load with no
		// initiator document, which a POST-only route cannot receive from a
		// browser at all. What is left is a client setting the header itself,
		// so it is refused even when the Origin looks right.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Sec-Fetch-Site', 'none' );
		$request->set_header( 'Origin', 'https://example.org' );

		$perm = $rest_api->auth_context->check_auth_context_permissions( $request );

		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );
	}

	public function test_auth_context_permissions_accepts_a_same_origin_referer_without_origin(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Referer', 'https://example.org/shop/product-1' );

		$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $request ) );
	}

	public function test_auth_context_permissions_accepts_https_origin_when_home_url_is_http(): void {
		// Behind a TLS-terminating proxy or flexible SSL, home_url() stays http
		// while the browser reports an https Origin. Refusing that pairing
		// would take the widget offline on a healthy store.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Origin', 'https://example.org' );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Referer', 'https://example.org/shop/' );

		$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $request ) );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_auth_context_permissions_accepts_the_site_url_host(): void {
		// WordPress in a subdirectory of the storefront: home_url() and
		// site_url() disagree, and requests legitimately arrive from either.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$home_filter               = static fn() => 'https://shop.example.com';
		$site_filter               = static fn() => 'https://wp.example.com';
		add_filter( 'home_url', $home_filter );
		add_filter( 'site_url', $site_filter );

		try {
			$rest_api = new REST_API();
			$request  = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
			$request->set_header( 'Origin', 'https://wp.example.com' );

			$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $request ) );
		} finally {
			remove_filter( 'home_url', $home_filter );
			remove_filter( 'site_url', $site_filter );
		}
	}

	public function test_auth_context_permissions_treats_default_ports_as_equal(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Origin', 'https://example.org:443' );
		$request->set_header( 'Referer', 'https://example.org:443/shop/' );

		$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $request ) );
	}

	public function test_auth_context_permissions_rejects_a_mismatched_explicit_port(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Origin', 'https://example.org:8443' );

		$perm = $rest_api->auth_context->check_auth_context_permissions( $request );

		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );
	}

	public function test_auth_context_permissions_rejects_a_non_http_origin_scheme(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$rest_api                  = new REST_API();
		$request                   = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Origin', 'chrome-extension://example.com' );

		$perm = $rest_api->auth_context->check_auth_context_permissions( $request );

		$this->assertInstanceOf( WP_Error::class, $perm );
		$this->assertSame( 403, $this->error_status( $perm ) );
	}

	/**
	 * @group ms-excluded
	 */
	public function test_auth_context_allowed_origins_are_filterable(): void {
		// Escape hatch for a headless front end or a mapped domain that
		// WordPress itself has no record of.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		add_filter(
			'gecx_auth_context_allowed_origins',
			static function ( $urls ) {
				$urls[] = 'https://headless.example.net';
				return $urls;
			}
		);

		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Origin', 'https://headless.example.net' );

		$this->assertTrue( true === $rest_api->auth_context->check_auth_context_permissions( $request ) );
	}

    /**
     * Only POST is registered, but WordPress dispatches GET ?_method=POST to
     * POST handlers. A CDN told to cache everything keys on the method that
     * crossed the wire, so it would store the response, nonce and customer
     * JWT included, for the next visitor. A same-origin <img> injected into
     * any store page would send exactly this request with the shopper's
     * cookies.
     */
    public function test_auth_context_permissions_refuse_a_get_dispatched_as_post(): void {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
        $request->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $request->set_header( 'Referer', 'https://example.org/product/hoodie/' );

        $perm = ( new REST_API() )->auth_context->check_auth_context_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 'rest_method_not_allowed', $perm->get_error_code() );
        $this->assertSame( 405, $this->error_status( $perm ) );
    }

	public function test_auth_context_permissions_accept_a_post_that_arrived_as_post(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$request = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Origin', 'https://example.org' );
		$request->set_header( 'Referer', 'https://example.org/shop/' );

		$this->assertTrue( true === ( new REST_API() )->auth_context->check_auth_context_permissions( $request ) );
	}

	public function test_refresh_token_permissions_accept_a_same_origin_post_with_a_nonce(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Origin', 'https://example.org' );
		$request->set_header( 'Referer', 'https://example.org/shop/' );

		$this->assertTrue( true === ( new REST_API() )->auth_context->check_refresh_token_permissions( $request ) );
	}

    public function test_refresh_token_permissions_still_require_a_nonce(): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
        $request->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $request->set_header( 'Origin', 'https://example.org' );

        $perm = ( new REST_API() )->auth_context->check_refresh_token_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    /**
     * The route hands out the same customer JWT as auth-context. A nonce does
     * not say where a request came from: logged-out shoppers share one, and
     * WordPress answers credentialed CORS preflights from any origin.
     */
    public function test_refresh_token_permissions_refuse_a_request_from_another_origin(): void {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $request->set_header( 'Sec-Fetch-Site', 'same-site' );
        $request->set_header( 'Origin', 'https://evil.example.org' );

        $perm = ( new REST_API() )->auth_context->check_refresh_token_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    /**
     * WordPress dispatches GET ?_method=POST to the POST handler, and a CDN
     * told to cache everything would store that response, JWT included.
     */
    public function test_refresh_token_permissions_refuse_a_get_dispatched_as_post(): void {
        $_SERVER['REQUEST_METHOD'] = 'GET';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
        $request->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $request->set_header( 'Origin', 'https://example.org' );

        $perm = ( new REST_API() )->auth_context->check_refresh_token_permissions( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 'rest_method_not_allowed', $perm->get_error_code() );
        $this->assertSame( 405, $this->error_status( $perm ) );
    }

    public function test_refresh_token_response_is_not_cacheable(): void {
        $this->ensure_user_with_id( 42, 'customer42', 'customer', 'customer@example.com' );
        wp_set_current_user( 42 );

        $request = new WP_REST_Request( 'POST', '/gecx/v1/refresh-token' );
        $request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

        $response = ( new REST_API() )->auth_context->refresh_token_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $response );
        $headers = $response->get_headers();
        $this->assertStringContainsString( 'no-store', $headers['Cache-Control'] );
        $this->assertStringContainsString( 'private', $headers['Cache-Control'] );
        $this->assertSame( 'Cookie, Origin', $headers['Vary'] );
    }

    /**
     * The headers of a batch sub-request are fields of the batch body, chosen
     * by whoever sent it. The headers of the HTTP request the browser made,
     * in $_SERVER, are the ones that decide.
     */
    public function test_verify_request_origin_reads_provenance_headers_from_the_wire_first(): void {
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-site';
        $_SERVER['HTTP_ORIGIN']         = 'https://evil.example.org';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $request->set_header( 'Origin', 'https://example.org' );

        $perm = Auth_Context::verify_request_origin( $request );

        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );
    }

    public function test_auth_context_handler_returns_guest_jwt_for_unauthenticated_user(): void {
        wp_set_current_user( 0 );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request();

        $response = $rest_api->auth_context->auth_context_handler( $request );

        $this->assertSame( 200, $response->get_status() );

        $data = $this->rest_data( $response );
        $this->assertTrue( $data['success'] );
        $this->assertIsString( $data['nonce'] );
        $this->assertNotSame( '', $data['nonce'] );
        $this->assertIsString( $data['customer_jwt'] );
        $this->assertNotSame( '', $data['customer_jwt'] );
    }

    public function test_auth_context_handler_returns_null_customer_jwt_when_no_secret(): void {
        wp_set_current_user( 0 );
        delete_option( 'gecx_keypair' );
        add_filter( 'salt', '__return_empty_string' );

        try {
            $rest_api = new REST_API();
            $request  = new WP_REST_Request();

            $response = $rest_api->auth_context->auth_context_handler( $request );

            $this->assertSame( 200, $response->get_status() );

            $data = $this->rest_data( $response );
            $this->assertTrue( $data['success'] );
            $this->assertIsString( $data['nonce'] );
            $this->assertNotSame( '', $data['nonce'] );
            $this->assertNull( $data['customer_jwt'] );
        } finally {
            remove_filter( 'salt', '__return_empty_string' );
        }
    }

    public function test_auth_context_route_accepts_post_only(): void {
        // The widget posts, so that a CDN told to "cache everything" cannot
        // serve one shopper's nonce and JWT to the next. GET was registered
        // alongside POST only for bundles deployed before that switch, and
        // must not come back.
        new REST_API();
        do_action( 'rest_api_init' );

        $routes = rest_get_server()->get_routes();
        $route  = $routes['/gecx/v1/auth-context'] ?? null;
        $this->assertIsArray( $route );
        $this->assertNotSame( [], $route );
        $this->assertSame( [ 'POST' ], array_keys( $route[0]['methods'] ) );
    }

    public function test_sync_cart_session_ignores_unrelated_rest_routes(): void {
        global $wpdb;
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [
            'item_1' => [
                'product_id' => 10,
                'quantity' => 1,
            ],
        ];

        $rest_api = new REST_API();
        foreach ( [ '/wp/v2/posts', '/gecx/v1/auth-context', '/wc/v3/orders' ] as $route ) {
            $request = new WP_REST_Request( 'POST', $route );
            $rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'ok' => true ], 200 ), rest_get_server(), $request );
        }

        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 0, WC()->cart->persistent_cart_updates );
        $this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ) );
    }

    public function test_sync_cart_session_ignores_read_only_store_api_cart_and_batch_requests(): void {
        global $wpdb;
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [
            'item_1' => [
                'product_id' => 10,
                'quantity' => 1,
            ],
        ];

        $rest_api = new REST_API();

        // 1. GET /wc/store/v1/cart (e.g. Mini-Cart block on /my-account/)
        $get_cart = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
        $rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $get_cart );

        // 2. POST /wc/store/v1/batch containing only GET sub-requests
        $read_only_batch = new WP_REST_Request( 'POST', '/wc/store/v1/batch' );
        $read_only_batch->set_param(
            'requests',
            [
                [
                    'path'   => '/wc/store/v1/cart',
                    'method' => 'GET',
                ],
            ]
        );
        $rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'responses' => [] ], 200 ), rest_get_server(), $read_only_batch );

        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 0, WC()->cart->persistent_cart_updates );
        $this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ) );
    }

    public function test_sync_cart_session_does_not_force_cookie_for_empty_cart_on_uncookied_guest(): void {
        global $wpdb;
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [];

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
        $rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 0, WC()->cart->persistent_cart_updates );
        $this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ) );
    }

    /**
     * WooCommerce sets the session cookie on a guest's own first cart change
     * itself, from woocommerce_add_to_cart. A second one set here would be
     * the one the browser keeps.
     */
	public function test_sync_cart_session_leaves_the_session_cookie_to_woocommerce_when_browser_adds_item_to_cart(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'abc123' => [
				'product_id' => 42,
				'quantity' => 2,
			],
		];
		$this->cookies               = [];

		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items_count' => 2 ], 200 ), rest_get_server(), $request );

		$this->assertSame( 0, $this->session_mock()->cookie_set_calls );
		$this->assertSame( [], $this->cookies );
		$this->assertSame( 1, WC()->cart->persistent_cart_updates );
		$stored = $this->get_wc_session( 't_guest_session_123' );
		$this->assertNotNull( $stored );
		$this->assertSame( WC()->cart->cart_for_session, $stored['cart'] );
	}

    public function test_sync_cart_session_syncs_cart_token_mutation_without_forcing_browser_cookie(): void {
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [
            'abc123' => [
                'product_id' => 99,
                'quantity' => 1,
            ],
        ];

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/wc/store/v1/batch' );
        $this->send_cart_token( $request, 'agent.cart.token' );
        $request->set_param(
            'requests',
            [
                [
                    'path'   => '/wc/store/v1/cart/add-item',
                    'method' => 'POST',
                ],
            ]
        );

        $rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'responses' => [] ], 200 ), rest_get_server(), $request );

        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 1, WC()->cart->persistent_cart_updates );
        $stored = $this->get_wc_session( 't_guest_session_123' );
        $this->assertNotNull( $stored );
    }

    public function test_save_session_handler_does_not_touch_wc_session_cookie_or_save_data(): void {
        WC()->cart = new WC_Cart_Mock();

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-1' );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( 'projects/123/locations/global/commerceSessions/sess-1', $this->session_mock()->get( 'gecx_session_id' ) );
        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 0, $this->session_mock()->save_data_calls );

        // Even when the browser already holds a WooCommerce session cookie,
        // save_session_handler updates only gecx_session_id in SQL and leaves
        // WC_Session_Handler::set_customer_session_cookie() / save_data() untouched.
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';
        $res_with_cookie                        = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res_with_cookie );
        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );
        $this->assertSame( 0, $this->session_mock()->save_data_calls );
    }

    /**
     * Regression guard: WooCommerce's Interactivity API cart.js
     * omits X-WP-Nonce, storing a logged-in shopper's cart in a `t_...` guest
     * session cookie. When /gecx/v1/session runs 250 ms later WITH X-WP-Nonce
     * while WC()->session is null, it must NOT initialize WC_Session_Handler
     * (which would migrate and delete `t_...` and rewrite the cookie to the
     * numeric user ID, causing the next un-nonced cart.js call to destroy_session()).
     */
    public function test_save_session_handler_preserves_logged_in_shopper_guest_cart_when_wc_session_is_null(): void {
        $this->ensure_user_with_id( 42, 'logged_in_shopper', 'customer', 'shopper42@example.com' );
        wp_set_current_user( 42 );

        global $wpdb;
        $guest_key  = 't_store_api_guest_cart_abc';
        $cart_items = [
            'line_1' => [
                'product_id' => 77,
                'quantity' => 1,
            ],
        ];
        $wpdb->replace(
            $wpdb->prefix . 'woocommerce_sessions',
            [
                'session_key'    => $guest_key,
                'session_value'  => maybe_serialize( [ 'cart' => maybe_serialize( $cart_items ) ] ),
                'session_expiry' => time() + DAY_IN_SECONDS,
            ],
            [ '%s', '%s', '%d' ]
        );

        // Sign a real WC_Session_Handler cookie for $guest_key across all WooCommerce
        // versions, then clear captured response cookies and reset WC()->session to null
        // to match a fresh non-Store-API WordPress REST request.
        $signer   = new WC_Session_Handler();
        $point_at = \Closure::bind(
            function ( string $key ): void {
                $this->_customer_id = $key;
            },
            $signer,
            WC_Session_Handler::class
        );
        $point_at( $guest_key );
        $signer->set_session_expiration();
        $signer->set_customer_session_cookie( true );

        $cookie_name             = 'wp_woocommerce_session_' . COOKIEHASH;
        $_COOKIE[ $cookie_name ] = $this->cookies[ $cookie_name ]['value'];
        $this->cookies           = [];
        WC()->session            = null;

        $session_id = 'projects/123/locations/global/commerceSessions/sess-logged-in-42';
        $request    = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', $session_id );

        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertNull( WC()->session );
        $this->assertArrayNotHasKey( $cookie_name, $this->cookies );
        $this->assertSame( $session_id, $_COOKIE['gecx_session_id'] ?? null );

        $guest_row = $this->get_wc_session( $guest_key );
        $this->assertNotNull( $guest_row );
        $this->assertSame( maybe_serialize( $cart_items ), $guest_row['cart'] ?? null );
        $this->assertSame( $session_id, $guest_row['gecx_session_id'] ?? null );

        $user_row = $this->get_wc_session( '42' );
        $this->assertNotNull( $user_row );
        $this->assertSame( $session_id, $user_row['gecx_session_id'] ?? null );
    }

    public function test_save_session_handler_writes_no_row_for_uncookied_guest(): void {
        WC()->cart = new WC_Cart_Mock();

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-flood' );
        $res = ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertNull( $this->get_wc_session( 't_guest_session_123' ) );
    }

    public function test_save_session_handler_writes_no_row_for_forged_session_cookie(): void {
        WC()->cart                              = new WC_Cart_Mock();
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||forged';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-forged' );
        ( new REST_API() )->session_attribution->save_session_handler( $request );

        $this->assertNull( $this->get_wc_session( 't_guest_session_123' ) );
    }

    public function test_save_session_handler_writes_row_for_verified_session_cookie(): void {
        WC()->cart                              = new WC_Cart_Mock();
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-cookie' );
        ( new REST_API() )->session_attribution->save_session_handler( $request );

        $stored = $this->get_wc_session( 't_guest_session_123' );
        $this->assertNotNull( $stored );
        $this->assertSame( 'projects/123/locations/global/commerceSessions/sess-cookie', $stored['gecx_session_id'] );
    }

    public function test_save_session_handler_persists_cart_token_session_id_to_database(): void {
        WC()->cart = new WC_Cart_Mock();
        // Even when WC()->session holds a default uncookied guest ID
        // ('t_guest_session_123'), an HMAC-verified guest Cart-Token minted by
        // the agent ('t_agent_shopper_888') must be bound in the DB.
        $token = $this->generate_jwt( 't_agent_shopper_888' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_header( 'Cart-Token', $token );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-token-1' );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertSame( 0, $this->session_mock()->cookie_set_calls );

        $stored = $this->get_wc_session( 't_agent_shopper_888' );
        $this->assertNotNull( $stored );
        $this->assertSame( 'projects/123/locations/global/commerceSessions/sess-token-1', $stored['gecx_session_id'] );
    }

    public function test_save_session_handler_rejects_cross_user_cart_token(): void {
        WC()->cart = new WC_Cart_Mock();
        $this->session_mock()->set_customer_id( 't_attacker_111' );

        // 1. Guest caller presenting a Cart-Token for registered user ID '999' is rejected.
        $victim_user_token = $this->generate_jwt( '999' );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_header( 'Cart-Token', $victim_user_token );
        $request->set_param( 'cart_token', $victim_user_token );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-attacker' );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );
        $this->assertNull( $this->get_wc_session( '999' ) );

        // 2. Logged-in user 42 presenting a Cart-Token for user 999 or guest 't_victim_999' is rejected.
        $this->ensure_user_with_id( 42, 'attacker', 'customer', 'attacker@example.com' );
        wp_set_current_user( 42 );
        $foreign_guest_token = $this->generate_jwt( 't_victim_999' );
        $request->set_header( 'Cart-Token', $foreign_guest_token );
        $request->set_param( 'cart_token', $foreign_guest_token );

        $res2 = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res2 );
        $this->assertNull( $this->get_wc_session( 't_victim_999' ) );
    }

    public function test_session_endpoint_blocked_under_cart_token_auth(): void {
        $_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';
        $this->ensure_user_with_id( 456, 'shopper456', 'customer', 'shopper456@example.com' );

        $auth = new Auth();
        $_SERVER['HTTP_CART_TOKEN'] = $this->generate_jwt( 456 );
        $this->assertSame( 456, $auth->authenticate_via_cart_token( 0 ) );

        $request = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $result  = $auth->block_cart_token_off_store_api( null, null, $request );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'rest_forbidden', $result->get_error_code() );
        $this->assertSame( 403, $this->error_status( $result ) );
    }

    public function test_save_session_handler_soft_ignores_invalid_or_expired_cart_token(): void {
        $this->ensure_user_with_id( 12, 'shopper12', 'customer', 'shopper@example.com' );
        wp_set_current_user( 12 );

        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/session' );
        $request->set_param( 'session_id', 'projects/123/locations/global/commerceSessions/sess-expired' );
        $request->set_param( 'cart_token', 'invalid-or-expired-token' );

        $res = $rest_api->session_attribution->save_session_handler( $request );
        $this->assertInstanceOf( WP_REST_Response::class, $res );
        $this->assertSame( 200, $res->get_status() );

        $stored = $this->get_wc_session( '12' );
        $this->assertNotNull( $stored );
        $this->assertSame( 'projects/123/locations/global/commerceSessions/sess-expired', $stored['gecx_session_id'] );
    }

	/**
	 * The bridged cookie is WooCommerce's own: a WC_Session_Handler pointed
	 * at the Cart-Token's session signs and sets it, as only WooCommerce
	 * knows the signature the installed version accepts. Nothing is built by
	 * hand.
	 */
	public function test_sync_cart_session_bridges_cart_token_to_cookie_on_get_cart_with_items(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 2,
			],
		];

		$token = $this->generate_jwt( 't_guest_shopper_999' );

		// storefront.js reading the cart from one of the store's own pages.
		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $token );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Referer', 'https://example.org/product/hoodie/' );

		$cookie_name = 'wp_woocommerce_session_' . COOKIEHASH;
		unset( $_COOKIE[ $cookie_name ] );

		$rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		// Not the request's own session handler, which names another session.
		$this->assertSame( 0, $this->session_mock()->cookie_set_calls );
		$this->assertArrayHasKey( $cookie_name, $this->cookies );
		$_COOKIE[ $cookie_name ] = $this->cookies[ $cookie_name ]['value'];
		$verified_cookie         = ( new WC_Session_Handler() )->get_session_cookie();
		$this->assertIsArray( $verified_cookie );
		$this->assertSame( 't_guest_shopper_999', $verified_cookie[0] );
		$this->assertLessThan( (int) $verified_cookie[1], time() );
		// Read-only Cart-Token GET bridges the cookie without writing cart data to DB, user meta, or WC()->session.
		$this->assertNull( $this->get_wc_session( 't_guest_shopper_999' ) );
		$this->assertSame( 0, WC()->cart->persistent_cart_updates );
		$this->assertSame( 0, $this->session_mock()->save_data_calls );
	}

	public function test_sync_cart_session_bridges_through_the_browser_session_handler_when_it_already_names_the_session(): void {
		$this->session_mock()->set_customer_id( 't_guest_shopper_999' );
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 2,
			],
		];

		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_guest_shopper_999' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Referer', 'https://example.org/product/hoodie/' );
		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$this->assertSame( 1, $this->session_mock()->cookie_set_calls );
		$this->assertSame( 1, $this->session_mock()->session_expiration_calls );
		$this->assertLessThan( $this->session_mock()->get_session_expiration_for_test(), time() );
	}

	/**
	 * A Cart-Token is a bearer credential that WooCommerce serves to any
	 * origin, so presenting one says nothing about whose browser is asking.
	 * A page on a sibling subdomain holding a token for its own guest session
	 * must not get that session planted in a shopper's cookies, where it could
	 * read back the cart and checkout address the shopper goes on to enter.
	 *
	 * @dataProvider cart_token_reads_from_outside_the_store_cases
	 *
	 * @param array<string, string> $headers Provenance headers the request carries.
	 */
	public function test_sync_cart_session_does_not_bridge_a_cart_token_read_from_outside_the_store( array $headers ): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 2,
			],
		];

		$cookie_name = 'wp_woocommerce_session_' . COOKIEHASH;
		unset( $_COOKIE[ $cookie_name ] );

		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_planted_session_777' ) );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		$this->cookies = [];

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$this->assertArrayNotHasKey( $cookie_name, $_COOKIE );
		$this->assertSame( 0, $this->session_mock()->cookie_set_calls );
		$this->assertSame( [], $this->cookies );
	}

	/**
	 * @return array<string, array{0: array<string, string>}>
	 */
	public function cart_token_reads_from_outside_the_store_cases(): array {
		return [
			'sibling subdomain'               => [
				[
					'Sec-Fetch-Site' => 'same-site',
					'Origin' => 'https://evil.example.org',
					'Referer' => 'https://evil.example.org/',
				],
			],
			'sibling subdomain, Origin only'  => [ [ 'Origin' => 'https://evil.example.org' ] ],
			'sibling subdomain, Referer only' => [ [ 'Referer' => 'https://evil.example.org/landing' ] ],
			'cross-site'                      => [
				[
					'Sec-Fetch-Site' => 'cross-site',
					'Origin' => 'https://attacker.test',
				],
			],
			'no provenance headers'           => [ [] ],
		];
	}

	/**
	 * Refusing the bridge is not enough on its own. The sync also carries the
	 * browser's gecx_session_id cookie into whichever session the Cart-Token
	 * selects, so from a sibling host it would hand a shopper's chat session
	 * to a cart that page holds the token for, and the orders placed from that
	 * cart would be delivered into the shopper's session.
	 *
	 * @dataProvider cart_token_requests_from_a_sibling_host_cases
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Store API route.
	 */
	public function test_sync_cart_session_does_not_carry_the_browser_session_id_into_a_cart_token_session_from_outside_the_store( string $method, string $route ): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 1,
			],
		];
		$this->set_wc_session( 't_sibling_cart_777', [ 'cart' => serialize( WC()->cart->cart_for_session ) ] );
		$_COOKIE['gecx_session_id']  = 'projects/123/locations/global/commerceSessions/shopper-sess';

		$request = new WP_REST_Request( $method, $route );
		$this->send_cart_token( $request, $this->generate_jwt( 't_sibling_cart_777' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-site' );
		$request->set_header( 'Origin', 'https://evil.example.org' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$row = $this->get_wc_session( 't_sibling_cart_777' );
		$this->assertIsArray( $row );
		$this->assertArrayNotHasKey( 'gecx_session_id', $row );
		$this->assertNotSame( 'projects/123/locations/global/commerceSessions/shopper-sess', $this->session_mock()->get( 'gecx_session_id' ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function cart_token_requests_from_a_sibling_host_cases(): array {
		return [
			'cart read'     => [ 'GET', '/wc/store/v1/cart' ],
			'cart mutation' => [ 'POST', '/wc/store/v1/cart/add-item' ],
		];
	}

	/**
	 * A batch sub-request's headers are fields of the batch body, so a sibling
	 * host can claim same-origin in them. WordPress runs rest_post_dispatch
	 * once per sub-request, and only the provenance of the HTTP request itself
	 * may decide whether the browser's gecx_session_id is carried into the
	 * session the Cart-Token selects; see Auth_Context::read_request_header().
	 */
	public function test_sync_cart_session_ignores_provenance_claimed_by_a_batch_sub_request(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 1,
			],
		];
		$_COOKIE['gecx_session_id']  = 'projects/123/locations/global/commerceSessions/shopper-sess';

		// The outer POST /wc/store/v1/batch, as the browser sent it from a
		// sibling host, carrying the sibling's Cart-Token.
		$_SERVER['HTTP_CART_TOKEN']     = $this->generate_jwt( 't_sibling_cart_888' );
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-site';
		$_SERVER['HTTP_ORIGIN']         = 'https://evil.example.org';

		// One of its sub-requests, claiming to come from the store.
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Origin', 'https://example.org' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$row = $this->get_wc_session( 't_sibling_cart_888' );
		$this->assertIsArray( $row );
		$this->assertArrayNotHasKey( 'gecx_session_id', $row );
	}

	/**
	 * WooCommerce chooses a request's session by the Cart-Token on the HTTP
	 * request and ignores one a batch sub-request names in its own headers.
	 * The sync has to ignore it too. Otherwise it writes the cart and chat
	 * session of the session actually loaded, here the shopper's, into the
	 * row the sub-request names, where the sibling host that sent it can read
	 * the cart back and have its orders delivered into the shopper's session.
	 */
	public function test_sync_cart_session_ignores_a_cart_token_named_only_by_a_batch_sub_request(): void {
		// Loaded from the shopper's cookie: the outer batch request carries no Cart-Token.
		$cookie_name             = 'wp_woocommerce_session_' . COOKIEHASH;
		$_COOKIE[ $cookie_name ] = 't_shopper_cookie_111||9999999999||9999999999||hash';
		$this->session_mock()->set_customer_id( 't_shopper_cookie_111' );
		$this->session_mock()->set( 'gecx_session_id', 'projects/123/locations/global/commerceSessions/shopper-sess' );
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'shopper_item' => [
				'product_id' => 77,
				'quantity' => 3,
			],
		];

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$request->set_header( 'Cart-Token', $this->generate_jwt( 't_sibling_cart_888' ) );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$this->assertNull( $this->get_wc_session( 't_sibling_cart_888' ) );
	}

	public function test_sync_cart_session_carries_the_browser_session_id_into_a_cart_token_session_read_from_the_store(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 1,
			],
		];
		$this->set_wc_session( 't_agent_cart_555', [ 'cart' => serialize( WC()->cart->cart_for_session ) ] );
		$_COOKIE['gecx_session_id']  = 'projects/123/locations/global/commerceSessions/shopper-sess';

		// storefront.js reading the agent's cart from one of the store's own pages.
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_agent_cart_555' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Referer', 'https://example.org/product/hoodie/' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$row = $this->get_wc_session( 't_agent_cart_555' );
		$this->assertIsArray( $row );
		$this->assertSame( 'projects/123/locations/global/commerceSessions/shopper-sess', $row['gecx_session_id'] ?? null );
	}

	public function test_sync_cart_session_cart_token_get_does_not_overwrite_newer_cart_or_resurrect_deleted_session(): void {
		// Simulate an in-flight GET /wc/store/v1/cart that loaded a stale 1-item cart
		// before a concurrent POST added a second item (and Variation attributes) to DB.
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'stale_item' => [
				'product_id' => 10,
				'quantity' => 1,
			],
		];

		$newer_cart = [
			'stale_item' => [
				'product_id' => 10,
				'quantity' => 1,
			],
			'var_item'   => [
				'product_id'   => 99,
				'variation_id' => 105,
				'variation'    => [ 'attribute_pa_size' => 'large' ],
				'quantity'     => 2,
			],
		];
		$this->set_wc_session( 't_concurrent_cart_111', [ 'cart' => $newer_cart ] );
		$_COOKIE['gecx_session_id'] = 'projects/123/locations/global/commerceSessions/shopper-sess';

		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_concurrent_cart_111' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Referer', 'https://example.org/shop/' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$row = $this->get_wc_session( 't_concurrent_cart_111' );
		$this->assertIsArray( $row );
		$raw_cart = $row['cart'];
		$this->assertSame( $newer_cart, is_string( $raw_cart ) ? maybe_unserialize( $raw_cart ) : $raw_cart );
		$this->assertSame( 'projects/123/locations/global/commerceSessions/shopper-sess', $row['gecx_session_id'] ?? null );
		$this->assertSame( 0, WC()->cart->persistent_cart_updates );
		$this->assertSame( 0, $this->session_mock()->save_data_calls );
		$this->assertArrayNotHasKey( 'cart', $this->session_mock()->get_session_data_for_test() );

		// Also verify an in-flight GET for an agent guest session already merged & deleted
		// by /gecx/v1/cart-session does NOT resurrect the deleted row in woocommerce_sessions.
		$merged_request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $merged_request, $this->generate_jwt( 't_already_merged_222' ) );
		$merged_request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$merged_request->set_header( 'Referer', 'https://example.org/shop/' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $merged_request );

		$this->assertNull( $this->get_wc_session( 't_already_merged_222' ) );

		// Custom non-SQL WC_Session handlers (Redis/Memcached) also do NOT call
		// save_data() or write back stale request-start cart snapshots on read-only
		// Cart-Token GETs, while still persisting both cart and gecx_session_id on
		// mutations.
		$custom_session = $this->create_store_api_session_mock( 't_redis_guest_333' );
		$custom_session->set( 'cart', [
			'stale_item' => [
				'product_id' => 10,
				'quantity' => 1,
			],
		] );
		WC()->session = $custom_session;

		$redis_request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $redis_request, $this->generate_jwt( 't_redis_guest_333' ) );
		$redis_request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$redis_request->set_header( 'Referer', 'https://example.org/shop/' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $redis_request );

		$this->assertSame( 0, $custom_session->save_data_calls );
		$this->assertNull( $custom_session->get( 'gecx_session_id' ) );

		WC()->cart->cart_for_session = $newer_cart;
		$redis_mutation              = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
		$this->send_cart_token( $redis_mutation, $this->generate_jwt( 't_redis_guest_333' ) );
		$redis_mutation->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$redis_mutation->set_header( 'Referer', 'https://example.org/shop/' );

		( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $redis_mutation );

		$this->assertSame( 1, $custom_session->save_data_calls );
		$this->assertSame( $newer_cart, $custom_session->get( 'cart' ) );
		$this->assertSame( 'projects/123/locations/global/commerceSessions/shopper-sess', $custom_session->get( 'gecx_session_id' ) );
	}

	public function test_sync_cart_session_does_not_set_cookie_on_empty_cart_read(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [];

		$token = $this->generate_jwt( 't_guest_empty' );

		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $token );

		$cookie_name = 'wp_woocommerce_session_' . COOKIEHASH;
		unset( $_COOKIE[ $cookie_name ] );

		$rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$this->assertArrayNotHasKey( $cookie_name, $_COOKIE );
	}

	public function test_sync_cart_session_does_not_bridge_a_numeric_cart_token_user_id_to_a_cookie(): void {
		// A Cart-Token minted while the shopper was logged in carries a numeric
		// user_id and stays valid after logout. Writing it as a session cookie for a
		// logged-out browser makes WC_Session_Handler::is_session_cookie_valid() fail,
		// which destroys that user's session row and empties their saved cart.
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [
			'item1' => [
				'product_id' => 42,
				'quantity' => 2,
			],
		];

		$token = $this->generate_jwt( '5' );

		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$this->send_cart_token( $request, $token );

		$cookie_name = 'wp_woocommerce_session_' . COOKIEHASH;
		unset( $_COOKIE[ $cookie_name ] );

		$rest_api->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items' => [] ], 200 ), rest_get_server(), $request );

		$this->assertArrayNotHasKey( $cookie_name, $_COOKIE );
	}

	public function test_is_mutating_store_api_cart_request_returns_false_when_batch_requests_missing(): void {
		$rest_api = new REST_API();
		$request  = new WP_REST_Request( 'POST', '/wc/store/v1/batch' );

		$ref = new ReflectionMethod( $rest_api->cart_session, 'is_mutating_store_api_cart_request' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}

		$this->assertFalse( $ref->invoke( $rest_api->cart_session, $request ) );

		$request->set_param( 'requests', 'invalid' );
		$this->assertFalse( $ref->invoke( $rest_api->cart_session, $request ) );

		$request->set_param( 'requests', [
			[
				'path' => '/wc/store/v1/products',
				'method' => 'GET',
			],
		] );
		$this->assertFalse( $ref->invoke( $rest_api->cart_session, $request ) );

		$request->set_param( 'requests', [
			[
				'path' => '/wc/store/v1/cart/add-item',
				'method' => 'POST',
			],
		] );
		$this->assertTrue( $ref->invoke( $rest_api->cart_session, $request ) );
	}

	public function test_attach_session_to_order_metadata_falls_back_to_database(): void {
		$order = new WC_Order();

		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( 't_order_shopper_111' );

		$this->set_wc_session( 't_order_shopper_111', [
			'gecx_session_id' => 'projects/123/locations/global/commerceSessions/sess-order-1',
		] );

		$rest_api = new REST_API();
		$rest_api->session_attribution->attach_session_to_order_metadata( $order, [] );

		$this->assertSame( 'projects/123/locations/global/commerceSessions/sess-order-1', $order->get_meta( '_gecx_session_id' ) );
	}

	public function test_attach_session_to_order_metadata_store_api_falls_back_to_cart_token(): void {
		$order = new WC_Order();

		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( '' );

		$token = $this->generate_jwt( 't_blocks_checkout_222' );
		$this->set_wc_session( 't_blocks_checkout_222', [
			'gecx_session_id' => 'projects/123/locations/global/commerceSessions/sess-blocks-2',
		] );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$this->send_cart_token( $request, $token );

		$rest_api = new REST_API();
		$rest_api->session_attribution->attach_session_to_order_metadata_store_api( $order, $request );

		$this->assertSame( 'projects/123/locations/global/commerceSessions/sess-blocks-2', $order->get_meta( '_gecx_session_id' ) );
	}

	public function test_attach_session_to_order_metadata_store_api_reads_cart_token_from_server_headers(): void {
		$order = new WC_Order();

		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( '' );

		// WooCommerce Blocks dispatches checkout internally, so the Cart-Token
		// only survives on $_SERVER. Sanitizing it must leave the base64url
		// segments and the dots intact or the HMAC check fails.
		$token                      = $this->generate_jwt( 't_blocks_checkout_333' );
		$_SERVER['HTTP_CART_TOKEN'] = $token;
		$this->set_wc_session( 't_blocks_checkout_333', [
			'gecx_session_id' => 'projects/123/locations/global/commerceSessions/sess-blocks-3',
		] );

		$rest_api = new REST_API();
		$rest_api->session_attribution->attach_session_to_order_metadata_store_api( $order, new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		$this->assertSame( 'projects/123/locations/global/commerceSessions/sess-blocks-3', $order->get_meta( '_gecx_session_id' ) );

		// A header carrying characters a JWT cannot contain resolves nothing.
		$junk_order                 = new WC_Order();
		$_SERVER['HTTP_CART_TOKEN'] = '<script>alert(1)</script>';
		$rest_api->session_attribution->attach_session_to_order_metadata_store_api( $junk_order, new WP_REST_Request( 'POST', '/wc/store/v1/checkout' ) );
		$this->assertSame( '', $junk_order->get_meta( '_gecx_session_id' ) );

		unset( $_SERVER['HTTP_CART_TOKEN'] );
	}

	/**
	 * A checkout carrying a Cart-Token places the order from the session of
	 * whoever holds the token. From a sibling host, the browser's
	 * gecx_session_id cookie would attribute that order to the shopper's chat
	 * session, and it would be delivered there.
	 */
	public function test_attach_session_to_order_metadata_store_api_ignores_the_browser_session_cookie_on_a_cart_token_checkout_from_outside_the_store(): void {
		$order = new WC_Order();

		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( 't_sibling_cart_777' );
		$_COOKIE['gecx_session_id'] = 'projects/123/locations/global/commerceSessions/shopper-sess';

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_sibling_cart_777' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-site' );
		$request->set_header( 'Origin', 'https://evil.example.org' );

		( new REST_API() )->session_attribution->attach_session_to_order_metadata_store_api( $order, $request );

		$this->assertSame( '', $order->get_meta( '_gecx_session_id' ) );
	}

	/**
	 * Checkout can be batched. A Cart-Token named only in a sub-request's own
	 * headers did not choose the session the order is placed from, so the
	 * gecx_session_id stored against it must not be attributed to the order.
	 */
	public function test_attach_session_to_order_metadata_store_api_ignores_a_cart_token_named_only_by_a_batch_sub_request(): void {
		$order = new WC_Order();

		// Loaded from the shopper's cookie; the shopper has not chatted.
		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( 't_shopper_cookie_111' );

		$this->set_wc_session( 't_sibling_cart_888', [
			'gecx_session_id' => 'projects/123/locations/global/commerceSessions/sibling-sess',
		] );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Cart-Token', $this->generate_jwt( 't_sibling_cart_888' ) );

		( new REST_API() )->session_attribution->attach_session_to_order_metadata_store_api( $order, $request );

		$this->assertSame( '', $order->get_meta( '_gecx_session_id' ) );
	}

	public function test_attach_session_to_order_metadata_store_api_uses_the_browser_session_cookie_on_a_cart_token_checkout_from_the_store(): void {
		$order = new WC_Order();

		WC()->session = new WC_Session_Mock();
		$this->session_mock()->set_customer_id( 't_agent_cart_555' );
		$_COOKIE['gecx_session_id'] = 'projects/123/locations/global/commerceSessions/shopper-sess';

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$this->send_cart_token( $request, $this->generate_jwt( 't_agent_cart_555' ) );
		$request->set_header( 'Sec-Fetch-Site', 'same-origin' );
		$request->set_header( 'Origin', 'https://example.org' );
		$request->set_header( 'Referer', 'https://example.org/checkout/' );

		( new REST_API() )->session_attribution->attach_session_to_order_metadata_store_api( $order, $request );

		$this->assertSame( 'projects/123/locations/global/commerceSessions/shopper-sess', $order->get_meta( '_gecx_session_id' ) );
	}

    public function test_sync_cart_session_persists_to_wc_sessions_table_and_wc_session_handler(): void {
        $token    = $this->generate_jwt( 't_guest_session_abc' );
        $rest_api = new REST_API();
        $request  = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
        $this->send_cart_token( $request, $token );

        $this->session_mock()->set_customer_id( 't_guest_session_abc' );
        $this->cart_mock()->session_cart = [
            'item_key_1' => [
                'key'        => 'item_key_1',
                'product_id' => 42,
                'quantity'   => 2,
            ],
        ];

        $response = new WP_REST_Response( [ 'items' => [] ], 200 );

        $rest_api->cart_session->sync_cart_session_after_dispatch( $response, rest_get_server(), $request );

        $session_row = $this->get_wc_session( 't_guest_session_abc' );
        $this->assertNotNull( $session_row );
        $this->assertArrayHasKey( 'cart', $session_row );

        $raw_cart  = $session_row['cart'];
        $cart_data = is_string( $raw_cart ) ? maybe_unserialize( $raw_cart ) : $raw_cart;
        $this->assertIsArray( $cart_data );
        $this->assertArrayHasKey( 'item_key_1', $cart_data );
        $this->assertIsArray( $cart_data['item_key_1'] );
        $this->assertSame( 42, $cart_data['item_key_1']['product_id'] );
        $this->assertSame( 2, $cart_data['item_key_1']['quantity'] );
        $this->assertSame( 1, $this->session_mock()->save_data_calls );
    }
    public function test_sync_cart_session_skips_get_requests_and_non_2xx_responses(): void {
        $token    = $this->generate_jwt( 't_guest_session_skip' );
        $rest_api = new REST_API();
        $this->session_mock()->set_customer_id( 't_guest_session_skip' );

        // A plain GET cart read (no Cart-Token) is never synced. Cart-Token cart
        // reads are intentionally bridged, see
        // test_sync_cart_session_bridges_cart_token_to_cookie_on_get_cart_with_items().
        $get_request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
        $ok_response = new WP_REST_Response( [ 'items' => [] ], 200 );

        $rest_api->cart_session->sync_cart_session_after_dispatch( $ok_response, rest_get_server(), $get_request );
        $this->assertNull( $this->get_wc_session( 't_guest_session_skip' ) );
        $this->assertSame( 0, $this->session_mock()->save_data_calls );

        $post_request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/add-item' );
        $this->send_cart_token( $post_request, $token );
        $err_response = new WP_REST_Response( [ 'code' => 'invalid_stock' ], 400 );

        $rest_api->cart_session->sync_cart_session_after_dispatch( $err_response, rest_get_server(), $post_request );
        $this->assertNull( $this->get_wc_session( 't_guest_session_skip' ) );
        $this->assertSame( 0, $this->session_mock()->save_data_calls );
    }
    public function test_widened_wc_auth_strips_capabilities_before_rest_pre_dispatch_and_restores_on_dispatch(): void {
        $admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $admin_id );
        $other_admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
        $request     = new WP_REST_Request( 'POST', '/gecx/v1/webhooks/order-created' );

        $rest_api = new REST_API();
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        // Before rest_pre_dispatch runs (e.g. during parse_request hook window),
        // widened WC API key auth cannot grant admin/woocommerce capabilities
        // to the API-key user, while unrelated users keep their capabilities.
        $this->assertFalse( current_user_can( 'manage_woocommerce' ) );
        $this->assertFalse( current_user_can( 'manage_options' ) );
        $this->assertTrue( user_can( $other_admin, 'manage_woocommerce' ) );

        // At rest_pre_dispatch priority 20 on an allowed GECX route, capabilities are unlocked.
        $rest_api->console->unlock_widened_wc_auth_on_dispatch( null, rest_get_server(), $request );
        $this->assertTrue( current_user_can( 'manage_woocommerce' ) );
        $this->assertTrue( current_user_can( 'manage_options' ) );

        // After rest_post_dispatch, both widened-auth flags are reset so shutdown
        // hooks see the user's normal capabilities again.
        $rest_api->console->lock_widened_wc_auth_after_dispatch( new WP_REST_Response(), rest_get_server(), $request );
        $this->assertTrue( current_user_can( 'manage_woocommerce' ) );
    }
    public function test_widened_wc_auth_rejects_a_route_mismatch_with_403_and_keeps_capabilities_withheld(): void {
        $admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $admin_id );
        $request  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );

        $rest_api = new REST_API();
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );

        // Baseline, non-gating capabilities stay truthful inside the window so
        // third-party code can still tell that somebody is logged in.
        $this->assertTrue( current_user_can( 'read' ) );
        $this->assertFalse( current_user_can( 'manage_woocommerce' ) );

        // WooCommerce key auth was widened for /gecx/v1/public-key, but the
        // route WordPress actually dispatches is a core route. It must be
        // rejected rather than served with the key owner's capabilities.
        $mismatch = new WP_REST_Request( 'GET', '/wp/v2/users' );
        $result   = $rest_api->console->unlock_widened_wc_auth_on_dispatch( null, rest_get_server(), $mismatch );
        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 403, $this->error_status( $result ) );

        // The rejection must not unlock capabilities for anything running later
        // in the same request.
        $this->assertFalse( current_user_can( 'manage_woocommerce' ) );
        $this->assertFalse( current_user_can( 'manage_options' ) );
        $this->assertTrue( current_user_can( 'read' ) );

        // An upstream WP_Error (e.g. WooCommerce's own scope check failing at
        // priority 10) is passed through with capabilities still withheld.
        $allowed  = new WP_REST_Request( 'GET', '/gecx/v1/public-key' );
        $wp_error = new WP_Error( 'woocommerce_rest_authentication_error', 'denied', [ 'status' => 401 ] );
        $this->assertSame( $wp_error, $rest_api->console->unlock_widened_wc_auth_on_dispatch( $wp_error, rest_get_server(), $allowed ) );
        $this->assertFalse( current_user_can( 'manage_woocommerce' ) );
    }

    public function test_widened_wc_auth_state_is_cleared_when_woocommerce_claims_the_request_itself(): void {
        $admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
        wp_set_current_user( $admin_id );
        $request  = new WP_REST_Request( 'POST', '/gecx/v1/link-agent' );

        $rest_api = new REST_API();
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( false, $request ) );
        $this->assertFalse( current_user_can( 'manage_woocommerce' ) );

        // woocommerce_rest_is_request_to_rest_api can fire more than once per
        // request. When WooCommerce answers true for one of its own /wc/
        // routes, nothing is widened by this plugin, so the flags must be
        // cleared instead of leaving a stale true that would 403 the route
        // WooCommerce is about to dispatch.
        $this->assertTrue( $rest_api->console->enable_wc_auth_for_custom_endpoints( true ) );
        $this->assertTrue( current_user_can( 'manage_woocommerce' ) );

        $wc_request = new WP_REST_Request( 'GET', '/wc/v3/orders' );
        $this->assertNull( $rest_api->console->unlock_widened_wc_auth_on_dispatch( null, rest_get_server(), $wc_request ) );
    }

    /**
     * @group ms-required
     */
    public function test_auth_context_multisite_subdirectory_rejects_sibling_site_referer_and_non_member_user(): void {
        if ( ! is_multisite() ) {
            self::markTestSkipped( 'Multisite only.' );
        }

        // The requests below are dispatched as POST, so they arrive as one.
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $other_user = self::factory()->user->create();
        $site_a     = self::factory()->blog->create( [ 'path' => '/site-a/' ] );
        $site_b     = self::factory()->blog->create( [ 'path' => '/site-b/' ] );

        switch_to_blog( $site_a );

        $rest_api = new REST_API();

        // Sibling subsite Referer must be rejected with 403 on subsite (/site-a).
        $cross_site_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
        $cross_site_req->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $cross_site_req->set_header( 'Origin', home_url() );
        $cross_site_req->set_header( 'Referer', get_home_url( $site_b, '/shop/' ) );
        $perm = $rest_api->auth_context->check_auth_context_permissions( $cross_site_req );
        $this->assertInstanceOf( WP_Error::class, $perm );
        $this->assertSame( 403, $this->error_status( $perm ) );

        // Same subsite Referer is accepted.
        $same_site_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
        $same_site_req->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $same_site_req->set_header( 'Origin', home_url() );
        $same_site_req->set_header( 'Referer', get_home_url( $site_a, '/shop/' ) );
        $this->assertTrue( $rest_api->auth_context->check_auth_context_permissions( $same_site_req ) );

        // A user who is not a member of site-a must be downgraded to guest (user_id === 0) for site-a.
        wp_set_current_user( $other_user );

        Auth::get_or_generate_keypair();
        $response = $rest_api->auth_context->auth_context_handler( $same_site_req );
        $data     = $this->rest_data( $response );
        $this->assertIsString( $data['customer_jwt'] );
        $payload = $this->decode_jwt_payload( $data['customer_jwt'] );
        $this->assertNotNull( $payload );
        $this->assertSame( 0, $payload['user_id'] );
        $this->assertSame( '', $payload['user_email'] );

        restore_current_blog();
    }

    /**
     * @group ms-required
     */
    public function test_auth_context_multisite_root_homepage_origin_only_referer_degrades_to_guest(): void {
        if ( ! is_multisite() ) {
            self::markTestSkipped( 'Multisite only.' );
        }

        // The requests below are dispatched as POST, so they arrive as one.
        $_SERVER['REQUEST_METHOD'] = 'POST';

        Auth::get_or_generate_keypair();
        $rest_api = new REST_API();

        $user_id = self::factory()->user->create( [ 'user_email' => 'rootmember@example.com' ] );
        wp_set_current_user( $user_id );

        // Root blog homepage: Referer carries no path (origin only), so identity is unknowable
        // and the shopper is served a guest nonce rather than a 403.
        $origin_only_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
        $origin_only_req->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $origin_only_req->set_header( 'Origin', home_url() );
        $origin_only_req->set_header( 'Referer', home_url( '/' ) );
        $this->assertTrue( $rest_api->auth_context->check_auth_context_permissions( $origin_only_req ) );

        $guest_response = $rest_api->auth_context->auth_context_handler( $origin_only_req );
        $this->assertSame( 200, $guest_response->get_status() );
        $guest_data = $this->rest_data( $guest_response );
        $this->assertIsString( $guest_data['customer_jwt'] );
        $guest_payload = $this->decode_jwt_payload( $guest_data['customer_jwt'] );
        $this->assertNotNull( $guest_payload );
        $this->assertSame( 0, $guest_payload['user_id'] );
        $this->assertSame( '', $guest_payload['user_email'] );

        // A Referer that names a root-blog path still yields the member identity.
        $path_req = new WP_REST_Request( 'POST', '/gecx/v1/auth-context' );
        $path_req->set_header( 'Sec-Fetch-Site', 'same-origin' );
        $path_req->set_header( 'Origin', home_url() );
        $path_req->set_header( 'Referer', home_url( '/shop/product-1/' ) );
        $this->assertTrue( $rest_api->auth_context->check_auth_context_permissions( $path_req ) );

        $member_response = $rest_api->auth_context->auth_context_handler( $path_req );
        $member_data     = $this->rest_data( $member_response );
        $this->assertIsString( $member_data['customer_jwt'] );
        $member_payload = $this->decode_jwt_payload( $member_data['customer_jwt'] );
        $this->assertNotNull( $member_payload );
        $this->assertSame( $user_id, $member_payload['user_id'] );
        $this->assertSame( 'rootmember@example.com', $member_payload['user_email'] );
    }
    public function test_rest_routes_declare_args_schemas_for_session_webhooks_and_link_agent(): void {
        new REST_API();
        do_action( 'rest_api_init' );

        $routes        = rest_get_server()->get_routes();
        $session_route = $routes['/gecx/v1/session'][0] ?? [];
        $this->assertArrayHasKey( 'args', $session_route );
        $this->assertArrayHasKey( 'session_id', $session_route['args'] );
        $validate = $session_route['args']['session_id']['validate_callback'] ?? null;
        $this->assertIsCallable( $validate );
        $this->assertTrue( $validate( 'sess_valid_123' ) );
        $this->assertFalse( $validate( 'bad session!' ) );

        $webhook_route = $routes['/gecx/v1/webhooks/order-created'][0] ?? [];
        $this->assertArrayHasKey( 'args', $webhook_route );
        $this->assertArrayHasKey( 'consumer_secret', $webhook_route['args'] );

        $link_route = $routes['/gecx/v1/link-agent'][0] ?? [];
        $this->assertArrayHasKey( 'args', $link_route );
        $this->assertArrayHasKey( 'agent_name', $link_route['args'] );
        $this->assertArrayHasKey( 'token_broker_name', $link_route['args'] );
    }

    public function test_omnichannel_session_id_accepted_for_save_and_webhook_gate(): void {
        $omnichannel_session = 'projects/123456789/locations/global/omnichannelSessions/sess_omnichannel_abc123';
        $this->assertTrue( Session_Attribution::is_valid_session_id( $omnichannel_session, false ) );
        $this->assertTrue( Session_Attribution::is_valid_session_id( $omnichannel_session, true ) );

        update_option( 'gecx_webhook_id', 901 );
        // Linked to an agent in the session's own project; see
        // WebhookLifecycleTest::test_delivery_suppressed_for_session_in_another_project().
        update_option( 'gecx_agent_name', 'projects/123456789/locations/global/agents/a1' );
        update_option( 'gecx_agent_enabled', 1 );

        $order    = $this->create_wc_order();
        $order_id = $order->get_id();
        $order->update_meta_data( '_gecx_session_id', $omnichannel_session );
        $order->save();

        $rest_api = new REST_API();
        $this->assertTrue( $rest_api->order_webhook->gate_order_webhook_delivery( true, 901, $order_id ) );

        $response = (object) [ 'data' => [] ];
        $prepared = $rest_api->session_attribution->add_session_id_to_order_rest_response( $response, $order );
        $this->assertInstanceOf( \stdClass::class, $prepared );
        $this->assertIsArray( $prepared->data );
        $this->assertSame( $omnichannel_session, $prepared->data['_gecx_session_id'] );

        $order->update_meta_data( '_gecx_session_id', 'invalid_unqualified_session' );
        $order->save();
        $this->assertFalse( $rest_api->order_webhook->gate_order_webhook_delivery( true, 901, $order_id ) );

        $order->update_meta_data( '_gecx_session_id', '' );
        $order->save();
        $this->assertFalse( $rest_api->order_webhook->gate_order_webhook_delivery( true, 901, $order_id ) );
    }

    /**
     * Sends a Cart-Token the way the browser and the agent do: as a header of
     * the HTTP request, which is where WooCommerce reads it to choose the
     * session, and so also in the WP_REST_Request copy WordPress builds.
     *
     * @param WP_REST_Request $request Request to send it with.
     * @param string          $token   Cart-Token.
     */
    private function send_cart_token( WP_REST_Request $request, string $token ): void {
        $request->set_header( 'Cart-Token', $token );
        $_SERVER['HTTP_CART_TOKEN'] = $token;
    }

    /**
     * Returns the sub-response envelopes from a Store API batch response.
     *
     * @return array<int, array<int|string, mixed>>
     */
    private function batch_responses( WP_REST_Response $response ): array {
        $data = $this->rest_data( $response );
        $this->assertArrayHasKey( 'responses', $data );
        $this->assertIsArray( $data['responses'] );
        $responses = [];
        foreach ( $data['responses'] as $index => $entry ) {
            $this->assertIsInt( $index );
            $this->assertIsArray( $entry );
            $responses[ $index ] = $entry;
        }
        return $responses;
    }

    /**
     * Runs the post-dispatch sync for a Store API cart request and returns
     * the woocommerce_items_in_cart and woocommerce_cart_hash cookies it set.
     *
     * @param array<string, string> $headers Further request headers.
     * @return array<string, array{value: string, expire: int, secure: bool}>
     */
    private function cart_cookies_set_by( string $method, string $route, string $cart_token = '', array $headers = [] ): array {
        $request = new WP_REST_Request( $method, $route );
        if ( '' !== $cart_token ) {
            $this->send_cart_token( $request, $cart_token );
        }
        foreach ( $headers as $name => $value ) {
            $request->set_header( $name, $value );
        }
        $this->cookies = [];
        ( new REST_API() )->cart_session->sync_cart_session_after_dispatch( new WP_REST_Response( [ 'items_count' => 1 ] ), rest_get_server(), $request );
        return array_intersect_key(
            $this->cookies,
            array_flip( [ 'woocommerce_items_in_cart', 'woocommerce_cart_hash' ] )
        );
    }

    public function test_browser_cart_read_refreshes_the_cart_cookies(): void {
        WC()->cart                              = new WC_Cart_Mock();
        WC()->cart->cart_for_session            = [ 'item' => [ 'quantity' => 1 ] ];
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';

        $cookies = $this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart' );

        $this->assertSame( '1', $cookies['woocommerce_items_in_cart']['value'] );
        $this->assertSame( WC()->cart->get_cart_hash(), $cookies['woocommerce_cart_hash']['value'] );
        $this->assertGreaterThan( 0, did_action( 'woocommerce_set_cart_cookies' ) );
    }

    public function test_browser_cart_read_clears_the_cart_cookies_once_the_cart_is_empty(): void {
        WC()->cart                              = new WC_Cart_Mock();
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';
        $_COOKIE['woocommerce_items_in_cart']   = '1';
        $_COOKIE['woocommerce_cart_hash']       = 'stale';

        $cookies = $this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart' );

        $this->assertLessThan( time(), $cookies['woocommerce_items_in_cart']['expire'] );
        $this->assertLessThan( time(), $cookies['woocommerce_cart_hash']['expire'] );
        $this->assertArrayNotHasKey( 'woocommerce_items_in_cart', $_COOKIE );
    }

    public function test_cart_read_without_a_session_cookie_leaves_the_cart_cookies_alone(): void {
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [ 'item' => [ 'quantity' => 1 ] ];

        $this->assertSame( [], $this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart' ) );
    }

    public function test_agent_cart_write_leaves_the_cart_cookies_alone(): void {
        WC()->cart                   = new WC_Cart_Mock();
        WC()->cart->cart_for_session = [ 'item' => [ 'quantity' => 1 ] ];

        $this->assertSame(
            [],
            $this->cart_cookies_set_by( 'POST', '/wc/store/v1/cart/add-item', $this->generate_jwt( 't_guest_session_123' ) )
        );
    }

    public function test_cart_token_read_refreshes_the_cookies_of_the_browser_that_owns_the_session(): void {
        WC()->cart                              = new WC_Cart_Mock();
        WC()->cart->cart_for_session            = [ 'item' => [ 'quantity' => 1 ] ];
        $_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';

        $cookies = $this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart', $this->generate_jwt( 't_guest_session_123' ) );

        $this->assertSame( '1', $cookies['woocommerce_items_in_cart']['value'] );
    }

	/**
	 * Creates a session mock that mirrors StoreApi\SessionHandler (extends WC_Session
	 * directly without get_session_cookie or set_customer_session_cookie).
	 *
	 * @param string $customer_id Customer ID.
	 */
	private function create_store_api_session_mock( string $customer_id ): WC_Custom_Session_Mock {
		return new WC_Custom_Session_Mock( $customer_id );
	}

	/**
	 * Sets a WooCommerce-signed session cookie in $_COOKIE for the given customer ID.
	 *
	 * @param string $customer_id Customer ID.
	 */
	private function set_signed_wc_session_cookie( string $customer_id ): void {
		$cookie_name = 'wp_woocommerce_session_' . COOKIEHASH;
		unset( $_COOKIE[ $cookie_name ] );
		$handler  = new WC_Session_Handler();
		$point_at = \Closure::bind(
			function ( string $guest_key ): void {
				$this->_customer_id = $guest_key;
			},
			$handler,
			WC_Session_Handler::class
		);
		$point_at( $customer_id );
		$handler->set_session_expiration();
		$handler->set_customer_session_cookie( true );
		if ( isset( $this->cookies[ $cookie_name ]['value'] ) ) {
			$_COOKIE[ $cookie_name ] = $this->cookies[ $cookie_name ]['value'];
		}
	}

	/**
	 * WooCommerce runs a Store API request carrying a valid Cart-Token on
	 * StoreApi\SessionHandler, which cannot verify the browser's cookie. A
	 * browser bound to the agent's session reads its cart with both, and
	 * still gets its cart cookies.
	 */
	public function test_cart_token_read_on_the_store_api_session_handler_refreshes_the_cookies_of_the_browser_that_owns_the_session(): void {
		WC()->session                = $this->create_store_api_session_mock( 't_bound_guest' );
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [ 'item' => [ 'quantity' => 1 ] ];
		$this->set_signed_wc_session_cookie( 't_bound_guest' );

		$cookies = $this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart', $this->generate_jwt( 't_bound_guest' ) );

		$this->assertSame( '1', $cookies['woocommerce_items_in_cart']['value'] );
		$this->assertSame( WC()->cart->get_cart_hash(), $cookies['woocommerce_cart_hash']['value'] );
	}

	public function test_cart_token_read_on_the_store_api_session_handler_leaves_the_cookies_of_another_browser_alone(): void {
		WC()->session                = $this->create_store_api_session_mock( 't_bound_guest' );
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [ 'item' => [ 'quantity' => 1 ] ];
		$this->set_signed_wc_session_cookie( 't_someone_else' );

		$this->assertSame(
			[],
			$this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart', $this->generate_jwt( 't_bound_guest' ) )
		);
	}

	/**
	 * The plugin never checks a session cookie's signature itself. Without
	 * get_session_cookie() on WC()->session, it asks a WC_Session_Handler,
	 * and takes whatever WooCommerce accepts or rejects.
	 */
	public function test_verifies_the_session_cookie_through_woocommerce_when_the_session_handler_cannot(): void {
		WC()->session = $this->create_store_api_session_mock( 't_bound_guest' );
		$cookie_name  = 'wp_woocommerce_session_' . COOKIEHASH;

		$this->set_signed_wc_session_cookie( 't_bound_guest' );
		$this->assertSame( 't_bound_guest', Cart_Session::get_verified_session_cookie_customer_id() );

		$_COOKIE[ $cookie_name ] = 't_bound_guest||12345||12345||forged';
		$this->assertSame( '', Cart_Session::get_verified_session_cookie_customer_id() );

		unset( $_COOKIE[ $cookie_name ] );
		$this->assertSame( '', Cart_Session::get_verified_session_cookie_customer_id() );
	}

	public function test_cart_token_read_for_another_session_leaves_the_browser_cookies_alone(): void {
		WC()->cart                              = new WC_Cart_Mock();
		WC()->cart->cart_for_session            = [ 'item' => [ 'quantity' => 1 ] ];
		$_COOKIE['wp_woocommerce_session_test'] = 't_guest_session_123||12345||12345||hash';

		$this->assertSame(
			[],
			$this->cart_cookies_set_by( 'GET', '/wc/store/v1/cart', $this->generate_jwt( 't_someone_else_999' ) )
		);
	}

	public function test_cart_token_read_that_bridges_a_guest_session_also_sets_the_cart_cookies(): void {
		WC()->cart                   = new WC_Cart_Mock();
		WC()->cart->cart_for_session = [ 'item' => [ 'quantity' => 1 ] ];

		$cookies = $this->cart_cookies_set_by(
			'GET',
			'/wc/store/v1/cart',
			$this->generate_jwt( 't_agent_shopper_888' ),
			[
				'Sec-Fetch-Site' => 'same-origin',
				'Referer' => 'https://example.org/cart/',
			]
		);

		$this->assertSame( '1', $cookies['woocommerce_items_in_cart']['value'] );
	}
}
