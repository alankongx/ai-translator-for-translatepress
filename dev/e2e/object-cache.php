<?php
/**
 * Test bench: a site with a persistent object cache (Redis, Memcached), without either of them.
 *
 * The code of the LiteSpeed Cache plugin (installed in the bench, not active) with files in place of
 * the server: every request sees what the others stored, transients are not in the options table,
 * and what was not there once is not asked for again in the same request.
 *
 * Copy to wp-content/object-cache.php to switch it on, delete it to switch it off (oc.sh).
 *
 * @package AI_Translator_For_TranslatePress
 */

namespace LiteSpeed {

	class Object_Cache {

		private static $one;
		private $dir;
		private $missed = false;
		private $global = array( 'users', 'userlogins', 'useremail', 'userslugs', 'usermeta', 'user_meta', 'site-transient', 'site-options', 'site-lookup', 'site-details', 'blog-lookup', 'blog-details', 'blog-id-cache', 'rss', 'global-posts' );
		private $np     = array( 'comment', 'counts', 'plugins', 'wc_session_id' );

		public static function cls() {
			self::$one = self::$one ? self::$one : new self();
			return self::$one;
		}

		public function __construct() {
			$this->dir = WP_CONTENT_DIR . '/aitp-e2e-oc';
			if ( ! is_dir( $this->dir ) ) {
				@mkdir( $this->dir, 0777, true );
			}
		}

		private function file( $id ) {
			return $this->dir . '/' . md5( $id );
		}

		public function get( $id, $group = '' ) {
			$raw = @file_get_contents( $this->file( $id ) );
			if ( $raw !== false && strlen( $raw ) >= 12 && ( ! (int) substr( $raw, 0, 12 ) || (int) substr( $raw, 0, 12 ) >= time() ) ) {
				$this->missed = false;
				return substr( $raw, 12 );
			}
			if ( $raw !== false ) {
				@unlink( $this->file( $id ) );
			}
			$this->missed = true;
			return false;
		}

		public function last_get_missed() {
			return $this->missed;
		}

		private function temp( $data, $expire ) {
			$tmp = $this->dir . '/t' . getmypid() . '-' . bin2hex( random_bytes( 6 ) );
			file_put_contents( $tmp, sprintf( '%012d', $expire > 0 ? time() + $expire : 0 ) . $data );
			return $tmp;
		}

		public function set( $id, $data, $expire ) {
			return @rename( $this->temp( $data, (int) $expire ), $this->file( $id ) );
		}

		public function add( $id, $data, $expire ) {
			if ( $this->get( $id ) !== false ) {
				return false;
			}
			$tmp = $this->temp( $data, (int) $expire );
			$ok  = @link( $tmp, $this->file( $id ) ); // Fails when somebody else was faster.
			@unlink( $tmp );
			return $ok;
		}

		public function replace( $id, $data, $expire ) {
			return $this->get( $id ) !== false && $this->set( $id, $data, $expire );
		}

		public function delete( $id ) {
			return @unlink( $this->file( $id ) );
		}

		public function flush() {
			foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
				@unlink( $f );
			}
			return true;
		}

		public function usable() {
			return true;
		}

		public function configured() {
			return true;
		}

		public function can_read( $group = '' ) {
			return true;
		}

		public function add_global_groups( $groups ) {
			$this->global = array_merge( $this->global, (array) $groups );
		}

		public function is_global( $group ) {
			return in_array( $group, $this->global, true );
		}

		public function add_non_persistent_groups( $groups ) {
			$this->np = array_merge( $this->np, (array) $groups );
		}

		public function is_non_persistent( $group ) {
			return in_array( $group, $this->np, true );
		}
	}
}

namespace {

	$aitp_ls = ( defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : WP_CONTENT_DIR . '/plugins' ) . '/litespeed-cache/src/';
	require_once $aitp_ls . 'object-cache-wp.cls.php';
	// Its functions wp_cache_*(), without its own connection to a server.
	eval( '?>' . preg_replace( '~^require_once .*$~m', '', (string) file_get_contents( $aitp_ls . 'object.lib.php' ) ) );
	unset( $aitp_ls );
}
