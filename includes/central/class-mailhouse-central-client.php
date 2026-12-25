<?php
/**
 * The connector's only way of talking to the centre.
 *
 * Every request goes to the one address fixed at registration, over https
 * with the certificate checked, follows no redirect, and -- registration
 * apart -- is signed with this site's key over the exact bytes sent. The
 * centre's answer is plain JSON; anything in it that would make this site
 * act is separately signed by the centre and checked before use
 * (Mailhouse_Central_Protocol::verify_command).
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Signed HTTPS client.
 */
class Mailhouse_Central_Client {

	/**
	 * Seconds to wait for the centre.
	 */
	const TIMEOUT = 15;

	/**
	 * What became of the last request this one made: for the connection
	 * log. Never the request's headers or body, nor the answer's.
	 *
	 * @var array|null
	 */
	protected static $last = null;

	/**
	 * What became of the last request: the centre's origin, the path, the
	 * seconds allowed, how many milliseconds it took, the HTTP status (zero
	 * when there was no answer) and the transport's error, if any.
	 *
	 * @return array{central:string,path:string,timeout:int,ms:int,status:int,error:string}|null
	 */
	public static function last() {
		return self::$last;
	}

	/**
	 * Forget the last request, before something that may or may not make one.
	 *
	 * @return void
	 */
	public static function forget() {
		self::$last = null;
	}

	/**
	 * A signed request to the centre this site is registered with.
	 *
	 * If the centre says this site's clock is out, the difference it
	 * reports is remembered and the request is made once more with the
	 * corrected time, so a drifting server does not lock itself out.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path, starting with a slash.
	 * @param array|null $body    Body to send as JSON, or null for none.
	 * @param int        $timeout Seconds.
	 * @param array      $query   Query string, as a list of array( name, value ).
	 * @return array{status:int,body:mixed}|WP_Error
	 */
	public static function signed( $method, $path, $body = null, $timeout = self::TIMEOUT, array $query = array() ) {
		$state      = Mailhouse_Central_Identity::state();
		self::$last = null;

		if ( '' === $state['central_url'] || '' === $state['website_id'] ) {
			return new WP_Error( 'mailhouse_central_unregistered', __( 'This site is not connected.', 'mailhouse' ) );
		}

		$answer = self::send( $state['central_url'], $method, $path, $body, $state, $timeout, $query );

		if ( ! is_wp_error( $answer ) && 401 === $answer['status'] && is_array( $answer['body'] ) && isset( $answer['body']['code'] ) && 'clock_skew' === $answer['body']['code'] ) {
			$offset = self::offset_from( $answer['body'] );

			if ( $offset !== (int) $state['clock_offset'] ) {
				Mailhouse_Central_Identity::update( array( 'clock_offset' => $offset ) );

				$answer = self::send( $state['central_url'], $method, $path, $body, Mailhouse_Central_Identity::state(), $timeout, $query );
			}
		}

		return $answer;
	}

	/**
	 * Make one request.
	 *
	 * @param string     $central The centre's origin, already validated.
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path, starting with a slash.
	 * @param array|null $body    Body to send as JSON, or null for none.
	 * @param array|null $state   Connection state to sign with, or null to send unsigned.
	 * @param int        $timeout Seconds.
	 * @param array      $query   Query string, as a list of array( name, value ).
	 * @return array{status:int,body:mixed}|WP_Error
	 */
	public static function send( $central, $method, $path, $body, $state, $timeout = self::TIMEOUT, array $query = array() ) {
		self::$last = null;

		if ( Mailhouse_Central::disabled() ) {
			return new WP_Error( 'mailhouse_central_disabled', __( 'The connector is switched off.', 'mailhouse' ) );
		}

		// A string is a body already encoded, and is sent as it is.
		$json    = null === $body ? '' : ( is_string( $body ) ? $body : wp_json_encode( $body ) );
		$headers = array(
			'Accept'                                  => 'application/json',
			Mailhouse_Central_Protocol::HEADER_PROTOCOL => (string) Mailhouse_Central_Protocol::VERSION,
		);

		if ( '' !== $json ) {
			$headers['Content-Type'] = 'application/json';
		}

		if ( null !== $state ) {
			$timestamp = (string) ( time() + (int) $state['clock_offset'] );
			$nonce     = bin2hex( random_bytes( 16 ) );
			$signature = Mailhouse_Central_Protocol::sign(
				Mailhouse_Central_Protocol::canonical_request( $method, $path, $query, $timestamp, $nonce, $state['website_id'], $json ),
				Mailhouse_Central_Identity::private_key()
			);

			if ( '' === $signature ) {
				return new WP_Error( 'mailhouse_central_key', __( 'This site’s key is missing or cannot be read. Disconnect and connect again.', 'mailhouse' ) );
			}

			$headers[ Mailhouse_Central_Protocol::HEADER_WEBSITE ]   = $state['website_id'];
			$headers[ Mailhouse_Central_Protocol::HEADER_KEY ]       = $state['key_id'];
			$headers[ Mailhouse_Central_Protocol::HEADER_TIMESTAMP ] = $timestamp;
			$headers[ Mailhouse_Central_Protocol::HEADER_NONCE ]     = $nonce;
			$headers[ Mailhouse_Central_Protocol::HEADER_SIGNATURE ] = $signature;
		}

		$args = array(
			'method'      => strtoupper( $method ),
			'headers'     => $headers,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => 'Mailhouse/' . MAILHOUSE_VERSION . '; connector',
		);

		if ( '' !== $json ) {
			$args['body'] = $json;
		}

		// The query is sent exactly as it was signed.
		$url = $central . $path . ( $query ? '?' . Mailhouse_Central_Protocol::canonical_query( $query ) : '' );

		// The safe variant refuses private addresses and unusual ports,
		// which is right for a real centre. The development switch exists
		// for a rig whose centre is another container on the same machine.
		$started  = microtime( true );
		$response = Mailhouse_Central_Identity::insecure_allowed()
			? wp_remote_request( $url, $args )
			: wp_safe_remote_request( $url, $args );

		self::$last = array(
			'central' => (string) $central,
			'path'    => (string) $path,
			'timeout' => (int) $timeout,
			'ms'      => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'status'  => is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ),
			'error'   => is_wp_error( $response ) ? $response->get_error_message() : '',
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'mailhouse_central_unreachable', $response->get_error_message() );
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return array(
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => is_array( $decoded ) ? $decoded : null,
			'date'   => (string) wp_remote_retrieve_header( $response, 'date' ),
		);
	}

	/**
	 * How far the centre's clock is from this server's, from the
	 * `server_time` every answer carries.
	 *
	 * @param mixed $body Decoded response body.
	 * @return int Seconds to add to this server's clock; zero when unknown.
	 */
	public static function offset_from( $body ) {
		if ( ! is_array( $body ) || empty( $body['server_time'] ) || ! is_string( $body['server_time'] ) ) {
			return 0;
		}

		$theirs = strtotime( $body['server_time'] );

		if ( false === $theirs ) {
			return 0;
		}

		$offset = $theirs - time();

		// A second or two is the journey, not the clock.
		return abs( $offset ) < 5 ? 0 : $offset;
	}
}
