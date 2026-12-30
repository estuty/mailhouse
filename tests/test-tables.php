<?php
/**
 * Converting the plugin's tables to InnoDB from Settings > Central.
 *
 * Starts from every one of the plugin's tables as MyISAM with rows in it,
 * and checks: that the button is offered beside the failing check, with a
 * nonce and a reminder to back up; that only an administrator with the
 * nonce can use it; that it will not start while mail is being sent, nor on
 * a server without InnoDB, nor while another conversion is running; that
 * the queue does not start while it runs; that every table ends up InnoDB
 * with the same rows; that no other table is touched; that a table that
 * fails is named, left as it was, and the rest converted, and that pressing
 * again finishes the job; that a slow site's conversion is carried over
 * several requests; that the result is in the connection log; and that a
 * new install creates InnoDB tables on a server whose default is MyISAM.
 *
 * It changes this site's own tables and puts them back as InnoDB at the
 * end, whatever happens.
 *
 * Usage: php tests/test-tables.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';

global $wpdb;

const MHT_DOMAIN   = 'mht.example.test';
const MHT_CAMPAIGN = 990001;
const MHT_ROWS     = 1500;

$saved_settings  = get_option( 'mailhouse_settings' );
$saved_central   = get_option( 'mailhouse_central', null );
$decoy_ours      = $wpdb->prefix . 'mailhouse_zz_decoy';
$decoy_other     = $wpdb->prefix . 'mht_other_plugin';
$parked          = array();

/**
 * A table's engine, from the database.
 */
function mht_engine( $table ) {
	global $wpdb;

	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ); // phpcs:ignore WordPress.DB
}

/**
 * Every plugin table's engine, by short name.
 */
function mht_engines() {
	$engines = array();

	foreach ( Mailhouse_Install::TABLES as $name ) {
		$engines[ $name ] = mht_engine( Mailhouse_Install::table( $name ) );
	}

	return $engines;
}

/**
 * Turn the plugin's tables, or some of them, into MyISAM.
 */
function mht_myisam( $names = null ) {
	global $wpdb;

	foreach ( null === $names ? Mailhouse_Install::TABLES : $names as $name ) {
		$wpdb->query( 'ALTER TABLE ' . Mailhouse_Install::table( $name ) . ' ENGINE=MyISAM' ); // phpcs:ignore WordPress.DB
	}
}

/**
 * Row counts, and a fingerprint of what the test's own rows hold.
 */
function mht_snapshot() {
	global $wpdb;

	$counts = array();

	foreach ( Mailhouse_Install::TABLES as $name ) {
		$counts[ $name ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Mailhouse_Install::table( $name ) ); // phpcs:ignore WordPress.DB
	}

	$subscribers = Mailhouse_Install::table( 'subscribers' );
	$queue       = Mailhouse_Install::table( 'queue' );
	$log         = Mailhouse_Install::table( 'log' );

	// phpcs:disable WordPress.DB
	$data = md5(
		wp_json_encode(
			array(
				$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$subscribers} WHERE email LIKE %s ORDER BY id", '%@' . MHT_DOMAIN ), ARRAY_A ),
				$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$queue} WHERE campaign_id = %d ORDER BY id", MHT_CAMPAIGN ), ARRAY_A ),
				$wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$log} WHERE campaign_id = %d ORDER BY id", MHT_CAMPAIGN ), ARRAY_A ),
			)
		)
	);
	// phpcs:enable

	return array( $counts, $data );
}

/**
 * Remove the rows this file added.
 */
function mht_clean() {
	global $wpdb;

	$t = array();

	foreach ( Mailhouse_Install::TABLES as $name ) {
		$t[ $name ] = Mailhouse_Install::table( $name );
	}

	// phpcs:disable WordPress.DB
	$wpdb->query( "DELETE p FROM {$t['subscriber_tags']} p JOIN {$t['subscribers']} s ON s.id = p.subscriber_id WHERE s.email LIKE '%@" . MHT_DOMAIN . "'" );
	$wpdb->query( "DELETE FROM {$t['subscribers']} WHERE email LIKE '%@" . MHT_DOMAIN . "'" );
	$wpdb->query( "DELETE FROM {$t['tags']} WHERE slug LIKE 'mht-%'" );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['queue']} WHERE campaign_id IN ( %d, %d )", MHT_CAMPAIGN, MHT_CAMPAIGN + 1 ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['log']} WHERE campaign_id = %d", MHT_CAMPAIGN ) );
	$wpdb->query( "DELETE FROM {$t['outbox']} WHERE type = 'mht.test'" );
	$wpdb->query( "DELETE FROM {$t['inbox']} WHERE type = 'mht.test'" );
	$wpdb->query( "DELETE FROM {$t['remote_campaigns']} WHERE name = 'mht test'" );
	$wpdb->query( "DELETE FROM {$t['list_recipients']} WHERE email = 'mht@" . MHT_DOMAIN . "'" );
	// phpcs:enable
}

// Put everything back even if this file dies half-way: the other suites
// expect InnoDB tables.
register_shutdown_function(
	static function () use ( $saved_settings, $saved_central, $decoy_ours, $decoy_other, &$parked ) {
		global $wpdb;

		$wpdb->query( 'UNLOCK TABLES' ); // phpcs:ignore WordPress.DB

		$tags = Mailhouse_Install::table( 'tags' );
		$key  = $wpdb->get_results( "SHOW KEYS FROM {$tags} WHERE Key_name = 'PRIMARY'" ); // phpcs:ignore WordPress.DB

		if ( count( (array) $key ) > 1 ) {
			$wpdb->query( "ALTER TABLE {$tags} DROP PRIMARY KEY, ADD PRIMARY KEY (id)" ); // phpcs:ignore WordPress.DB
		}

		mht_clean();

		foreach ( Mailhouse_Install::TABLES as $name ) {
			$wpdb->query( 'ALTER TABLE ' . Mailhouse_Install::table( $name ) . ' ENGINE=InnoDB' ); // phpcs:ignore WordPress.DB
		}

		$wpdb->query( "DROP TABLE IF EXISTS {$decoy_ours}, {$decoy_other}" ); // phpcs:ignore WordPress.DB

		if ( $parked ) {
			$queue = Mailhouse_Install::table( 'queue' );
			$wpdb->query( "UPDATE {$queue} SET status = 'pending' WHERE id IN ( " . implode( ',', array_map( 'intval', $parked ) ) . ' )' ); // phpcs:ignore WordPress.DB
		}

		delete_option( Mailhouse_Tables::CONVERTING );
		delete_transient( 'mailhouse_queue_lock' );
		update_option( 'mailhouse_settings', $saved_settings );

		if ( null === $saved_central ) {
			delete_option( 'mailhouse_central' );
		} else {
			update_option( 'mailhouse_central', $saved_central, false );
		}
	}
);

add_filter( 'pre_wp_mail', '__return_true' );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( (int) $admins[0] );

// Whatever the site already had due in its queue is set aside, so that only
// this file's rows decide whether mail is being sent.
$queue_table = Mailhouse_Install::table( 'queue' );
$parked      = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$queue_table} WHERE status = 'pending' AND scheduled_at <= %s", mailhouse_now() ) ) ); // phpcs:ignore WordPress.DB

if ( $parked ) {
	$wpdb->query( "UPDATE {$queue_table} SET status = 'paused' WHERE id IN ( " . implode( ',', $parked ) . ' )' ); // phpcs:ignore WordPress.DB
}

delete_transient( 'mailhouse_queue_lock' );
delete_option( 'mailhouse_central' );
Mailhouse_Central_Identity::flush();
mht_clean();

// ---------------------------------------------------------------------------
echo "Which tables\n";

check( 'the plugin knows all nine of its tables, inbox, remote_campaigns and list_recipients among them', array( 'subscribers', 'tags', 'subscriber_tags', 'queue', 'log', 'outbox', 'inbox', 'remote_campaigns', 'list_recipients' ) === Mailhouse_Install::TABLES );
check( 'and uninstalling still drops every one of them', array() === array_diff( Mailhouse_Install::TABLES, array( 'list_recipients', 'remote_campaigns', 'inbox', 'outbox', 'log', 'queue', 'subscriber_tags', 'tags', 'subscribers' ) ) );

$status = Mailhouse_Tables::status();
check( 'each is found under this site’s own table prefix', array_keys( $status ) === Mailhouse_Install::TABLES && $wpdb->prefix . 'mailhouse_remote_campaigns' === $status['remote_campaigns']['table'] );
check( 'and they all start as InnoDB on this server', array( 'InnoDB' ) === array_values( array_unique( mht_engines() ) ), wp_json_encode( mht_engines() ) );
check( 'the check passes', 'InnoDB' === Mailhouse_Central_Identity::db_engine() );

foreach ( array( 'inbox', 'remote_campaigns' ) as $name ) {
	mht_myisam( array( $name ) );
	Mailhouse_Central_Identity::flush();
	check( "the check now looks at {$name} too, which it did not before", 'MyISAM' === Mailhouse_Central_Identity::db_engine() );
	$wpdb->query( 'ALTER TABLE ' . Mailhouse_Install::table( $name ) . ' ENGINE=InnoDB' ); // phpcs:ignore WordPress.DB
}

check( 'the server says it offers InnoDB', true === Mailhouse_Tables::innodb_available() );
check( 'so new tables are created as InnoDB', ' ENGINE=InnoDB' === Mailhouse_Tables::create_options() );

// ---------------------------------------------------------------------------
echo "\nA new install on a server whose default is MyISAM\n";

$inbox = Mailhouse_Install::table( 'inbox' );
$aside = $wpdb->prefix . 'mht_inbox_aside';
$wpdb->query( "RENAME TABLE {$inbox} TO {$aside}" ); // phpcs:ignore WordPress.DB
$wpdb->query( 'SET SESSION default_storage_engine = MyISAM' ); // phpcs:ignore WordPress.DB
check( 'this connection now makes MyISAM tables unless told otherwise', 'MyISAM' === $wpdb->get_var( 'SELECT @@SESSION.default_storage_engine' ) ); // phpcs:ignore WordPress.DB

Mailhouse_Install::install( true );
check( 'the installer creates the missing table as InnoDB regardless', 'InnoDB' === mht_engine( $inbox ), mht_engine( $inbox ) );
check( 'and leaves the engine of the tables that were there alone', array( 'InnoDB' ) === array_values( array_unique( mht_engines() ) ) );

$wpdb->query( "DROP TABLE {$inbox}" ); // phpcs:ignore WordPress.DB
add_filter( 'mailhouse_innodb_available', '__return_false' );
check( 'where the server has no InnoDB, no engine is asked for', '' === Mailhouse_Tables::create_options() );
Mailhouse_Install::install( true );
check( 'and the table takes the server’s default instead of failing', 'MyISAM' === mht_engine( $inbox ), mht_engine( $inbox ) );
remove_filter( 'mailhouse_innodb_available', '__return_false' );

$wpdb->query( "DROP TABLE {$inbox}" ); // phpcs:ignore WordPress.DB
$wpdb->query( "RENAME TABLE {$aside} TO {$inbox}" ); // phpcs:ignore WordPress.DB
$wpdb->query( 'SET SESSION default_storage_engine = InnoDB' ); // phpcs:ignore WordPress.DB
check( 'the site’s own inbox table is back', 'InnoDB' === mht_engine( $inbox ) );

// ---------------------------------------------------------------------------
echo "\nStarting from MyISAM tables with data in them\n";

$t = array();

foreach ( Mailhouse_Install::TABLES as $name ) {
	$t[ $name ] = Mailhouse_Install::table( $name );
}

$now    = mailhouse_now();
$values = array();

for ( $i = 1; $i <= MHT_ROWS; $i++ ) {
	$values[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s)', "person{$i}@" . MHT_DOMAIN, "Person {$i}", 'Tést ' . ( $i % 7 ), 0 === $i % 9 ? 'unsubscribed' : 'subscribed', 'mht', md5( "m{$i}" ), $now, $now );
}

// phpcs:disable WordPress.DB
foreach ( array_chunk( $values, 500 ) as $chunk ) {
	$wpdb->query( "INSERT INTO {$t['subscribers']} (email, first_name, last_name, status, source, manage_key, created_at, updated_at) VALUES " . implode( ',', $chunk ) );
}

$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['tags']} (name, slug, created_at) VALUES ('MHT one', 'mht-one', %s), ('MHT two', 'mht-two', %s)", $now, $now ) );
$tag = (int) $wpdb->get_var( "SELECT id FROM {$t['tags']} WHERE slug = 'mht-one'" );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['subscriber_tags']} (subscriber_id, tag_id, added_at) SELECT id, %d, %s FROM {$t['subscribers']} WHERE email LIKE %s", $tag, $now, '%@' . MHT_DOMAIN ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['queue']} (campaign_id, subscriber_id, email, status, scheduled_at, sent_at) SELECT %d, id, email, 'sent', %s, %s FROM {$t['subscribers']} WHERE email LIKE %s", MHT_CAMPAIGN, $now, $now, '%@' . MHT_DOMAIN ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['log']} (created_at, status, mailer, to_email, subject, body, campaign_id) SELECT %s, 'sent', 'mht', email, 'MHT issue', REPEAT('body ', 200), %d FROM {$t['subscribers']} WHERE email LIKE %s", $now, MHT_CAMPAIGN, '%@' . MHT_DOMAIN ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['outbox']} (event_id, type, payload, occurred_at) VALUES (%s, 'mht.test', '{}', %s)", wp_generate_uuid4(), $now ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['inbox']} (command_id, type, received_at) VALUES (%s, 'mht.test', %s)", wp_generate_uuid4(), $now ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['remote_campaigns']} (execution_id, campaign_id, name, subject, preheader, body_html, body_text, content_hash, recipients_hash, fields, start_at, deadline_at, state, unknown, created_at, updated_at) VALUES (%s, %s, 'mht test', 'S', '', '<p>x</p>', 'x', %s, %s, '[]', %s, %s, 'completed', '[]', %s, %s)", wp_generate_uuid4(), wp_generate_uuid4(), str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), $now, $now, $now, $now ) );
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['list_recipients']} (remote_id, job_id, email, created_at) VALUES (0, %s, %s, %s)", wp_generate_uuid4(), 'mht@' . MHT_DOMAIN, $now ) );

// Two tables that are not Mailhouse's, both MyISAM: one whose name even
// starts like Mailhouse's.
$wpdb->query( "CREATE TABLE {$decoy_ours} (id int NOT NULL PRIMARY KEY) ENGINE=MyISAM" );
$wpdb->query( "CREATE TABLE {$decoy_other} (id int NOT NULL PRIMARY KEY) ENGINE=MyISAM" );
$wpdb->query( "INSERT INTO {$decoy_other} VALUES (1), (2)" );
// phpcs:enable

$options_engine = mht_engine( $wpdb->options );

mht_myisam();
Mailhouse_Central_Identity::flush();
list( $counts_before, $data_before ) = mht_snapshot();

check( 'every plugin table is now MyISAM', array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), wp_json_encode( mht_engines() ) );
check( 'and each has rows in it', ! in_array( 0, $counts_before, true ), wp_json_encode( $counts_before ) );
check( 'the check fails, naming the engine', 'MyISAM' === Mailhouse_Central_Identity::db_engine() );

$checks = Mailhouse_Central_Screen::checklist();
$engine = null;

foreach ( $checks as $item ) {
	if ( false !== strpos( $item['label'], 'InnoDB' ) ) {
		$engine = $item;
	}
}

check( 'the InnoDB check fails and blocks connecting', $engine && false === $engine['ok'] && $engine['blocking'] );
check( 'it names each table and its engine', $engine && false !== strpos( $engine['detail'], $t['inbox'] . ' (MyISAM)' ) && false !== strpos( $engine['detail'], $t['remote_campaigns'] . ' (MyISAM)' ) && 9 === substr_count( $engine['detail'], '(MyISAM)' ), $engine ? $engine['detail'] : '' );
check( 'and no longer sends anybody to phpMyAdmin', $engine && false === stripos( $engine['detail'], 'ALTER TABLE' ) );
check( 'and offers to fix it', $engine && 'convert' === $engine['fix'] );

/**
 * Settings > Central, as an administrator sees it.
 */
function mht_render() {
	$screen = new Mailhouse_Central_Screen();

	ob_start();
	$screen->render();

	return (string) ob_get_clean();
}

$html = mht_render();
$row  = preg_match( '#<tr><td[^>]*><strong>No</strong></td><td>The plugin’s database tables use InnoDB.*?</tr>#s', $html, $m ) ? $m[0] : '';
check( 'a Convert tables button sits beside the failing check', '' !== $row && false !== strpos( $row, 'value="mailhouse_central_convert"' ) && false !== strpos( $row, 'value="Convert tables"' ), substr( $html, 0, 300 ) );
check( 'in its own form, with its own nonce', 1 === preg_match( '/name="_wpnonce" value="' . preg_quote( wp_create_nonce( 'mailhouse_central_convert' ), '/' ) . '"/', $row ) );
check( 'with one sentence on what it does and a reminder to back up', false !== strpos( $row, 'switches these 9 Mailhouse tables to InnoDB' ) && false !== strpos( $row, 'no other table in the database is touched' ) && false !== strpos( $row, 'Take a backup of the site first.' ) );
check( 'and asks once more before it starts', false !== strpos( $row, 'return confirm(' ) && false !== strpos( $row, 'taken a backup' ) );
check( 'it is not disabled', false === strpos( $row, 'disabled' ) );
check( 'the form is not inside the connect form', 1 === preg_match( '#mailhouse_central_convert.*?</form>.*?<form[^>]*>\s*<input type="hidden" name="action" value="mailhouse_central_connect"#s', $html ) );

// ---------------------------------------------------------------------------
echo "\nWho may press it\n";

/**
 * Thrown in place of wp_die() and of the redirect that ends an action.
 */
final class MHT_Stop extends Exception {}

$die = static function () {
	return static function ( $message ) {
		throw new MHT_Stop( is_string( $message ) ? $message : 'died' );
	};
};
add_filter( 'wp_die_handler', $die );
add_filter( 'wp_die_ajax_handler', $die );
add_filter(
	'wp_redirect',
	static function ( $location ) {
		throw new MHT_Stop( 'redirect:' . $location );
	}
);

/**
 * Press the button (or follow a redirect back to it), and say how it ended.
 *
 * @param array $get Query arguments, for a continuation.
 */
function mht_press( $nonce = 'mailhouse_central_convert', $get = array() ) {
	$_GET     = $get;
	$_POST    = array();
	$_REQUEST = array_merge( $get, null === $nonce ? array() : array( '_wpnonce' => wp_create_nonce( $nonce ) ) );

	try {
		do_action( 'admin_post_mailhouse_central_convert' );
	} catch ( MHT_Stop $stop ) {
		return $stop->getMessage();
	} finally {
		$_GET     = array();
		$_REQUEST = array();
	}

	return 'returned';
}

/**
 * The notice left for the next page view, taken.
 */
function mht_notice() {
	$key    = Mailhouse_Central_Screen::NOTICE . get_current_user_id();
	$notice = get_transient( $key );
	delete_transient( $key );

	return is_array( $notice ) ? $notice : array(
		'type'    => '',
		'message' => '',
	);
}

/**
 * The connection log's newest entry.
 */
function mht_logged() {
	$entries = Mailhouse_Central_Log::entries();

	return $entries ? $entries[0] : array();
}

Mailhouse_Central_Log::clear();

$outcome = mht_press( null );
check( 'without a nonce it is refused, and nothing is converted', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), $outcome );

$outcome = mht_press( 'mailhouse_central_log_clear' );
check( 'with another action’s nonce too', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), $outcome );

$editor = wp_insert_user(
	array(
		'user_login' => 'mht-editor-' . wp_rand( 1000, 9999 ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	)
);
wp_set_current_user( $editor );
$outcome = mht_press();
check( 'someone who may not manage the plugin cannot convert', 'returned' !== $outcome && 0 !== strpos( $outcome, 'redirect:' ) && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), $outcome );
check( 'and is not shown the button', false === strpos( mht_render(), 'mailhouse_central_convert' ) );
wp_set_current_user( (int) $admins[0] );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $editor );
check( 'none of that is in the connection log', array() === Mailhouse_Central_Log::entries() );

// ---------------------------------------------------------------------------
echo "\nNot while mail is being sent\n";

// phpcs:disable WordPress.DB
$wpdb->query( $wpdb->prepare( "INSERT INTO {$t['queue']} (campaign_id, subscriber_id, email, status, scheduled_at) VALUES (%d, 1, %s, 'pending', %s)", MHT_CAMPAIGN + 1, 'due@' . MHT_DOMAIN, gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
// phpcs:enable
check( 'a message due in the queue counts as a newsletter being sent', false !== strpos( Mailhouse_Tables::sending(), '1 message is waiting' ) );
check( 'the button says so, and is disabled', 1 === preg_match( '#value="Convert tables"[^>]*disabled#', mht_render() ) && false !== strpos( mht_render(), 'Not now: a newsletter is being sent' ) );

$outcome = mht_press();
$notice  = mht_notice();
check( 'pressed anyway, it does not start', 0 === strpos( $outcome, 'redirect:' ) && 'error' === $notice['type'] && false !== strpos( $notice['message'], 'A newsletter is being sent' ) && false !== strpos( $notice['message'], 'Nothing was changed' ), $notice['message'] );
check( 'every table is still MyISAM', array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ) );
check( 'and the queue is not held up by it', ! Mailhouse_Tables::converting() );
$entry = mht_logged();
check( 'the refusal is in the connection log', isset( $entry['action'] ) && 'convert' === $entry['action'] && 'failed' === $entry['outcome'] && 0 === strpos( $entry['error'], 'Not started.' ) && 'Convert tables to InnoDB' === Mailhouse_Central_Log::action_label( $entry ) );

$wpdb->query( $wpdb->prepare( "UPDATE {$t['queue']} SET status = 'sending' WHERE campaign_id = %d", MHT_CAMPAIGN + 1 ) ); // phpcs:ignore WordPress.DB
check( 'so does a message claimed by a batch', '' !== Mailhouse_Tables::sending() );
$wpdb->query( $wpdb->prepare( "UPDATE {$t['queue']} SET status = 'pending', scheduled_at = %s WHERE campaign_id = %d", gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ), MHT_CAMPAIGN + 1 ) ); // phpcs:ignore WordPress.DB
check( 'but not one scheduled for tomorrow', '' === Mailhouse_Tables::sending() );

set_transient( 'mailhouse_queue_lock', 1, MINUTE_IN_SECONDS );
check( 'a batch in progress counts too', false !== strpos( Mailhouse_Tables::sending(), 'being sent right now' ) );
$outcome = mht_press();
$notice  = mht_notice();
check( 'and stops it as well', 'error' === $notice['type'] && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ) );
delete_transient( 'mailhouse_queue_lock' );

// ---------------------------------------------------------------------------
echo "\nThe queue waits while it runs\n";

$wpdb->query( $wpdb->prepare( "UPDATE {$t['queue']} SET scheduled_at = %s WHERE campaign_id = %d", gmdate( 'Y-m-d H:i:s', time() - 60 ), MHT_CAMPAIGN + 1 ) ); // phpcs:ignore WordPress.DB
update_option( Mailhouse_Tables::CONVERTING, time(), false );
check( 'a conversion under way is seen', Mailhouse_Tables::converting() );

$kicks = 0;
$count = static function ( $pre, $args, $url ) use ( &$kicks ) {
	if ( false !== strpos( $url, 'admin-ajax.php' ) ) {
		++$kicks;
	}

	return $pre;
};
add_filter( 'pre_http_request', $count, 10, 3 );
Mailhouse_Queue::kick();
check( 'the queue is not kicked', 0 === $kicks );
check( 'and a scheduled run sends nothing', 0 === Mailhouse_Queue::process() );
check( 'leaving the message where it was, unclaimed', 'pending' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$t['queue']} WHERE campaign_id = %d", MHT_CAMPAIGN + 1 ) ) ); // phpcs:ignore WordPress.DB
check( 'and the run’s own lock let go', false === get_transient( 'mailhouse_queue_lock' ) );

update_option( Mailhouse_Tables::CONVERTING, time() - Mailhouse_Tables::STALE - 1, false );
check( 'one that never finished stops holding the queue after a while', ! Mailhouse_Tables::converting() );
remove_filter( 'pre_http_request', $count, 10 );
delete_option( Mailhouse_Tables::CONVERTING );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$t['queue']} WHERE campaign_id = %d", MHT_CAMPAIGN + 1 ) ); // phpcs:ignore WordPress.DB

// ---------------------------------------------------------------------------
echo "\nNot on a server without InnoDB\n";

add_filter( 'mailhouse_innodb_available', '__return_false' );
$detail = Mailhouse_Central_Screen::engine_detail();
check( 'the check says to ask the host', false !== strpos( $detail, 'does not offer InnoDB' ) && false !== strpos( $detail, 'Ask the host' ) );
check( 'and no button is offered', false === strpos( mht_render(), 'value="mailhouse_central_convert"' ) );
$outcome = mht_press();
$notice  = mht_notice();
check( 'pressed anyway, nothing is changed', 'error' === $notice['type'] && false !== strpos( $notice['message'], 'does not offer InnoDB' ) && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), $notice['message'] );
remove_filter( 'mailhouse_innodb_available', '__return_false' );

// ---------------------------------------------------------------------------
echo "\nNot twice at once\n";

$other = mysqli_init();
$host  = explode( ':', DB_HOST );
mysqli_real_connect( $other, $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) ? (int) $host[1] : 3306 );
$lock = 'mailhouse_tables_' . md5( DB_NAME . '|' . $wpdb->prefix );
mysqli_query( $other, "SELECT GET_LOCK( '" . mysqli_real_escape_string( $other, $lock ) . "', 0 )" );

$result = Mailhouse_Tables::convert();
check( 'while another request is converting, a second does not start', false !== strpos( $result['refused'], 'being converted already' ) && array( 'MyISAM' ) === array_values( array_unique( mht_engines() ) ), $result['refused'] );
mysqli_query( $other, "SELECT RELEASE_LOCK( '" . mysqli_real_escape_string( $other, $lock ) . "' )" );

// A conversion the database is still working on for a request that has
// gone: here, one held up behind a lock taken by a third connection.
$third = mysqli_init();
mysqli_real_connect( $third, $host[0], DB_USER, DB_PASSWORD, DB_NAME, isset( $host[1] ) ? (int) $host[1] : 3306 );
mysqli_query( $third, "LOCK TABLES {$t['log']} READ" );
mysqli_query( $other, "ALTER TABLE `{$t['log']}` ENGINE=InnoDB", MYSQLI_ASYNC );
usleep( 300000 );

$result = Mailhouse_Tables::convert();
check( 'while the database is still converting one of them, it does not start', false !== strpos( $result['refused'], 'still converting' ) && 'MyISAM' === mht_engine( $t['subscribers'] ), $result['refused'] );

mysqli_query( $third, 'UNLOCK TABLES' );
mysqli_reap_async_query( $other );
mysqli_close( $third );
mysqli_close( $other );
mht_myisam( array( 'log' ) );

// ---------------------------------------------------------------------------
echo "\nConverting\n";

$pressed  = microtime( true );
$outcome  = mht_press();
$notice   = mht_notice();
$engines  = mht_engines();
list( $counts_after, $data_after ) = mht_snapshot();

check( 'pressed, it finishes in one go and goes back to the tab', 0 === strpos( $outcome, 'redirect:' ) && false === strpos( $outcome, 'continue' ), $outcome );
check( 'every plugin table is InnoDB', array( 'InnoDB' ) === array_values( array_unique( $engines ) ), wp_json_encode( $engines ) );
check( 'with as many rows as before, in every table', $counts_before === $counts_after, wp_json_encode( array( $counts_before, $counts_after ) ) );
check( 'and the same rows', $data_before === $data_after );
check( 'the tables that are not Mailhouse’s are untouched', 'MyISAM' === mht_engine( $decoy_ours ) && 'MyISAM' === mht_engine( $decoy_other ) && $options_engine === mht_engine( $wpdb->options ) );
check( 'the success message says what was converted and checked', 'success' === $notice['type'] && false !== strpos( $notice['message'], 'Converted and checked' ) && false !== strpos( $notice['message'], $t['remote_campaigns'] ) && false !== strpos( $notice['message'], number_format_i18n( array_sum( $counts_after ) ) ) && false !== strpos( $notice['message'], 'check now passes' ), $notice['message'] );
check( 'the check passes', 'InnoDB' === Mailhouse_Central_Identity::db_engine() );
check( 'the queue is free again', ! Mailhouse_Tables::converting() && false === get_option( Mailhouse_Tables::CONVERTING ) );

$entry = mht_logged();
check( 'the connection log says it was converted', 'convert' === $entry['action'] && 'converted' === $entry['outcome'] && 'Converted' === Mailhouse_Central_Log::outcome_label( $entry ) && 0 === strpos( $entry['error'], 'Converted 9 to InnoDB' ) && 'manual' === $entry['trigger'], wp_json_encode( $entry ) );
check( 'and the copy for support has it', false !== strpos( Mailhouse_Central_Log::text(), 'Convert tables to InnoDB: Converted' ) );

$html = mht_render();
check( 'the screen shows the check passing, and no button', 1 === preg_match( '#<strong>Yes</strong></td><td>The plugin’s database tables use InnoDB#', $html ) && false === strpos( $html, 'value="mailhouse_central_convert"' ) );

$outcome = mht_press();
$notice  = mht_notice();
check( 'pressed again, there is nothing to do and it says so', 'success' === $notice['type'] && false !== strpos( $notice['message'], 'uses InnoDB already' ) );

// ---------------------------------------------------------------------------
echo "\nWhen one table fails\n";

mht_myisam();
// A key InnoDB will not have: the counter as the second part of the primary
// key. MyISAM allows it, so a site can have it.
$wpdb->query( "ALTER TABLE {$t['tags']} DROP PRIMARY KEY, ADD PRIMARY KEY (slug, id)" ); // phpcs:ignore WordPress.DB
list( $counts_before, $data_before ) = mht_snapshot();

$outcome = mht_press();
$notice  = mht_notice();
$engines = mht_engines();

check( 'the message is an error naming the table and what the database said', 'error' === $notice['type'] && 0 === strpos( $notice['message'], $t['tags'] . ' could not be converted: Incorrect table definition' ) && false !== strpos( $notice['message'], 'It is unchanged and works as before.' ), $notice['message'] );
check( 'and says to press again', false !== strpos( $notice['message'], 'press Convert tables again' ) );
check( 'that table is left as it was', 'MyISAM' === $engines['tags'] );
check( 'and still works', 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t['tags']} WHERE slug LIKE 'mht-%'" ) && false !== $wpdb->insert( $t['tags'], array( 'name' => 'MHT three', 'slug' => 'mht-three', 'created_at' => mailhouse_now() ) ) ); // phpcs:ignore WordPress.DB
$wpdb->delete( $t['tags'], array( 'slug' => 'mht-three' ) ); // phpcs:ignore WordPress.DB
check( 'the others were converted all the same', 8 === count( array_keys( $engines, 'InnoDB', true ) ), wp_json_encode( $engines ) );
check( 'with their rows', array( $counts_before, $data_before ) === mht_snapshot() );
check( 'the message says which were', false !== strpos( $notice['message'], 'Converted and checked: ' ) && false !== strpos( $notice['message'], $t['subscribers'] ) );

$entry = mht_logged();
check( 'the log has the failure, with the table first', 'convert' === $entry['action'] && 'failed' === $entry['outcome'] && 0 === strpos( $entry['error'], $t['tags'] . ': Incorrect table definition' ) && false !== strpos( $entry['error'], 'Converted 8 to InnoDB' ), $entry['error'] );
check( 'the check still fails, naming only that table', 'MyISAM' === Mailhouse_Central_Identity::db_engine() && 1 === substr_count( Mailhouse_Central_Screen::engine_detail(), '(MyISAM)' ) && false !== strpos( Mailhouse_Central_Screen::engine_detail(), $t['tags'] ) );
check( 'and the button is there to press again', false !== strpos( mht_render(), 'switches this Mailhouse table to InnoDB' ) );
check( 'nothing is holding the queue', ! Mailhouse_Tables::converting() );

$wpdb->query( "ALTER TABLE {$t['tags']} DROP PRIMARY KEY, ADD PRIMARY KEY (id)" ); // phpcs:ignore WordPress.DB
$outcome = mht_press();
$notice  = mht_notice();
check( 'once the cause is dealt with, pressing again converts only that table', 'success' === $notice['type'] && 0 === strpos( $notice['message'], 'Converted and checked: ' . $t['tags'] . ' now uses InnoDB' ), $notice['message'] );
check( 'and every table is InnoDB', array( 'InnoDB' ) === array_values( array_unique( mht_engines() ) ) );
check( 'still with the same rows', array( $counts_before, $data_before ) === mht_snapshot() );

// ---------------------------------------------------------------------------
echo "\nA little at a time, for a host with a short time limit\n";

mht_myisam();
list( $counts_before, $data_before ) = mht_snapshot();
add_filter( 'mailhouse_convert_budget', '__return_zero' );
Mailhouse_Central_Log::clear();

$outcome = mht_press();
$steps   = 1;
check( 'with no time to spare, one table is converted and the browser sent back for more', 0 === strpos( $outcome, 'redirect:' ) && false !== strpos( $outcome, 'action=mailhouse_central_convert' ) && false !== strpos( $outcome, 'continue=1' ) && 8 === count( array_keys( mht_engines(), 'MyISAM', true ) ), $outcome );
check( 'the queue stays held in between', Mailhouse_Tables::converting() );
check( 'nothing is in the log yet', array() === Mailhouse_Central_Log::entries() );

while ( false !== strpos( $outcome, 'continue=1' ) && $steps < 20 ) {
	parse_str( (string) wp_parse_url( substr( $outcome, strlen( 'redirect:' ) ), PHP_URL_QUERY ), $query );
	$nonce   = $query['_wpnonce'];
	$outcome = mht_press( null, array_merge( $query, array( '_wpnonce' => $nonce ) ) );
	++$steps;
}

$notice = mht_notice();
check( 'it took one request per table', 9 === $steps, (string) $steps );
check( 'every table is InnoDB, with the same rows', array( 'InnoDB' ) === array_values( array_unique( mht_engines() ) ) && array( $counts_before, $data_before ) === mht_snapshot() );
check( 'the last request reports on all nine', 'success' === $notice['type'] && 9 === substr_count( $notice['message'], $wpdb->prefix . 'mailhouse_' ), $notice['message'] );
check( 'with one entry in the log for the lot', 1 === count( Mailhouse_Central_Log::entries() ) && 0 === strpos( mht_logged()['error'], 'Converted 9 to InnoDB' ) );
check( 'and the queue is free again', ! Mailhouse_Tables::converting() );
check( 'a continuation without a nonce is refused like any other', 'returned' !== mht_press( null, array( 'continue' => 1 ) ) );
remove_filter( 'mailhouse_convert_budget', '__return_zero' );

// ---------------------------------------------------------------------------
echo "\nWhat each table's result says\n";

mht_myisam( array( 'outbox' ) );
$result = Mailhouse_Tables::convert_one( Mailhouse_Tables::status()['outbox'] );
check( 'a table converted on its own reports its engine and both counts, made under a lock', $result['ok'] && 'InnoDB' === $result['engine'] && $result['locked'] && $result['before'] === $result['after'] && $result['before'] >= 1 && '' === $result['error'], wp_json_encode( $result ) );

list( $message ) = Mailhouse_Central_Screen::convert_report(
	array(
		'done'   => array(
			array(
				'name'   => 'log',
				'table'  => $t['log'],
				'engine' => 'InnoDB',
				'before' => 10,
				'after'  => 11,
				'locked' => false,
			),
		),
		'failed' => array(),
	)
);
check( 'where the rows could not be counted under a lock and changed, it says so instead of claiming they match', false === strpos( $message, 'as many rows as before' ) && false !== strpos( $message, 'went from 10 rows to 11' ), $message );

// ---------------------------------------------------------------------------
echo "\nA site connected before inbox and remote_campaigns were checked\n";

mht_myisam( array( 'inbox' ) );
update_option(
	'mailhouse_central',
	array(
		'status'         => 'connected',
		'central_url'    => 'https://central.example.test',
		'website_id'     => '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b',
		'registered_url' => home_url(),
		'key_id'         => 'k-0000000000000000',
	),
	false
);
Mailhouse_Settings::set( array( Mailhouse_Central_Identity::FLAG_SETTING => true ) );
Mailhouse_Central_Identity::flush();
$html = mht_render();
check( 'the site is taken to be connected', 'connected' === Mailhouse_Central_Identity::status() );
check( 'the connected screen warns, names the table and offers the button', false !== strpos( $html, 'Not every Mailhouse table uses InnoDB' ) && false !== strpos( $html, $t['inbox'] . ' (MyISAM)' ) && false !== strpos( $html, 'value="mailhouse_central_convert"' ) );
delete_option( 'mailhouse_central' );
Mailhouse_Settings::set( array( Mailhouse_Central_Identity::FLAG_SETTING => false ) );
Mailhouse_Central_Identity::flush();
mht_press();
mht_notice();
check( 'and converting there works the same', 'InnoDB' === mht_engine( $t['inbox'] ) );

mailhouse_test_results();
