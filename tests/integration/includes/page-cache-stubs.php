<?php
/**
 * Stand-in global functions for third-party page cache plugins used by PageCacheTest.
 *
 * @package Google\Gemini_Enterprise_For_CX
 */

declare(strict_types=1);

if ( ! function_exists( 'rocket_clean_domain' ) ) {
	function rocket_clean_domain(): bool {
		if ( ! isset( $GLOBALS['gecx_test_page_cache_purges'] ) || ! is_array( $GLOBALS['gecx_test_page_cache_purges'] ) ) {
			$GLOBALS['gecx_test_page_cache_purges'] = [];
		}
		$GLOBALS['gecx_test_page_cache_purges'][] = 'wp-rocket';
		return true;
	}
}

if ( ! function_exists( 'w3tc_flush_all' ) ) {
	function w3tc_flush_all(): void {
		if ( ! isset( $GLOBALS['gecx_test_page_cache_purges'] ) || ! is_array( $GLOBALS['gecx_test_page_cache_purges'] ) ) {
			$GLOBALS['gecx_test_page_cache_purges'] = [];
		}
		$GLOBALS['gecx_test_page_cache_purges'][] = 'w3-total-cache';
	}
}

if ( ! function_exists( 'spinupwp_purge_site' ) ) {
	function spinupwp_purge_site(): bool {
		if ( ! isset( $GLOBALS['gecx_test_page_cache_purges'] ) || ! is_array( $GLOBALS['gecx_test_page_cache_purges'] ) ) {
			$GLOBALS['gecx_test_page_cache_purges'] = [];
		}
		$GLOBALS['gecx_test_page_cache_purges'][] = 'spinupwp';
		return true;
	}
}

if ( ! function_exists( 'batcache_clear_url' ) ) {
	function batcache_clear_url( string $url ): bool {
		if ( ! isset( $GLOBALS['gecx_test_batcache_cleared_urls'] ) || ! is_array( $GLOBALS['gecx_test_batcache_cleared_urls'] ) ) {
			$GLOBALS['gecx_test_batcache_cleared_urls'] = [];
		}
		$GLOBALS['gecx_test_batcache_cleared_urls'][] = $url;
		return true;
	}
}
