<?php
/**
 * The connection log: what happened when this site tried to reach the centre.
 *
 * Kept apart from the Email log, in one option that is not autoloaded, so
 * that a failure can still be looked at after the notice that reported it
 * has gone -- including on a site that never managed to connect.
 *
 * What is written down is what went wrong, and the few things that go
 * right and matter: a site connected, disconnected, or reaching the centre
 * again after failing. An ordinary report that is accepted is not, so a
 * healthy site writes nothing here from one month to the next.
 *
 * A failure that repeats is counted on the entry it repeats, rather than
 * added again each minute, and only the newest entries are kept.
 *
 * Nothing secret goes in: no enrolment token, key, signature, request or
 * answer body, and nothing about a subscriber. An entry holds the centre's
 * address, the path asked for, the HTTP status, the error as the transport
 * gave it (put through Mailhouse_Log::redact and more), how long it took,
 * and -- when the connection timed out or was refused -- the addresses the
 * centre's name resolved to.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connection log.
 */
class Mailhouse_Central_Log {

	/**
	 * Option holding the entries, newest first.
	 */
	const OPTION = 'mailhouse_central_log';

	/**
	 * Most entries kept.
	 */
	const MAX = 50;

	/**
	 * Longest error kept, in characters.
	 */
	const MAX_ERROR = 300;

	/**
	 * What was being tried, as recorded.
	 */
	const ACTIONS = array( 'check', 'register', 'heartbeat', 'sync', 'disconnect', 'convert' );

	/**
	 * How it ended, as recorded.
	 */
	const OUTCOMES = array( 'failed', 'connected', 'disconnected', 'recovered', 'converted' );

	/**
	 * The entries, newest first.
	 *
	 * @return array[]
	 */
	public static function entries() {
		$entries = get_option( self::OPTION, array() );

		return is_array( $entries ) ? array_values( array_filter( $entries, 'is_array' ) ) : array();
	}

	/**
	 * Forget every entry.
	 *
	 * @return void
	 */
	public static function clear() {
		delete_option( self::OPTION );
	}

	/**
	 * Write down that something failed.
	 *
	 * A failure the same as the last one recorded for the same action is
	 * counted on that entry, which moves to the top.
	 *
	 * @param string     $action  One of ACTIONS.
	 * @param string     $message What went wrong, in words.
	 * @param array|null $request What Mailhouse_Central_Client::last() said
	 *                            of the request; null for none was made.
	 * @return void
	 */
	public static function failure( $action, $message, $request = null ) {
		self::write( $action, 'failed', $message, $request );
	}

	/**
	 * Write down something that went right and matters.
	 *
	 * @param string     $action  One of ACTIONS.
	 * @param string     $outcome connected, disconnected, recovered or converted.
	 * @param string     $message What happened, in words.
	 * @param array|null $request What was sent, if anything; as failure().
	 * @return void
	 */
	public static function success( $action, $outcome, $message = '', $request = null ) {
		self::write( $action, $outcome, $message, $request );
	}

	/**
	 * Add an entry, or count a repeat.
	 *
	 * @param string     $action  One of ACTIONS.
	 * @param string     $outcome One of OUTCOMES.
	 * @param string     $message Words.
	 * @param array|null $request Request details.
	 * @return void
	 */
	protected static function write( $action, $outcome, $message, $request ) {
		if ( ! in_array( $action, self::ACTIONS, true ) || ! in_array( $outcome, self::OUTCOMES, true ) ) {
			return;
		}

		$request = is_array( $request ) ? $request : array();
		$central = isset( $request['central'] ) ? self::origin( (string) $request['central'] ) : '';

		// No request was made, or none could be: the centre this site is
		// connected to, if it is.
		if ( '' === $central ) {
			$central = self::origin( (string) Mailhouse_Central_Identity::get( 'central_url' ) );
		}
		$path    = isset( $request['path'] ) ? (string) $request['path'] : '';
		$status  = isset( $request['status'] ) ? (int) $request['status'] : 0;
		$error   = self::clean( '' !== (string) $message ? $message : ( isset( $request['error'] ) ? $request['error'] : '' ) );
		$kind    = 'failed' === $outcome ? self::kind( isset( $request['error'] ) ? (string) $request['error'] : '', $status ) : '';
		$now     = time();

		// Only a path of ours, without its query: it says which request it was.
		if ( ! preg_match( '#^/[a-z0-9/_.-]{0,100}$#', $path ) ) {
			$path = '';
		}

		$entry = array(
			'time'    => $now,
			'first'   => $now,
			'count'   => 1,
			'action'  => $action,
			'outcome' => $outcome,
			'trigger' => wp_doing_cron() ? 'scheduled' : 'manual',
			'central' => $central,
			'path'    => $path,
			'status'  => $status,
			'error'   => $error,
			'kind'    => $kind,
			'ip'      => in_array( $kind, array( 'timeout', 'refused', 'blocked' ), true ) ? self::addresses( $central ) : '',
			'ms'      => isset( $request['ms'] ) ? max( 0, (int) $request['ms'] ) : 0,
			'timeout' => isset( $request['timeout'] ) ? max( 0, (int) $request['timeout'] ) : 0,
		);

		// wp_safe_remote_request() says the same of a name that does not
		// resolve as of one that resolves to a private address. Which it was
		// is the difference between a DNS record and a firewall.
		if ( 'blocked' === $kind && '' === $entry['ip'] ) {
			$entry['kind'] = 'dns';
			$kind          = 'dns';
		}

		// What makes two failures the same one: numbers aside, since a
		// timeout after 10001 milliseconds is the one after 10002.
		$entry['key'] = md5( implode( '|', array( $action, $outcome, $central, $path, $status, $kind, preg_replace( '/\d+/', '#', $error ) ) ) );

		$entries = self::entries();

		if ( 'failed' === $outcome ) {
			foreach ( $entries as $index => $earlier ) {
				if ( ! isset( $earlier['action'] ) || $earlier['action'] !== $action ) {
					continue;
				}

				// The newest entry for this action decides: the same failure
				// is a repeat; anything else in between makes this a new one.
				if ( isset( $earlier['key'] ) && $earlier['key'] === $entry['key'] ) {
					$entry['first'] = isset( $earlier['first'] ) ? (int) $earlier['first'] : $now;
					$entry['count'] = ( isset( $earlier['count'] ) ? (int) $earlier['count'] : 1 ) + 1;

					unset( $entries[ $index ] );
				}

				break;
			}
		}

		array_unshift( $entries, $entry );

		update_option( self::OPTION, array_slice( array_values( $entries ), 0, self::MAX ), false );
	}

	/**
	 * The scheme, host and port of an address, and nothing else.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	protected static function origin( $url ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = isset( $parts['scheme'] ) && 'http' === strtolower( $parts['scheme'] ) ? 'http' : 'https';

		return $scheme . '://' . strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}

	/**
	 * Take anything secret or personal out of an error before it is kept.
	 *
	 * Mailhouse_Log::redact first (subscriber keys, and any credential the
	 * site has saved); then enrolment tokens, email addresses, and any long
	 * run of key-like characters such as a signature or a key.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function clean( $text ) {
		$text = Mailhouse_Log::redact( wp_strip_all_tags( (string) $text ) );

		if ( '' === $text ) {
			return '';
		}

		$text = (string) preg_replace(
			array(
				// Enrolment tokens, and anything named like one.
				'/\bmh[a-z]_[A-Za-z0-9_-]{8,}/',
				'/[A-Z0-9._%+-]+@[A-Z0-9-]+(?:\.[A-Z0-9-]+)*\.[A-Z]{2,}/i',
				// Keys and signatures, in base64, base64url or hex: forty
				// characters or more with a digit among them.
				'#(?<![A-Za-z0-9+/_-])(?=[A-Za-z0-9+/_-]{40,})(?=[A-Za-z0-9+/_-]*[0-9])[A-Za-z0-9+/_-]+={0,2}#',
			),
			Mailhouse_Log::REDACTED,
			$text
		);

		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::MAX_ERROR ) : substr( $text, 0, self::MAX_ERROR );
	}

	/**
	 * What sort of failure an error is.
	 *
	 * @param string $error  The transport's error, if there was one.
	 * @param int    $status HTTP status, if there was an answer.
	 * @return string timeout, refused, dns, tls, blocked, http, or other.
	 */
	public static function kind( $error, $status = 0 ) {
		$error = strtolower( (string) $error );

		if ( '' === $error ) {
			return $status > 0 ? 'http' : 'other';
		}

		if ( preg_match( '/curl error 28\b|timed out|timeout/', $error ) ) {
			return 'timeout';
		}

		if ( preg_match( '/curl error 6\b|could not resolve|resolve host|name or service not known|getaddrinfo/', $error ) ) {
			return 'dns';
		}

		if ( preg_match( '/curl error 7\b|connection refused|failed to connect|couldn\'t connect|could not connect/', $error ) ) {
			return 'refused';
		}

		if ( preg_match( '/curl error (35|51|58|60|77)\b|ssl|tls|certificate/', $error ) ) {
			return 'tls';
		}

		// What wp_safe_remote_request says of a private address or an odd port.
		if ( false !== strpos( $error, 'valid url was not provided' ) ) {
			return 'blocked';
		}

		return 'other';
	}

	/**
	 * The addresses a centre's name resolves to from here, up to three.
	 *
	 * @param string $central The centre's origin.
	 * @return string Comma-separated; empty when the name does not resolve.
	 */
	protected static function addresses( $central ) {
		$host = (string) wp_parse_url( $central, PHP_URL_HOST );
		$host = trim( $host, '[]' );

		if ( '' === $host ) {
			return '';
		}

		/**
		 * Filter the addresses a centre's name is said to resolve to, before
		 * they are looked up. Return an array of addresses to skip the lookup.
		 *
		 * @param array|null $addresses Null to look them up.
		 * @param string     $host      The centre's host name.
		 */
		$found = apply_filters( 'mailhouse_central_log_addresses', null, $host );

		if ( ! is_array( $found ) ) {
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				$found = array( $host );
			} else {
				// The transport has just looked the name up, so this is answered
				// from the resolver's cache rather than with another wait.
				$found = (array) gethostbynamel( $host );

				if ( ! $found && function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
					$found = wp_list_pluck( (array) @dns_get_record( $host, DNS_AAAA ), 'ipv6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		}

		$found = array_filter( array_map( 'strval', $found ), static function ( $ip ) {
			return false !== filter_var( $ip, FILTER_VALIDATE_IP );
		} );

		return implode( ', ', array_slice( array_values( array_unique( $found ) ), 0, 3 ) );
	}

	/**
	 * What to check, in plain words, for an entry that failed.
	 *
	 * @param array $entry Entry.
	 * @return string Empty when there is nothing useful to say.
	 */
	public static function hint( array $entry ) {
		$central = isset( $entry['central'] ) ? (string) $entry['central'] : '';
		$host    = (string) wp_parse_url( $central, PHP_URL_HOST );
		$port    = (int) wp_parse_url( $central, PHP_URL_PORT );
		$port    = $port ? $port : ( 0 === strpos( $central, 'http://' ) ? 80 : 443 );
		$ip      = isset( $entry['ip'] ) && '' !== $entry['ip'] ? (string) $entry['ip'] : __( 'no address found', 'mailhouse' );
		// The name and where it led, or the address alone when that is what was entered.
		/* translators: 1: host name, 2: IP addresses. */
		$where   = $host === $ip ? $host : sprintf( __( '%1$s (%2$s)', 'mailhouse' ), $host, $ip );
		$status  = isset( $entry['status'] ) ? (int) $entry['status'] : 0;
		$waited  = isset( $entry['timeout'] ) ? (int) $entry['timeout'] : 0;

		switch ( isset( $entry['kind'] ) ? $entry['kind'] : '' ) {
			case 'timeout':
				return sprintf(
					/* translators: 1: host name and its address, 2: seconds, 3: port number. */
					__( 'No answer from %1$s within %2$d seconds. Usually a firewall is dropping the connection without saying so: check that the centre’s server firewall allows incoming connections on port %3$d from this site’s server, and that this site’s host allows outgoing connections to it. If both do, check that the centre is running.', 'mailhouse' ),
					$where,
					$waited,
					$port
				);

			case 'refused':
				return sprintf(
					/* translators: 1: host name and its address, 2: port number. */
					__( '%1$s turned the connection away on port %2$d: nothing is listening there, or a firewall is rejecting it. Check that the centre’s web server is running on that port and that its firewall allows this site’s server.', 'mailhouse' ),
					$where,
					$port
				);

			case 'dns':
				return sprintf(
					/* translators: %s: host name. */
					__( 'This server could not look up %s. Check that the Central address is spelt correctly and that its DNS record exists. A name created in the last hour may not have reached this server yet.', 'mailhouse' ),
					$host
				);

			case 'tls':
				return sprintf(
					/* translators: %s: host name. */
					__( 'A secure connection to %s could not be made, or its certificate was not accepted. Check that the centre’s certificate is valid for that name and has not expired, and that this server’s certificate bundle is up to date.', 'mailhouse' ),
					$host
				);

			case 'blocked':
				return sprintf(
					/* translators: %s: host name and its address. */
					__( 'WordPress would not send the request: %s is a private or local address, or the port is not a usual one. A centre must be on a public address, on port 443.', 'mailhouse' ),
					$where
				);
		}

		if ( 401 === $status ) {
			return __( 'The centre did not accept this site’s signature or token. If it keeps happening, disconnect and connect again with a new token.', 'mailhouse' );
		}

		if ( 404 === $status ) {
			return __( 'Something answered at that address, but not as Mailhouse Central does. Check that the address is the dashboard’s.', 'mailhouse' );
		}

		if ( 429 === $status ) {
			return __( 'The centre asked this site to slow down. It tries again later by itself.', 'mailhouse' );
		}

		if ( $status >= 500 ) {
			return __( 'The centre, or a proxy in front of it, had a problem of its own. Its logs say what.', 'mailhouse' );
		}

		return '';
	}

	/**
	 * What was being tried, in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function action_label( array $entry ) {
		$scheduled = isset( $entry['trigger'] ) && 'scheduled' === $entry['trigger'];

		switch ( isset( $entry['action'] ) ? $entry['action'] : '' ) {
			case 'check':
				return __( 'Check: this site can reach the centre', 'mailhouse' );
			case 'register':
				return __( 'Connect (register)', 'mailhouse' );
			case 'heartbeat':
				return $scheduled ? __( 'Scheduled report', 'mailhouse' ) : __( 'Report', 'mailhouse' );
			case 'sync':
				return $scheduled ? __( 'Scheduled sync of changes', 'mailhouse' ) : __( 'Sync of changes', 'mailhouse' );
			case 'disconnect':
				return __( 'Disconnect', 'mailhouse' );
			case 'convert':
				return __( 'Convert tables to InnoDB', 'mailhouse' );
		}

		return '';
	}

	/**
	 * How it ended, in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function outcome_label( array $entry ) {
		switch ( isset( $entry['outcome'] ) ? $entry['outcome'] : '' ) {
			case 'connected':
				return __( 'Connected', 'mailhouse' );
			case 'disconnected':
				return __( 'Disconnected', 'mailhouse' );
			case 'recovered':
				return __( 'Working again', 'mailhouse' );
			case 'converted':
				return __( 'Converted', 'mailhouse' );
		}

		return __( 'Failed', 'mailhouse' );
	}

	/**
	 * The status, or what happened instead of one, in words.
	 *
	 * @param array $entry Entry.
	 * @return string
	 */
	public static function result_label( array $entry ) {
		$status = isset( $entry['status'] ) ? (int) $entry['status'] : 0;
		$error  = isset( $entry['error'] ) ? (string) $entry['error'] : '';

		if ( $status > 0 ) {
			/* translators: %d: HTTP status. */
			$http = sprintf( __( 'HTTP %d', 'mailhouse' ), $status );

			return '' === $error ? $http : $http . ' — ' . $error;
		}

		return $error;
	}

	/**
	 * The whole log as plain text, for a support request.
	 *
	 * @return string
	 */
	public static function text() {
		$entries = self::entries();
		$lines   = array(
			/* translators: 1: plugin version, 2: this site's address. */
			sprintf( __( 'Mailhouse %1$s connection log for %2$s', 'mailhouse' ), MAILHOUSE_VERSION, home_url() ),
			/* translators: %s: connection status. */
			sprintf( __( 'Connection status: %s', 'mailhouse' ), '' === Mailhouse_Central_Identity::status() ? __( 'not connected', 'mailhouse' ) : Mailhouse_Central_Identity::status() ),
			/* translators: %s: a date and time in UTC. */
			sprintf( __( 'Copied: %s', 'mailhouse' ), gmdate( 'Y-m-d H:i:s' ) . ' UTC' ),
			'',
		);

		if ( ! $entries ) {
			$lines[] = __( 'No connection events recorded.', 'mailhouse' );
		}

		foreach ( $entries as $entry ) {
			$count = isset( $entry['count'] ) ? (int) $entry['count'] : 1;
			$head  = gmdate( 'Y-m-d H:i:s', (int) $entry['time'] ) . ' UTC  ' . self::action_label( $entry ) . ': ' . self::outcome_label( $entry );

			if ( $count > 1 ) {
				/* translators: 1: number of times, 2: a date and time in UTC. */
				$head .= ' ' . sprintf( __( '(%1$s times since %2$s)', 'mailhouse' ), number_format_i18n( $count ), gmdate( 'Y-m-d H:i:s', (int) $entry['first'] ) . ' UTC' );
			}

			$lines[] = $head;

			if ( '' !== (string) $entry['central'] ) {
				$lines[] = '  ' . $entry['central'] . (string) $entry['path'];
			}

			$result = self::result_label( $entry );

			if ( '' !== $result ) {
				$lines[] = '  ' . $result;
			}

			$detail = array();

			if ( ! empty( $entry['ms'] ) ) {
				/* translators: %s: milliseconds. */
				$detail[] = sprintf( __( 'took %s ms', 'mailhouse' ), number_format_i18n( (int) $entry['ms'] ) );
			}

			if ( ! empty( $entry['ip'] ) ) {
				/* translators: %s: IP addresses. */
				$detail[] = sprintf( __( 'resolved to %s', 'mailhouse' ), $entry['ip'] );
			}

			if ( $detail ) {
				$lines[] = '  ' . implode( '; ', $detail );
			}

			$hint = 'failed' === $entry['outcome'] ? self::hint( $entry ) : '';

			if ( '' !== $hint ) {
				$lines[] = '  ' . $hint;
			}
		}

		return implode( "\n", $lines ) . "\n";
	}
}
