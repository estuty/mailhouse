<?php
/**
 * The sending speed: per second, per minute or per hour, kept.
 *
 * The queue runs for real -- Mailhouse_Queue::process(), real rows, the
 * real Postmark transport with its HTTP answered here -- against a clock
 * that only moves when the code waits or a send takes time. That is what
 * lets two hours of once-a-minute runs happen in a few seconds, and what
 * lets the checks be exact: every email handed to the transport is written
 * down at the moment it was handed over, and the checks are about those
 * moments.
 *
 * What is checked is what the setting promises: that the number is never
 * exceeded in any one second, minute or hour, wherever the window falls;
 * that per second the emails are spread out and per hour they come a share
 * at a time; that a site saved before there was a unit keeps its speed;
 * that the settings page says what a speed comes to and when this site
 * cannot reach it; and that nothing is sent twice.
 *
 * Usage: php tests/test-pace.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

global $wpdb;

$saved_settings = get_option( 'mailhouse_settings' );
$saved_pace     = get_option( Mailhouse_Pace::OPTION, null );

register_shutdown_function(
	static function () use ( $saved_settings, $saved_pace ) {
		update_option( 'mailhouse_settings', $saved_settings );
		Mailhouse_Settings::flush();
		delete_transient( 'mailhouse_queue_lock' );

		if ( null === $saved_pace ) {
			delete_option( Mailhouse_Pace::OPTION );
		} else {
			update_option( Mailhouse_Pace::OPTION, $saved_pace, false );
		}

		Mailhouse_Pace::$clock   = null;
		Mailhouse_Pace::$sleeper = null;
	}
);

$queue   = Mailhouse_Queue::table();
$cleanup = array(
	'subscribers' => array(),
	'posts'       => array(),
);

// ---------------------------------------------------------------------------
// The clock, and a transport that takes time.

$GLOBALS['mhp_now']    = 1800000000.0;
$GLOBALS['mhp_cost']   = 0.05;
$GLOBALS['mhp_handed'] = array();

Mailhouse_Pace::$clock   = static function () {
	return $GLOBALS['mhp_now'];
};
Mailhouse_Pace::$sleeper = static function ( $seconds ) {
	$GLOBALS['mhp_now'] += $seconds;
};

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( false === strpos( (string) $url, 'postmarkapp.com' ) ) {
			return $pre;
		}

		$body = json_decode( (string) $args['body'], true );

		$GLOBALS['mhp_handed'][] = array( $GLOBALS['mhp_now'], isset( $body['To'] ) ? (string) $body['To'] : '' );
		$GLOBALS['mhp_now']     += $GLOBALS['mhp_cost'];

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'ErrorCode' => 0, 'MessageID' => 'pace-' . count( $GLOBALS['mhp_handed'] ) ) ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

Mailhouse_Settings::set(
	array(
		'mailer'          => 'postmark',
		'campaign_mailer' => '',
		'fallback_mailer' => '',
		'postmark_token'  => 'pm-pace-test',
		'from_email'      => 'sender@example.com',
		'track_opens'     => false,
		'track_clicks'    => false,
	)
);
Mailhouse_Settings::flush();

/**
 * Subscribers for this file, made once.
 *
 * @param int $count How many.
 * @return int[] Subscriber ids.
 */
function mhp_people( $count ) {
	global $cleanup;

	static $people = array();

	while ( count( $people ) < $count ) {
		$row = Mailhouse_Subscribers::add(
			array(
				'email'       => strtolower( 'pace-' . count( $people ) . '-' . wp_generate_password( 6, false ) . '@example.com' ),
				'status'      => 'subscribed',
				'send_emails' => false,
			)
		);

		$people[]                 = (int) $row['id'];
		$cleanup['subscribers'][] = (int) $row['id'];
	}

	return array_slice( $people, 0, $count );
}

/**
 * A campaign queued to that many people, due now.
 *
 * @param int $count Recipients.
 * @return int Campaign id.
 */
function mhp_campaign( $count ) {
	global $cleanup, $wpdb, $queue;

	// Nothing from an earlier scenario left waiting.
	$wpdb->query( "DELETE FROM {$queue} WHERE status IN ('pending', 'sending')" ); // phpcs:ignore WordPress.DB

	$post = wp_insert_post(
		array(
			'post_type'    => Mailhouse_Emails::POST_TYPE,
			'post_status'  => 'publish',
			'post_title'   => 'Pace campaign',
			'post_content' => '<p>Hello {{first_name|there}}</p>',
		)
	);

	$cleanup['posts'][] = $post;
	update_post_meta( $post, '_mailhouse_type', 'newsletter' );
	update_post_meta( $post, '_mailhouse_subject', 'Pace subject' );
	update_post_meta( $post, '_mailhouse_status', 'sending' );

	foreach ( mhp_people( $count ) as $id ) {
		Mailhouse_Queue::enqueue_one( $post, $id, Mailhouse_Subscribers::get( $id )->email, time() - 60 );
	}

	return $post;
}

/**
 * Set the speed, and forget what was sent before.
 *
 * @param int    $count Number.
 * @param string $unit  Unit.
 * @return void
 */
function mhp_speed( $count, $unit ) {
	Mailhouse_Settings::set(
		array(
			'batch_size' => $count,
			'batch_unit' => $unit,
		)
	);
	Mailhouse_Settings::flush();
	Mailhouse_Pace::reset();

	$GLOBALS['mhp_handed'] = array();
}

/**
 * One run of the queue at a moment on the test clock.
 *
 * @param float $at When.
 * @return int Sent.
 */
function mhp_run( $at ) {
	$GLOBALS['mhp_now'] = max( $GLOBALS['mhp_now'], (float) $at );
	delete_transient( 'mailhouse_queue_lock' );

	return Mailhouse_Queue::process();
}

/**
 * The most emails handed over in any window of that length.
 *
 * Every window that could hold the most ends at a hand-over, so those are
 * the only ones looked at.
 *
 * @param float $window Seconds.
 * @return int
 */
function mhp_busiest( $window ) {
	$times = array_column( $GLOBALS['mhp_handed'], 0 );
	sort( $times );

	$most  = 0;
	$first = 0;

	foreach ( $times as $last => $time ) {
		while ( $times[ $first ] <= $time - $window ) {
			$first++;
		}

		$most = max( $most, $last - $first + 1 );
	}

	return $most;
}

/**
 * The shortest time between two hand-overs.
 *
 * @return float
 */
function mhp_closest() {
	$times = array_column( $GLOBALS['mhp_handed'], 0 );
	sort( $times );

	$closest = INF;

	for ( $i = 1, $n = count( $times ); $i < $n; $i++ ) {
		$closest = min( $closest, $times[ $i ] - $times[ $i - 1 ] );
	}

	return $closest;
}

/**
 * Hand-overs between two moments.
 *
 * @param float $from From, inclusive.
 * @param float $to   To, exclusive.
 * @return int
 */
function mhp_between( $from, $to ) {
	return count(
		array_filter(
			array_column( $GLOBALS['mhp_handed'], 0 ),
			static function ( $time ) use ( $from, $to ) {
				return $time >= $from && $time < $to;
			}
		)
	);
}

// ---------------------------------------------------------------------------
echo "== A site saved before there was a unit ==\n";

$stored = get_option( 'mailhouse_settings' );
unset( $stored['batch_unit'] );
$stored['batch_size'] = 35;
update_option( 'mailhouse_settings', $stored );
Mailhouse_Settings::flush();

$rate = Mailhouse_Pace::rate();
check( 'its number is still per minute', 35 === $rate['count'] && 'minute' === $rate['unit'] && 60 === $rate['window'], wp_json_encode( $rate ) );
check( 'and the default for a new site is 20 a minute', 20 === Mailhouse_Settings::defaults()['batch_size'] && 'minute' === Mailhouse_Settings::defaults()['batch_unit'] );

$stored['batch_size'] = 0;
$stored['batch_unit'] = 'fortnight';
update_option( 'mailhouse_settings', $stored );
Mailhouse_Settings::flush();
$rate = Mailhouse_Pace::rate();
check( 'nought means one, as it always did, and a unit nobody knows means per minute', 1 === $rate['count'] && 'minute' === $rate['unit'], wp_json_encode( $rate ) );

// ---------------------------------------------------------------------------
echo "\n== The settings page ==\n";

$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
set_current_screen( 'toplevel_page_mailhouse' );

mhp_speed( 35, 'minute' );
$screen      = new Mailhouse_Admin_Settings();
$_GET['tab'] = 'newsletter';
ob_start();
$screen->render();
$html = ob_get_clean();

check( 'it asks for a number and a unit', false !== strpos( $html, 'name="mailhouse[batch_size]"' ) && false !== strpos( $html, 'name="mailhouse[batch_unit]"' ) );
check( 'per second, per minute and per hour', 1 === substr_count( $html, '<option value="second"' ) && 1 === substr_count( $html, '<option value="hour"' ) && false !== strpos( $html, '<option value="minute" selected=\'selected\'>' ), '' );
check( 'with the saved number', false !== strpos( $html, 'value="35"' ) );
check( 'and says what it comes to', false !== strpos( $html, 'That comes to about 35 a minute, 2,100 an hour and 50,400 a day.' ) );
check( 'with no warning at a speed the site can keep', false === strpos( $html, 'mailhouse-rate-warning' ) );

mhp_speed( 5, 'second' );
ob_start();
$screen->render();
$html = ob_get_clean();
check( 'per second, it says the site cannot reach it, and what it can', false !== strpos( $html, 'mailhouse-rate-warning' ) && false !== strpos( $html, 'at most about 100 a minute (144,000 a day)' ), wp_strip_all_tags( substr( $html, (int) strpos( $html, 'mailhouse-rate-reach' ), 900 ) ) );
unset( $_GET['tab'] );

// Saved through the real handler, which ends in a redirect.
$save = static function ( $post ) use ( $screen ) {
	$_POST    = array_merge(
		array(
			'action'   => 'mailhouse_save_settings',
			'tab'      => 'newsletter',
			'_wpnonce' => wp_create_nonce( 'mailhouse_save_settings' ),
		),
		$post
	);
	$_REQUEST = $_POST;

	$stop = static function () {
		throw new RuntimeException( 'redirected' );
	};
	add_filter( 'wp_redirect', $stop );

	try {
		$screen->save();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}

	remove_filter( 'wp_redirect', $stop );
	$_POST    = array();
	$_REQUEST = array();
	Mailhouse_Settings::flush();
};

$save( array( 'mailhouse' => array( 'batch_size' => '100', 'batch_unit' => 'hour' ) ) );
check( 'saving 100 per hour stores both', 100 === (int) mailhouse_option( 'batch_size' ) && 'hour' === mailhouse_option( 'batch_unit' ) );

$save( array( 'mailhouse' => array( 'batch_size' => '7', 'batch_unit' => 'fortnight' ) ) );
check( 'a unit the form does not offer is not stored', 7 === (int) mailhouse_option( 'batch_size' ) && 'minute' === mailhouse_option( 'batch_unit' ), (string) mailhouse_option( 'batch_unit' ) );

$save( array( 'mailhouse' => array( 'batch_size' => '', 'batch_unit' => 'second' ) ) );
check( 'an empty number leaves the speed as it was rather than one', 7 === (int) mailhouse_option( 'batch_size' ) && 'second' === mailhouse_option( 'batch_unit' ) );

$save( array( 'mailhouse' => array( 'batch_size' => '9999999', 'batch_unit' => 'minute' ) ) );
check( 'and a number past the largest is the largest', Mailhouse_Pace::MAX === (int) mailhouse_option( 'batch_size' ) );

// ---------------------------------------------------------------------------
echo "\n== What a speed comes to ==\n";

$r = Mailhouse_Pace::reach( array( 'count' => 20, 'unit' => 'minute' ), 0 );
check( '20 a minute is 28,800 a day', 20.0 === (float) $r['per_minute'] && 28800.0 === (float) $r['per_day'] && $r['reachable'] );

$r = Mailhouse_Pace::reach( array( 'count' => 100, 'unit' => 'hour' ), 0.5 );
check( '100 an hour is within reach of a slow transport', $r['reachable'] && abs( $r['per_minute'] - 100 / 60 ) < 1e-9 );

$r = Mailhouse_Pace::reach( array( 'count' => 100, 'unit' => 'minute' ), 0.5 );
check( '100 a minute at half a second each is not: 40 a minute', ! $r['reachable'] && 'transport' === $r['limit'] && abs( $r['reach_per_minute'] - 40 ) < 1e-9, wp_json_encode( $r ) );

$r = Mailhouse_Pace::reach( array( 'count' => 5, 'unit' => 'second' ), 0.01 );
check( '5 a second is spread over 20 seconds of each minute: 100 a minute', ! $r['reachable'] && 'budget' === $r['limit'] && abs( $r['reach_per_minute'] - 100 ) < 1e-9, wp_json_encode( $r ) );

$r = Mailhouse_Pace::reach( array( 'count' => 5, 'unit' => 'second' ), 0.5 );
check( 'and a slow transport is what limits it, when it limits it more', 'transport' === $r['limit'] && abs( $r['reach_per_minute'] - 40 ) < 1e-9, wp_json_encode( $r ) );

// ---------------------------------------------------------------------------
echo "\n== Per hour ==\n";

mhp_speed( 100, 'hour' );
$GLOBALS['mhp_cost'] = 0.2;
$campaign            = mhp_campaign( 260 );
$t0                  = $GLOBALS['mhp_now'] + 1000;
$per_run             = array();

// Two hours and a half of runs once a minute.
for ( $k = 0; $k < 150; $k++ ) {
	$per_run[] = mhp_run( $t0 + 60 * $k );
}

check( 'never more than 100 in any hour', mhp_busiest( 3600 ) <= 100, (string) mhp_busiest( 3600 ) );
check( 'and the hour is used: at least 97 in the first', mhp_between( $t0, $t0 + 3600 ) >= 97, (string) mhp_between( $t0, $t0 + 3600 ) );
check( 'not a burst at the top of the hour: at most 20 in the first ten minutes', mhp_between( $t0, $t0 + 600 ) <= 20, (string) mhp_between( $t0, $t0 + 600 ) );
check( 'a share every minute: no run sends more than 3', max( $per_run ) <= 3, (string) max( $per_run ) );
check( 'and nearly every run sends something', count( array_filter( $per_run ) ) >= 140, (string) count( array_filter( $per_run ) ) );
check( 'two and a half hours, about 250 sent', array_sum( $per_run ) >= 245 && array_sum( $per_run ) <= 252, (string) array_sum( $per_run ) );

$GLOBALS['mhp_handed'] = array();
$extra                 = mhp_run( $GLOBALS['mhp_now'] + 1 ) + mhp_run( $GLOBALS['mhp_now'] + 1 ) + mhp_run( $GLOBALS['mhp_now'] + 1 );
check( 'runs kicked off in between send nothing ahead of the pace', $extra <= 1, (string) $extra );

// ---------------------------------------------------------------------------
echo "\n== Per minute ==\n";

mhp_speed( 20, 'minute' );
$GLOBALS['mhp_cost'] = 0.1;
$campaign            = mhp_campaign( 120 );
$t0                  = $GLOBALS['mhp_now'] + 1000;

$first = mhp_run( $t0 );
check( 'a run sends the number, as it always has', 20 === $first, (string) $first );

$kicked = mhp_run( $t0 + 10 );
check( 'a second run in the same minute sends none: the minute holds 20 already', 0 === $kicked, (string) $kicked );

// System cron is never exactly on the minute. A run a second early waits
// for the earliest of the last minute's to count no more, then carries on.
$early = mhp_run( $t0 + 59 );
check( 'a run a little early still sends the minute’s 20, by waiting for them', 20 === $early, (string) $early );

mhp_run( $t0 + 118 );
mhp_run( $t0 + 180 );
mhp_run( $t0 + 239.5 );
check( 'never more than 20 in any minute', mhp_busiest( 60 ) <= 20, (string) mhp_busiest( 60 ) );
check( 'and 20 a minute is what it reaches', count( $GLOBALS['mhp_handed'] ) >= 100, (string) count( $GLOBALS['mhp_handed'] ) );

// ---------------------------------------------------------------------------
echo "\n== Per second ==\n";

mhp_speed( 5, 'second' );
$GLOBALS['mhp_cost'] = 0.01;
$campaign            = mhp_campaign( 150 );
$t0                  = $GLOBALS['mhp_now'] + 1000;
$sent                = mhp_run( $t0 );

check( 'one run sends for its 20 seconds: 100', 100 === $sent, (string) $sent );
check( 'never more than 5 in any second', mhp_busiest( 1 ) <= 5, (string) mhp_busiest( 1 ) );
check( 'spread out: one every 200 ms, never closer', mhp_closest() >= 0.2 - 1e-6, (string) mhp_closest() );
check( 'and the run stopped inside its time', $GLOBALS['mhp_now'] - $t0 <= Mailhouse_Pace::time_budget() + 1, (string) ( $GLOBALS['mhp_now'] - $t0 ) );

$next = mhp_run( $t0 + 60 );
check( 'the next run carries on with the rest', 50 === $next, (string) $next );
check( 'and the two runs together still never go over 5 a second', mhp_busiest( 1 ) <= 5 );

$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, email FROM {$queue} WHERE campaign_id = %d", $campaign ) ); // phpcs:ignore WordPress.DB
$to   = array_column( $GLOBALS['mhp_handed'], 1 );
check( 'every one sent, once', 150 === count( wp_list_filter( $rows, array( 'status' => 'sent' ) ) ) && 150 === count( $to ) && 150 === count( array_unique( $to ) ) );
check( 'and the campaign finished', 'sent' === Mailhouse_Emails::status( $campaign ) );

// A transport slower than the pace: the pace is never the problem, then.
mhp_speed( 5, 'second' );
$GLOBALS['mhp_cost'] = 0.5;
$campaign            = mhp_campaign( 60 );
$sent                = mhp_run( $GLOBALS['mhp_now'] + 1000 );
check( 'at half a second per email a run sends 40, back to back', $sent >= 39 && $sent <= 41, (string) $sent );
check( 'and the time each email took is kept for the settings page', abs( Mailhouse_Pace::average() - 0.5 ) < 0.05, (string) Mailhouse_Pace::average() );
check( 'which then says the transport is what limits it', 'transport' === Mailhouse_Pace::reach()['limit'] );

// ---------------------------------------------------------------------------
echo "\n== Only what reaches the transport takes a turn ==\n";

mhp_speed( 3, 'minute' );
$GLOBALS['mhp_cost'] = 0.1;
$campaign            = mhp_campaign( 8 );
$gone                = array_slice( mhp_people( 8 ), 0, 4 );

foreach ( $gone as $id ) {
	Mailhouse_Subscribers::update( $id, array( 'status' => 'unsubscribed' ) );
}

$sent = mhp_run( $GLOBALS['mhp_now'] + 1000 );
check( 'four who unsubscribed are skipped, and three of the rest still go', 3 === $sent && 3 === count( $GLOBALS['mhp_handed'] ), (string) $sent );

foreach ( $gone as $id ) {
	Mailhouse_Subscribers::update( $id, array( 'status' => 'subscribed' ) );
}

$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue} WHERE campaign_id = %d AND status = 'pending'", $campaign ) ); // phpcs:ignore WordPress.DB
check( 'and what the run did not reach is back in the queue, unclaimed', 1 === $left && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$queue} WHERE status = 'sending'" ), (string) $left ); // phpcs:ignore WordPress.DB

// ---------------------------------------------------------------------------
echo "\n== The record ==\n";

mhp_speed( 20, 'minute' );
$campaign = mhp_campaign( 0 );
mhp_run( $GLOBALS['mhp_now'] + 1000 );
check( 'a run with nothing to send writes nothing', false === get_option( Mailhouse_Pace::OPTION ) );

// A run per hour that dies part-way has written down what it sent so far.
$pace = Mailhouse_Pace::start( array( 'count' => 1000, 'unit' => 'hour' ) );

for ( $i = 0; $i < 30; $i++ ) {
	$GLOBALS['mhp_now'] += 0.5;
	$pace->note( $GLOBALS['mhp_now'], 0.01 );
}

unset( $pace );
$after = Mailhouse_Pace::start( array( 'count' => 1000, 'unit' => 'hour' ) );
check( 'per hour, sends are written down during the run, not only after it', $after->used( $GLOBALS['mhp_now'] ) >= 20, (string) $after->used( $GLOBALS['mhp_now'] ) );

// A change of unit keeps what was sent: never less than it was.
Mailhouse_Pace::reset();
$pace = Mailhouse_Pace::start( array( 'count' => 20, 'unit' => 'minute' ) );

for ( $i = 0; $i < 20; $i++ ) {
	$pace->note( $GLOBALS['mhp_now'], 0.01 );
	$GLOBALS['mhp_now'] += 0.1;
}

$pace->finish();
$hourly = Mailhouse_Pace::start( array( 'count' => 30, 'unit' => 'hour' ) );
check( 'what went out per minute counts when the speed becomes per hour', 10 === $hourly->left( $GLOBALS['mhp_now'] ), (string) $hourly->left( $GLOBALS['mhp_now'] ) );

// ---------------------------------------------------------------------------
echo "\n== One run at a time ==\n";

mhp_speed( 20, 'minute' );
$campaign = mhp_campaign( 5 );

// Another process holds the run's database lock: this one leaves the
// sending to it, even with the transient out of the way.
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$name  = 'mailhouse_queue_' . md5( DB_NAME . '|' . $wpdb->prefix );
$held  = $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $name ) );

if ( '1' === (string) $held ) {
	$sent = mhp_run( $GLOBALS['mhp_now'] + 1000 );
	check( 'a second run at the same moment sends nothing', 0 === $sent && 0 === count( $GLOBALS['mhp_handed'] ), (string) $sent );
	check( 'and claims nothing', 5 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue} WHERE campaign_id = %d AND status = 'pending'", $campaign ) ) ); // phpcs:ignore WordPress.DB
	$other->query( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
} else {
	echo "  --   this database does not offer GET_LOCK; skipped\n";
}

$other->close();

$sent = mhp_run( $GLOBALS['mhp_now'] + 1 );
check( 'once it is let go, the next run sends', 5 === $sent, (string) $sent );
check( 'and lets go of the lock itself', '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK( %s )', $name ) ) && false === get_transient( 'mailhouse_queue_lock' ) );

// ---------------------------------------------------------------------------
echo "\n== Cleaning up ==\n";

$wpdb->query( "DELETE FROM {$queue} WHERE campaign_id IN (" . implode( ',', array_map( 'intval', $cleanup['posts'] ) ) . ')' ); // phpcs:ignore WordPress.DB
Mailhouse_Subscribers::delete( $cleanup['subscribers'] );

foreach ( $cleanup['posts'] as $post_id ) {
	wp_delete_post( $post_id, true );
}

echo "  cleaned up\n";

mailhouse_test_results();
