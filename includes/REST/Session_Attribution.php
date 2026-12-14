<?php
/**
 * Copyright 2026 Google LLC
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Gemini Enterprise for CX chat session to order attribution
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\REST;

use Google\Gemini_Enterprise_For_CX\Admin\Review_Prompt;
use Google\Gemini_Enterprise_For_CX\Auth;
use Google\Gemini_Enterprise_For_CX\Storefront;

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

/**
 * Records which chat session a shopper is in (the /session route and the
 * gecx_session_id cookie) and copies it onto the orders they place.
 */
class Session_Attribution {

    /**
     * First-party cookie name used to persist the GECX session ID for uncookied
     * guests before WooCommerce allocates a `wp_woocommerce_session_*` cookie.
     */
    private const SESSION_COOKIE_NAME = 'gecx_session_id';

    /**
     * Default lifetime (48 hours) for the fallback `gecx_session_id` cookie,
     * matching WooCommerce's default guest session expiration.
     */
    private const SESSION_COOKIE_TTL = 172800;

    /**
     * Registers this component's hooks.
     */
    public function __construct() {
        add_action( 'rest_api_init', [ $this, 'register_session_rest_route' ] );
        add_action( 'woocommerce_checkout_create_order', [ $this, 'attach_session_to_order_metadata' ], 10, 2 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'attach_session_to_order_metadata_store_api' ], 10, 2 );
        add_action( 'rest_api_init', [ $this, 'register_session_rest_field' ] );
        add_filter( 'woocommerce_rest_prepare_shop_order_object', [ $this, 'add_session_id_to_order_rest_response' ], 10, 2 );
    }

    /**
     * Persists the GECX session ID in a first-party HttpOnly cookie without
     * touching `wp_woocommerce_session_*` (preserving `wp_rest` and login
     * nonces for uncookied guests).
     *
     * @param string $session_id Validated GECX session ID.
     */
    private static function set_session_cookie( string $session_id ): void {
        $_COOKIE[ self::SESSION_COOKIE_NAME ] = $session_id;
        if ( headers_sent() ) {
            return;
        }
        $cookie_path   = defined( 'COOKIEPATH' ) && '' !== (string) COOKIEPATH ? (string) COOKIEPATH : '/';
        // @phpstan-ignore function.alreadyNarrowedType (COOKIE_DOMAIN defaults to false on WordPress 6.2-6.5.)
        $cookie_domain = defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '';
        $is_secure     = is_ssl();
        setcookie(
            self::SESSION_COOKIE_NAME,
            $session_id,
            [
                'expires'  => time() + self::SESSION_COOKIE_TTL,
                'path'     => $cookie_path,
                'domain'   => $cookie_domain,
                'secure'   => $is_secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]
        );
    }

    /**
     * Register Custom Session API Route
     */
    public function register_session_rest_route(): void {
        register_rest_route( 'gecx/v1', '/session', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'save_session_handler' ],
            'permission_callback' => [ $this, 'check_save_session_permissions' ],
            'args'                => [
                'session_id' => [
                    'description'       => __( 'GECX commerce session resource name or session identifier.', 'gemini-enterprise-for-cx' ),
                    'type'              => 'string',
                    'required'          => true,
                    'validate_callback' => static function( $value ): bool {
                        return is_string( $value ) && self::is_valid_session_id( trim( $value ) );
                    },
                ],
                'cart_token' => [
                    'description'       => __( 'Optional WooCommerce Store API Cart-Token to associate the session ID with.', 'gemini-enterprise-for-cx' ),
                    'type'              => 'string',
                    'required'          => false,
                    'validate_callback' => static function( $value ): bool {
                        return is_string( $value );
                    },
                ],
            ],
        ] );
    }

    /**
     * Checks whether a session ID matches a valid GECX session format.
     *
     * @param string $session_id           Candidate session ID.
     * @param bool   $strict_resource_name When true, requires the canonical 6-part GCP resource name
     *                                     with numeric project number required by the backend.
     * @return bool True if valid.
     */
    public static function is_valid_session_id( string $session_id, bool $strict_resource_name = false ): bool {
        if ( '' === $session_id || strlen( $session_id ) > 256 ) {
            return false;
        }
        if ( $strict_resource_name ) {
            return 1 === preg_match( '#^projects/[0-9]+/locations/[a-zA-Z0-9_\-]+/(?:commerceSessions|omnichannelSessions)/[a-zA-Z0-9_\-:]+$#', $session_id );
        }
        return 1 === preg_match( '#^(projects/[0-9]+/locations/[a-zA-Z0-9_\-]+/(?:commerceSessions|omnichannelSessions)/[a-zA-Z0-9_\-:]+|[a-zA-Z0-9_\-:]+)$#', $session_id );
    }

    /**
     * Project number of the agent the storefront widget is configured with,
     * or '' when the store is not linked or its agent name carries none.
     *
     * The widget takes the project number for the session resource names it
     * sends from its agent-name attribute, so this reads the agent the same
     * way, through Storefront::resolve_active_agent_name().
     *
     * @return string Numeric project number, or ''.
     */
    private static function get_linked_project_number(): string {
        $agent_name = Storefront::resolve_active_agent_name();
        if ( 1 !== preg_match( '#^projects/([0-9]+)/#', $agent_name, $matches ) ) {
            return '';
        }
        return $matches[1];
    }

    /**
     * Whether a session ID names a session in the Google Cloud project of the
     * agent this store is linked to.
     *
     * The widget names its sessions projects/{project}/locations/.../{id},
     * with {project} taken from the store's agent. An ID naming another
     * project did not come from this store's widget. A bare ID names no
     * project and fails too.
     *
     * The plugin only logs a mismatch, on the /gecx/v1/session route and the
     * order webhook; the route also keeps a session in the linked project that
     * the browser already has bound rather than overwrite it. The backend is
     * what refuses to attribute an order to a session outside the project of
     * the agent the store is linked to.
     *
     * A store whose agent name carries no project number has nothing to
     * compare against, so every ID passes there, as before.
     *
     * @param string $session_id Session ID, already checked by is_valid_session_id().
     * @return bool
     */
    public static function is_in_linked_project( string $session_id ): bool {
        $project_number = self::get_linked_project_number();
        if ( '' === $project_number ) {
            return true;
        }
        return 0 === strpos( $session_id, 'projects/' . $project_number . '/' );
    }

    /**
     * Handle the POST request to save the session ID in the WooCommerce customer session.
     *
     * @param \WP_REST_Request $request REST request instance.
     * @return \WP_REST_Response|\WP_Error
     */
    public function save_session_handler( \WP_REST_Request $request ) {
        // Validated raw against is_valid_session_id(), which is a strict
        // allowlist. Sanitizing first can only remove the characters that
        // allowlist rejects, so it converts a 400 into a silently mangled
        // accept: "sess<script>alert(1)</script>" would be stored as "sess".
        $raw_session_id = $request->get_param( 'session_id' );
        $session_id     = is_scalar( $raw_session_id ) ? trim( (string) $raw_session_id ) : '';
        if ( empty( $session_id ) ) {
            return new \WP_Error( 'missing_session_id', __( 'Session ID is required.', 'gemini-enterprise-for-cx' ), [ 'status' => 400 ] );
        }
        if ( ! self::is_valid_session_id( $session_id ) ) {
            return new \WP_Error( 'invalid_session_id', __( 'Session ID is invalid.', 'gemini-enterprise-for-cx' ), [ 'status' => 400 ] );
        }
        if ( ! function_exists( 'WC' ) ) {
            return new \WP_Error( 'session_not_initialized', __( 'WooCommerce session not active.', 'gemini-enterprise-for-cx' ), [ 'status' => 500 ] );
        }

        // Do NOT call WC()->initialize_session() or new \WC_Session_Handler()
        // here when WC()->session is null (as it is on non-Store-API REST
        // routes): recording `gecx_session_id` does not need a full
        // `WC_Session_Handler` boot, which would run `save_data()` over an
        // in-memory snapshot and rewrite `wp_woocommerce_session_*` cookies
        // (including migrating any guest `t_...` cookie on stores with custom
        // REST auth filters).

        // A session outside the linked agent's project is logged, not refused:
        // the order webhook never delivers a bare ID, and the backend
        // attributes an order only to a session in the project of the agent
        // the store is linked to, so a 400 would only break a widget that
        // sends an ID this store did not expect. It is stored unless this
        // browser already has a session in the linked project bound. That one
        // is the only kind the backend attributes an order to, so overwriting
        // it would silently cost the shopper's next order its attribution.
        if ( ! self::is_in_linked_project( $session_id ) ) {
            $bound_session_id   = self::get_gecx_session_id_safely();
            $keep_bound_session = self::is_valid_session_id( $bound_session_id, true )
                && self::is_in_linked_project( $bound_session_id );

            Auth::log(
                sprintf(
                    'Session annotation names %s, which is not the project of the linked agent; %s.',
                    0 === strpos( $session_id, 'projects/' )
                        ? 'project ' . (string) strtok( substr( $session_id, strlen( 'projects/' ) ), '/' )
                        : 'no project',
                    $keep_bound_session
                        ? 'keeping the session already bound in the linked project'
                        : 'storing it for the backend to decide'
                ),
                'warning'
            );

            if ( $keep_bound_session ) {
                return new \WP_REST_Response( [ 'success' => true ], 200 );
            }
        }

        $session = WC()->session;
        if ( null !== $session ) {
            $session->set( 'gecx_session_id', $session_id );
        }

        // Persist the session ID in a first-party HttpOnly cookie so both
        // uncookied guests and logged-in shoppers holding a Store API guest
        // cart cookie carry their GECX session to checkout without touching
        // WooCommerce's `wp_woocommerce_session_*` cart cookie.
        self::set_session_cookie( $session_id );

        // Resolve the WooCommerce session key. A cryptographically verified
        // Cart-Token is accepted when it authenticated the Store API request,
        // when it names a numeric user ID matching the logged-in user, or when
        // the caller is an unauthenticated guest and the token names a guest
        // session key minted by the agent via the Store API.
        $current_user_key = is_user_logged_in()
            ? (string) get_current_user_id()
            : '';
        $wc_customer_key  = null !== $session
            ? (string) $session->get_customer_id()
            : '';

        $session_key    = '';
        $raw_cart_token = (string) $request->get_header( 'Cart-Token' );
        if ( '' === $raw_cart_token ) {
            $raw_cart_token = Cart_Session::find_cart_token( $request->get_headers() );
        }
        if ( '' === $raw_cart_token ) {
            $raw_cart_token = Cart_Session::read_cart_token_from_server();
        }
        if ( '' === $raw_cart_token ) {
            foreach ( [ 'cart_token', 'cartId', 'cart_id' ] as $param_name ) {
                $param_val = $request->get_param( $param_name );
                if ( is_string( $param_val ) && '' !== trim( $param_val ) ) {
                    $raw_cart_token = sanitize_text_field( $param_val );
                    break;
                }
            }
        }
        $cart_token_verified = false;
        if ( '' !== $raw_cart_token ) {
            $candidate_key = Auth::get_cart_token_customer_id( $raw_cart_token );
            if ( '' !== $candidate_key ) {
                $is_numeric_user_id = ctype_digit( $candidate_key );
                $matches_user       = $is_numeric_user_id && '' !== $current_user_key && $candidate_key === $current_user_key;
                $valid_guest_token  = ! $is_numeric_user_id && '' === $current_user_key;
                if ( $matches_user || $valid_guest_token ) {
                    $session_key         = $candidate_key;
                    $cart_token_verified = true;
                }
            }
        }

        if ( empty( $session_key ) && '' !== $current_user_key ) {
            $session_key = $current_user_key;
        }

        $cookie_customer_key = Cart_Session::get_verified_session_cookie_customer_id();
        if ( empty( $session_key ) && '' !== $cookie_customer_key ) {
            $session_key = $cookie_customer_key;
        }

        if ( empty( $session_key ) && '' !== $wc_customer_key ) {
            $session_key = $wc_customer_key;
        }

        // Persist gecx_session_id directly to the database session table so
        // order attribution survives across requests, without calling
        // WC()->session->save_data() or set_customer_session_cookie( true )
        // (which would overwrite concurrent cart writes or rewrite a logged-in
        // shopper's `t_...` Store API cookie to a numeric user ID). Only a
        // session that already belongs to this caller is written: one named by
        // the browser's verified WooCommerce session cookie, by an
        // HMAC-verified Cart-Token, or by the logged-in user.
        $may_persist_session_row = ( '' !== $cookie_customer_key && $cookie_customer_key === $session_key )
            || $cart_token_verified
            || '' !== $current_user_key;

        global $wpdb;
        $uses_sql_session_handler = ! isset( WC()->session )
            || ! class_exists( 'WC_Session_Handler' )
            || WC()->session instanceof \WC_Session_Handler
            || ( class_exists( '\Automattic\WooCommerce\StoreApi\SessionHandler' ) && WC()->session instanceof \Automattic\WooCommerce\StoreApi\SessionHandler );

        if ( $may_persist_session_row && ! empty( $session_key ) && $uses_sql_session_handler && isset( $wpdb ) ) {
            self::persist_session_id_to_row( $wpdb, $session_key, $session_id, true );

            // When a logged-in shopper also holds a verified guest session
            // cookie (for example on a site where custom REST auth filters ran
            // Store API requests unauthenticated), annotate that existing guest
            // row in place without migrating or altering cookies.
            if ( '' !== $current_user_key && 0 === strpos( $cookie_customer_key, 't_' ) && $cookie_customer_key !== $session_key ) {
                self::persist_session_id_to_row( $wpdb, $cookie_customer_key, $session_id, false );
            }
        }

        return new \WP_REST_Response( [ 'success' => true ], 200 );
    }

    /**
     * Writes `gecx_session_id` onto a WooCommerce session row in place without
     * touching `WC_Session_Handler` cookies or rewriting rows that already hold
     * the same session ID.
     *
     * @param \wpdb  $wpdb                WordPress database instance.
     * @param string $session_key         Target WooCommerce session key.
     * @param string $session_id          Validated GECX session ID.
     * @param bool   $insert_when_missing Whether to insert a new row if none exists yet.
     */
    private static function persist_session_id_to_row( $wpdb, string $session_key, string $session_id, bool $insert_when_missing ): void {
        $table = $wpdb->prefix . 'woocommerce_sessions';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query required to sync WooCommerce session data across requests.
        $existing_session = $wpdb->get_var( $wpdb->prepare(
            'SELECT session_value FROM %i WHERE session_key = %s',
            $table,
            $session_key
        ) );

        if ( null === $existing_session && ! $insert_when_missing ) {
            return;
        }

        $session_data = [];
        if ( ! empty( $existing_session ) ) {
            $session_data = maybe_unserialize( $existing_session );
        }
        if ( ! is_array( $session_data ) ) {
            $session_data = [];
        }

        if ( null !== $existing_session && isset( $session_data['gecx_session_id'] ) && $session_data['gecx_session_id'] === $session_id ) {
            return;
        }

        $session_data['gecx_session_id'] = $session_id;

        $serialized_data = maybe_serialize( $session_data );
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Using core WooCommerce filter.
        $expiry = time() + (int) apply_filters( 'wc_session_expiration', 2 * DAY_IN_SECONDS );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct query required to sync WooCommerce session data across requests.
        $sync_result = $wpdb->query( (string) $wpdb->prepare(
            'INSERT INTO %i (session_key, session_value, session_expiry)
             VALUES (%s, %s, %d)
             ON DUPLICATE KEY UPDATE session_value = %s, session_expiry = %d',
            $table,
            $session_key,
            $serialized_data,
            $expiry,
            $serialized_data,
            $expiry
        ) );

        if ( false !== $sync_result ) {
            $cache_group = defined( 'WC_SESSION_CACHE_GROUP' )
                ? WC_SESSION_CACHE_GROUP
                : ( defined( 'WC_Cache_Helper::WC_SESSION_CACHE_GROUP' ) ? \WC_Cache_Helper::WC_SESSION_CACHE_GROUP : 'wc_sessions' );

            $cache_prefix = class_exists( 'WC_Cache_Helper' )
                ? \WC_Cache_Helper::get_cache_prefix( $cache_group )
                : 'wc_session_';

            wp_cache_delete( $cache_prefix . $session_key, $cache_group );
        }
    }

    /**
     * Check permissions for session API route.
     * Requires a valid WP REST nonce to prevent CSRF.
     *
     * @param \WP_REST_Request $request REST request instance.
     * @return true|\WP_Error
     */
    public static function check_session_permissions( \WP_REST_Request $request ) {
        $nonce = $request->get_header( 'X-WP-Nonce' );
        if ( null === $nonce || '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            return new \WP_Error( 'rest_forbidden', __( 'Invalid nonce.', 'gemini-enterprise-for-cx' ), [ 'status' => 403 ] );
        }
        return true;
    }

    /**
     * Permission check for POST /gecx/v1/session: a valid wp_rest nonce, on a
     * request from one of the store's own pages.
     *
     * The nonce alone does not establish where the request came from. Every
     * uncookied guest is issued the same logged-out nonce, and WordPress
     * answers a credentialed CORS preflight from any origin. A page on a
     * same-site sibling host could otherwise post here from a shopper's
     * browser, set the gecx_session_id cookie there, and have that shopper's
     * orders attributed to a session it chose.
     *
     * @param \WP_REST_Request $request REST request instance.
     * @return true|\WP_Error
     */
    public static function check_save_session_permissions( \WP_REST_Request $request ) {
        $nonce_check = self::check_session_permissions( $request );
        if ( true !== $nonce_check ) {
            return $nonce_check;
        }
        return Auth_Context::verify_request_origin( $request );
    }

    /**
     * Helper to safely retrieve session ID from WooCommerce, falling back to
     * the first-party `gecx_session_id` cookie set when an uncookied guest
     * started a chat before adding items to the cart.
     *
     * @param bool $include_cookie        Whether the browser's cookie may be used. The
     *                                    callers acting on a Cart-Token session pass
     *                                    false unless the request came from one of
     *                                    the store's own pages, because that session
     *                                    need not be this browser's.
     * @param bool $persist_to_wc_session Whether to copy a cookie-resolved ID into
     *                                    WC()->session. Read-only GET cart requests
     *                                    pass false so WC()->session is not marked
     *                                    dirty (which would trigger a shutdown
     *                                    save_data() write-back of stale cart state).
     * @return string Session ID, or '' when none is bound.
     */
    public static function get_gecx_session_id_safely( bool $include_cookie = true, bool $persist_to_wc_session = true ) {
        $session_id = '';
        if ( function_exists( 'WC' ) ) {
            $session = WC()->session;
            if ( null !== $session ) {
                $raw_session_id = $session->get( 'gecx_session_id' );
                $session_id     = is_string( $raw_session_id ) ? $raw_session_id : '';
            }
            if ( ! empty( $session_id ) ) {
                return $session_id;
            }

            // Fallback to database lookup without initializing WC_Session_Handler
            // on read-only attribution checks.
            global $wpdb;
            $candidate_keys = [];
            if ( null !== $session ) {
                $wc_key = (string) $session->get_customer_id();
                if ( '' !== $wc_key ) {
                    $candidate_keys[] = $wc_key;
                }
            }
            if ( $include_cookie ) {
                $cookie_key = Cart_Session::get_verified_session_cookie_customer_id();
                if ( '' !== $cookie_key && ! in_array( $cookie_key, $candidate_keys, true ) ) {
                    $candidate_keys[] = $cookie_key;
                }
            }
            $user_id = get_current_user_id();
            if ( $user_id > 0 && ! in_array( (string) $user_id, $candidate_keys, true ) ) {
                $candidate_keys[] = (string) $user_id;
            }

            if ( isset( $wpdb ) ) {
                foreach ( $candidate_keys as $session_key ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback lookup when session cache missed.
                    $raw = $wpdb->get_var( $wpdb->prepare(
                        "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
                        $session_key
                    ) );
                    if ( ! empty( $raw ) ) {
                        $data = maybe_unserialize( $raw );
                        if ( is_array( $data ) && isset( $data['gecx_session_id'] ) && is_string( $data['gecx_session_id'] ) && '' !== $data['gecx_session_id'] ) {
                            return $data['gecx_session_id'];
                        }
                    }
                }
            }
        }

        if ( $include_cookie && isset( $_COOKIE[ self::SESSION_COOKIE_NAME ] ) && is_string( $_COOKIE[ self::SESSION_COOKIE_NAME ] ) ) {
            $cookie_session_id = sanitize_text_field( wp_unslash( $_COOKIE[ self::SESSION_COOKIE_NAME ] ) );
            if ( self::is_valid_session_id( $cookie_session_id ) ) {
                $session_id = $cookie_session_id;
                if ( $persist_to_wc_session && function_exists( 'WC' ) ) {
                    $wc_session = WC()->session;
                    if ( null !== $wc_session ) {
                        $wc_session->set( 'gecx_session_id', $session_id );
                    }
                }
            }
        }

        return $session_id;
    }

    /**
     * Bind Session ID to Created Order
     *
     * @param \WC_Order            $order Order instance.
     * @param array<string, mixed> $data  Posted checkout data.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce action callback signature.
    public function attach_session_to_order_metadata( $order, $data ): void {
        $session_id = self::get_gecx_session_id_safely();
        if ( ! empty( $session_id ) ) {
            $order->update_meta_data( '_gecx_session_id', $session_id );
            Review_Prompt::record_attributed_order();
        }
    }

    /**
     * Bind Session ID to Created Order (WooCommerce Blocks Checkout)
     *
     * A checkout carrying a Cart-Token places the order from the session of
     * whoever holds that token, so the browser's gecx_session_id cookie is
     * attributed to it only on a request from one of the store's own pages,
     * as in Cart_Session::sync_cart_session_after_dispatch(). Otherwise a page
     * on a same-site sibling host could check out a cart it holds the token
     * for from a shopper's browser and have that order delivered into the
     * shopper's chat session. The session's own gecx_session_id, and the one
     * stored against the token, are used either way.
     */
    // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce Store API action callback signature.
    public function attach_session_to_order_metadata_store_api( \WC_Order $order, \WP_REST_Request $request ): void {
        // The Cart-Token WooCommerce chose this checkout's session by. Checkout
        // can be batched, and a sub-request's own headers do not count; see
        // Cart_Session::read_cart_token_from_server().
        $cart_token = Cart_Session::read_cart_token_from_server();

        $session_id = self::get_gecx_session_id_safely( '' === $cart_token || true === Auth_Context::verify_request_origin( $request ) );
        if ( empty( $session_id ) && '' !== $cart_token ) {
            $customer_id = Auth::get_cart_token_customer_id( $cart_token );
            if ( '' !== $customer_id ) {
                global $wpdb;
                if ( isset( $wpdb ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback lookup for Store API order creation.
                    $raw = $wpdb->get_var( $wpdb->prepare(
                        "SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
                        $customer_id
                    ) );
                    if ( ! empty( $raw ) ) {
                        $data = maybe_unserialize( $raw );
                        if ( is_array( $data ) && isset( $data['gecx_session_id'] ) && is_string( $data['gecx_session_id'] ) && '' !== $data['gecx_session_id'] ) {
                            $session_id = $data['gecx_session_id'];
                        }
                    }
                }
            }
        }
        if ( ! empty( $session_id ) ) {
            $order->update_meta_data( '_gecx_session_id', $session_id );
            Review_Prompt::record_attributed_order();
        }
    }

    /**
     * Expose Meta Key in WooCommerce REST API
     */
    public function register_session_rest_field(): void {
        register_rest_field( 'shop_order', '_gecx_session_id', [
            'get_callback' => function( $order_array ) {
                if ( function_exists( 'wc_get_order' ) ) {
                    $order = wc_get_order( $order_array['id'] );
                    return false !== $order ? $order->get_meta( '_gecx_session_id' ) : '';
                }
                return '';
            },
            'schema' => [
                'description' => 'GECX Chat Session ID associated with this order.',
                'type'        => 'string',
                'context'     => [ 'view', 'edit' ],
            ],
        ] );
    }

    /**
     * Adds `_gecx_session_id` to the HPOS WooCommerce REST API order response.
     *
     * @param mixed $response WP_REST_Response object.
     * @param mixed $order    WC_Order object.
     * @return mixed
     */
    public function add_session_id_to_order_rest_response( $response, $order ) {
        if ( is_object( $response ) && isset( $response->data ) && is_array( $response->data ) && is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
            $response->data['_gecx_session_id'] = (string) $order->get_meta( '_gecx_session_id', true );
        }
        return $response;
    }
}
