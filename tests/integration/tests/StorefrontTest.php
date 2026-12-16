<?php
/**
 * Copyright 2026 Google LLC
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 *
 * Storefront Test Suite for Gemini Enterprise for Customer Experience (GECX)
 *
 * @package GECX
 */

declare(strict_types=1);

namespace Google\Gemini_Enterprise_For_CX\Tests\Integration;

use Google\Gemini_Enterprise_For_CX\Storefront;
use WP_Block_Metadata_Registry;
use WP_Block_Type;
use WP_Block_Type_Registry;

class StorefrontTest extends TestCase {

	public function set_up(): void {
		parent::set_up();
		wp_scripts()->remove( [ 'gecx-widget-script', 'gecx-storefront-js', 'gecx-editor-blocks' ] );
		wp_scripts()->queue = [];
		wp_styles()->remove( [ 'gecx-widget-style', 'gecx-storefront-css' ] );
		wp_styles()->queue = [];
		\WC_Frontend_Scripts::load_scripts();
	}

    public function test_storefront_never_renders_customer_jwt_or_wp_nonce_in_html(): void {
        $user_id = self::factory()->user->create();
        wp_set_current_user( $user_id );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        ob_start();
        $storefront->inject_chat_widget();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( '<gecx-woocommerce-chat-widget', $html );
        $this->assertStringNotContainsString( 'customer-jwt=', $html );
        $this->assertStringNotContainsString( 'wp-nonce=', $html );
    }

    public function test_storefront_omits_customer_jwt_and_wp_nonce_for_guests(): void {
        wp_set_current_user( 0 );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        ob_start();
        $storefront->inject_chat_widget();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( '<gecx-woocommerce-chat-widget', $html );
        $this->assertStringNotContainsString( 'customer-jwt=', $html );
        $this->assertStringNotContainsString( 'wp-nonce=', $html );
    }

    /**
     * Sets up an enabled agent and renders the widget markup.
     *
     * @return string Rendered HTML.
     */
    private function render_widget_html(): string {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        ob_start();
        $storefront->inject_chat_widget();
        return (string) ob_get_clean();
    }

    public function test_storefront_passes_rest_root_to_widget(): void {
        $html = $this->render_widget_html();

        $this->assertStringContainsString( 'rest-url="' . esc_attr( rest_url() ) . '"', $html );
    }

    public function test_storefront_rest_url_follows_a_renamed_rest_prefix(): void {
        add_filter( 'rest_url_prefix', static function (): string {
            return 'api';
        } );

        $html = $this->render_widget_html();

        $this->assertStringContainsString( 'rest-url="' . esc_attr( rest_url() ) . '"', $html );
        $this->assertStringContainsString( '/api/', $html );
    }

    public function test_storefront_rest_url_follows_plain_permalinks(): void {
        update_option( 'permalink_structure', '' );

        $html = $this->render_widget_html();

        // On plain permalinks /wp-json/ does not resolve, so the widget must be
        // told to use the query-string form instead of assuming a path prefix.
        $this->assertStringContainsString( 'rest-url="' . esc_attr( rest_url() ) . '"', $html );
        $this->assertStringContainsString( '?rest_route=/', $html );
    }

    public function test_storefront_rest_url_follows_a_subdirectory_install(): void {
        add_filter( 'home_url', static function ( $url, $path ) {
            return 'https://example.com/shop' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
        }, 10, 2 );

        $html = $this->render_widget_html();

        $this->assertStringContainsString( 'rest-url="https://example.com/shop/wp-json/"', $html );
    }

    public function test_nav_menu_injection_primary_location(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $args = (object) [ 'theme_location' => 'primary' ];
        $items = '<li class="menu-item">Home</li>';
        $result = $storefront->inject_nav_menu_agent_button( $items, $args );

        $this->assertStringContainsString( 'gecx-agent-button', $result );
        $this->assertStringContainsString( 'gecx-nav-menu-item', $result );
    }

    public function test_nav_menu_injection_ignores_empty_or_footer_location(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $items = '<li class="menu-item">Privacy Policy</li>';

        // Empty location (e.g. unassigned or default footer menu)
        $empty_args = (object) [ 'theme_location' => '' ];
        $result_empty = $storefront->inject_nav_menu_agent_button( $items, $empty_args );
        $this->assertSame( $items, $result_empty );

        // Null args
        $result_null = $storefront->inject_nav_menu_agent_button( $items, null );
        $this->assertSame( $items, $result_null );

        // Top bar location (should be ignored to avoid injecting into utility headers)
        $top_args = (object) [ 'theme_location' => 'top' ];
        $result_top = $storefront->inject_nav_menu_agent_button( $items, $top_args );
        $this->assertSame( $items, $result_top );

        // Explicit footer location
        $footer_args = (object) [ 'theme_location' => 'footer' ];
        $result_footer = $storefront->inject_nav_menu_agent_button( $items, $footer_args );
        $this->assertSame( $items, $result_footer );

        // Subsequent main menu location should successfully inject
        $main_args = (object) [ 'theme_location' => 'main' ];
        $result_main = $storefront->inject_nav_menu_agent_button( $items, $main_args );
        $this->assertStringContainsString( 'gecx-agent-button', $result_main );
    }

    public function test_block_navigation_injection_header_block(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $block = [
            'blockName' => 'core/navigation',
            'attrs' => [ 'ariaLabel' => 'Header' ],
        ];
        $content = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Link</li></ul></nav>';
        $result = $storefront->inject_block_navigation_agent_button( $content, $block );

        $this->assertStringContainsString( 'gecx-agent-button', $result );
        $this->assertStringContainsString( 'gecx-nav-menu-item', $result );
    }

    public function test_block_navigation_injection_ignores_footer_block(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $block = [
            'blockName' => 'core/navigation',
            'attrs' => [
                'ariaLabel' => 'Footer Navigation',
                'className' => 'footer-nav',
            ],
        ];
        $content = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Footer Link</li></ul></nav>';
        $result = $storefront->inject_block_navigation_agent_button( $content, $block );

        $this->assertSame( $content, $result );
        $this->assertFalse( strpos( $result, 'gecx-agent-button' ) );
    }

    public function test_nav_menu_injection_only_once_per_request(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $args = (object) [ 'theme_location' => 'primary' ];
        $items_first = '<li class="menu-item">Header Menu</li>';
        $result_first = $storefront->inject_nav_menu_agent_button( $items_first, $args );
        $this->assertStringContainsString( 'gecx-agent-button', $result_first );

        // Second menu call on same request should be skipped
        $items_second = '<li class="menu-item">Secondary/Footer Menu</li>';
        $result_second = $storefront->inject_nav_menu_agent_button( $items_second, $args );
        $this->assertSame( $items_second, $result_second );
        $this->assertFalse( strpos( $result_second, 'gecx-agent-button' ) );
    }

    public function test_block_navigation_injection_only_once_per_request(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'nav_menu' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $block = [
            'blockName' => 'core/navigation',
            'attrs' => [ 'ariaLabel' => 'Header' ],
        ];
        $content_first = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Header Link</li></ul></nav>';
        $result_first = $storefront->inject_block_navigation_agent_button( $content_first, $block );
        $this->assertStringContainsString( 'gecx-agent-button', $result_first );

        // Second block navigation call on same request should be skipped
        $content_second = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Footer Link</li></ul></nav>';
        $result_second = $storefront->inject_block_navigation_agent_button( $content_second, $block );
        $this->assertSame( $content_second, $result_second );
        $this->assertFalse( strpos( $result_second, 'gecx-agent-button' ) );
    }

    public function test_suggested_prompts_injection_on_product_page(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        ob_start();
        $storefront->inject_suggested_prompts();
        $html = (string) ob_get_clean();

        $this->assertStringContainsString( '<gecx-suggested-prompts', $html );
        $this->assertStringContainsString( 'chat-widget-selector="gecx-woocommerce-chat-widget"', $html );
    }

    public function test_suggested_prompts_block_injection(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $block_html = '<div class="wp-block-woocommerce-add-to-cart-form"><button>Add to Cart</button></div>';

        $output = $storefront->inject_block_suggested_prompts( $block_html, [ 'blockName' => 'woocommerce/add-to-cart-form' ] );

        $this->assertStringContainsString( '<div class="wp-block-woocommerce-add-to-cart-form">', $output );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $output );
    }

    public function test_suggested_prompts_duplicate_prevention(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        ob_start();
        $storefront->inject_suggested_prompts();
        $first_html = (string) ob_get_clean();
        $this->assertStringContainsString( '<gecx-suggested-prompts', $first_html );

        // Subsequent injection should be skipped
        ob_start();
        $storefront->inject_suggested_prompts();
        $second_html = ob_get_clean();
        $this->assertEquals( '', $second_html );

        // Block injection should also be skipped if already injected
        $block_html = '<div class="wp-block-woocommerce-add-to-cart-form">Cart</div>';
        $output     = $storefront->inject_block_suggested_prompts( $block_html );
        $this->assertSame( $block_html, $output );
    }

    public function test_suggested_prompts_shortcode_rendering(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $html       = $storefront->render_suggested_prompts_shortcode( [ 'id' => $product_id ] );

        $this->assertStringContainsString( '<gecx-suggested-prompts', $html );
    }

    /**
     * @dataProvider hidden_product_cases
     */
    public function test_prompts_for_a_named_product_the_visitor_cannot_see_are_not_shown( string $status, bool $password ): void {
        $storefront = $this->activate_widget( 'manual' );
        $product_id = self::factory()->post->create( [
            'post_type'     => 'product',
            'post_status'   => $status,
            'post_password' => $password ? 'secret' : '',
        ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', 'Secret launch question?' );

        $this->assertSame( '', $storefront->render_suggested_prompts_shortcode( [ 'id' => $product_id ] ) );
        $this->assertSame( '', $storefront->render_suggested_prompts_shortcode( [ 'product_id' => $product_id ] ) );
        $this->assertSame( '', $storefront->render_suggested_prompts_block( [ 'productId' => $product_id ] ) );
        $this->assertSame( '', $storefront->render_suggested_prompts_block( [], '', (object) [ 'context' => [ 'postId' => $product_id ] ] ) );

        // Someone who can read the product, such as the admin previewing the
        // page, still sees its prompts.
        wp_set_current_user( 1 );
        $this->assertStringContainsString( 'Secret launch question?', $storefront->render_suggested_prompts_shortcode( [ 'id' => $product_id ] ) );
    }

    public static function hidden_product_cases(): array {
        return [
            'draft'              => [ 'draft', false ],
            'private'            => [ 'private', false ],
            'pending review'     => [ 'pending', false ],
            'password protected' => [ 'publish', true ],
        ];
    }

    public function test_prompts_for_a_named_post_that_is_not_a_product_are_not_shown(): void {
        $post_id    = self::factory()->post->create( [ 'post_type' => 'post' ] );
        update_post_meta( $post_id, '_gecx_suggested_prompts_override', 'Not a product?' );
        $storefront = $this->activate_widget( 'manual' );

        $this->assertSame( '', $storefront->render_suggested_prompts_shortcode( [ 'id' => $post_id ] ) );
    }

    public function test_suggested_prompts_shortcode_marks_injected_and_prevents_auto_injection(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $shortcode_html = $storefront->render_suggested_prompts_shortcode();
        $this->assertStringContainsString( '<gecx-suggested-prompts', $shortcode_html );

        // Subsequent auto-injection hook should be skipped
        ob_start();
        $storefront->inject_suggested_prompts();
        $auto_html = ob_get_clean();
        $this->assertEquals( '', $auto_html );

        // Subsequent block filter should be skipped
        $block_html = '<div class="wp-block-woocommerce-add-to-cart-form">Cart</div>';
        $output     = $storefront->inject_block_suggested_prompts( $block_html );
        $this->assertSame( $block_html, $output );
    }

    public function test_suggested_prompts_with_post_meta_override(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', "Is it waterproof?\nWhat sizes are available?" );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $html       = $storefront->get_suggested_prompts_html( $product_id );

        $this->assertStringContainsString( 'static-prompts="[&quot;Is it waterproof?&quot;,&quot;What sizes are available?&quot;]"', $html );
    }

    public function test_suggested_prompts_resolves_queried_object_id_outside_loop(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', 'Custom question outside loop?' );
        $this->go_to( (string) get_permalink( $product_id ) );
        global $post;
        $post = null;

        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $html       = $storefront->get_suggested_prompts_html();

        $this->assertStringContainsString( 'static-prompts="[&quot;Custom question outside loop?&quot;]"', $html );
    }

    public function test_suggested_prompts_block_injection_ignores_empty_content(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        // Empty block content should return empty unmodified and not mark injected
        $empty_output = $storefront->inject_block_suggested_prompts( '   ' );
        $this->assertSame( '   ', $empty_output );

        // Subsequent valid block should still be injected
        $block_html   = '<div class="wp-block-woocommerce-add-to-cart-form">Cart</div>';
        $valid_output = $storefront->inject_block_suggested_prompts( $block_html );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $valid_output );
    }

    public function test_suggested_prompts_shortcode_works_when_auto_inject_disabled(): void {
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_pdp_prompts_enabled', 0 ); // Auto-injection disabled

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $html       = $storefront->render_suggested_prompts_shortcode();

        $this->assertStringContainsString( '<gecx-suggested-prompts', $html );
    }

    public function test_storefront_assets_are_enqueued_for_a_page_render(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertTrue( wp_style_is( 'gecx-widget-style', 'enqueued' ) );
        $this->assertTrue( wp_style_is( 'gecx-storefront-css', 'enqueued' ) );
        $this->assertSame(
            dirname( __DIR__, 3 ) . '/assets/css/storefront.css',
            wp_styles()->get_data( 'gecx-storefront-css', 'path' )
        );
        $this->assertTrue( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
    }

    /**
     * Localized config for a storefront page render.
     *
     * @return array<string, mixed>
     */
    private function localized_storefront_config(): array {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        wp_scripts()->remove( 'gecx-storefront-js' );
        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        return $this->get_localized_script( 'gecx-storefront-js', 'gecxStorefrontConfig' );
    }

    /**
     * Localized markup strings from gecxStorefrontConfig.
     *
     * @param array<string, mixed>|null $config Optional pre-fetched config.
     * @return array<string, string>
     */
    private function localized_markup( ?array $config = null ): array {
        $config = $config ?? $this->localized_storefront_config();
        $this->assertArrayHasKey( 'markup', $config );
        $this->assertIsArray( $config['markup'] );
        $markup = [];
        foreach ( $config['markup'] as $key => $value ) {
            $this->assertIsString( $key );
            $this->assertIsString( $value );
            $markup[ $key ] = $value;
        }
        return $markup;
    }

    public function test_storefront_config_carries_the_store_api_cart_url(): void {
        $config = $this->localized_storefront_config();

        // The script used to hardcode /wp-json/wc/store/v1/cart, which 404s on
        // any store that is not at the domain root with the default prefix.
        $this->assertEquals(
            rest_url( 'wc/store/v1/cart' ),
            $config['cartRestUrl']
        );
        $this->assertEquals(
            rest_url( 'gecx/v1/auth-context' ),
            $config['authContextUrl']
        );
    }

    public function test_storefront_cart_url_follows_a_subdirectory_install(): void {
        add_filter( 'home_url', static function ( $url, $path ) {
            return 'https://example.com/shop' . ( '' !== $path ? '/' . ltrim( $path, '/' ) : '' );
        }, 10, 2 );

        $config = $this->localized_storefront_config();

        $this->assertEquals(
            'https://example.com/shop/wp-json/wc/store/v1/cart',
            $config['cartRestUrl']
        );
        $this->assertEquals(
            'https://example.com/shop/wp-json/gecx/v1/auth-context',
            $config['authContextUrl']
        );
    }

    public function test_storefront_cart_url_follows_a_renamed_rest_prefix(): void {
        add_filter( 'rest_url_prefix', static function (): string {
            return 'api';
        } );

        $config = $this->localized_storefront_config();

        $this->assertIsString( $config['cartRestUrl'] );
        $this->assertEquals(
            rest_url( 'wc/store/v1/cart' ),
            $config['cartRestUrl']
        );
        $this->assertStringContainsString( '/api/wc/store/v1/cart', $config['cartRestUrl'] );
        $this->assertIsString( $config['authContextUrl'] );
        $this->assertEquals(
            rest_url( 'gecx/v1/auth-context' ),
            $config['authContextUrl']
        );
        $this->assertStringContainsString( '/api/gecx/v1/auth-context', $config['authContextUrl'] );
    }

    public function test_storefront_config_reports_cart_and_checkout_pages(): void {
        // A product page, including one whose slug merely starts with "cart",
        // must not be reported: the script reloads the page when this is true,
        // which would interrupt the conversation.
        $this->assertFalse( $this->localized_storefront_config()['isCartOrCheckout'] );

        add_filter( 'woocommerce_is_cart', '__return_true' );
        $this->assertTrue( $this->localized_storefront_config()['isCartOrCheckout'] );
        remove_filter( 'woocommerce_is_cart', '__return_true' );

        add_filter( 'woocommerce_is_checkout', '__return_true' );
        $this->assertTrue( $this->localized_storefront_config()['isCartOrCheckout'] );
        remove_filter( 'woocommerce_is_checkout', '__return_true' );
    }

    public function test_storefront_assets_are_not_enqueued_off_a_page_render(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        // 1. is_admin
        set_current_screen( 'dashboard' );
        wp_scripts()->queue = [];
        wp_styles()->queue  = [];
        $storefront->enqueue_storefront_assets();
        $this->assertFalse( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
        $this->assertFalse( wp_style_is( 'gecx-widget-style', 'enqueued' ) );
        set_current_screen( 'front' );

        // 2. doing_ajax
        add_filter( 'wp_doing_ajax', '__return_true' );
        wp_scripts()->queue = [];
        wp_styles()->queue  = [];
        $storefront->enqueue_storefront_assets();
        $this->assertFalse( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
        $this->assertFalse( wp_style_is( 'gecx-widget-style', 'enqueued' ) );
        remove_filter( 'wp_doing_ajax', '__return_true' );

        // 3. is_feed
        global $wp_query;
        $wp_query->is_feed  = true;
        wp_scripts()->queue = [];
        wp_styles()->queue  = [];
        $storefront->enqueue_storefront_assets();
        $this->assertFalse( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
        $this->assertFalse( wp_style_is( 'gecx-widget-style', 'enqueued' ) );
        $wp_query->is_feed = false;
    }

    public function test_storefront_assets_are_enqueued_when_the_page_request_accepts_json(): void {
        // Some clients send Accept: application/json for an ordinary page,
        // which makes wp_is_json_request() true. The page still renders the
        // launcher markup, and a page cache serves that copy to shoppers, so
        // it must include the scripts that define the launcher.
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        $_SERVER['HTTP_ACCEPT'] = 'application/json';

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertTrue( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
        $this->assertTrue( wp_script_is( 'gecx-storefront-js', 'enqueued' ) );
        $this->assertSame( 'defer', wp_scripts()->get_data( 'gecx-widget-script', 'strategy' ) );
        $this->assertSame( 1, wp_scripts()->get_data( 'gecx-widget-script', 'group' ) );
        $this->assertSame( 'low', wp_scripts()->get_data( 'gecx-widget-script', 'fetchpriority' ) );
        $this->assertSame( 'defer', wp_scripts()->get_data( 'gecx-storefront-js', 'strategy' ) );
        $this->assertSame( 1, wp_scripts()->get_data( 'gecx-storefront-js', 'group' ) );
        $this->assertSame( 'low', wp_scripts()->get_data( 'gecx-storefront-js', 'fetchpriority' ) );
        $this->assertSame( 'gemini-enterprise-for-cx', wp_scripts()->registered['gecx-storefront-js']->textdomain );
        $this->assertSame( '', wp_scripts()->registered['gecx-storefront-js']->translations_path );
    }

    public function test_enqueue_storefront_assets_primes_storefront_option_caches(): void {
        if ( ! function_exists( 'wp_prime_option_caches' ) ) {
            self::markTestSkipped( 'wp_prime_option_caches() requires WordPress 6.4+.' );
        }

        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_floating_position', 'bottom_right', false );
        wp_cache_flush();

        $this->assertFalse( wp_cache_get( 'gecx_floating_position', 'options' ) );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        // gecx_floating_position is only read in inject_chat_widget(), so its
        // presence in the options cache proves wp_prime_option_caches() ran.
        $this->assertSame( 'bottom_right', wp_cache_get( 'gecx_floating_position', 'options' ) );
    }

    public function test_agent_button_short_label_falls_back_to_a_translated_shop(): void {
        delete_option( 'gecx_button_short_label' );
        add_filter(
            'gettext',
            static function ( $translation, $text, $domain ) {
                return 'Shop' === $text && 'gemini-enterprise-for-cx' === $domain ? 'Boutique' : $translation;
            },
            10,
            3
        );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        $this->assertStringContainsString( 'short-label="Boutique"', $storefront->get_agent_button_html() );

        // Also when the option exists but is empty, which is what the settings
        // page writes when the field is cleared.
        update_option( 'gecx_button_short_label', '' );
        $this->assertStringContainsString( 'short-label="Boutique"', $storefront->get_agent_button_html() );
    }

    public function test_agent_button_short_label_prefers_the_configured_value(): void {
        update_option( 'gecx_button_short_label', 'Ask us' );
        add_filter(
            'gettext',
            static function ( $translation, $text, $domain ) {
                return 'Shop' === $text && 'gemini-enterprise-for-cx' === $domain ? 'Boutique' : $translation;
            },
            10,
            3
        );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        $this->assertStringContainsString( 'short-label="Ask us"', $storefront->get_agent_button_html() );
    }

    public function test_enqueue_storefront_assets_includes_mobile_responsive_styles(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertTrue( wp_style_is( 'gecx-storefront-css', 'enqueued' ) );
        $storefront_css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/storefront.css' );
        // Menu item versus mobile button is decided in storefront.js from the
        // theme's hamburger, not from breakpoints that only fit some themes.
        $this->assertStringNotContainsString( '.main-navigation', $storefront_css );
        $this->assertStringNotContainsString( '.wp-block-navigation .gecx-mobile-header-button', $storefront_css );
        // Zero-specificity layout so vertical and off-canvas menus keep theirs.
        $this->assertStringContainsString( ':where(.gecx-nav-menu-item)', $storefront_css );
        $this->assertStringNotContainsString( 'display: inline-flex !important', $storefront_css );
        $this->assertStringContainsString( '.gecx-mobile-header-button--floating', $storefront_css );
        $this->assertStringContainsString( 'chat-messenger.slide-over', $storefront_css );
        $this->assertStringNotContainsString( '.wp-block-navigation__container', $storefront_css );
        $this->assertStringNotContainsString( '.wp-block-woocommerce-customer-account', $storefront_css );
        $this->assertStringNotContainsString( '.wp-block-woocommerce-mini-cart', $storefront_css );
    }

    public function test_enqueue_storefront_assets_includes_relative_centering_styles(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertTrue( wp_style_is( 'gecx-storefront-css', 'enqueued' ) );
        $storefront_css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/storefront.css' );
        $this->assertStringContainsString( 'transition: transform 0.5s cubic-bezier(0.32, 0.72, 0, 1);', $storefront_css );
        $this->assertStringContainsString( 'body.gecx-chat-no-transition .gecx-floating-button-container', $storefront_css );
        $this->assertStringContainsString( 'body.gecx-chat-open .gecx-floating-button-container--center-right', $storefront_css );
        $this->assertStringContainsString( 'body.gecx-chat-open .gecx-floating-button-container--bottom-right', $storefront_css );
        $this->assertStringContainsString( 'body.gecx-chat-open .gecx-floating-button-container--bottom-center', $storefront_css );
        $this->assertStringContainsString( 'body.rtl.gecx-chat-open .gecx-floating-button-container--bottom-center', $storefront_css );
        $this->assertStringNotContainsString( ':not(.gecx-floating-button-container--center-right)', $storefront_css );
        $this->assertStringContainsString( 'inset-inline-end: 20px;', $storefront_css );
        $this->assertStringContainsString( 'var(--gecx-chat-panel-width, 360px)', $storefront_css );
        $this->assertStringContainsString( 'var(--gecx-chat-panel-width, clamp(0px, 412px, 50dvw))', $storefront_css );
        $this->assertStringContainsString( '@media (max-width: 599.98px)', $storefront_css );
    }

    public function test_inject_chat_widget_floating_placement_includes_position_modifier_classes(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', 'floating' );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        // Default position is bottom_center.
        update_option( 'gecx_floating_position', 'bottom_center' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_bottom = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--bottom-center"', $html_bottom );
        $this->assertStringContainsString( 'position: fixed; bottom: calc(24px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 50%; transform: translateX(-50%);', $html_bottom );

        // Bottom right (20px offset to align with mobile floating button)
        update_option( 'gecx_floating_position', 'bottom_right' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_bottom_right = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--bottom-right"', $html_bottom_right );
        $this->assertStringContainsString( 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); right: 20px; z-index: 999999;', $html_bottom_right );

        // Center right
        update_option( 'gecx_floating_position', 'center_right' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_right = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--center-right"', $html_right );
        $this->assertStringContainsString( 'position: fixed; top: 50%; right: 0; transform: translateY(-50%);', $html_right );

        // Center left
        update_option( 'gecx_floating_position', 'center_left' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_center_left = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--center-left"', $html_center_left );
        $this->assertStringContainsString( 'position: fixed; top: 50%; left: 0; transform: translateY(-50%);', $html_center_left );

        // Bottom left
        update_option( 'gecx_floating_position', 'bottom_left' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_bottom_left = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--bottom-left"', $html_bottom_left );
        $this->assertStringContainsString( 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 20px; z-index: 999999;', $html_bottom_left );

        // Unknown stored option falls back to bottom_center
        update_option( 'gecx_floating_position', 'unknown_invalid_position' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_unknown = (string) ob_get_clean();

        $this->assertStringContainsString( 'class="gecx-floating-button-container gecx-floating-button-container--bottom-center"', $html_unknown );
        $this->assertStringContainsString( 'position: fixed; bottom: calc(24px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 50%; transform: translateX(-50%);', $html_unknown );

        // RTL locales mirror horizontal placement
        global $wp_locale;
        $wp_locale->text_direction = 'rtl';

        update_option( 'gecx_floating_position', 'bottom_right' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_rtl_bottom_right = (string) ob_get_clean();
        $this->assertStringContainsString( 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); left: 20px; z-index: 999999;', $html_rtl_bottom_right );

        update_option( 'gecx_floating_position', 'bottom_left' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_rtl_bottom_left = (string) ob_get_clean();
        $this->assertStringContainsString( 'position: fixed; bottom: calc(20px + var(--gecx-floating-offset, 0px) + var(--gecx-floating-extra-offset, 0px) + env(safe-area-inset-bottom, 0px)); right: 20px; z-index: 999999;', $html_rtl_bottom_left );

        update_option( 'gecx_floating_position', 'center_right' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_rtl_center_right = (string) ob_get_clean();
        $this->assertStringContainsString( 'position: fixed; top: 50%; left: 0; transform: translateY(-50%); z-index: 999999;', $html_rtl_center_right );

        update_option( 'gecx_floating_position', 'center_left' );
        ob_start();
        $storefront->inject_chat_widget();
        $html_rtl_center_left = (string) ob_get_clean();
        $this->assertStringContainsString( 'position: fixed; top: 50%; right: 0; transform: translateY(-50%); z-index: 999999;', $html_rtl_center_left );

        $wp_locale->text_direction = 'ltr';
    }
    public function test_widget_stylesheet_is_served_from_the_plugin_directory(): void {
        $storefront = new StorefrontUrlProbe( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        $urls = $storefront->widget_urls();

        $this->assertStringContainsString( 'assets/css/theme.css', $urls['style'] );
        $this->assertStringNotContainsString( 'gstatic.com', $urls['style'] );
        $this->assertFileExists( dirname( __DIR__, 3 ) . '/assets/css/theme.css' );
    }

    public function test_widget_stylesheet_url_remains_filterable(): void {
        add_filter(
            'gecx_chat_widget_style_url',
            static function (): string {
                return 'https://cdn.example.test/custom-theme.css';
            }
        );

        $storefront = new StorefrontUrlProbe( dirname( __DIR__, 3 ) . '/gecx-agent.php' );

        $this->assertSame(
            'https://cdn.example.test/custom-theme.css',
            $storefront->widget_urls()['style']
        );
    }

    public function test_widget_script_can_be_deferred_via_option_or_filter_until_consent_or_interaction(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_defer_widget_until_interaction', true );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertFalse( wp_script_is( 'gecx-widget-script', 'enqueued' ) );
        $this->assertTrue( wp_script_is( 'gecx-storefront-js', 'enqueued' ) );

        $config = $this->get_localized_script( 'gecx-storefront-js', 'gecxStorefrontConfig' );
        $this->assertFalse( $config['shouldLoadWidget'] );
        $this->assertIsString( $config['widgetScriptUrl'] );
        $this->assertStringContainsString( 'woocommerce-chat-widget.js', $config['widgetScriptUrl'] );
    }

    public function test_inline_style_and_theme_css_respect_prefers_reduced_motion(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_storefront_assets();

        $this->assertTrue( wp_style_is( 'gecx-storefront-css', 'enqueued' ) );
        $storefront_css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/storefront.css' );
        $this->assertStringContainsString( 'prefers-reduced-motion: reduce', $storefront_css );

        $theme_css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/theme.css' );
        $this->assertStringContainsString( 'prefers-reduced-motion: reduce', $theme_css );
        $this->assertStringNotContainsString( 'sourceMappingURL', $theme_css );
    }

    /**
     * Resolves the built storefront script bundle for Node vm runtime tests.
     *
     * @return string Path to the built storefront script.
     */
    private function resolve_storefront_script_path(): string {
        $root = dirname( __DIR__, 3 );
        foreach ( [ 'build/scripts/storefront/index.js', 'build/scripts/storefront/index.min.js' ] as $relative ) {
            $path = $root . '/' . $relative;
            if ( file_exists( $path ) ) {
                return $path;
            }
        }
        self::markTestSkipped( 'Built storefront script not found; run npm run build first.' );
    }

    public function test_storefront_js_captures_cart_token_on_plain_permalink_stores(): void {
        $node = exec( 'which node' );
        if ( empty( $node ) ) {
            self::markTestSkipped( 'Node.js is not available to test storefront.js runtime.' );
        }

        $script_path = $this->resolve_storefront_script_path();
        $js_code     = file_get_contents( $script_path );
        $this->assertIsString( $js_code );
        $this->assertNotSame( '', $js_code );

        $test_runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');
let capturedFetchInit = null;
const validJwt = 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoxMjN9.signature';
const sandbox = {
  window: {
    location: { origin: 'https://example.com' },
    addEventListener: () => {},
    gecxStorefrontConfig: {
      sessionUrl: 'https://example.com/?rest_route=/gecx/v1/session',
      cartRestUrl: 'https://example.com/?rest_route=/wc/store/v1/cart'
    },
    fetch: function(input, init) {
      capturedFetchInit = init;
      return Promise.resolve({
        headers: {
          get: (h) => (h.toLowerCase() === 'cart-token' ? validJwt : null)
        }
      });
    }
  },
  document: {
    readyState: 'loading',
    addEventListener: () => {},
    querySelector: () => null,
    querySelectorAll: () => []
  },
  URL: URL,
  RegExp: RegExp,
  console: console
};
vm.createContext(sandbox);
vm.runInContext(code, sandbox);

sandbox.window.fetch('https://example.com/?rest_route=/wc/store/v1/cart', {}).then(() => {
  return sandbox.window.fetch('https://example.com/?rest_route=/gecx/v1/session', {});
}).then(() => {
  const token = capturedFetchInit && capturedFetchInit.headers && capturedFetchInit.headers['Cart-Token'];
  if (token !== validJwt) {
    console.error('Mismatch: expected ' + validJwt + ' got ' + token);
    process.exit(1);
  }
  process.exit(0);
}).catch(err => {
  console.error(err);
  process.exit(1);
});
JS;

        $temp_runner = (string) tempnam( sys_get_temp_dir(), 'gecx_js_' );
        file_put_contents( $temp_runner, $test_runner );

        $cmd    = sprintf( '%s %s %s', escapeshellcmd( $node ), escapeshellarg( $temp_runner ), escapeshellarg( $script_path ) );
        $output = [];
        $status = 0;
        exec( $cmd, $output, $status );
        if ( file_exists( $temp_runner ) ) {
            unlink( $temp_runner );
        }

        $this->assertSame( 0, $status, 'Storefront.js failed to capture and attach Cart-Token on plain permalink store: ' . implode( "\n", $output ) );
    }

    public function test_storefront_js_freezes_config_and_rejects_tampered_widget_html(): void {
        $node = exec( 'which node' );
        if ( empty( $node ) ) {
            self::markTestSkipped( 'Node.js is not available to test storefront.js runtime.' );
        }

        $script_path = $this->resolve_storefront_script_path();
        $test_runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');

let domLoadedCallback = null;
let appendedNavItem = null;
const navUl = {
  children: [],
  parentElement: null,
  closest: () => null,
  appendChild: (child) => { appendedNavItem = child; }
};

function makeMockTemplateOrDiv(tag) {
  let rawHtml = '';
  const parseNode = (htmlStr) => {
    const hasForbidden = /<(script|iframe|object|embed|svg|img|link|style)\b/i.test(htmlStr);
    const match = htmlStr.match(/^<([a-z0-9-]+)([^>]*)><\/\1>$/i);
    return {
      querySelector: (sel) => {
        if (sel.indexOf('script') !== -1) {
          return hasForbidden ? {} : null;
        }
        if (!match || match[1].toLowerCase() !== sel.toLowerCase()) {
          return null;
        }
        const attrs = [];
        const attrRegex = /([a-zA-Z0-9_-]+)="([^"]*)"/g;
        let m;
        while ((m = attrRegex.exec(match[2])) !== null) {
          attrs.push({ name: m[1], value: m[2] });
        }
        return {
          children: [],
          attributes: attrs
        };
      }
    };
  };
  if (tag === 'template') {
    const tpl = {};
    Object.defineProperty(tpl, 'innerHTML', {
      set: (v) => { rawHtml = v; tpl.content = parseNode(v); },
      get: () => rawHtml
    });
    tpl.content = parseNode('');
    return tpl;
  }
  const el = {
    tagName: tag.toUpperCase(),
    className: '',
    style: {},
    attrs: {},
    children: [],
    setAttribute: function(k, v) { this.attrs[k] = v; },
    appendChild: function(c) { this.children.push(c); }
  };
  return el;
}

const initialConfig = {
  isWidgetEnabled: true,
  placement: 'nav_menu',
  markup: { button: '<gecx-agent-button display-style="responsive" onclick="evil()"></gecx-agent-button>' },
  sessionUrl: 'https://example.com/wp-json/gecx/v1/session'
};

const sandbox = {
  window: {
    location: { origin: 'https://example.com' },
    innerWidth: 1024,
    addEventListener: () => {},
    gecxStorefrontConfig: initialConfig,
    fetch: () => Promise.resolve({ headers: { get: () => null } })
  },
  document: {
    readyState: 'loading',
    addEventListener: (evt, cb) => {
      if (evt === 'DOMContentLoaded') {
        domLoadedCallback = cb;
      }
    },
    createElement: (tag) => makeMockTemplateOrDiv(tag),
    querySelector: () => null,
    querySelectorAll: (sel) => (sel.indexOf('header nav ul') !== -1 ? [navUl] : [])
  },
  Object: Object,
  URL: URL,
  RegExp: RegExp,
  console: console
};
vm.createContext(sandbox);
vm.runInContext(code, sandbox);

if (!Object.isFrozen(sandbox.window.gecxStorefrontConfig)) {
  console.error('Expected window.gecxStorefrontConfig to be frozen');
  process.exit(1);
}

if (!Object.isFrozen(initialConfig.markup)) {
  console.error('Expected the nested markup object to be frozen');
  process.exit(1);
}

// Attempt post-load replacement of window.gecxStorefrontConfig with malicious payload
sandbox.window.gecxStorefrontConfig = {
  isWidgetEnabled: true,
  placement: 'nav_menu',
  markup: { button: '<script>alert(1)</script>' }
};

if (typeof domLoadedCallback === 'function') {
  domLoadedCallback();
}

if (!appendedNavItem || appendedNavItem.children.length !== 1) {
  console.error('Expected safe button element to be appended from frozen initial config');
  process.exit(1);
}
const btn = appendedNavItem.children[0];
if (btn.tagName !== 'GECX-AGENT-BUTTON' || btn.attrs['display-style'] !== 'responsive' || btn.attrs['onclick']) {
  console.error('Unexpected button element or unstripped onclick attribute:', JSON.stringify(btn));
  process.exit(1);
}
process.exit(0);
JS;

        $temp_runner = (string) tempnam( sys_get_temp_dir(), 'gecx_js_freeze_' );
        file_put_contents( $temp_runner, $test_runner );

        $cmd    = sprintf( '%s %s %s', escapeshellcmd( $node ), escapeshellarg( $temp_runner ), escapeshellarg( $script_path ) );
        $output = [];
        $status = 0;
        exec( $cmd, $output, $status );
        if ( file_exists( $temp_runner ) ) {
            unlink( $temp_runner );
        }

        $this->assertSame( 0, $status, 'Storefront.js config freeze / safe element test failed: ' . implode( "\n", $output ) );
    }

    public function test_cart_fragments_are_enqueued_on_classic_themes(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );

        ( new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' ) )->enqueue_cart_fragments();

        $this->assertTrue( wp_script_is( 'wc-cart-fragments', 'enqueued' ) );
    }

    public function test_cart_fragments_are_not_enqueued_on_block_themes(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        $this->set_block_theme( true );

        ( new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' ) )->enqueue_cart_fragments();

        $this->assertFalse( wp_script_is( 'wc-cart-fragments', 'enqueued' ) );
        $this->set_block_theme( false );
    }

    public function test_cart_fragments_enqueue_is_filterable(): void {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        add_filter( 'gecx_enqueue_cart_fragments', '__return_false' );

        ( new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' ) )->enqueue_cart_fragments();

        $this->assertFalse( wp_script_is( 'wc-cart-fragments', 'enqueued' ) );
    }

    public function test_cart_fragments_are_not_enqueued_without_a_linked_agent_or_when_unregistered(): void {
        update_option( 'gecx_agent_enabled', 1 );
        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        $storefront->enqueue_cart_fragments();
        $this->assertFalse( wp_script_is( 'wc-cart-fragments', 'enqueued' ) );

        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        wp_deregister_script( 'wc-cart-fragments' );
        $storefront->enqueue_cart_fragments();
        $this->assertFalse( wp_script_is( 'wc-cart-fragments', 'enqueued' ) );
    }

    public function test_storefront_config_carries_typed_cart_refresh_settings(): void {
        $config = $this->localized_storefront_config();

        $this->assertSame(
            [
                'nativeEvents'   => true,
                'legacyEvents'   => false,
                'badgeSelectors' => Storefront::DEFAULT_CART_BADGE_SELECTORS,
            ],
            $config['cartRefresh']
        );
    }

    public function test_cart_refresh_settings_are_filterable_and_badge_selectors_are_cleaned(): void {
        add_filter( 'gecx_cart_refresh_native_events', '__return_false' );
        add_filter( 'gecx_cart_refresh_legacy_events', '__return_true' );
        add_filter(
            'gecx_cart_badge_selectors',
            static function (): array {
                return [ ' .theme-cart-count ', '', 42, '.wc-block-mini-cart__badge' ];
            }
        );

        $this->assertSame(
            [
                'nativeEvents'   => false,
                'legacyEvents'   => true,
                'badgeSelectors' => [ '.theme-cart-count', '.wc-block-mini-cart__badge' ],
            ],
            Storefront::get_cart_refresh_config()
        );
    }

    /**
     * Runs storefront.js in a sandbox, fires chat-messenger-update-cart and
     * returns what the page observed, as decoded by the runner.
     *
     * @param array<string, mixed> $scenario Options read by the runner; see the JS below.
     * @return array{
     *     fetches: list<array{url: string, method: string, headers: array<string, string>}>,
     *     jquery: list<string>,
     *     events: list<array{type: string, detail: array<string, mixed>}>,
     *     received: array<int, mixed>,
     *     reloads: int,
     *     badges: array<string, string>,
     *     sequence: list<string>,
     *     maxInFlightCartSession: int
     * }
     */
    private function run_cart_update_scenario( array $scenario ): array {
        $node = exec( 'which node' );
        if ( empty( $node ) ) {
            self::markTestSkipped( 'Node.js is not available to test storefront.js runtime.' );
        }

        $test_runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');
const scenario = JSON.parse(process.argv[3]);

const log = { fetches: [], jquery: [], events: [], received: [], reloads: 0, badges: {}, sequence: [], maxInFlightCartSession: 0 };
const listeners = { window: {}, document: {} };
const on = (target) => (name, cb) => { (listeners[target][name] = listeners[target][name] || []).push(cb); };

let cartResponses = scenario.cartResponses.slice();
let bindings = Array.isArray(scenario.bindings) ? scenario.bindings.slice() : null;
let bindingStatuses = Array.isArray(scenario.bindingStatuses) ? scenario.bindingStatuses.slice() : null;
let inFlightCartSession = 0;
function fakeFetch(url, init) {
  log.fetches.push({ url: url, method: (init && init.method) || 'GET', headers: (init && init.headers) || {} });
  if (url.indexOf('auth-context') !== -1) {
    const nonce = 'nonce-' + log.fetches.filter(f => f.url.indexOf('auth-context') !== -1).length;
    return Promise.resolve({ ok: true, status: 200, headers: { get: () => null }, json: () => Promise.resolve({ nonce: nonce }) });
  }
  if (url.indexOf('/gecx/v1/cart-session') !== -1) {
    log.sequence.push('cart-session');
    inFlightCartSession++;
    if (inFlightCartSession > log.maxInFlightCartSession) {
      log.maxInFlightCartSession = inFlightCartSession;
    }
    const status = bindingStatuses ? (bindingStatuses.shift() || 200) : 200;
    const binding = bindings ? (bindings.shift() || 'existing') : (scenario.binding || 'existing');
    const token = binding === 'agent' ? (scenario.boundToken || null) : null;
    const finish = () => {
      inFlightCartSession--;
      return {
        ok: status >= 200 && status < 300,
        status: status,
        headers: { get: (name) => String(name).toLowerCase() === 'cart-token' ? token : null },
        json: () => Promise.resolve(status >= 200 && status < 300 ? { binding: binding } : { code: 'cart_merge_failed' })
      };
    };
    if (scenario.cartSessionDelayMs) {
      return new Promise((resolve) => setTimeout(() => resolve(finish()), scenario.cartSessionDelayMs));
    }
    return Promise.resolve(finish());
  }
  if (url.indexOf('/gecx/v1/session') !== -1) {
    log.sequence.push('session');
    return Promise.resolve({ ok: true, status: 200, headers: { get: () => null }, json: () => Promise.resolve({}) });
  }
  log.sequence.push('cart read');
  const next = cartResponses.shift() || { status: 200, body: {} };
  return Promise.resolve({
    ok: next.status >= 200 && next.status < 300,
    status: next.status,
    headers: { get: () => null },
    json: () => Promise.resolve(next.body)
  });
}

const badgeEls = {};
(scenario.badges || []).forEach((sel) => {
  badgeEls[sel] = { textContent: '', style: {}, attrs: {}, setAttribute(k, v) { this.attrs[k] = v; }, removeAttribute(k) { delete this.attrs[k]; } };
});

class FakeCustomEvent { constructor(type, init) { this.type = type; this.detail = init && init.detail; } }

const storage = scenario.localStorage || null;
const window = {
  location: { origin: 'https://example.com', pathname: scenario.pathname || '/', reload: () => { log.reloads++; } },
  innerWidth: 1024,
  addEventListener: on('window'),
  localStorage: storage ? { getItem: (key) => Object.prototype.hasOwnProperty.call(storage, key) ? storage[key] : null } : undefined,
  gecxStorefrontConfig: Object.assign({
    isWidgetEnabled: true,
    placement: 'floating',
    cartRestUrl: 'https://example.com/wp-json/wc/store/v1/cart',
    authContextUrl: 'https://example.com/wp-json/gecx/v1/auth-context',
    sessionUrl: 'https://example.com/wp-json/gecx/v1/session'
  }, scenario.config || {}),
  fetch: fakeFetch
};

if (scenario.jquery) {
  window.jQuery = () => ({ trigger: (name) => { log.jquery.push(name); log.sequence.push(name); } });
}
if (scenario.store) {
  const storeState = { itemsCount: scenario.store.itemsCount };
  window.wp = { data: {
    select: (name) => name === 'wc/store/cart' ? { getCartData: () => ({ itemsCount: storeState.itemsCount }) } : undefined,
    dispatch: (name) => {
      if (name === 'wc/store/cart') {
        return { setIsCartDataStale: () => {}, receiveCart: (cart) => { log.received.push(cart); storeState.itemsCount = cart.items_count; } };
      }
      if (name === 'core/data') {
        return { invalidateResolution: () => {} };
      }
      return undefined;
    }
  } };
}

const document = {
  readyState: 'complete',
  addEventListener: on('document'),
  body: { classList: { contains: () => false }, dispatchEvent: (evt) => { log.events.push({ type: evt.type, detail: evt.detail }); } },
  documentElement: { style: { removeProperty: () => {}, setProperty: () => {} } },
  createElement: () => ({ style: {}, setAttribute() {}, appendChild() {} }),
  querySelector: (sel) => (scenario.presentSelectors || []).indexOf(sel) !== -1 ? {} : null,
  querySelectorAll: (sel) => badgeEls[sel] ? [badgeEls[sel]] : []
};

const sandbox = {
  window: window, document: document, fetch: fakeFetch, CustomEvent: FakeCustomEvent,
  atob: (s) => Buffer.from(s, 'base64').toString('binary'),
  MutationObserver: class { observe() {} }, URL: URL, console: { warn: () => {}, error: console.error },
  setTimeout: setTimeout, clearTimeout: clearTimeout
};
sandbox.window.getComputedStyle = () => ({ display: 'block', visibility: 'visible', paddingRight: '0' });
vm.createContext(sandbox);
vm.runInContext(code, sandbox);

const fireCartUpdate = (detail) => {
  const evt = { type: 'chat-messenger-update-cart', detail: detail || {} };
  // A bubbling event reaches the document listener and then the window one.
  (listeners.document['chat-messenger-update-cart'] || []).forEach((cb) => cb(evt));
  (listeners.window['chat-messenger-update-cart'] || []).forEach((cb) => cb(evt));
};
fireCartUpdate(scenario.detail);
if (scenario.secondDetail) {
  setTimeout(() => fireCartUpdate(scenario.secondDetail), scenario.secondUpdateAfterMs || 5);
}

setTimeout(() => {
  Object.keys(badgeEls).forEach((sel) => { log.badges[sel] = badgeEls[sel].textContent; });
  process.stdout.write(JSON.stringify(log));
}, scenario.waitMs || 50);
JS;

        $temp_runner = (string) tempnam( sys_get_temp_dir(), 'gecx_js_cart_' );
        file_put_contents( $temp_runner, $test_runner );

        $script_path = $this->resolve_storefront_script_path();
        $cmd = sprintf(
            '%s %s %s %s',
            escapeshellcmd( $node ),
            escapeshellarg( $temp_runner ),
            escapeshellarg( $script_path ),
            escapeshellarg( (string) wp_json_encode( $scenario ) )
        );
        $output = [];
        $status = 0;
        exec( $cmd . ' 2>&1', $output, $status );
        unlink( $temp_runner );

        $this->assertSame( 0, $status, implode( "\n", $output ) );
        $log = json_decode( implode( "\n", $output ), true );
        $this->assertIsArray( $log, implode( "\n", $output ) );

        $this->assertIsArray( $log['fetches'] ?? null );
        $fetches = [];
        foreach ( $log['fetches'] as $fetch ) {
            $this->assertIsArray( $fetch );
            $this->assertIsString( $fetch['url'] ?? null );
            $this->assertIsString( $fetch['method'] ?? null );
            $this->assertIsArray( $fetch['headers'] ?? null );
            $headers = [];
            foreach ( $fetch['headers'] as $k => $v ) {
                $this->assertIsString( $k );
                $this->assertTrue( is_scalar( $v ) );
                $headers[ $k ] = (string) $v;
            }
            $fetches[] = [
                'url'     => $fetch['url'],
                'method'  => $fetch['method'],
                'headers' => $headers,
            ];
        }

        $this->assertIsArray( $log['events'] ?? null );
        $events = [];
        foreach ( $log['events'] as $event ) {
            $this->assertIsArray( $event );
            $this->assertIsString( $event['type'] ?? null );
            $this->assertIsArray( $event['detail'] ?? null );
            $detail = [];
            foreach ( $event['detail'] as $k => $v ) {
                $detail[ (string) $k ] = $v;
            }
            $events[] = [
                'type'   => $event['type'],
                'detail' => $detail,
            ];
        }

        $this->assertIsArray( $log['jquery'] ?? null );
        $jquery = [];
        foreach ( $log['jquery'] as $entry ) {
            $this->assertIsString( $entry );
            $jquery[] = $entry;
        }

        $this->assertIsArray( $log['sequence'] ?? null );
        $sequence = [];
        foreach ( $log['sequence'] as $entry ) {
            $this->assertIsString( $entry );
            $sequence[] = $entry;
        }

        $this->assertIsArray( $log['badges'] ?? null );
        $badges = [];
        foreach ( $log['badges'] as $sel => $text ) {
            $this->assertIsString( $sel );
            $this->assertIsString( $text );
            $badges[ $sel ] = $text;
        }

        $this->assertIsArray( $log['received'] ?? null );
        $received = array_values( $log['received'] );
        $this->assertIsInt( $log['reloads'] ?? null );
        $this->assertIsInt( $log['maxInFlightCartSession'] ?? null );

        return [
            'fetches'                => $fetches,
            'jquery'                 => $jquery,
            'events'                 => $events,
            'received'               => $received,
            'reloads'                => $log['reloads'],
            'badges'                 => $badges,
            'sequence'               => $sequence,
            'maxInFlightCartSession' => $log['maxInFlightCartSession'],
        ];
    }

    /**
     * @param array{fetches: list<array{url: string, method: string, headers: array<string, string>}>, ...} $log
     * @return string[]
     */
    private static function cart_fetch_urls( array $log ): array {
        return array_values(
            array_filter(
                array_column( $log['fetches'], 'url' ),
                static function ( string $url ): bool {
                    return false !== strpos( $url, 'wc/store/v1/cart' );
                }
            )
        );
    }

    /**
     * @param array{events: list<array{type: string, detail: array<string, mixed>}>, ...} $log
     * @return string[]
     */
    private static function event_types( array $log ): array {
        return array_column( $log['events'], 'type' );
    }

    public function test_cart_update_on_a_classic_theme_refreshes_fragments_and_badges_once(): void {
        $log = $this->run_cart_update_scenario(
            [
                'jquery'        => true,
                'badges'        => [ '.wc-block-mini-cart__badge' ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 2 ],
                    ],
                ],
            ]
        );

        // Handled once although the event reached both document and window.
        $this->assertCount( 1, self::cart_fetch_urls( $log ) );
        $this->assertSame( [ 'wc_fragment_refresh' ], $log['jquery'] );
        // After the cart read, which is what bridges the agent's cart
        // session to a browser that had no WooCommerce session cookie.
        $this->assertSame( [ 'cart read', 'wc_fragment_refresh' ], $log['sequence'] );
        $this->assertSame( '2', $log['badges']['.wc-block-mini-cart__badge'] );
        $this->assertSame( [ 'wc-blocks_added_to_cart', 'gecx:cart-updated' ], self::event_types( $log ) );
        $this->assertSame( [ 'preserveCartData' => false ], $log['events'][0]['detail'] );
        $this->assertSame( 'added', $log['events'][1]['detail']['change'] );
        $this->assertSame( 2, $log['events'][1]['detail']['itemsCount'] );
    }

    public function test_cart_update_with_the_blocks_store_receives_the_cart_and_reports_a_removal(): void {
        $log = $this->run_cart_update_scenario(
            [
                'store'         => [ 'itemsCount' => 3 ],
                'badges'        => [ '.wc-block-mini-cart__badge' ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );

        $this->assertSame( [ [ 'items_count' => 1 ] ], $log['received'] );
        // The data store redraws the mini-cart, so the badge is left alone.
        $this->assertSame( '', $log['badges']['.wc-block-mini-cart__badge'] );
        $this->assertSame( 'wc-blocks_removed_from_cart', $log['events'][0]['type'] );
        $this->assertSame( [ 'preserveCartData' => true ], $log['events'][0]['detail'] );
        $this->assertSame( 3, $log['events'][1]['detail']['previousItemsCount'] );
        $this->assertSame( 'removed', $log['events'][1]['detail']['change'] );
    }

    public function test_cart_update_legacy_jquery_events_are_opt_in(): void {
        $default = $this->run_cart_update_scenario(
            [
                'jquery'        => true,
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertNotContains( 'added_to_cart', $default['jquery'] );

        $opted_in = $this->run_cart_update_scenario(
            [
                'jquery'        => true,
                'config'        => [ 'cartRefresh' => [ 'legacyEvents' => true ] ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertContains( 'added_to_cart', $opted_in['jquery'] );
        // The block mini-cart turns the jQuery event into the native one
        // itself, so sending both would refresh it twice.
        $this->assertSame( [ 'gecx:cart-updated' ], self::event_types( $opted_in ) );
    }

    public function test_cart_update_retries_once_with_a_fresh_nonce_after_a_403(): void {
        $log = $this->run_cart_update_scenario(
            [
                'cartResponses' => [
                    [
                        'status' => 403,
                        'body' => [],
                    ],
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 4 ],
                    ],
                ],
            ]
        );

        $cart_fetches = array_values(
            array_filter(
                $log['fetches'],
                static function ( array $fetch ): bool {
                    return false !== strpos( $fetch['url'], 'wc/store/v1/cart' );
                }
            )
        );
        $this->assertCount( 2, $cart_fetches );
        $this->assertSame( 'nonce-1', $cart_fetches[0]['headers']['X-WP-Nonce'] );
        $this->assertSame( 'nonce-2', $cart_fetches[1]['headers']['X-WP-Nonce'] );
        $this->assertSame( 4, $log['events'][1]['detail']['itemsCount'] );
    }

    public function test_cart_update_sends_the_widget_cart_token_with_the_cart_read(): void {
        $token = 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIn0.sig';
        $log   = $this->run_cart_update_scenario(
            [
                'detail'        => [ 'cartId' => $token ],
                'binding'       => 'agent',
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );

        $cart_reads = array_values(
            array_filter(
                $log['fetches'],
                static function ( array $fetch ): bool {
                    return false !== strpos( $fetch['url'], 'wc/store/v1/cart' );
                }
            )
        );
        $this->assertCount( 1, $cart_reads );
        $this->assertSame( $token, $cart_reads[0]['headers']['Cart-Token'] );
    }

    public function test_cart_update_omits_widget_cart_token_when_server_merged_or_kept_existing_browser_session(): void {
        $token = 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIn0.sig';
        // First update answers 'merged', follow-up update answers 'existing':
        // neither read sends the agent's Cart-Token, so the Blocks store keeps
        // receiving the browser's cart rather than the agent's guest cart.
        $log = $this->run_cart_update_scenario(
            [
                'store'               => [ 'itemsCount' => 1 ],
                'detail'              => [ 'cartId' => $token ],
                'secondDetail'        => [ 'cartId' => $token ],
                'secondUpdateAfterMs' => 15,
                'waitMs'              => 70,
                'bindings'            => [ 'merged', 'existing' ],
                'cartResponses'       => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 3 ],
                    ],
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 3 ],
                    ],
                ],
            ]
        );

        $cart_reads = array_values(
            array_filter(
                $log['fetches'],
                static function ( array $fetch ): bool {
                    return false !== strpos( $fetch['url'], 'wc/store/v1/cart' );
                }
            )
        );
        $this->assertCount( 2, $cart_reads );
        $this->assertArrayNotHasKey( 'Cart-Token', $cart_reads[0]['headers'] );
        $this->assertArrayNotHasKey( 'Cart-Token', $cart_reads[1]['headers'] );
        $this->assertSame( [ [ 'items_count' => 3 ], [ 'items_count' => 3 ] ], $log['received'] );

        // Follow-up binds that answer 'deferred' (GET_LOCK timeout), 'unsupported',
        // or HTTP 500 ('cart_merge_failed') also omit the agent's Cart-Token so the
        // Blocks store never receives the agent's guest cart over the shopper's.
        foreach (
            [
                [
                    'bindings' => [ 'merged', 'deferred' ],
                    'statuses' => [ 200, 200 ],
                ],
                [
                    'bindings' => [ 'merged', 'unsupported' ],
                    'statuses' => [ 200, 200 ],
                ],
                [
                    'bindings' => [ 'merged', 'merged' ],
                    'statuses' => [ 200, 500 ],
                ],
            ] as $case
        ) {
            $fallback_log = $this->run_cart_update_scenario(
                [
                    'store'               => [ 'itemsCount' => 1 ],
                    'detail'              => [ 'cartId' => $token ],
                    'secondDetail'        => [ 'cartId' => $token ],
                    'secondUpdateAfterMs' => 15,
                    'waitMs'              => 70,
                    'bindings'            => $case['bindings'],
                    'bindingStatuses'     => $case['statuses'],
                    'cartResponses'       => [
                        [
                            'status' => 200,
                            'body' => [ 'items_count' => 3 ],
                        ],
                        [
                            'status' => 200,
                            'body' => [ 'items_count' => 3 ],
                        ],
                    ],
                ]
            );
            $reads = array_values(
                array_filter(
                    $fallback_log['fetches'],
                    static function ( array $fetch ): bool {
                        return false !== strpos( $fetch['url'], 'wc/store/v1/cart' );
                    }
                )
            );
            $this->assertCount( 2, $reads );
            $this->assertArrayNotHasKey( 'Cart-Token', $reads[0]['headers'] );
            $this->assertArrayNotHasKey( 'Cart-Token', $reads[1]['headers'] );
        }
    }

    public function test_cart_update_serializes_overlapping_cart_session_binds_for_same_session(): void {
        $token_a = 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIiwibiI6MX0.sig';
        $token_b = 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIiwibiI6Mn0.sig';

        // Two overlapping updates for the same t_1 session where the first answers 'merged':
        // the second waits for the first POST /gecx/v1/cart-session to settle before starting.
        $merged_log = $this->run_cart_update_scenario(
            [
                'detail'              => [ 'cartId' => $token_a ],
                'secondDetail'        => [ 'cartId' => $token_b ],
                'secondUpdateAfterMs' => 5,
                'cartSessionDelayMs'  => 20,
                'waitMs'              => 90,
                'bindings'            => [ 'merged', 'merged' ],
                'cartResponses'       => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 2 ],
                    ],
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 3 ],
                    ],
                ],
            ]
        );

        $merged_binds = array_values(
            array_filter(
                $merged_log['fetches'],
                static function ( array $fetch ): bool {
                    return false !== strpos( $fetch['url'], '/gecx/v1/cart-session' );
                }
            )
        );
        $this->assertSame( 1, $merged_log['maxInFlightCartSession'] );
        $this->assertCount( 2, $merged_binds );

        // When the first in-flight bind answers 'agent', the queued second call reuses
        // the bound session rather than issuing a redundant second POST.
        $agent_log = $this->run_cart_update_scenario(
            [
                'detail'              => [ 'cartId' => $token_a ],
                'secondDetail'        => [ 'cartId' => $token_b ],
                'secondUpdateAfterMs' => 5,
                'cartSessionDelayMs'  => 20,
                'waitMs'              => 90,
                'bindings'            => [ 'agent', 'agent' ],
                'boundToken'          => $token_b,
                'cartResponses'       => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 2 ],
                    ],
                ],
            ]
        );

        $agent_binds = array_values(
            array_filter(
                $agent_log['fetches'],
                static function ( array $fetch ): bool {
                    return false !== strpos( $fetch['url'], '/gecx/v1/cart-session' );
                }
            )
        );
        $this->assertSame( 1, $agent_log['maxInFlightCartSession'] );
        $this->assertCount( 1, $agent_binds );
    }

    public function test_cart_update_binds_the_cart_session_before_reading_the_cart_without_reposting_the_bare_session_id(): void {
        $log = $this->run_cart_update_scenario(
            [
                'detail'        => [ 'cartId' => 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIn0.sig' ],
                'binding'       => 'agent',
                'boundToken'    => 'eyJhbGciOiJIUzI1NiJ9.eyJ1c2VyX2lkIjoidF8xIiwibiI6Mn0.sig',
                'localStorage'  => [ 'gecx_session_id' => 'chat-session-1' ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );

        // The bare ID in localStorage is not re-posted to /gecx/v1/session:
        // that would overwrite the full resource name in the cookie and
        // session row with an ID the linked-project check refuses.
        $this->assertSame( [ 'cart-session', 'cart read' ], $log['sequence'] );
        $this->assertSame(
            [ 'gecx:cart-session-bound', 'wc-blocks_added_to_cart', 'gecx:cart-updated' ],
            self::event_types( $log )
        );
        // The token the route sent stays out of the DOM.
        $this->assertSame( [ 'binding' => 'agent' ], $log['events'][0]['detail'] );
    }

    public function test_cart_update_never_reloads_checkout(): void {
        $checkout = $this->run_cart_update_scenario(
            [
                'config'        => [
                    'isCart' => false,
                    'isCheckout' => true,
                    'isCartOrCheckout' => true,
                ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertSame( 0, $checkout['reloads'] );

        $cart = $this->run_cart_update_scenario(
            [
                'config'        => [
                    'isCart' => true,
                    'isCheckout' => false,
                    'isCartOrCheckout' => true,
                ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertSame( 1, $cart['reloads'] );
    }

    public function test_cart_update_only_refreshes_classic_forms_that_are_on_the_page(): void {
        $block_checkout = $this->run_cart_update_scenario(
            [
                'jquery'        => true,
                'config'        => [
                    'isCart' => false,
                    'isCheckout' => true,
                    'isCartOrCheckout' => true,
                ],
                'cartResponses' => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertNotContains( 'update_checkout', $block_checkout['jquery'] );

        $classic_checkout = $this->run_cart_update_scenario(
            [
                'jquery'           => true,
                'presentSelectors' => [ 'form.checkout' ],
                'config'           => [
                    'isCart' => false,
                    'isCheckout' => true,
                    'isCartOrCheckout' => true,
                ],
                'cartResponses'    => [
                    [
                        'status' => 200,
                        'body' => [ 'items_count' => 1 ],
                    ],
                ],
            ]
        );
        $this->assertContains( 'update_checkout', $classic_checkout['jquery'] );
    }
    private function activate_widget( string $placement = 'nav_menu' ): Storefront {
        update_option( 'gecx_agent_name', 'projects/123/locations/global/agents/agent-1' );
        update_option( 'gecx_agent_enabled', 1 );
        update_option( 'gecx_button_placement', $placement );
        return new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
    }

    public function test_nav_menu_injection_reaches_desktop_and_mobile_menu_locations(): void {
        $storefront = $this->activate_widget();
        $items      = '<li class="menu-item">Home</li>';

        // Storefront renders its desktop menu at 'primary' and its drawer at
        // 'handheld'. Each needs its own launcher.
        $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( $items, (object) [ 'theme_location' => 'primary' ] ) );
        $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( $items, (object) [ 'theme_location' => 'handheld' ] ) );
        foreach ( [ 'main_menu', 'main_navigation', 'menu_1', 'mobile_menu' ] as $location ) {
            $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( $items, (object) [ 'theme_location' => $location ] ), $location );
        }
    }

    public function test_nav_menu_item_carries_no_inline_layout(): void {
        $result = $this->activate_widget()->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'primary' ] );

        $this->assertStringContainsString( '<li class="menu-item gecx-nav-menu-item">', $result );
        $this->assertStringNotContainsString( 'li class="menu-item gecx-nav-menu-item" style=', $result );
    }

    public function test_nav_menu_target_location_limits_injection_to_that_location(): void {
        $storefront = $this->activate_widget();
        update_option( 'gecx_nav_menu_target', 'location:top-bar' );

        $this->assertSame( '', $storefront->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'primary' ] ) );
        $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'top-bar' ] ) );
    }

    public function test_nav_menu_target_menu_reaches_page_builder_menus_without_a_location(): void {
        $storefront = $this->activate_widget();
        $menu_id    = wp_create_nav_menu( 'shop-header' );
        $this->assertIsInt( $menu_id );
        update_option( 'gecx_nav_menu_target', 'menu:' . $menu_id );

        // Elementor's Nav Menu widget passes the menu slug and no location.
        $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( '', (object) [
            'theme_location' => '',
            'menu' => 'shop-header',
        ] ) );
        $this->assertSame( '', $storefront->inject_nav_menu_agent_button( '', (object) [
            'theme_location' => '',
            'menu' => 'other',
        ] ) );
    }

    public function test_nav_menu_target_menu_matches_the_menu_assigned_to_a_location(): void {
        $storefront = $this->activate_widget();
        $menu_id    = wp_create_nav_menu( 'primary-nav' );
        $this->assertIsInt( $menu_id );
        set_theme_mod( 'nav_menu_locations', [ 'primary' => $menu_id ] );
        update_option( 'gecx_nav_menu_target', 'menu:' . $menu_id );

        $this->assertStringContainsString( 'gecx-agent-button', $storefront->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'primary' ] ) );
    }

    public function test_nav_menu_target_is_sanitized(): void {
        $this->assertSame( 'location:primary', Storefront::sanitize_nav_menu_target( 'location:primary' ) );
        $this->assertSame( 'menu:12', Storefront::sanitize_nav_menu_target( 'menu:12' ) );
        $this->assertSame( '', Storefront::sanitize_nav_menu_target( 'menu:0' ) );
        $this->assertSame( '', Storefront::sanitize_nav_menu_target( 'location:"><script>' ) );
        $this->assertSame( '', Storefront::sanitize_nav_menu_target( [ 'menu:1' ] ) );
    }

    public function test_page_menu_fallback_gets_the_launcher_inside_its_list(): void {
        $storefront = $this->activate_widget();
        $menu       = '<div class="menu"><ul><li class="page_item page_item_has_children"><a>Shop</a><ul class="children"><li>Sub</li></ul></li><li>About</li></ul></div>';

        $result = $storefront->inject_page_menu_agent_button( $menu, [ 'theme_location' => 'primary' ] );

        $this->assertStringContainsString( '<li>About</li><li class="page_item gecx-nav-menu-item">', $result );
        $this->assertStringEndsWith( '</li></ul></div>', $result );
        $this->assertSame( $menu, $storefront->inject_page_menu_agent_button( $menu, [ 'theme_location' => 'footer' ] ) );
    }

    public function test_insert_into_list_respects_nesting_and_class(): void {
        $html = '<nav><ul class="wp-block-navigation__container is-x"><li>A<ul class="sub"><li>B</li></ul></li></ul><ul class="other"><li>C</li></ul></nav>';

        $this->assertSame(
            '<nav><ul class="wp-block-navigation__container is-x"><li>A<ul class="sub"><li>B</li></ul></li>X</ul><ul class="other"><li>C</li></ul></nav>',
            Storefront::insert_into_list( $html, 'X', 'wp-block-navigation__container' )
        );
        $this->assertNull( Storefront::insert_into_list( '<nav><div>logo</div></nav>', 'X', 'wp-block-navigation__container' ) );
        $this->assertNull( Storefront::insert_into_list( '<ul class="wp-block-navigation__container-extra"><li></li></ul>', 'X', 'wp-block-navigation__container' ) );
    }

    public function test_block_navigation_injection_lands_in_its_own_list_not_the_last_one(): void {
        $storefront = $this->activate_widget();
        $content    = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Link</li></ul><div class="wp-block-social-links"><ul><li>Social</li></ul></div></nav>';

        $result = $storefront->inject_block_navigation_agent_button( $content, [ 'attrs' => [] ] );

        $this->assertStringContainsString( '<li>Link</li><li class="wp-block-navigation-item gecx-nav-menu-item">', $result );
        $this->assertStringContainsString( '<ul><li>Social</li></ul>', $result );
    }

    public function test_block_navigation_without_a_list_is_left_to_the_script(): void {
        $content = '<nav class="wp-block-navigation"><div class="wp-block-search"></div></nav>';

        $this->assertSame( $content, $this->activate_widget()->inject_block_navigation_agent_button( $content, [ 'attrs' => [] ] ) );
    }

    public function test_block_navigation_is_skipped_when_a_classic_menu_is_targeted(): void {
        $storefront = $this->activate_widget();
        update_option( 'gecx_nav_menu_target', 'location:primary' );
        $content = '<nav class="wp-block-navigation"><ul class="wp-block-navigation__container"><li>Link</li></ul></nav>';

        $this->assertSame( $content, $storefront->inject_block_navigation_agent_button( $content, [ 'attrs' => [] ] ) );
    }

    public function test_manual_placement_disables_automatic_placement_and_enables_the_shortcode(): void {
        $storefront = $this->activate_widget( 'manual' );
        $this->assertSame( 'manual', Storefront::sanitize_button_placement( 'manual' ) );

        $this->assertSame( '', $storefront->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'primary' ] ) );
        ob_start();
        $storefront->inject_chat_widget();
        $html = (string) ob_get_clean();
        $this->assertStringNotContainsString( 'gecx-floating-button-container', $html );
        $this->assertStringContainsString( '<gecx-woocommerce-chat-widget', $html );

        $this->assertStringContainsString( '<span class="gecx-agent-button-slot"><gecx-agent-button', $storefront->render_agent_button_shortcode() );
    }

    public function test_agent_button_shortcode_is_empty_while_the_widget_is_off(): void {
        $storefront = $this->activate_widget( 'manual' );
        update_option( 'gecx_agent_enabled', 0 );

        $this->assertSame( '', $storefront->render_agent_button_shortcode() );
    }

    public function test_agent_button_block_is_server_rendered(): void {
        $storefront = $this->activate_widget( 'manual' );
        foreach ( [ 'gecx/agent-button', 'gecx/suggested-prompts', 'gecx/price-history-link' ] as $block_name ) {
            if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
                WP_Block_Type_Registry::get_instance()->unregister( $block_name );
            }
        }
        $storefront->register_blocks();

        $block = WP_Block_Type_Registry::get_instance()->get_registered( 'gecx/agent-button' );
        $this->assertInstanceOf( WP_Block_Type::class, $block );
        $this->assertSame( 3, $block->api_version );
        $this->assertSame( [ 'gecx-editor-blocks' ], $block->editor_script_handles );
        $this->assertSame( [ $storefront, 'render_agent_button_shortcode' ], $block->render_callback );
        $this->assertSame( 'gemini-enterprise-for-cx', wp_scripts()->registered['gecx-editor-blocks']->textdomain );
        $this->assertSame( '', wp_scripts()->registered['gecx-editor-blocks']->translations_path );

        $plugin_dir = dirname( __DIR__, 3 );
        if ( class_exists( WP_Block_Metadata_Registry::class ) && file_exists( $plugin_dir . '/build/blocks-manifest.php' ) ) {
            $this->assertTrue(
                WP_Block_Metadata_Registry::has_metadata( $plugin_dir . '/includes/blocks/agent-button/block.json' )
            );
            $this->assertTrue(
                WP_Block_Metadata_Registry::has_metadata( $plugin_dir . '/includes/blocks/suggested-prompts/block.json' )
            );
            $this->assertTrue(
                WP_Block_Metadata_Registry::has_metadata( $plugin_dir . '/includes/blocks/price-history-link/block.json' )
            );
        }
    }

    public function test_suggested_prompts_block_is_server_rendered(): void {
        $storefront = $this->activate_widget( 'manual' );
        foreach ( [ 'gecx/agent-button', 'gecx/suggested-prompts', 'gecx/price-history-link' ] as $block_name ) {
            if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
                WP_Block_Type_Registry::get_instance()->unregister( $block_name );
            }
        }
        $storefront->register_blocks();

        $block = WP_Block_Type_Registry::get_instance()->get_registered( 'gecx/suggested-prompts' );
        $this->assertInstanceOf( WP_Block_Type::class, $block );
        $this->assertSame( 3, $block->api_version );
        $this->assertSame( [ 'gecx-editor-blocks' ], $block->editor_script_handles );
        $this->assertSame( [ 'postId' ], $block->get_uses_context() );
        $this->assertSame( [ $storefront, 'render_suggested_prompts_block' ], $block->render_callback );
    }

    public function test_suggested_prompts_block_renders_for_the_chosen_or_context_product(): void {
        $storefront = $this->activate_widget( 'manual' );
        update_option( 'gecx_pdp_prompts_enabled', 0 );

        // No product ID and no product in context or on the page: nothing.
        $this->assertSame( '', $storefront->render_suggested_prompts_block( [] ) );

        // A post that isn't a product in the block context is ignored.
        $post_id = self::factory()->post->create( [ 'post_type' => 'post' ] );
        $this->assertSame( '', $storefront->render_suggested_prompts_block( [], '', (object) [ 'context' => [ 'postId' => $post_id ] ] ) );

        // The Product ID setting works anywhere, even with auto prompts off.
        $product_101 = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $storefront->render_suggested_prompts_block( [ 'productId' => $product_101 ] ) );

        // A product in the block context (Single Product block or template).
        $product_303 = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $storefront->render_suggested_prompts_block( [], '', (object) [ 'context' => [ 'postId' => $product_303 ] ] ) );
    }

    public function test_nothing_is_output_on_amp_pages(): void {
        $storefront = $this->activate_widget( 'floating' );
        add_filter( 'gecx_is_amp_request', '__return_true' );

        $storefront->enqueue_storefront_assets();
        $this->assertFalse( wp_script_is( 'gecx-storefront-js', 'enqueued' ) );

        ob_start();
        $storefront->inject_chat_widget();
        $this->assertSame( '', (string) ob_get_clean() );

        $this->assertSame( '', $storefront->render_agent_button_shortcode() );
        update_option( 'gecx_button_placement', 'nav_menu' );
        $this->assertSame( '', $storefront->inject_nav_menu_agent_button( '', (object) [ 'theme_location' => 'primary' ] ) );
        remove_filter( 'gecx_is_amp_request', '__return_true' );
    }

    public function test_launcher_scripts_opt_out_of_js_delay_optimizers(): void {
        $storefront = $this->activate_widget();
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Test fixture HTML for script_loader_tag filter.
        $tag = '<script src="https://example.com/storefront.js" id="gecx-storefront-js-js"></script>';

        $result = $storefront->exclude_script_from_optimizers( $tag, 'gecx-storefront-js' );
        $this->assertStringContainsString( 'data-cfasync="false"', $result );
        $this->assertStringContainsString( 'data-no-optimize="1"', $result );
        $this->assertStringContainsString( 'data-no-defer="1"', $result );
        $this->assertStringContainsString( 'src="https://example.com/storefront.js"', $result );
        $this->assertSame( $result, $storefront->exclude_script_from_optimizers( $result, 'gecx-storefront-js' ) );
        $this->assertSame( $tag, $storefront->exclude_script_from_optimizers( $tag, 'some-other-script' ) );

        $this->assertSame(
            [
                'id'               => 'gecx-storefront-js-js-before',
                'data-cfasync'     => 'false',
                'data-no-optimize' => '1',
                'data-no-defer'    => '1',
            ],
            $storefront->exclude_inline_config_from_optimizers( [ 'id' => 'gecx-storefront-js-js-before' ] )
        );
        $this->assertSame( [ 'id' => 'other' ], $storefront->exclude_inline_config_from_optimizers( [ 'id' => 'other' ] ) );

        $storefront->enqueue_storefront_assets();
        $inline_tag = wp_scripts()->get_inline_script_tag( 'gecx-storefront-js', 'before' );
        $this->assertStringContainsString( 'id="gecx-storefront-js-js-before"', $inline_tag );
        $this->assertStringContainsString( 'data-cfasync="false"', $inline_tag );
        $this->assertStringContainsString( 'data-no-optimize="1"', $inline_tag );
        $this->assertStringContainsString( 'data-no-defer="1"', $inline_tag );

        $exclusions = $storefront->add_wp_rocket_delay_exclusions( [ 'jquery' ] );
        $this->assertIsArray( $exclusions );
        $this->assertContains( 'gecxStorefrontConfig', $exclusions );
        $this->assertContains( 'www.gstatic.com/gecx/chat-widget/woocommerce-chat-widget.js', $exclusions );
        $this->assertSame( 'jquery', $exclusions[0] );
    }

    public function test_js_delay_opt_out_can_be_turned_off(): void {
        $storefront = $this->activate_widget();
        add_filter( 'gecx_exclude_from_js_delay', '__return_false' );
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Test fixture HTML for script_loader_tag filter.
        $tag = '<script src="x.js"></script>';

        $this->assertSame( $tag, $storefront->exclude_script_from_optimizers( $tag, 'gecx-widget-script' ) );
        $this->assertSame( [ 'a' ], $storefront->add_wp_rocket_delay_exclusions( [ 'a' ] ) );
    }

    public function test_prompts_markup_is_localized_off_product_pages_for_dynamically_loaded_products(): void {
        $config = $this->localized_storefront_config();
        $markup = $this->localized_markup( $config );

        $this->assertFalse( $config['isPdp'] );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $markup['prompts'] );
    }

    public function test_product_page_config_keeps_its_overrides_out_of_the_generic_prompts_markup(): void {
        // Themes that switch pages without a reload keep the first page's
        // config, so the markup used for later products must not carry this
        // product's overrides.
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', 'Is it grain free?' );
        $this->go_to( (string) get_permalink( $product_id ) );

        $config = $this->localized_storefront_config();
        $markup = $this->localized_markup( $config );

        $this->assertTrue( $config['isPdp'] );
        $this->assertStringContainsString( '<gecx-suggested-prompts', $markup['prompts'] );
        $this->assertStringNotContainsString( 'static-prompts', $markup['prompts'] );
        $this->assertStringContainsString( 'Is it grain free?', $markup['productPrompts'] );
    }

    public function test_quotes_in_labels_and_prompts_survive_wp_localize_script(): void {
        // wp_localize_script() decodes entities in top-level strings, which
        // turned &quot; back into " and ended the attribute early.
        update_option( 'gecx_button_label', 'Ask "Woo"' );
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', 'What does "grain free" mean?' );
        $this->go_to( (string) get_permalink( $product_id ) );

        $markup = $this->localized_markup();

        $this->assertStringContainsString( 'label="Ask &quot;Woo&quot;"', $markup['button'] );
        $this->assertStringContainsString( '&quot;What does \\&quot;grain free\\&quot; mean?&quot;', $markup['productPrompts'] );
    }

    public function test_password_protected_product_prompts_stay_hidden_until_the_password_is_entered(): void {
        $product_id = self::factory()->post->create( [
            'post_type'     => 'product',
            'post_password' => 'secret_pass',
        ] );
        update_post_meta( $product_id, '_gecx_suggested_prompts_override', 'Is the private-sale blend grain free?' );
        $this->go_to( (string) get_permalink( $product_id ) );
        update_option( 'gecx_pdp_prompts_enabled', 1 );

        $config = $this->localized_storefront_config();
        $this->assertArrayNotHasKey( 'productPrompts', $this->localized_markup( $config ) );
        $this->assertStringNotContainsString( 'private-sale', (string) wp_json_encode( $config ) );

        $storefront = new Storefront( dirname( __DIR__, 3 ) . '/gecx-agent.php' );
        ob_start();
        $storefront->inject_suggested_prompts();
        $this->assertSame( '', (string) ob_get_clean() );
        $block_html = '<div class="wp-block-woocommerce-add-to-cart-form">Cart</div>';
        $this->assertSame( $block_html, $storefront->inject_block_suggested_prompts( $block_html ) );
        $this->assertSame( '', $storefront->render_suggested_prompts_shortcode() );
        $this->assertSame( '', $storefront->render_suggested_prompts_block( [] ) );

        // Once the shopper has entered the password, the prompts come back.
        add_filter( 'post_password_required', '__return_false' );
        $this->assertStringContainsString( 'private-sale', $storefront->render_suggested_prompts_shortcode() );
        $this->assertStringContainsString( 'private-sale', $this->localized_markup()['productPrompts'] );
        remove_filter( 'post_password_required', '__return_false' );
    }

    public function test_config_has_no_product_prompts_markup_off_product_pages(): void {
        $this->assertArrayNotHasKey( 'productPrompts', $this->localized_markup() );
    }

    public function test_pages_embedding_a_product_count_as_product_pages(): void {
        $post_1 = self::factory()->post->create( [ 'post_content' => 'Intro [product_page id="12"]' ] );
        $this->go_to( (string) get_permalink( $post_1 ) );
        $this->assertTrue( $this->localized_storefront_config()['isPdp'] );

        $post_2 = self::factory()->post->create( [ 'post_content' => '<!-- wp:woocommerce/single-product {"productId":12} /-->' ] );
        $this->go_to( (string) get_permalink( $post_2 ) );
        $this->assertTrue( $this->localized_storefront_config()['isPdp'] );
    }

    public function test_floating_positions_clear_bottom_bars_and_the_safe_area(): void {
        $style = $this->activate_widget( 'floating' )->get_floating_container_style( 'bottom_right' );

        $this->assertStringContainsString( 'var(--gecx-floating-offset, 0px)', $style );
        $this->assertStringContainsString( 'var(--gecx-floating-extra-offset, 0px)', $style );
        $this->assertStringContainsString( 'env(safe-area-inset-bottom, 0px)', $style );
    }
    public function test_classic_prompts_hook_is_skipped_on_block_themes(): void {
        $storefront = $this->activate_widget();
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );
        $this->set_block_theme( true );

        ob_start();
        $storefront->inject_suggested_prompts();
        $this->assertSame( '', (string) ob_get_clean() );

        // The add-to-cart block filter still places them.
        $this->assertStringContainsString( '<gecx-suggested-prompts', $storefront->inject_block_suggested_prompts( '<div class="wp-block-woocommerce-add-to-cart-form"></div>', [] ) );
        $this->set_block_theme( false );
    }

    public function test_inline_styles_cover_megamenu_drawer_and_mobile_header_row(): void {
        $storefront = $this->activate_widget();
        $storefront->enqueue_storefront_assets();
        $this->assertTrue( wp_style_is( 'gecx-storefront-css', 'enqueued' ) );
        $css = (string) file_get_contents( dirname( __DIR__, 3 ) . '/assets/css/storefront.css' );

        $this->assertStringContainsString( '.mega-menu-open .gecx-nav-menu-item', $css );
        $this->assertStringContainsString( '.gecx-mobile-header-button.gecx-mobile-header-button--row', $css );
        $this->assertStringContainsString( 'body.gecx-chat-open .gecx-mobile-header-button--floating', $css );
        $this->assertStringContainsString( '--gecx-price-history-link-margin: 0', $css );
        $this->assertStringContainsString( 'gecx-price-history-link:not(:defined)', $css );
    }

    /**
     * Activates the storefront widget with the Price history link setting enabled.
     */
    private function activate_price_history_widget(): Storefront {
        update_option( 'gecx_price_history_link_enabled', 1 );
        return $this->activate_widget();
    }

    /**
     * Creates a purchasable simple product and visits its page.
     *
     * @param array{post_password?: string} $post_args Extra post fields, such as post_password.
     * @return int Product ID.
     */
    private function go_to_purchasable_product( array $post_args = [] ): int {
        $product = new \WC_Product_Simple();
        $product->set_name( 'Price history product' );
        $product->set_regular_price( '20' );
        $product->set_status( 'publish' );
        $product_id = $product->save();
        if ( [] !== $post_args ) {
            wp_update_post( array_merge( $post_args, [ 'ID' => $product_id ] ) );
        }
        $this->go_to( (string) get_permalink( $product_id ) );
        return $product_id;
    }

    /**
     * Runs the classic summary hook callback and returns what it printed.
     */
    private function render_classic_price_history_link( Storefront $storefront ): string {
        ob_start();
        $storefront->inject_price_history_link();
        return (string) ob_get_clean();
    }

    /**
     * The link markup placed for a product.
     */
    private function expected_price_history_link_html( int $product_id ): string {
        return '<gecx-price-history-link product-id="' . $product_id . '" chat-widget-selector="gecx-woocommerce-chat-widget" label="Price history"></gecx-price-history-link>';
    }

    /**
     * Removes the price history callbacks of every Storefront other than
     * $storefront (the plugin's own instance from plugins_loaded), so tests
     * that fire real hooks see one placer. Hooks are restored after each test.
     */
    private function isolate_price_history_storefront( Storefront $storefront ): void {
        global $wp_filter;
        foreach ( $wp_filter as $hook => $wp_hook ) {
            foreach ( $wp_hook->callbacks as $priority => $callbacks ) {
                foreach ( $callbacks as $callback ) {
                    $function = $callback['function'];
                    if ( is_array( $function ) && isset( $function[0], $function[1] ) && $function[0] instanceof Storefront && $function[0] !== $storefront && is_string( $function[1] )
                        && in_array( $function[1], [ 'inject_after_single_price_template', 'inject_price_history_link', 'inject_block_price_history_link', 'register_price_history_link_hook' ], true ) ) {
                        remove_action( $hook, [ $function[0], $function[1] ], $priority );
                    }
                }
            }
        }
    }

    /**
     * Creates a product of the given type, visits its page and sets up the
     * globals a single product template reads.
     *
     * @param \WC_Product $product Unsaved product.
     * @return int Product ID.
     */
    private function go_to_product_page( \WC_Product $product ): int {
        $product->set_name( 'Price history product' );
        $product->set_status( 'publish' );
        $product_id = $product->save();
        $this->go_to( (string) get_permalink( $product_id ) );
        $post = get_post( $product_id );
        $this->assertInstanceOf( \WP_Post::class, $post );
        $GLOBALS['post'] = $post;
        setup_postdata( $post );
        return $product_id;
    }

    /**
     * Fires woocommerce_single_product_summary and returns what it printed.
     */
    private function render_single_product_summary(): string {
        ob_start();
        do_action( 'woocommerce_single_product_summary' );
        return (string) ob_get_clean();
    }

    private const PRICE_BLOCK_HTML = '<div class="wp-block-woocommerce-product-price"><div class="wc-block-components-product-price">$20.00</div></div>';

    public function test_price_history_link_is_off_by_default(): void {
        delete_option( 'gecx_price_history_link_enabled' );
        $storefront = $this->activate_widget();
        $this->go_to_purchasable_product();

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_renders_after_the_price_on_classic_product_pages(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();

        $this->assertSame(
            $this->expected_price_history_link_html( $product_id ),
            $this->render_classic_price_history_link( $storefront )
        );
        // Hooked onto woocommerce_after_template_part for single-product/price.php
        // and woocommerce_single_product_summary (priority 11) as fallback.
        $this->assertSame( 10, has_action( 'woocommerce_after_template_part', [ $storefront, 'inject_after_single_price_template' ] ) );
        $this->assertSame( 11, has_action( 'woocommerce_single_product_summary', [ $storefront, 'inject_price_history_link' ] ) );
    }

    public function test_price_history_link_renders_after_single_price_template_part_and_respects_custom_hook_filters(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();

        ob_start();
        $storefront->inject_after_single_price_template( 'single-product/title.php' );
        $this->assertSame( '', (string) ob_get_clean() );

        ob_start();
        $storefront->inject_after_single_price_template( 'single-product/price.php' );
        $printed = (string) ob_get_clean();

        $this->assertSame(
            $this->expected_price_history_link_html( $product_id ),
            $printed
        );
        // Summary fallback does not duplicate it once placed.
        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_template_part_accepts_a_leading_slash(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();

        // Elementor Pro's Product Price widget calls
        // wc_get_template( '/single-product/price.php' ).
        ob_start();
        $storefront->inject_after_single_price_template( '/single-product/price.php' );
        $this->assertSame( $this->expected_price_history_link_html( $product_id ), (string) ob_get_clean() );
    }

    public function test_price_history_link_priority_filter_added_after_plugins_loaded_applies(): void {
        // As from a theme's functions.php: after the plugin constructed
        // Storefront on plugins_loaded, before `wp`.
        $storefront      = $this->activate_price_history_widget();
        $priority_filter = static function (): int {
            return 25;
        };
        add_filter( 'gecx_price_history_link_priority', $priority_filter );
        $this->go_to_purchasable_product();

        $this->assertSame( 25, has_action( 'woocommerce_single_product_summary', [ $storefront, 'inject_price_history_link' ] ) );

        // The custom placement replaces the template-part placement.
        ob_start();
        $storefront->inject_after_single_price_template( 'single-product/price.php' );
        $this->assertSame( '', (string) ob_get_clean() );
        $this->assertStringContainsString( '<gecx-price-history-link', $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_hook_filter_moves_the_link_to_another_action(): void {
        $storefront  = $this->activate_price_history_widget();
        $hook_filter = static function (): string {
            return 'woocommerce_after_single_product_summary';
        };
        add_filter( 'gecx_price_history_link_hook', $hook_filter );
        $this->go_to_purchasable_product();
        $this->isolate_price_history_storefront( $storefront );

        $this->assertFalse( has_action( 'woocommerce_single_product_summary', [ $storefront, 'inject_price_history_link' ] ) );
        $this->assertSame( 11, has_action( 'woocommerce_after_single_product_summary', [ $storefront, 'inject_price_history_link' ] ) );

        ob_start();
        $storefront->inject_after_single_price_template( 'single-product/price.php' );
        $this->assertSame( '', (string) ob_get_clean() );

        ob_start();
        do_action( 'woocommerce_after_single_product_summary' );
        $this->assertSame( 1, substr_count( (string) ob_get_clean(), '<gecx-price-history-link' ) );
    }

    public function test_price_history_link_hook_is_registered_once_when_wp_fires_again(): void {
        $storefront = $this->activate_price_history_widget();
        $this->go_to_purchasable_product();
        $storefront->register_price_history_link_hook();

        global $wp_filter;
        $count = 0;
        foreach ( $wp_filter['woocommerce_single_product_summary']->callbacks as $callbacks ) {
            foreach ( $callbacks as $callback ) {
                if ( [ $storefront, 'inject_price_history_link' ] === $callback['function'] ) {
                    ++$count;
                }
            }
        }
        $this->assertSame( 1, $count );
    }

    public function test_price_history_link_follows_the_product_price_block_not_inside_it(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();
        $block      = (object) [ 'context' => [ 'postId' => $product_id ] ];

        $output = $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML, [ 'blockName' => 'woocommerce/product-price' ], $block );

        $this->assertStringStartsWith( self::PRICE_BLOCK_HTML . '<gecx-price-history-link product-id="' . $product_id . '"', $output );
    }

    public function test_price_history_link_skips_price_blocks_of_other_products_and_dirty_global_post(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();
        $related_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $block      = (object) [ 'context' => [ 'postId' => $related_id ] ];

        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML, [], $block ) );

        // Even without block context, a secondary loop pointing global $post at
        // another product must not claim the link or leak that product's ID.
        $original_post   = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = get_post( $related_id );
        try {
            $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
            ob_start();
            $storefront->inject_after_single_price_template( 'single-product/price.php' );
            $this->assertSame( '', (string) ob_get_clean() );

            // Classic summary fallback still resolves the main queried product ID.
            $this->assertSame(
                $this->expected_price_history_link_html( $product_id ),
                $this->render_classic_price_history_link( $storefront )
            );
        } finally {
            $GLOBALS['post'] = $original_post;
        }
    }

    public function test_price_history_link_is_placed_once_when_hook_and_block_filter_both_fire(): void {
        $storefront = $this->activate_price_history_widget();
        $this->go_to_purchasable_product();

        $this->assertStringContainsString( '<gecx-price-history-link', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );

        $storefront = $this->activate_price_history_widget();
        $this->assertStringContainsString( '<gecx-price-history-link', $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_is_left_to_the_price_block_when_the_hook_runs_inside_render_block(): void {
        $storefront = $this->activate_price_history_widget();
        $this->go_to_purchasable_product();

        // WooCommerce's block template compatibility layer fires
        // woocommerce_single_product_summary from a render_block callback,
        // before the excerpt block rather than after the price.
        $printed = '';
        $capture = function ( $content ) use ( $storefront, &$printed ) {
            $printed = $this->render_classic_price_history_link( $storefront );
            return $content;
        };
        add_filter( 'render_block', $capture );
        $excerpt = [
            'blockName' => 'core/post-excerpt',
            'attrs' => [],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ];
        apply_filters( 'render_block', '<p>Excerpt</p>', $excerpt, new \WP_Block( $excerpt ) );
        remove_filter( 'render_block', $capture );

        $this->assertSame( '', $printed );
        $this->assertStringContainsString( '<gecx-price-history-link', $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_is_not_rendered_with_the_setting_off(): void {
        $storefront = $this->activate_price_history_widget();
        update_option( 'gecx_price_history_link_enabled', 0 );
        $this->go_to_purchasable_product();

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_is_not_rendered_off_product_pages(): void {
        $storefront = $this->activate_price_history_widget();
        $page_id    = self::factory()->post->create( [ 'post_type' => 'page' ] );
        $this->go_to( (string) get_permalink( $page_id ) );

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_is_not_rendered_for_password_protected_products(): void {
        $storefront = $this->activate_price_history_widget();
        $this->go_to_purchasable_product( [ 'post_password' => 'secret_pass' ] );

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_is_not_rendered_for_products_that_cannot_be_bought(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = self::factory()->post->create( [ 'post_type' => 'product' ] );
        $this->go_to( (string) get_permalink( $product_id ) );

        // No price, so WooCommerce reports it as not purchasable.
        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_is_not_rendered_while_the_widget_is_disabled(): void {
        $storefront = $this->activate_price_history_widget();
        update_option( 'gecx_agent_enabled', 0 );
        $this->go_to_purchasable_product();

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_filter_can_turn_it_off_per_product(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();
        $seen       = 0;
        $filter     = static function ( $render, $id ) use ( &$seen ) {
            $seen = $id;
            return false;
        };
        add_filter( 'gecx_render_price_history_link', $filter, 10, 2 );

        $html = $this->render_classic_price_history_link( $storefront );
        remove_filter( 'gecx_render_price_history_link', $filter, 10 );

        $this->assertSame( '', $html );
        $this->assertSame( $product_id, $seen );
    }

    public function test_price_history_link_is_placed_once_right_after_the_price_through_the_summary_hook(): void {
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        $product = new \WC_Product_Simple();
        $product->set_regular_price( '20' );
        $product_id = $this->go_to_product_page( $product );

        $html = $this->render_single_product_summary();

        $this->assertSame( 1, substr_count( $html, '<gecx-price-history-link' ), $html );
        $this->assertMatchesRegularExpression( '#<p class="price">.*?</p>\s*' . preg_quote( $this->expected_price_history_link_html( $product_id ), '#' ) . '#s', $html );
    }

    public function test_price_history_link_follows_the_price_when_a_store_moves_it_to_priority_25(): void {
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_price', 10 );
        add_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_price', 25 );
        $product = new \WC_Product_Simple();
        $product->set_regular_price( '20' );
        $product->set_short_description( 'Short description' );
        $product_id = $this->go_to_product_page( $product );

        $html = $this->render_single_product_summary();

        $this->assertSame( 1, substr_count( $html, '<gecx-price-history-link' ), $html );
        $this->assertMatchesRegularExpression( '#<p class="price">.*?</p>\s*' . preg_quote( $this->expected_price_history_link_html( $product_id ), '#' ) . '#s', $html );
        $this->assertLessThan( strpos( $html, '<gecx-price-history-link' ), strpos( $html, 'Short description' ) );
    }

    public function test_price_history_link_falls_back_to_the_summary_hook_when_the_price_is_unhooked(): void {
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        remove_action( 'woocommerce_single_product_summary', 'woocommerce_template_single_price', 10 );
        $product = new \WC_Product_Simple();
        $product->set_regular_price( '20' );
        $this->go_to_product_page( $product );

        // No price template, so the priority-11 fallback is the only placer
        // left. It still places the link: the store only moved the price.
        // Hiding the price is covered by the empty price HTML check.
        $this->assertSame( 1, substr_count( $this->render_single_product_summary(), '<gecx-price-history-link' ) );
    }

    public function test_price_history_link_is_not_placed_when_the_price_html_is_blank(): void {
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        add_filter( 'woocommerce_get_price_html', '__return_empty_string' );
        $product = new \WC_Product_Simple();
        $product->set_regular_price( '20' );
        $this->go_to_product_page( $product );

        $this->assertStringNotContainsString( '<gecx-price-history-link', $this->render_single_product_summary() );
        $this->assertSame( self::PRICE_BLOCK_HTML, $storefront->inject_block_price_history_link( self::PRICE_BLOCK_HTML ) );
    }

    public function test_price_history_link_follows_a_rendered_product_price_block(): void {
        if ( ! WP_Block_Type_Registry::get_instance()->is_registered( 'woocommerce/product-price' ) ) {
            self::markTestSkipped( 'WooCommerce did not register the Product Price block.' );
        }
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        $product = new \WC_Product_Simple();
        $product->set_regular_price( '20' );
        $product_id = $this->go_to_product_page( $product );
        $related    = new \WC_Product_Simple();
        $related->set_name( 'Related' );
        $related->set_regular_price( '30' );
        $related->set_status( 'publish' );
        $related_id = $related->save();

        $parsed = [
            'blockName' => 'woocommerce/product-price',
            'attrs' => [ 'isDescendentOfSingleProductTemplate' => true ],
            'innerBlocks' => [],
            'innerHTML' => '',
            'innerContent' => [],
        ];

        $related_html = ( new \WP_Block( $parsed, [ 'postId' => $related_id ] ) )->render();
        $this->assertStringNotContainsString( '<gecx-price-history-link', $related_html );

        $html = ( new \WP_Block( $parsed, [ 'postId' => $product_id ] ) )->render();
        $this->assertStringContainsString( 'wc-block-components-product-price', $html );
        $this->assertStringEndsWith( $this->expected_price_history_link_html( $product_id ), $html );
        $this->assertSame( 1, substr_count( $html, '<gecx-price-history-link' ) );
    }

    public function test_price_history_link_renders_for_variable_products(): void {
        $storefront = $this->activate_price_history_widget();
        $this->isolate_price_history_storefront( $storefront );
        $product    = new \WC_Product_Variable();
        $product_id = $this->go_to_product_page( $product );
        $variation  = new \WC_Product_Variation();
        $variation->set_parent_id( $product_id );
        $variation->set_regular_price( '20' );
        $variation->set_status( 'publish' );
        $variation->save();
        \WC_Product_Variable::sync( $product_id );
        wc_delete_product_transients( $product_id );

        $this->assertSame( $this->expected_price_history_link_html( $product_id ), $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_never_renders_for_grouped_or_external_products(): void {
        $external = new \WC_Product_External();
        $external->set_regular_price( '20' );
        $external->set_product_url( 'https://example.com/product' );
        foreach ( [ new \WC_Product_Grouped(), $external ] as $product ) {
            $storefront = $this->activate_price_history_widget();
            $this->go_to_product_page( $product );
            $this->assertSame( '', $this->render_classic_price_history_link( $storefront ), get_class( $product ) );
        }
    }

    public function test_price_history_link_is_placed_once_per_product_on_a_page_embedding_two(): void {
        $storefront = $this->activate_price_history_widget();
        $first_id   = $this->go_to_purchasable_product();
        $this->assertSame( $this->expected_price_history_link_html( $first_id ), $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );

        // A second product the same Storefront instance has not placed a link for.
        $second_id = $this->go_to_purchasable_product();
        $this->assertSame( $this->expected_price_history_link_html( $second_id ), $this->render_classic_price_history_link( $storefront ) );
    }

    public function test_price_history_link_attributes_filter(): void {
        $storefront = $this->activate_price_history_widget();
        $product_id = $this->go_to_purchasable_product();
        $seen       = 0;
        $filter     = static function ( array $attrs, int $id ) use ( &$seen ): array {
            $seen                 = $id;
            $attrs['label']       = 'Price trend';
            $attrs['always-show'] = true;
            return $attrs;
        };
        add_filter( 'gecx_price_history_link_attributes', $filter, 10, 2 );

        $html = $storefront->get_price_history_link_html( $product_id );

        $this->assertSame( $product_id, $seen );
        $this->assertStringContainsString( ' label="Price trend"', $html );
        $this->assertStringContainsString( ' always-show>', $html );
    }

    public function test_price_history_link_shortcode_and_block_render_with_automatic_placement_off(): void {
        $storefront = $this->activate_price_history_widget();
        foreach ( [ 'gecx/agent-button', 'gecx/suggested-prompts', 'gecx/price-history-link' ] as $block_name ) {
            if ( WP_Block_Type_Registry::get_instance()->is_registered( $block_name ) ) {
                WP_Block_Type_Registry::get_instance()->unregister( $block_name );
            }
        }
        $storefront->register_blocks();
        $block = WP_Block_Type_Registry::get_instance()->get_registered( 'gecx/price-history-link' );
        $this->assertInstanceOf( WP_Block_Type::class, $block );
        $this->assertSame( 3, $block->api_version );
        $this->assertSame( [ 'gecx-editor-blocks' ], $block->editor_script_handles );
        $this->assertSame( [ $storefront, 'render_price_history_link_shortcode' ], $block->render_callback );
        $this->assertTrue( shortcode_exists( 'gecx_price_history_link' ) );

        add_filter( 'gecx_render_price_history_link', '__return_false' );
        $product_id = $this->go_to_purchasable_product();

        $this->assertSame( '', $this->render_classic_price_history_link( $storefront ) );
        $this->assertSame( $this->expected_price_history_link_html( $product_id ), $storefront->render_price_history_link_shortcode() );
        // Still once per product.
        $this->assertSame( '', $storefront->render_price_history_link_shortcode() );
    }

    public function test_price_history_link_shortcode_applies_the_same_checks(): void {
        $storefront = $this->activate_price_history_widget();
        $this->go_to_purchasable_product( [ 'post_password' => 'secret_pass' ] );
        $this->assertSame( '', $storefront->render_price_history_link_shortcode() );

        $storefront = $this->activate_price_history_widget();
        update_option( 'gecx_price_history_link_enabled', 0 );
        $this->go_to_purchasable_product();
        $this->assertSame( '', $storefront->render_price_history_link_shortcode() );

        $storefront = $this->activate_price_history_widget();
        $page_id    = self::factory()->post->create( [ 'post_type' => 'page' ] );
        $this->go_to( (string) get_permalink( $page_id ) );
        $this->assertSame( '', $storefront->render_price_history_link_shortcode() );
    }
}
