<?php
/**
 * The address the owner's own AI tool calls: POST /wp-json/aitp/v1/mcp (MCP over HTTP, one
 * JSON-RPC message per request, no sessions). Knows the protocol only; the work is done in
 * AITP_Agent.
 *
 * The address exists only while the owner allows it and a tool is connected. Without a valid
 * key it tells the names of the tools and nothing of the website.
 *
 * @package AI_Translator_For_TranslatePress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AITP_Agent_Api {

	const SPACE = 'aitp/v1';
	const ROUTE = '/mcp';

	/** Hooks. */
	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/** @return string Address for the tools. */
	public static function url() {
		return rest_url( self::SPACE . self::ROUTE );
	}

	/** The route, while tools may call. */
	public static function register() {
		if ( ! AITP_Agent::on() ) {
			return;
		}
		register_rest_route(
			self::SPACE,
			self::ROUTE,
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'handle' ),
					'permission_callback' => '__return_true', // The key is looked at with every call (AITP_Agent::auth()).
					'show_in_index'       => false,
				),
				array(
					'methods'             => 'GET, DELETE',
					'callback'            => array( __CLASS__, 'not_here' ),
					'permission_callback' => '__return_true',
					'show_in_index'       => false,
				),
			)
		);
		add_filter( 'rest_pre_serve_request', array( __CLASS__, 'empty_body' ), 10, 3 );
		add_filter( 'rest_index', array( __CLASS__, 'unlisted' ) );
	}

	/**
	 * The list of addresses every visitor can read (/wp-json/) says nothing of this one: WordPress
	 * would still name the part in front of it.
	 *
	 * @param WP_REST_Response $response Index.
	 * @return WP_REST_Response
	 */
	public static function unlisted( $response ) {
		$d = $response->get_data();
		if ( isset( $d['namespaces'], $d['routes'] ) ) {
			$d['namespaces'] = array_values( array_diff( $d['namespaces'], array( self::SPACE ) ) );
			unset( $d['routes'][ '/' . self::SPACE ] );
			$response->set_data( $d );
		}
		return $response;
	}

	/**
	 * No stream is offered and there is no session to end: the protocol asks for "405" then.
	 *
	 * @return WP_REST_Response
	 */
	public static function not_here() {
		return new WP_REST_Response( null, 405, array( 'Allow' => 'POST', 'Cache-Control' => 'no-store' ) );
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		$bearer = (string) $request->get_header( 'authorization' );
		if ( $bearer === '' && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$bearer = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}
		$key = AITP_Agent_Logic::key_of( (string) $request->get_header( 'x_aitp_key' ), $bearer );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		list( $status, $body ) = AITP_Agent_Logic::rpc(
			$request->get_body(),
			(string) $request->get_header( 'mcp_protocol_version' ),
			array( 'name' => 'ai-translator-for-translatepress', 'title' => 'AI Translator for TranslatePress', 'version' => AITP_VERSION ),
			function ( $tool, $args ) use ( $key ) {
				try {
					return AITP_Agent::call( $tool, $args, $key );
				} catch ( Throwable $e ) {
					( new AITP_WP_Log() )->log( 'error', 'agent_error', array( 'tool' => $tool, 'error' => $e->getMessage(), 'at' => basename( $e->getFile() ) . ':' . $e->getLine() ) );
					return array( 'error' => true, 'say' => 'Something went wrong on the website. Make the same call again in a minute; if it fails again, stop and tell the user to look at the log of AI Translator on the website.' );
				}
			},
			function ( $client ) use ( $key ) {
				AITP_Agent::hello( $key, $client );
			}
		);
		// Whether the key arrived and is right, for the test the home page makes after connecting.
		$known = AITP_Agent_Logic::find_key( AITP_Agent::keys(), $key, time() ) ? 'known' : ( $key === '' ? 'none' : 'unknown' );
		return new WP_REST_Response( $body, $status, array( 'Cache-Control' => 'no-store', 'X-AITP-Key-State' => $known ) );
	}

	/**
	 * "202 Accepted" has no body; WordPress would send "null".
	 *
	 * @param bool             $served  Already served.
	 * @param WP_HTTP_Response $result  Response.
	 * @param WP_REST_Request  $request Request.
	 * @return bool
	 */
	public static function empty_body( $served, $result, $request ) {
		return $served || ( $request->get_route() === '/' . self::SPACE . self::ROUTE && in_array( $result->get_status(), array( 202, 405 ), true ) );
	}
}
