<?php
/**
 * Minimal stubs for optional third-party page cache plugins checked in Page_Cache.
 */

namespace FlyingPress {
	class Purge {
		public static function purge_pages(): void {}
	}
}

namespace {
	class WpeCommon {
		public static function purge_memcached(): void {}
		public static function purge_varnish_cache(): void {}
	}
}
