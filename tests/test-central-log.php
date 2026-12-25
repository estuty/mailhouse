<?php
/**
 * The connection log: what is written down when this site tries to reach
 * the centre and fails, connects, disconnects or reaches it again; that a
 * repeated failure is counted on one entry; that the number kept is capped;
 * that nothing secret or personal is kept; and the list, the copy and the
 * clear button on Settings > Central, connected or not.
 *
 * No centre is needed: every request is answered by a stand-in below.
 *
 * Usage: php tests/test-central-log.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';

$saved_settings = get_option( 'mailhouse_settings' );
$saved_central  = get_option( 'mailhouse_central', null );
$saved_log      = get_option( 'mailhouse_central_log', null );

const MHL_CENTRAL = 'https://central.example.test';
const MHL_WEBSITE = '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
const MHL_DOMAIN  = 'mhl.example.test';

/**
 * Remove the subscribers and outbox rows this file added.
 */
function mhl_clean() {
	global $wpdb;

	$subscribers = Mailhouse_Install::table( 'subscribers' );
	$outbox      = Mailhouse_Install::table( 'outbox' );

	// phpcs:disable WordPress.DB
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$subscribers} WHERE email LIKE %s", '%@' . MHL_DOMAIN ) );
	$wpdb->query( "DELETE FROM {$outbox}" );
	// phpcs:enable
}

// Put back even if this file dies half-way.
register_shutdown_function(
	static function () use ( $saved_settings, $saved_central, $saved_log ) {
		mhl_clean();
		update_option( 'mailhouse_settings', $saved_settings );

		foreach ( array( 'mailhouse_central' => $saved_central, 'mailhouse_central_log' => $saved_log ) as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value, false );
			}
		}
	}
);

add_filter( 'pre_wp_mail', '__return_true' );

/**
 * The stand-in centre.
 */
final class MHL_Centre {

	/** @var string How to answer: ok, timeout, refused, dns, 500, gone, suspended. */
	public static $mode = 'ok';

	/** @var string How to answer a registration: ok, or gone. */
	public static $register = 'ok';

	/** @var int Requests seen. */
	public static $requests = 0;

	/** @var int Milliseconds the timeout says it waited, so repeats differ. */
	public static $waited = 10002;

	/**
	 * A response in the shape WordPress's HTTP API returns.
	 */
	protected static function answer( $status, $body ) {
		$body['server_time'] = gmdate( 'Y-m-d\TH:i:s\Z' );

		return array(
			'headers'  => new WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'date' => gmdate( 'D, d M Y H:i:s' ) . ' GMT' ) ),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Catch a request and answer it.
	 */
	public static function handle( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, MHL_CENTRAL ) ) {
			return $pre;
		}

		++self::$requests;

		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		switch ( self::$mode ) {
			case 'timeout':
				return new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after ' . self::$waited . ' milliseconds' );
			case 'refused':
				return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to central.example.test port 443 after 3 ms: Connection refused' );
			case 'dns':
				return new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: central.example.test' );
		}

		if ( '/api/health' === $path ) {
			return self::answer( '500' === self::$mode ? 500 : 200, array( 'status' => 'ok' ) );
		}

		if ( '/api/v1/connector/register' === $path ) {
			if ( 'ok' !== self::$register ) {
				return self::answer( 410, array( 'code' => 'gone' ) );
			}

			$keypair = sodium_crypto_sign_keypair();

			return self::answer(
				201,
				array(
					'website_id'    => MHL_WEBSITE,
					'protocol'      => 1,
					'platform_keys' => array(
						array(
							'key_id'     => 'p-test',
							'public_key' => base64_encode( sodium_crypto_sign_publickey( $keypair ) ), // phpcs:ignore
							'status'     => 'active',
						),
					),
				)
			);
		}

		switch ( self::$mode ) {
			case '500':
				return self::answer( 500, array( 'code' => 'internal' ) );
			case 'gone':
				return self::answer( 410, array( 'code' => 'gone' ) );
			case 'suspended':
				return self::answer( 423, array( 'code' => 'website_suspended', 'reason' => 'key_revoked' ) );
		}

		if ( '/api/v1/connector/sync/events' === $path ) {
			$body = json_decode( (string) $args['body'], true );
			$last = end( $body['events'] );

			return self::answer( 200, array( 'accepted_through_seq' => (int) $last['seq'] ) );
		}

		if ( '/api/v1/connector/disconnect' === $path ) {
			return self::answer( 200, array( 'disconnected' => true ) );
		}

		return self::answer( 200, array( 'status' => 'connected', 'commands_pending' => 0 ) );
	}
}

add_filter( 'pre_http_request', array( 'MHL_Centre', 'handle' ), 10, 3 );

// A timed-out or refused centre's name, as this server would resolve it.
add_filter(
	'mailhouse_central_log_addresses',
	static function ( $found, $host ) {
		return 'central.example.test' === $host ? array( '203.0.113.7' ) : $found;
	},
	10,
	2
);

// The dev site is on plain http. A connected site is an https one.
add_filter(
	'home_url',
	static function ( $url, $path ) {
		return 'https://shop.example.test' . ( $path ? '/' . ltrim( $path, '/' ) : '' );
	},
	10,
	2
);

/**
 * Forget any connection, as a site that never had one.
 */
function mhl_forget() {
	delete_option( 'mailhouse_central' );
	Mailhouse_Settings::set(
		array(
			'central_connected'   => false,
			'central_private_key' => '',
		)
	);
	Mailhouse_Central_Identity::flush();
	Mailhouse_Central_Outbox::reset();
	MHL_Centre::$mode     = 'ok';
	MHL_Centre::$register = 'ok';
}

/**
 * A token in the shape the centre issues.
 */
function mhl_token() {
	return 'mhe_' . rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore
}

/**
 * The newest entry, or null.
 */
function mhl_newest() {
	$entries = Mailhouse_Central_Log::entries();

	return $entries ? $entries[0] : null;
}

/**
 * The option as stored, in one string, for looking for what must not be there.
 */
function mhl_stored() {
	global $wpdb;

	// phpcs:ignore WordPress.DB
	return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", Mailhouse_Central_Log::OPTION ) );
}

/**
 * Draw the Central tab.
 */
function mhl_render() {
	static $screen = null;

	if ( null === $screen ) {
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$screen = new Mailhouse_Central_Screen();
	}

	ob_start();
	$screen->render();

	return (string) ob_get_clean();
}

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );

mhl_clean();
mhl_forget();
Mailhouse_Central_Log::clear();

// ---------------------------------------------------------------------------
echo "\nA site that is not connected\n";

$html = mhl_render();
check( 'the Central tab has a connection log, even before connecting', false !== strpos( $html, 'id="mailhouse-central-log"' ) && false !== strpos( $html, 'Nothing recorded yet.' ) );
check( 'and no copy or clear button while there is nothing in it', false === strpos( $html, 'data-mailhouse-copy' ) && false === strpos( $html, 'mailhouse_central_log_clear' ) );

$checks = Mailhouse_Central_Screen::checklist();
check( 'drawing the checklist without an address asks nothing and writes nothing', 0 === MHL_Centre::$requests && array() === Mailhouse_Central_Log::entries() );

$checks = Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
check( 'a check that reaches the centre is not written down', 1 === MHL_Centre::$requests && array() === Mailhouse_Central_Log::entries() );

// The CookDiaries case.
MHL_Centre::$mode = 'timeout';
$checks           = Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
$entry            = mhl_newest();

check( 'a check that times out is written down', $entry && 'check' === $entry['action'] && 'failed' === $entry['outcome'], wp_json_encode( $entry ) );
check( 'with the time, the centre’s address and what was asked for', $entry && abs( $entry['time'] - time() ) < 5 && MHL_CENTRAL === $entry['central'] && '/api/health' === $entry['path'] );
check( 'with the error as the transport gave it', $entry && 'cURL error 28: Connection timed out after 10002 milliseconds' === $entry['error'] && 0 === $entry['status'] );
check( 'how long it took, and how long it was allowed', $entry && is_int( $entry['ms'] ) && $entry['ms'] >= 0 && 10 === $entry['timeout'] );
check( 'and the address the name resolved to', $entry && 'timeout' === $entry['kind'] && '203.0.113.7' === $entry['ip'] );

$hint = $entry ? Mailhouse_Central_Log::hint( $entry ) : '';
check( 'it says what to check, in words: the firewall, the port, the address', false !== strpos( $hint, 'firewall' ) && false !== strpos( $hint, 'port 443' ) && false !== strpos( $hint, '203.0.113.7' ) && false !== strpos( $hint, '10 seconds' ), $hint );
check( 'and is labelled as the checklist’s check', $entry && 'Check: this site can reach the centre' === Mailhouse_Central_Log::action_label( $entry ) );

// The same failure a minute later.
MHL_Centre::$waited = 10001;
Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
$entries = Mailhouse_Central_Log::entries();

check( 'the same failure again is counted on the same entry', 1 === count( $entries ) && 2 === $entries[0]['count'], wp_json_encode( $entries ) );
check( 'which keeps when it first happened, and shows the latest error', $entry && $entries[0]['first'] === $entry['first'] && false !== strpos( $entries[0]['error'], '10001' ) );

MHL_Centre::$mode = 'refused';
Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
$entries = Mailhouse_Central_Log::entries();

check( 'a different failure is a new entry, at the top', 2 === count( $entries ) && 'refused' === $entries[0]['kind'] && 'timeout' === $entries[1]['kind'] );
check( 'a refused connection also has the address, and what to check', '203.0.113.7' === $entries[0]['ip'] && false !== strpos( Mailhouse_Central_Log::hint( $entries[0] ), 'firewall' ) );

MHL_Centre::$mode = 'dns';
Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
$entry = mhl_newest();
check( 'a name that does not resolve: no address, and a word about DNS', 'dns' === $entry['kind'] && '' === $entry['ip'] && false !== strpos( Mailhouse_Central_Log::hint( $entry ), 'DNS' ) );

MHL_Centre::$mode = '500';
Mailhouse_Central_Screen::checklist( MHL_CENTRAL );
$entry = mhl_newest();
check( 'an answer that is not well: the status is kept', 500 === $entry['status'] && 'http' === $entry['kind'] && 0 === strpos( Mailhouse_Central_Log::result_label( $entry ), 'HTTP 500' ) );

MHL_Centre::$mode = 'ok';

$html = mhl_render();
check( 'the list is shown on a site that is not connected', false !== strpos( $html, 'class="widefat striped mailhouse-central-log"' ) && false !== strpos( $html, 'cURL error 28' ) && false !== strpos( $html, '203.0.113.7' ) );
check( 'newest first', strpos( $html, 'HTTP 500' ) < strpos( $html, 'cURL error 28' ) );
check( 'with the count of a repeated failure', false !== strpos( $html, '2 times since' ) );
check( 'and the explanation', false !== strpos( $html, 'firewall allows incoming connections' ) );

// ---------------------------------------------------------------------------
echo "\nConnecting\n";

Mailhouse_Central_Log::clear();

$token = mhl_token();
MHL_Centre::$register = 'gone';
$result = Mailhouse_Central_Identity::register( MHL_CENTRAL, $token );
$entry  = mhl_newest();

check( 'a refused registration is written down, with its status', is_wp_error( $result ) && $entry && 'register' === $entry['action'] && 'failed' === $entry['outcome'] && 410 === $entry['status'] && '/api/v1/connector/register' === $entry['path'], wp_json_encode( $entry ) );
check( 'and the reason in words', $entry && false !== strpos( $entry['error'], 'enrolment token is unknown' ) );
check( 'the token is not kept', false === strpos( mhl_stored(), $token ) && false === strpos( mhl_stored(), substr( $token, 4, 20 ) ) );

$result = Mailhouse_Central_Identity::register( MHL_CENTRAL, 'mhe_short' );
$entry  = mhl_newest();
check( 'a token that is not one is written down without its text, and without a request', is_wp_error( $result ) && 'register' === $entry['action'] && 0 === $entry['status'] && '' === $entry['path'] && MHL_CENTRAL === $entry['central'] && false === strpos( mhl_stored(), 'mhe_short' ) );

MHL_Centre::$mode = 'timeout';
MHL_Centre::$register = 'ok';
Mailhouse_Central_Identity::register( MHL_CENTRAL, mhl_token() );
$entry = mhl_newest();
check( 'a registration that times out has the address and what to check', 'register' === $entry['action'] && 'timeout' === $entry['kind'] && '203.0.113.7' === $entry['ip'] );

MHL_Centre::$mode = 'ok';
$before = count( Mailhouse_Central_Log::entries() );
$token  = mhl_token();
$result = Mailhouse_Central_Identity::register( MHL_CENTRAL, $token );
$entry  = mhl_newest();

check( 'a successful connect is written down', true === $result && 'register' === $entry['action'] && 'connected' === $entry['outcome'] && 201 === $entry['status'] && $before + 1 === count( Mailhouse_Central_Log::entries() ) );
check( 'with no token, key or signature anywhere in the log', false === strpos( mhl_stored(), $token ) && false === strpos( mhl_stored(), (string) Mailhouse_Central_Identity::private_key() ) && false === strpos( mhl_stored(), (string) Mailhouse_Central_Identity::get( 'public_key' ) ) );

$before = count( Mailhouse_Central_Log::entries() );
Mailhouse_Central_Identity::register( MHL_CENTRAL, mhl_token() );
check( 'trying to connect a site that is connected already is not an entry', $before === count( Mailhouse_Central_Log::entries() ) );

// ---------------------------------------------------------------------------
echo "\nReports\n";

Mailhouse_Central_Log::clear();

check( 'an accepted report is not written down', true === Mailhouse_Central::heartbeat() && true === Mailhouse_Central::heartbeat() && array() === Mailhouse_Central_Log::entries() );

$cron = static function () {
	return true;
};
add_filter( 'wp_doing_cron', $cron );

MHL_Centre::$mode = '500';
Mailhouse_Central::heartbeat();
Mailhouse_Central::heartbeat();
Mailhouse_Central::heartbeat();
$entries = Mailhouse_Central_Log::entries();

check( 'a failing scheduled report is one entry, counted', 1 === count( $entries ) && 3 === $entries[0]['count'] && 'heartbeat' === $entries[0]['action'] && 500 === $entries[0]['status'], wp_json_encode( $entries ) );
check( 'labelled as the scheduled report, at the address it went to', 'Scheduled report' === Mailhouse_Central_Log::action_label( $entries[0] ) && 'scheduled' === $entries[0]['trigger'] && '/api/v1/connector/heartbeat' === $entries[0]['path'] );
check( 'and for a status of the centre’s own, a word about its logs', false !== strpos( Mailhouse_Central_Log::hint( $entries[0] ), 'logs' ) );

MHL_Centre::$mode = 'ok';
Mailhouse_Central::heartbeat();
$entry = mhl_newest();
check( 'a report accepted after failures is written down as working again', 'heartbeat' === $entry['action'] && 'recovered' === $entry['outcome'] && false !== strpos( $entry['error'], '3 failed attempts' ), wp_json_encode( $entry ) );

Mailhouse_Central::heartbeat();
check( 'and the next accepted report is not', 2 === count( Mailhouse_Central_Log::entries() ) );

MHL_Centre::$mode = '500';
Mailhouse_Central::heartbeat();
$entries = Mailhouse_Central_Log::entries();
check( 'the same failure after a recovery is a new entry, not added to the old one', 3 === count( $entries ) && 1 === $entries[0]['count'] && 3 === $entries[2]['count'] );

MHL_Centre::$mode = 'suspended';
Mailhouse_Central::heartbeat();
$entry = mhl_newest();
check( 'a suspension is written down', 'heartbeat' === $entry['action'] && 'failed' === $entry['outcome'] && 423 === $entry['status'] && false !== strpos( $entry['error'], 'revoked' ) );

MHL_Centre::$mode = 'ok';
Mailhouse_Central::heartbeat();
$entry = mhl_newest();
check( 'and being let back in', 'recovered' === $entry['outcome'] && 'connected' === Mailhouse_Central_Identity::status() );

remove_filter( 'wp_doing_cron', $cron );

MHL_Centre::$mode = 'refused';
Mailhouse_Central::heartbeat();
$entry = mhl_newest();
check( 'a report made by hand that is refused: labelled so, with the address', 'Report' === Mailhouse_Central_Log::action_label( $entry ) && 'refused' === $entry['kind'] && '203.0.113.7' === $entry['ip'] && 15 === $entry['timeout'] );
MHL_Centre::$mode = 'ok';
Mailhouse_Central::heartbeat();


// ---------------------------------------------------------------------------
echo "\nSyncs\n";

Mailhouse_Central_Log::clear();
Mailhouse_Central_Identity::update(
	array(
		'push_next_at' => 0,
		'backfill'     => array(),
	)
);

Mailhouse_Subscribers::add(
	array(
		'email'       => 'reader-' . wp_rand( 1000, 9999 ) . '@' . MHL_DOMAIN,
		'status'      => 'subscribed',
		'source'      => 'form',
		'send_emails' => false,
	)
);

MHL_Centre::$mode = '500';
$push             = Mailhouse_Central_Sync::push();
$entry            = mhl_newest();

check( 'a sync the centre will not take is written down', '' !== $push['error'] && $entry && 'sync' === $entry['action'] && 'failed' === $entry['outcome'] && 500 === $entry['status'] && '/api/v1/connector/sync/events' === $entry['path'], wp_json_encode( $entry ) );
check( 'and the log has no subscriber in it', false === strpos( mhl_stored(), MHL_DOMAIN ) );

Mailhouse_Central_Identity::update( array( 'push_next_at' => 0 ) );
Mailhouse_Central_Sync::push();
check( 'the same again is counted', 1 === count( Mailhouse_Central_Log::entries() ) && 2 === mhl_newest()['count'] );

MHL_Centre::$mode = 'ok';
Mailhouse_Central_Identity::update( array( 'push_next_at' => 0 ) );
$push  = Mailhouse_Central_Sync::push();
$entry = mhl_newest();
check( 'a sync accepted after failures is written down as working again', $push['sent'] > 0 && 'sync' === $entry['action'] && 'recovered' === $entry['outcome'] && false !== strpos( $entry['error'], '2 failed attempts' ), wp_json_encode( $entry ) );

// A report and a sync failing in turn are each counted on their own entry.
Mailhouse_Central_Log::clear();
MHL_Centre::$mode = 'timeout';

for ( $i = 0; $i < 3; $i++ ) {
	Mailhouse_Subscribers::add(
		array(
			'email'       => 'turn-' . $i . '-' . wp_rand( 1000, 9999 ) . '@' . MHL_DOMAIN,
			'status'      => 'subscribed',
			'source'      => 'form',
			'send_emails' => false,
		)
	);
	Mailhouse_Central::heartbeat();
	Mailhouse_Central_Identity::update( array( 'push_next_at' => 0 ) );
	Mailhouse_Central_Sync::push();
}

$entries = Mailhouse_Central_Log::entries();
check( 'a report and a sync failing in turn: two entries, each counted three times', 2 === count( $entries ) && 3 === $entries[0]['count'] && 3 === $entries[1]['count'], wp_json_encode( wp_list_pluck( $entries, 'count', 'action' ) ) );

MHL_Centre::$mode = 'ok';
Mailhouse_Central::heartbeat();
Mailhouse_Central_Identity::update( array( 'push_next_at' => 0 ) );
Mailhouse_Central_Sync::push();

// ---------------------------------------------------------------------------
echo "\nThe Central tab while connected\n";

$html = mhl_render();
check( 'the list is shown on a connected site too', false !== strpos( $html, 'id="mailhouse-central-log"' ) && false !== strpos( $html, 'Working again' ) && false !== strpos( $html, 'value="mailhouse_central_disconnect"' ) );
check( 'with a box of text for support, and a button that copies it', 1 === preg_match( '/<textarea id="mailhouse-central-log-text"[^>]*readonly/', $html ) && false !== strpos( $html, 'data-mailhouse-copy="mailhouse-central-log-text"' ) );
check( 'and a clear button, with its own nonce', false !== strpos( $html, 'value="mailhouse_central_log_clear"' ) && 1 === preg_match( '/name="_wpnonce" value="' . preg_quote( wp_create_nonce( 'mailhouse_central_log_clear' ), '/' ) . '"/', $html ) );

$text = Mailhouse_Central_Log::text();
check( 'the text for support names the site, its status and each entry', false !== strpos( $text, 'https://shop.example.test' ) && false !== strpos( $text, 'Connection status: connected' ) && false !== strpos( $text, 'cURL error 28' ) && false !== strpos( $text, 'resolved to 203.0.113.7' ) && false !== strpos( $text, '(3 times since' ) );
check( 'and carries no key', false === strpos( $text, (string) Mailhouse_Central_Identity::private_key() ) );

wp_set_current_user( 0 );
check( 'someone who may not manage the plugin is shown nothing', '' === mhl_render() );
wp_set_current_user( (int) $admins[0] );

// ---------------------------------------------------------------------------
echo "\nClearing\n";

/**
 * Thrown in place of wp_die() and of the redirect that ends an action.
 */
final class MHL_Stop extends Exception {}

$die = static function () {
	return static function ( $message ) {
		throw new MHL_Stop( is_string( $message ) ? $message : 'died' );
	};
};
add_filter( 'wp_die_handler', $die );
add_filter( 'wp_die_ajax_handler', $die );
$redirect = static function ( $location ) {
	throw new MHL_Stop( 'redirect:' . $location );
};
add_filter( 'wp_redirect', $redirect );

/**
 * Run the clear action, and say how it ended.
 */
function mhl_clear_action() {
	try {
		do_action( 'admin_post_mailhouse_central_log_clear' );
	} catch ( MHL_Stop $stop ) {
		return $stop->getMessage();
	}

	return 'returned';
}

$count = count( Mailhouse_Central_Log::entries() );

$_REQUEST = array();
$_POST    = array();
$outcome  = mhl_clear_action();
check( 'clearing without a nonce is refused, and clears nothing', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && $count === count( Mailhouse_Central_Log::entries() ), $outcome );

$_REQUEST['_wpnonce'] = wp_create_nonce( 'mailhouse_central_disconnect' );
$outcome              = mhl_clear_action();
check( 'or with another action’s nonce', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && $count === count( Mailhouse_Central_Log::entries() ), $outcome );

$editor = wp_insert_user(
	array(
		'user_login' => 'mhl-editor-' . wp_rand( 1000, 9999 ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
wp_set_current_user( $editor );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'mailhouse_central_log_clear' );
$outcome              = mhl_clear_action();
check( 'someone who may not manage the plugin cannot clear it', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && $count === count( Mailhouse_Central_Log::entries() ), $outcome );
wp_set_current_user( (int) $admins[0] );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );

$_REQUEST['_wpnonce'] = wp_create_nonce( 'mailhouse_central_log_clear' );
$outcome              = mhl_clear_action();
// Where to: the tab, though wp_safe_redirect() sends this test to wp-admin/
// instead, since home_url() is filtered to another host above.
check( 'an administrator with the nonce clears it, and is sent on', 0 === strpos( $outcome, 'redirect:' ) && array() === Mailhouse_Central_Log::entries() && false === get_option( Mailhouse_Central_Log::OPTION ), $outcome );
check( 'and the connection is not touched', 'connected' === Mailhouse_Central_Identity::status() );
$_REQUEST = array();
delete_transient( Mailhouse_Central_Screen::NOTICE . get_current_user_id() );

remove_filter( 'wp_redirect', $redirect );

// ---------------------------------------------------------------------------
echo "\nDisconnecting\n";

Mailhouse_Central_Identity::disconnect();
$entry = mhl_newest();
check( 'a disconnect is written down, saying the centre was told', 'disconnect' === $entry['action'] && 'disconnected' === $entry['outcome'] && 200 === $entry['status'] && false !== strpos( $entry['error'], 'centre was told' ) && MHL_CENTRAL === $entry['central'] );
check( 'and the log outlives the connection', '' === Mailhouse_Central_Identity::status() && 1 === count( Mailhouse_Central_Log::entries() ) );

mhl_forget();
Mailhouse_Central_Identity::register( MHL_CENTRAL, mhl_token() );
MHL_Centre::$mode = 'timeout';
Mailhouse_Central_Identity::disconnect();
$entry = mhl_newest();
check( 'a disconnect the centre could not be told of says so, and why', 'disconnected' === $entry['outcome'] && false !== strpos( $entry['error'], 'could not be told' ) && false !== strpos( $entry['error'], 'cURL error 28' ) );
MHL_Centre::$mode = 'ok';

// ---------------------------------------------------------------------------
echo "\nWhat is kept, and how much\n";

$secret = 'pw-' . wp_generate_password( 24, false );
Mailhouse_Settings::set( array( 'smtp_pass' => $secret ) );

$signature = base64_encode( random_bytes( 64 ) ); // phpcs:ignore
$hex       = bin2hex( random_bytes( 32 ) );
$dirty     = 'Refused mhe_' . str_repeat( 'Ab1_', 11 ) . ' for jane.doe@example.com, sig ' . $signature . ' key ' . $hex . ' pass ' . $secret . ' at https://example.test/mailhouse/unsubscribe/' . md5( 'x' ) . ' <b>bold</b>';
$clean     = Mailhouse_Central_Log::clean( $dirty );

check( 'an enrolment token is taken out', false === strpos( $clean, 'mhe_' ) );
check( 'an email address is taken out', false === strpos( $clean, 'jane.doe' ) && false === strpos( $clean, '@example.com' ) );
check( 'a signature and a hex key are taken out', false === strpos( $clean, substr( $signature, 0, 30 ) ) && false === strpos( $clean, substr( $hex, 0, 30 ) ) );
check( 'a credential the site has saved is taken out (Mailhouse_Log::redact)', false === strpos( $clean, $secret ) );
check( 'a subscriber’s key in a link is taken out (Mailhouse_Log::redact)', false === strpos( $clean, md5( 'x' ) ) );
check( 'markup is taken out', false === strpos( $clean, '<b>' ) );
check( 'what helps is left: the words, a path, a cURL error', 'cURL error 28: Connection timed out after 10002 milliseconds' === Mailhouse_Central_Log::clean( 'cURL error 28: Connection timed out after 10002 milliseconds' ) && false !== strpos( Mailhouse_Central_Log::clean( 'Failed at /api/v1/connector/sync/events (status 500)' ), '/api/v1/connector/sync/events' ) );
check( 'and a long error is cut short', Mailhouse_Central_Log::MAX_ERROR === strlen( Mailhouse_Central_Log::clean( str_repeat( 'word ', 200 ) ) ) );

Mailhouse_Settings::set( array( 'smtp_pass' => '' ) );

// wp_safe_remote_request() says "A valid URL was not provided." both of a
// name that does not resolve and of one that resolves to a private address.
Mailhouse_Central_Log::clear();
Mailhouse_Central_Log::failure( 'check', '', array( 'central' => MHL_CENTRAL, 'path' => '/api/health', 'error' => 'A valid URL was not provided.' ) );
$entry = mhl_newest();
check( 'a refused request to a name that resolves is put down to the address, which is shown', 'blocked' === $entry['kind'] && '203.0.113.7' === $entry['ip'] && false !== strpos( Mailhouse_Central_Log::hint( $entry ), 'private or local address' ) );
Mailhouse_Central_Log::failure( 'check', '', array( 'central' => 'https://nowhere.invalid', 'path' => '/api/health', 'error' => 'A valid URL was not provided.' ) );
$entry = mhl_newest();
check( 'and one to a name that does not resolve, to DNS', 'dns' === $entry['kind'] && '' === $entry['ip'] && false !== strpos( Mailhouse_Central_Log::hint( $entry ), 'DNS record' ) );
check( 'an address entered as an IP is not given twice in what to check', false === strpos( Mailhouse_Central_Log::hint( array( 'kind' => 'timeout', 'central' => 'https://192.0.2.1', 'ip' => '192.0.2.1', 'timeout' => 8 ) ), '(192.0.2.1)' ) );

Mailhouse_Central_Log::clear();

for ( $i = 1; $i <= Mailhouse_Central_Log::MAX + 10; $i++ ) {
	Mailhouse_Central_Log::failure( 'check', 'Failure number ' . str_repeat( 'x', $i ), array( 'central' => MHL_CENTRAL ) );
}

$entries = Mailhouse_Central_Log::entries();
check( 'only the newest ' . Mailhouse_Central_Log::MAX . ' are kept', Mailhouse_Central_Log::MAX === count( $entries ) && false !== strpos( $entries[0]['error'], str_repeat( 'x', Mailhouse_Central_Log::MAX + 10 ) ) && false !== strpos( end( $entries )['error'], 'number ' . str_repeat( 'x', 11 ) ) );
check( 'in an option that is not loaded on every request', 'off' === wp_load_alloptions() ? false : ! array_key_exists( Mailhouse_Central_Log::OPTION, wp_load_alloptions() ) );

Mailhouse_Central_Log::failure( 'nonsense', 'x' );
check( 'an action it does not know is not written down', MHL_CENTRAL === mhl_newest()['central'] && 'check' === mhl_newest()['action'] );

$uninstall = (string) file_get_contents( MAILHOUSE_PATH . 'uninstall.php' ); // phpcs:ignore
check( 'uninstalling removes the connection log with the plugin’s other data', false !== strpos( $uninstall, "delete_option( 'mailhouse_central_log' );" ) );

$log_class = (string) file_get_contents( MAILHOUSE_PATH . 'includes/mail/class-mailhouse-log.php' ); // phpcs:ignore
check( 'and it is not the Email log: nothing of it goes in that table', false === strpos( $log_class, 'mailhouse_central_log' ) && 0 === (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM ' . Mailhouse_Log::table() . ' WHERE error LIKE %s', '%central.example.test%' ) ) ); // phpcs:ignore WordPress.DB

Mailhouse_Central_Log::clear();
mhl_forget();

mailhouse_test_results();
