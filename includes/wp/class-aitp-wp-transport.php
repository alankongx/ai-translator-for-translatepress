<?php
/**
 * HTTP transport on top of WordPress' bundled Requests library.
 *
 * - Parallel requests (curl multi) in waves of $concurrency.
 * - TLS verification on, redirects off (an endpoint cannot redirect the API key elsewhere).
 * - WordPress proxy settings respected.
 * - A request whose wave would start after its "not_after" time is not sent at all.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_WP_Transport implements AITP_Transport {

	/**
	 * @param array $requests    Requests (url, headers, body, timeout, not_after?, deadline?).
	 * @param int   $concurrency Parallel requests.
	 * @return array
	 */
	public function send( array $requests, $concurrency ) {
		$out = array();
		if ( ! function_exists( 'curl_multi_init' ) ) {
			// Without curl the requests of a wave go out one after the other: waves of one, so each
			// looks at the clock before it is sent.
			$concurrency = 1;
		}
		foreach ( array_chunk( $requests, max( 1, (int) $concurrency ), true ) as $wave ) {
			$now  = microtime( true );
			$send = array();
			foreach ( $wave as $id => $r ) {
				if ( isset( $r['not_after'] ) && $now > (float) $r['not_after'] ) {
					$out[ $id ] = self::failure( 'Not sent: time budget used up', 'skipped', 0 );
					continue;
				}
				$timeout = (float) $r['timeout'];
				if ( isset( $r['deadline'] ) ) {
					$timeout = max( 5.0, min( $timeout, (float) $r['deadline'] - $now ) );
				}
				$r['timeout'] = $timeout;
				$send[ $id ]  = $r;
			}
			if ( ! $send ) {
				continue;
			}
			$class = self::requests_class();
			if ( count( $send ) === 1 || $class === '' ) {
				foreach ( $send as $id => $r ) {
					$out[ $id ] = $this->single( $r );
				}
			} else {
				$out += $this->multi( $send, $class );
			}
		}
		return $out;
	}

	/** @return string */
	private static function requests_class() {
		if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
			return '\WpOrg\Requests\Requests';
		}
		if ( class_exists( 'Requests' ) ) {
			return 'Requests';
		}
		return '';
	}

	/**
	 * @param array $r Request.
	 * @return array
	 */
	private function single( array $r ) {
		$start = microtime( true );
		$resp  = wp_remote_post( $r['url'], self::wp_args( $r ) );
		return self::from_wp( $resp, (int) round( ( microtime( true ) - $start ) * 1000 ) );
	}

	/**
	 * @param array $r Request.
	 * @return array Arguments of wp_remote_post().
	 */
	private static function wp_args( array $r ) {
		// With every key the HTTP API itself passes to that filter: code hooked there reads them.
		return array(
			'method'              => 'POST',
			'timeout'             => $r['timeout'],
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'user-agent'          => self::user_agent(),
			'reject_unsafe_urls'  => false,
			'blocking'            => true,
			'headers'             => $r['headers'],
			'cookies'             => array(),
			'body'                => $r['body'],
			'compress'            => false,
			'decompress'          => true,
			'sslverify'           => true,
			'sslcertificates'     => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => null,
			'data_format'         => 'body',
		);
	}

	/**
	 * @param array|WP_Error $resp Answer of the WordPress HTTP API.
	 * @param int            $ms   Duration.
	 * @return array
	 */
	private static function from_wp( $resp, $ms ) {
		if ( is_wp_error( $resp ) ) {
			return self::failure( $resp->get_error_message(), self::error_type( $resp->get_error_message() ), $ms );
		}
		$headers = array();
		foreach ( (array) wp_remote_retrieve_headers( $resp ) as $k => $v ) {
			$headers[ strtolower( (string) $k ) ] = $v;
		}
		$raw = wp_remote_retrieve_headers( $resp );
		if ( is_object( $raw ) && method_exists( $raw, 'getAll' ) ) {
			$headers = array();
			foreach ( $raw->getAll() as $k => $v ) {
				$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ', ', $v ) : $v;
			}
		}
		return array(
			'status'      => (int) wp_remote_retrieve_response_code( $resp ),
			'headers'     => $headers,
			'body'        => (string) wp_remote_retrieve_body( $resp ),
			'error'       => null,
			'error_type'  => null,
			'duration_ms' => $ms,
		);
	}

	/**
	 * @param array  $send  Requests.
	 * @param string $class Requests class name.
	 * @return array
	 */
	private function multi( array $send, $class ) {
		$reqs = array();
		$out  = array();
		$http = function_exists( '_wp_http_get_object' ) ? _wp_http_get_object() : null;
		foreach ( $send as $id => $r ) {
			// What the site decides about outgoing requests holds for these too, although they do
			// not go through wp_remote_post(): WP_HTTP_BLOCK_EXTERNAL, and whoever answers or
			// refuses requests with the filter pre_http_request (a firewall, a test).
			// Asked in the order WordPress itself asks: the filter first, then the block.
			/** This filter is documented in wp-includes/class-wp-http.php */
			$pre = apply_filters( 'pre_http_request', false, self::wp_args( $r ), $r['url'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			if ( false !== $pre ) {
				$out[ $id ] = self::from_wp( $pre, 0 );
				continue;
			}
			if ( $http && method_exists( $http, 'block_request' ) && $http->block_request( $r['url'] ) ) {
				$out[ $id ] = self::failure( 'Not sent: this site blocks outgoing requests (WP_HTTP_BLOCK_EXTERNAL) and the address is not in WP_ACCESSIBLE_HOSTS', 'network', 0 );
				continue;
			}
			$options = array(
				'timeout'          => $r['timeout'],
				'connect_timeout'  => min( 10, $r['timeout'] ),
				'follow_redirects' => false,
				'redirects'        => 0,
				'useragent'        => self::user_agent(),
				'verify'           => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
				'verifyname'       => true,
			);
			$proxy = self::proxy( $r['url'] );
			if ( $proxy !== null ) {
				$options['proxy'] = $proxy;
			}
			$reqs[ $id ] = array(
				'url'     => $r['url'],
				'headers' => $r['headers'],
				'data'    => $r['body'],
				'type'    => 'POST',
				'options' => $options,
			);
		}
		if ( ! $reqs ) {
			return $out;
		}
		$start = microtime( true );
		try {
			$responses = call_user_func( array( $class, 'request_multiple' ), $reqs, array() );
		} catch ( Exception $e ) {
			// Fall back to sequential requests.
			foreach ( $reqs as $id => $q ) {
				$out[ $id ] = $this->single( $send[ $id ] );
			}
			return $out;
		}
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );
		foreach ( $reqs as $id => $q ) {
			$r    = $send[ $id ];
			$resp = isset( $responses[ $id ] ) ? $responses[ $id ] : null;
			if ( ! is_object( $resp ) || $resp instanceof Exception ) {
				$msg        = $resp instanceof Exception ? $resp->getMessage() : 'No response';
				$out[ $id ] = self::failure( $msg, self::error_type( $msg ), $ms );
				continue;
			}
			$headers = array();
			if ( isset( $resp->headers ) && is_object( $resp->headers ) && method_exists( $resp->headers, 'getAll' ) ) {
				foreach ( $resp->headers->getAll() as $k => $v ) {
					$headers[ strtolower( (string) $k ) ] = is_array( $v ) ? implode( ', ', $v ) : $v;
				}
			}
			$out[ $id ] = array(
				'status'      => (int) $resp->status_code,
				'headers'     => $headers,
				'body'        => (string) $resp->body,
				'error'       => null,
				'error_type'  => null,
				'duration_ms' => $ms,
			);
		}
		return $out;
	}

	/**
	 * WordPress proxy settings for a URL, in the form Requests expects.
	 *
	 * @param string $url URL.
	 * @return mixed|null
	 */
	private static function proxy( $url ) {
		if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
			return null;
		}
		$p = new WP_HTTP_Proxy();
		if ( ! $p->is_enabled() || ! $p->send_through_proxy( $url ) ) {
			return null;
		}
		$args = array( $p->host() . ':' . $p->port() );
		if ( $p->use_authentication() ) {
			$args[] = $p->username();
			$args[] = $p->password();
		}
		if ( class_exists( '\WpOrg\Requests\Proxy\Http' ) ) {
			return new \WpOrg\Requests\Proxy\Http( $args );
		}
		if ( class_exists( 'Requests_Proxy_HTTP' ) ) {
			return new Requests_Proxy_HTTP( $args );
		}
		return null;
	}

	/** @return string */
	private static function user_agent() {
		return 'AI-Translator-for-TranslatePress/' . AITP_VERSION . '; WordPress/' . get_bloginfo( 'version' );
	}

	/**
	 * @param string $message Error message.
	 * @return string
	 */
	private static function error_type( $message ) {
		return preg_match( '~timed out|timeout|cURL error 28~i', (string) $message ) ? 'timeout' : 'network';
	}

	/**
	 * @param string $message Message.
	 * @param string $type    Type.
	 * @param int    $ms      Duration.
	 * @return array
	 */
	private static function failure( $message, $type, $ms ) {
		return array(
			'status'      => 0,
			'headers'     => array(),
			'body'        => '',
			'error'       => (string) $message,
			'error_type'  => $type,
			'duration_ms' => (int) $ms,
		);
	}
}
