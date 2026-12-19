<?php
/**
 * Multilingual sitemap sync: the hooks into Yoast SEO's XML sitemaps and the <url> groups
 * TranslatePress SEO Pack adds to them. One sitemap request at a time; no page is fetched
 * and no dictionary is read here.
 *
 * Observe mode: the translated addresses of each file are remembered, the XML is returned
 * as it came. Sync mode: the <lastmod> of translated addresses with an accepted record is
 * replaced, and the index dates the files whose output changed.
 *
 * Any failure leaves the XML as Yoast and TranslatePress wrote it.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Sitemap_Bridge {

	/** @var AITP_Sitemap_Store */
	private $store;

	/** @var string Address of the sitemap file being built ('' = not ours to handle). */
	private $address = '';

	/** @var array Route id => accepted date. */
	private $events = array();

	/** @var array Route id => route found in this request. */
	private $routes = array();

	/** @var int Blog the hooks were registered for. */
	private $blog = 0;

	/** @var int */
	private $now = 0;

	/** @param AITP_Sitemap_Store $store Storage. */
	public function __construct( AITP_Sitemap_Store $store ) {
		$this->store = $store;
		$this->blog  = get_current_blog_id();
	}

	/** Register the hooks. */
	public function register() {
		// A sitemap served from Yoast's XML cache skips both the address list and the dates.
		add_filter( 'wpseo_enable_xml_sitemap_transient_caching', array( $this, 'dynamic_xml' ), PHP_INT_MAX );
		add_filter( 'wpseo_sitemap_urlset', array( $this, 'begin' ), 99 );
		add_filter( 'trp_xml_sitemap_output_for_url', array( $this, 'fragment' ), 999, 6 );
		add_filter( 'wpseo_sitemap_http_headers', array( $this, 'finish' ), 999 );
		add_filter( 'wpseo_sitemap_index_links', array( $this, 'index' ), 999 );
	}

	/**
	 * @param mixed $enabled Yoast's setting.
	 * @return mixed False only for a sitemap request this class handles; the setting is kept
	 *               for cache maintenance and every other request.
	 */
	public function dynamic_xml( $enabled ) {
		if ( $enabled && $this->ready() && has_filter( 'wpseo_sitemap_url' ) && isset( $GLOBALS['wp_query'] ) && get_query_var( 'sitemap' ) ) {
			return false;
		}
		return $enabled;
	}

	/** @return bool */
	private function ready() {
		return get_current_blog_id() === $this->blog && defined( 'WPSEO_VERSION' )
			&& class_exists( 'TRP_Translate_Press' ) && class_exists( 'DOMDocument' )
			&& class_exists( 'WPSEO_Sitemaps_Router' ) && AITP_Sitemap::owner();
	}

	/** @param Throwable $e What went wrong. */
	private function failure( $e ) {
		$this->address = '';
		AITP_Sitemap::log( 'warning', 'sitemap_bridge', array( 'error' => $e instanceof AITP_Sitemap_Failure ? $e->reason : get_class( $e ) ) );
	}

	/**
	 * Start of a sitemap file.
	 *
	 * @param mixed $urlset Opening tag.
	 * @return mixed Unchanged.
	 */
	public function begin( $urlset ) {
		$this->address = '';
		$this->routes  = array();
		$this->events  = array();
		if ( ! $this->ready() ) {
			return $urlset;
		}
		$type = get_query_var( 'sitemap' );
		$page = get_query_var( 'sitemap_n' );
		if ( ! is_string( $type ) || ! preg_match( '/^[a-z0-9_-]{1,64}$/D', $type )
			|| ( $page !== '' && $page !== null && ( ! is_scalar( $page ) || ! preg_match( '/^\d{1,7}$/D', (string) $page ) ) ) ) {
			return $urlset;
		}
		$name = $type . '-sitemap' . ( (int) $page > 1 ? (int) $page : '' ) . '.xml';
		try {
			$this->address = AITP_Sitemap_Logic::url( WPSEO_Sitemaps_Router::get_base_url( $name ) );
			$this->now     = time();
			if ( $this->store->active() ) {
				$this->events = $this->store->dates();
			}
		} catch ( Throwable $e ) {
			$this->failure( $e );
		}
		return $urlset;
	}

	/**
	 * One group of <url> elements from the SEO Pack.
	 *
	 * @param mixed $xml        The group.
	 * @param mixed $original   Yoast's <url> of the original (unused).
	 * @param mixed $settings   TranslatePress settings.
	 * @param mixed $alternates Unused.
	 * @param mixed $urls       Unused.
	 * @param mixed $item       Unused.
	 * @return mixed The group, some dates replaced in sync mode.
	 */
	public function fragment( $xml, $original = null, $settings = null, $alternates = null, $urls = null, $item = null ) {
		if ( ! $this->address || ! doing_filter( 'wpseo_sitemap_url' ) || ! is_string( $xml ) ) {
			return $xml;
		}
		try {
			if ( ! is_array( $settings ) || empty( $settings['default-language'] ) || empty( $settings['publish-languages'] ) ) {
				$settings = get_option( 'trp_settings', array() );
			}
			list( $result, $rows ) = AITP_Sitemap_Logic::fragment( $xml, $settings, $this->events, $this->now );
			foreach ( $rows as $id => $row ) {
				$this->routes[ $id ] = $row;
			}
			return $result;
		} catch ( Throwable $e ) {
			$this->failure( $e );
			return $xml;
		}
	}

	/**
	 * End of a sitemap file: remember its translated addresses.
	 *
	 * @param mixed $headers HTTP headers.
	 * @return mixed Unchanged.
	 */
	public function finish( $headers ) {
		if ( $this->address && $this->routes && get_current_blog_id() === $this->blog ) {
			try {
				$this->store->observe( $this->address, $this->routes );
			} catch ( Throwable $e ) {
				$this->failure( $e );
			}
		}
		$this->address = '';
		$this->routes  = array();
		$this->events  = array();
		return $headers;
	}

	/**
	 * The sitemap index: a file whose output changed through accepted records is dated then,
	 * unless Yoast's date is later.
	 *
	 * @param mixed $links Index entries.
	 * @return mixed
	 */
	public function index( $links ) {
		if ( ! $this->ready() || ! is_array( $links ) || ! has_filter( 'wpseo_sitemap_url' ) ) {
			return $links;
		}
		try {
			if ( ! $this->store->active() ) {
				return $links;
			}
			$dates  = array_column( $this->store->maps(), 'touched', 'address' );
			$result = $links;
			$now    = time();
			foreach ( $links as $i => $link ) {
				if ( ! is_array( $link ) ) {
					continue;
				}
				$url  = AITP_Sitemap_Logic::url( isset( $link['loc'] ) ? $link['loc'] : '' );
				// Yoast passes raw post_modified_gmt values here, before its own formatting.
				$date = AITP_Sitemap_Logic::index_date( isset( $link['lastmod'] ) ? $link['lastmod'] : '', isset( $dates[ $url ] ) ? (int) $dates[ $url ] : 0, $now );
				if ( $date !== null ) {
					$result[ $i ]['lastmod'] = $date;
				}
			}
			return $result;
		} catch ( Throwable $e ) {
			$this->failure( $e );
			return $links;
		}
	}
}
