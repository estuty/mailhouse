<?php
/**
 * Sending an email again: to the people who have not got it, or to everybody.
 *
 * What is checked is what the screen promises: that each choice reaches
 * exactly the people it says it will, and nobody unconfirmed, unsubscribed
 * or bounced; that a whole-list resend is a send of its own and leaves the
 * first send's opens, clicks and report as they were; that a double click
 * sends nothing twice; that it goes through the queue at the sending speed;
 * that the report and the Emails list say why the rest did not get it; that
 * a campaign from Mailhouse Central is never resent from here; and that a
 * site upgraded from before rounds has its old unique key taken away.
 *
 * Usage: php tests/test-resend.php
 *
 * @package Mailhouse
 */

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

global $wpdb;

$mhr_queue       = Mailhouse_Queue::table();
$mhr_subscribers = Mailhouse_Subscribers::table();
$mhr_log         = Mailhouse_Log::table();
$mhr_saved       = get_option( 'mailhouse_settings' );
$mhr_saved_pace  = get_option( Mailhouse_Pace::OPTION, null );
$mhr_posts       = array();
$mhr_issues      = array();

set_error_handler(
	function ( $no, $string, $file, $line ) use ( &$mhr_issues ) {
		if ( false !== strpos( str_replace( '\\', '/', $file ), '/mailhouse/' ) ) {
			$mhr_issues[] = "$string in $file:$line";
		}

		return true;
	}
);

/**
 * Remove what this run made.
 *
 * @return void
 */
function mhr_cleanup() {
	global $wpdb, $mhr_posts;

	$subscribers = Mailhouse_Subscribers::table();
	$queue       = Mailhouse_Queue::table();
	$log         = Mailhouse_Log::table();
	$ids         = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$subscribers} WHERE email LIKE '%@resend.test'" ) ); // phpcs:ignore

	if ( $ids ) {
		$wpdb->query( "DELETE FROM {$queue} WHERE subscriber_id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore
		$wpdb->query( "DELETE FROM " . Mailhouse_Tags::pivot() . ' WHERE subscriber_id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore
		$wpdb->query( "DELETE FROM {$subscribers} WHERE id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore
	}

	$wpdb->query( "DELETE FROM {$log} WHERE to_email LIKE '%@resend.test%' OR subject LIKE 'Resend test%'" ); // phpcs:ignore

	foreach ( $mhr_posts as $id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$queue} WHERE campaign_id = %d", $id ) ); // phpcs:ignore
		delete_option( 'mailhouse_resend_lock_' . $id );
		wp_delete_post( $id, true );
	}

	foreach ( $wpdb->get_col( "SELECT id FROM " . Mailhouse_Install::table( 'tags' ) . " WHERE slug LIKE 'resend-test%'" ) as $tag ) { // phpcs:ignore
		Mailhouse_Tags::delete( (int) $tag );
	}
}

mhr_cleanup();

register_shutdown_function(
	static function () use ( $mhr_saved, $mhr_saved_pace ) {
		mhr_cleanup();
		update_option( 'mailhouse_settings', $mhr_saved );
		Mailhouse_Settings::flush();
		delete_transient( 'mailhouse_queue_lock' );

		if ( null === $mhr_saved_pace ) {
			delete_option( Mailhouse_Pace::OPTION );
		} else {
			update_option( Mailhouse_Pace::OPTION, $mhr_saved_pace, false );
		}
	}
);

$mhr_admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );

if ( ! $mhr_admin ) {
	exit( "No administrator on this site; the admin screens cannot be tested.\n" );
}

wp_set_current_user( $mhr_admin[0]->ID );

// Nothing leaves the building. Each address handed over is written down,
// and one address is refused with a reason of the transport's own.
$GLOBALS['mhr_mail']   = array();
$GLOBALS['mhr_refuse'] = array();

add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) {
		$to = is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'];

		if ( isset( $GLOBALS['mhr_refuse'][ $to ] ) ) {
			Mailhouse_Mailer::set_result(
				array(
					'outcome' => 'rejected',
					'error'   => $GLOBALS['mhr_refuse'][ $to ],
				)
			);

			return false;
		}

		$GLOBALS['mhr_mail'][] = $to;

		return true;
	},
	1,
	2
);

Mailhouse_Settings::set(
	array(
		'batch_size' => 500,
		'batch_unit' => 'minute',
	)
);

/**
 * A subscriber with the fields given.
 *
 * @param string $slug   Name for the address.
 * @param array  $fields Columns.
 * @return int
 */
function mhr_subscriber( $slug, $fields = array() ) {
	global $wpdb;

	$wpdb->insert(
		Mailhouse_Subscribers::table(),
		array_merge(
			array(
				'email'        => $slug . '@resend.test',
				'first_name'   => ucfirst( $slug ),
				'status'       => 'subscribed',
				'source'       => 'form',
				'manage_key'   => mailhouse_token( 16 ),
				'created_at'   => '2019-01-01 00:00:00',
				'confirmed_at' => '2019-01-01 00:00:00',
				'updated_at'   => '2019-01-01 00:00:00',
			),
			$fields
		)
	);

	return (int) $wpdb->insert_id;
}

/**
 * Run the queue until nothing is due.
 *
 * @return int Sent.
 */
function mhr_drain() {
	$sent = 0;

	for ( $i = 0; $i < 10; $i++ ) {
		delete_transient( 'mailhouse_queue_lock' );
		Mailhouse_Pace::reset();

		$now   = Mailhouse_Queue::process();
		$sent += $now;

		if ( ! $now ) {
			break;
		}
	}

	return $sent;
}

/**
 * The rows of a campaign, by address.
 *
 * @param int $post_id Campaign.
 * @return array<string,object[]>
 */
function mhr_rows( $post_id ) {
	global $wpdb;

	$out = array();

	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Mailhouse_Queue::table() . ' WHERE campaign_id = %d ORDER BY id', $post_id ) ) as $row ) { // phpcs:ignore
		$out[ strtok( $row->email, '@' ) ][] = $row;
	}

	return $out;
}

/**
 * Render something, failing on anything it raised.
 *
 * @param string   $label  What.
 * @param callable $render Prints it.
 * @return string
 */
function mhr_render( $label, $render ) {
	global $mhr_issues;

	$mhr_issues = array();
	ob_start();

	try {
		$render();
		$html = (string) ob_get_clean();
	} catch ( Throwable $e ) {
		ob_end_clean();
		$html         = '';
		$mhr_issues[] = get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
	}

	check( "$label renders cleanly", '' !== $html && ! $mhr_issues, $mhr_issues ? implode( ' | ', $mhr_issues ) : 'empty output' );

	return $html;
}

/**
 * Post the resend form, and say where it went.
 *
 * @param int   $post_id Email.
 * @param array $fields  Form fields.
 * @return string The address it sent the browser to.
 */
function mhr_post_form( $post_id, $fields ) {
	$_POST    = array_merge(
		array(
			'action'   => 'mailhouse_resend_campaign',
			'email'    => $post_id,
			'_wpnonce' => wp_create_nonce( 'mailhouse_resend_campaign_' . $post_id ),
		),
		$fields
	);
	$_REQUEST = $_POST;

	$catch = static function ( $location ) {
		throw new RuntimeException( $location );
	};

	add_filter( 'wp_redirect', $catch, 1 );

	try {
		( new Mailhouse_Resend() )->handle();
		$where = '';
	} catch ( RuntimeException $e ) {
		$where = $e->getMessage();
	}

	remove_filter( 'wp_redirect', $catch, 1 );

	$_POST    = array();
	$_REQUEST = array();

	return $where;
}

// ---------------------------------------------------------------------------
echo "== The queue table takes one row per person per send ==\n";

$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$mhr_queue}" ); // phpcs:ignore
$keys    = $wpdb->get_results( "SHOW INDEX FROM {$mhr_queue}" ); // phpcs:ignore
$wide    = array();

foreach ( $keys as $key ) {
	if ( 'campaign_subscriber_guest_round' === $key->Key_name ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$wide[ (int) $key->Seq_in_index ] = $key->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}
}

ksort( $wide );

check( 'the queue has a send_round column', in_array( 'send_round', $columns, true ) );
check( 'its unique key is on campaign, subscriber, list recipient and round (1.14.0)', array( 'campaign_id', 'subscriber_id', 'guest_id', 'send_round' ) === array_values( $wide ), wp_json_encode( $wide ) );
check( 'and the key of 1.12.0 on campaign, subscriber and round is gone', ! in_array( 'campaign_subscriber_round', wp_list_pluck( $keys, 'Key_name' ), true ) );
check( 'and the key on campaign and subscriber alone is gone', ! in_array( 'campaign_subscriber', wp_list_pluck( $keys, 'Key_name' ), true ) );
check( 'so rounds are supported', Mailhouse_Resend::rounds_supported() );
check( 'dropping the old key again is harmless', Mailhouse_Install::drop_old_queue_key() );

// A site upgraded from 1.11.0: the old key is still there until the upgrade runs.
$wpdb->query( "ALTER TABLE {$mhr_queue} ADD UNIQUE KEY campaign_subscriber (campaign_id,subscriber_id)" ); // phpcs:ignore
Mailhouse_Resend::flush_key_check();
check( 'with the old key back, rounds are not supported', ! Mailhouse_Resend::rounds_supported() );

update_option( Mailhouse_Install::DB_OPTION, '1.8.0' );
Mailhouse_Install::maybe_install();
Mailhouse_Resend::flush_key_check();
check( 'the upgrade from 1.8.0 drops the old key and records 1.14.0', Mailhouse_Resend::rounds_supported() && '1.14.0' === get_option( Mailhouse_Install::DB_OPTION ) );

// ---------------------------------------------------------------------------
echo "== Who has not got it, and why ==\n";

$tag = Mailhouse_Tags::create( 'Resend test' );
$tag = is_object( $tag ) ? (int) $tag->id : (int) $tag;

$people = array(
	'got1'    => mhr_subscriber( 'got1' ),
	'got2'    => mhr_subscriber( 'got2' ),
	'fails'   => mhr_subscriber( 'fails' ),
	'oldfail' => mhr_subscriber( 'oldfail' ),
	'skipped' => mhr_subscriber( 'skipped' ),
	'unsub'   => mhr_subscriber( 'unsub' ),
	'unconf'  => mhr_subscriber( 'unconf', array( 'status' => 'pending', 'confirmed_at' => null ) ),
	'bounced' => mhr_subscriber( 'bounced', array( 'status' => 'bounced' ) ),
	'outside' => mhr_subscriber( 'outside' ),
);

foreach ( $people as $slug => $id ) {
	if ( 'outside' !== $slug ) {
		Mailhouse_Tags::attach( $id, array( $tag ) );
	}
}

$email = wp_insert_post(
	array(
		'post_type'    => Mailhouse_Emails::POST_TYPE,
		'post_status'  => 'publish',
		'post_title'   => 'Resend test issue',
		'post_content' => '<p>Hello {{first_name}}</p>',
	)
);

$mhr_posts[] = $email;

update_post_meta( $email, '_mailhouse_type', 'newsletter' );
update_post_meta( $email, '_mailhouse_subject', 'Resend test issue' );
update_post_meta( $email, '_mailhouse_tag', $tag );

check( 'before it is sent, it cannot be resent', 'not_sent' === Mailhouse_Resend::unavailable( $email ) );

// One unsubscribes after it was queued and before their turn: skipped.
$queued = Mailhouse_Queue::enqueue_campaign( $email );
check( 'the first send queues the six subscribed people in the tag', 6 === $queued, "queued $queued" );
check( 'and remembers when the list was read', '' !== (string) get_post_meta( $email, '_mailhouse_queued_at', true ) );

$GLOBALS['mhr_refuse']['fails@resend.test'] = 'Mailbox unavailable (550 5.1.1)';

$wpdb->update( $mhr_subscribers, array( 'status' => 'unsubscribed' ), array( 'id' => $people['skipped'] ) );

for ( $i = 0; $i < 3; $i++ ) {
	$wpdb->query( $wpdb->prepare( "UPDATE {$mhr_queue} SET scheduled_at = %s WHERE campaign_id = %d AND status = 'pending'", gmdate( 'Y-m-d H:i:s', time() - 60 ), $email ) ); // phpcs:ignore
	mhr_drain();
}

$rows = mhr_rows( $email );

check( 'a message refused three times is failed, with what the transport said', 'failed' === $rows['fails'][0]->status && 'Mailbox unavailable (550 5.1.1)' === $rows['fails'][0]->error, wp_json_encode( $rows['fails'][0] ) );
check( 'the one who left before their turn was skipped', 'skipped' === $rows['skipped'][0]->status );
check( 'and the campaign is marked sent, though some failed', 'sent' === Mailhouse_Emails::status( $email ) );

// The person is back now; and one failed before 1.12.0, with the reason
// only in the email log.
$wpdb->update( $mhr_subscribers, array( 'status' => 'subscribed' ), array( 'id' => $people['skipped'] ) );
$wpdb->update(
	$mhr_queue,
	array(
		'status' => 'failed',
		'error'  => 'Delivery failed. See the email log for the reason.',
	),
	array( 'id' => $rows['oldfail'][0]->id )
);
$wpdb->insert(
	$mhr_log,
	array(
		'created_at'    => mailhouse_now(),
		'status'        => 'failed',
		'to_email'      => 'oldfail@resend.test',
		'subject'       => 'Resend test issue',
		'error'         => 'SMTP Error: 552 Mailbox full',
		'campaign_id'   => $email,
		'subscriber_id' => $people['oldfail'],
	)
);
$wpdb->update( $mhr_queue, array( 'opened_at' => mailhouse_now(), 'opens' => 2, 'clicked_at' => mailhouse_now(), 'clicks' => 1 ), array( 'id' => $rows['got1'][0]->id ) );

// They left after it went: the unsubscribe counts against the email, and
// they are not sent it again.
$wpdb->update( $mhr_subscribers, array( 'status' => 'unsubscribed' ), array( 'id' => $people['unsub'] ) );

// And somebody joined after the list was read.
$people['late'] = mhr_subscriber( 'late', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ), 'confirmed_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ) );
Mailhouse_Tags::attach( $people['late'], array( $tag ) );

$missed = Mailhouse_Resend::missed( $email, true );
$others = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mhr_subscribers}" ) - (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Mailhouse_Tags::pivot() . ' WHERE tag_id = %d', $tag ) ); // phpcs:ignore

check( 'unsub was sent it before leaving, so three people have it', 3 === $missed['got'], wp_json_encode( $missed ) );
check( 'two failed', 2 === $missed['reasons']['failed'], wp_json_encode( $missed['reasons'] ) );
check( 'one was skipped', 1 === $missed['reasons']['skipped'] );
check( 'one is not confirmed', 1 === $missed['reasons']['unconfirmed'] );
check( 'one is bounced', 1 === $missed['reasons']['bounced'] );
check( 'one joined after it was sent', 1 === $missed['reasons']['joined_after'] );
check( 'everyone else on the site is outside the tag', $others === $missed['reasons']['outside_tag'], "expected $others, got {$missed['reasons']['outside_tag']}" );
check( 'nothing is put down as still to send or not queued', 0 === $missed['reasons']['waiting'] && 0 === $missed['reasons']['not_queued'] );

$reasons = wp_list_pluck( $missed['failures'], 'count', 'reason' );
check( 'the failure reasons include what the transport said', isset( $reasons['Mailbox unavailable (550 5.1.1)'] ), wp_json_encode( $missed['failures'] ) );
check( 'and, for a failure from before 1.12.0, what the email log says', isset( $reasons['SMTP Error: 552 Mailbox full'] ), wp_json_encode( $missed['failures'] ) );
check( 'the skip says why', 'No longer subscribed.' === $missed['skips'][0]['reason'], wp_json_encode( $missed['skips'] ) );

$counts = Mailhouse_Resend::counts( $email );
check( 'to the people who have not got it: 2 failed, 1 skipped, 1 late', 4 === $counts['missed'], wp_json_encode( $counts ) );
check( 'to everybody: the six subscribed in the tag now', 6 === $counts['all'] && 2 === $counts['got'], wp_json_encode( $counts ) );
check( 'the short summary names the reasons', false !== strpos( Mailhouse_Resend::summary( $missed ), '2 failed' ), Mailhouse_Resend::summary( $missed ) );

// ---------------------------------------------------------------------------
echo "== The report and the Emails list ==\n";

$_GET = array( 'email' => $email );
$html = mhr_render( 'the report', array( new Mailhouse_Report_Screen(), 'render' ) );

check( 'it says who has not got it', false !== strpos( $html, 'Who has not got it' ) && false !== strpos( $html, 'Joined after it was sent' ) && false !== strpos( $html, 'Not confirmed' ) && false !== strpos( $html, 'Outside the tag' ) );
check( 'with the failure reasons', false !== strpos( $html, 'Mailbox unavailable (550 5.1.1)' ) && false !== strpos( $html, 'SMTP Error: 552 Mailbox full' ) );
check( 'it offers both choices, with how many each reaches', false !== strpos( $html, 'Only the people who have not got it: 4 people' ) && false !== strpos( $html, 'Everybody on the list: 6 people' ) );
check( 'with a warning, and a box to tick, for everybody', false !== strpos( $html, 'sends the same email twice' ) && false !== strpos( $html, 'I understand that 2 people will get this email a second time.' ) && false !== strpos( $html, 'name="mailhouse_resend_sure"' ) );
check( 'and a confirmation before sending', false !== strpos( $html, 'window.confirm' ) && false !== strpos( $html, 'Send this email to the 4 people who have not got it?' ) );
check( 'it carries the number of resends so far, for the double-click check', false !== strpos( $html, 'name="mailhouse_resend_seq" value="0"' ) );
check( 'it says it goes at the sending speed', false !== strpos( $html, 'sending speed, 500 emails per minute' ) );

$emails = new Mailhouse_Emails();
$cell   = mhr_render( 'the Results column', static function () use ( $emails, $email ) { $emails->column( 'mailhouse_stats', $email ); } );

check( 'the Emails list says how many have not got it, and why', false !== strpos( $cell, '7 have not got it:' ) || false !== strpos( $cell, 'have not got it: ' ), $cell );
check( 'with the reasons named', false !== strpos( $cell, 'failed' ) && false !== strpos( $cell, 'not confirmed' ), $cell );
check( 'and a link to resend', false !== strpos( $cell, 'Why, and resend' ) );
check( 'the row has a Resend action', isset( $emails->row_actions( array(), get_post( $email ) )['mailhouse_resend'] ) );

// ---------------------------------------------------------------------------
echo "== Only the people who have not got it ==\n";

unset( $GLOBALS['mhr_refuse']['fails@resend.test'] );

$before = $rows;
$result = Mailhouse_Resend::start( $email, Mailhouse_Resend::MISSED, 1 );
check( 'a form showing a different number of resends is refused', is_wp_error( $result ) && 'already' === $result->get_error_code() );

// Two clicks arriving together: the one that finds the lock taken sends nothing.
add_option( 'mailhouse_resend_lock_' . $email, time(), '', false );
$result = Mailhouse_Resend::start( $email, Mailhouse_Resend::MISSED, 0 );
check( 'while another request holds the lock, nothing is queued', is_wp_error( $result ) && 'already' === $result->get_error_code() && 4 === Mailhouse_Resend::counts( $email )['missed'] );
update_option( 'mailhouse_resend_lock_' . $email, time() - 600, false );
$result = Mailhouse_Resend::start( $email, Mailhouse_Resend::MISSED, 0 );
check( 'a lock left by a request that died is taken over: four are queued', 4 === $result, is_wp_error( $result ) ? $result->get_error_message() : (string) $result );
check( 'and the lock is let go', false === get_option( 'mailhouse_resend_lock_' . $email ) );
check( 'four are queued', 4 === $result, is_wp_error( $result ) ? $result->get_error_message() : (string) $result );
check( 'the email is sending again', 'sending' === Mailhouse_Emails::status( $email ) );

$again = Mailhouse_Resend::start( $email, Mailhouse_Resend::MISSED, 0 );
check( 'the same click again sends nothing more', is_wp_error( $again ) );

$rows = mhr_rows( $email );
check( 'the failed and skipped rows are tried again where they are', $rows['fails'][0]->id === $before['fails'][0]->id && 'pending' === $rows['fails'][0]->status && 'pending' === $rows['skipped'][0]->status && 'pending' === $rows['oldfail'][0]->status );
check( 'the late joiner is added to the first send', 1 === count( $rows['late'] ) && 0 === (int) $rows['late'][0]->send_round );
check( 'nobody unconfirmed, unsubscribed, bounced or outside the tag is queued', ! isset( $rows['unconf'] ) && 1 === count( $rows['unsub'] ) && ! isset( $rows['bounced'] ) && ! isset( $rows['outside'] ) );
check( 'those who have it keep their one row, opens and clicks', 1 === count( $rows['got1'] ) && 2 === (int) $rows['got1'][0]->opens && 1 === (int) $rows['got1'][0]->clicks );

$GLOBALS['mhr_mail'] = array();
mhr_drain();
sort( $GLOBALS['mhr_mail'] );

check( 'exactly those four get it', array( 'fails@resend.test', 'late@resend.test', 'oldfail@resend.test', 'skipped@resend.test' ) === $GLOBALS['mhr_mail'], wp_json_encode( $GLOBALS['mhr_mail'] ) );
check( 'and the email is sent again', 'sent' === Mailhouse_Emails::status( $email ) );

$first = Mailhouse_Stats::campaign( $email, true );
check( 'the first send now reached seven, its opens and clicks kept', 7 === $first['sent'] && 1 === $first['opened'] && 1 === $first['clicked'], wp_json_encode( $first ) );

$missed = Mailhouse_Resend::missed( $email );
check( 'who has not got it is counted afresh', 7 === $missed['got'] && 0 === $missed['reasons']['failed'] && 0 === $missed['reasons']['joined_after'], wp_json_encode( $missed ) );
check( 'the resend is in the history', 1 === count( Mailhouse_Resend::history( $email ) ) && 'missed' === Mailhouse_Resend::history( $email )[0]['mode'] );
check( 'and now there is nobody left to send it to', 0 === Mailhouse_Resend::counts( $email )['missed'] );

$nobody = Mailhouse_Resend::start( $email, Mailhouse_Resend::MISSED, 1 );
check( 'asked anyway, it sends nothing and adds no history', 0 === $nobody && 1 === count( Mailhouse_Resend::history( $email ) ) && 'sent' === Mailhouse_Emails::status( $email ) );

// ---------------------------------------------------------------------------
echo "== Everybody on the list again ==\n";

$where = mhr_post_form( $email, array( 'mailhouse_resend_mode' => 'all', 'mailhouse_resend_seq' => 1 ) );
check( 'without the box ticked, nothing is sent', false !== strpos( $where, 'why=unsure' ) && 1 === count( Mailhouse_Resend::rounds( $email ) ), $where );

$where = mhr_post_form( $email, array( 'mailhouse_resend_mode' => 'all', 'mailhouse_resend_seq' => 1, 'mailhouse_resend_sure' => 1 ) );
check( 'with it ticked, everybody is queued', false !== strpos( $where, 'resend=all' ) && false !== strpos( $where, 'queued=6' ), $where );

$where = mhr_post_form( $email, array( 'mailhouse_resend_mode' => 'all', 'mailhouse_resend_seq' => 1, 'mailhouse_resend_sure' => 1 ) );
check( 'a double click is told it was already started', false !== strpos( $where, 'why=already' ), $where );

check( 'it is a second send', array( 0, 1 ) === Mailhouse_Resend::rounds( $email ) );

$rows = mhr_rows( $email );
check( 'each of the six has a second row, in round 1', 2 === count( $rows['got1'] ) && 1 === (int) $rows['got1'][1]->send_round && 2 === count( $rows['late'] ) );
check( 'nobody unsubscribed, unconfirmed or bounced is queued', 1 === count( $rows['unsub'] ) && ! isset( $rows['unconf'] ) && ! isset( $rows['bounced'] ) );

$wpdb->suppress_errors( true );
$dup = $wpdb->insert(
	$mhr_queue,
	array(
		'campaign_id'   => $email,
		'subscriber_id' => $people['got1'],
		'email'         => 'got1@resend.test',
		'status'        => 'pending',
		'scheduled_at'  => mailhouse_now(),
		'send_round'    => 1,
	)
);
$wpdb->suppress_errors( false );
check( 'the database refuses a second row for one person in one send', false === $dup );

// The sending speed: two a minute is two a run.
Mailhouse_Settings::set( array( 'batch_size' => 2, 'batch_unit' => 'minute' ) );
delete_transient( 'mailhouse_queue_lock' );
Mailhouse_Pace::reset();
$GLOBALS['mhr_mail'] = array();
$sent = Mailhouse_Queue::process();
check( 'it goes at the sending speed: two a minute sends two in a run', 2 === $sent && 2 === count( $GLOBALS['mhr_mail'] ), "sent $sent" );

Mailhouse_Settings::set( array( 'batch_size' => 500, 'batch_unit' => 'minute' ) );
mhr_drain();
$counts = array_count_values( $GLOBALS['mhr_mail'] );

check( 'each of the six got it once more', 6 === count( $counts ) && array( 1 ) === array_values( array_unique( $counts ) ), wp_json_encode( $counts ) );

$first = Mailhouse_Stats::campaign( $email, true, 0 );
$round = Mailhouse_Stats::campaign( $email, true, 1 );
check( 'the first send’s report is as it was', 7 === $first['sent'] && 1 === $first['opened'] && 1 === $first['clicked'], wp_json_encode( $first ) );
check( 'the second send has its own', 6 === $round['sent'] && 0 === $round['opened'] && 1 === $round['round'], wp_json_encode( $round ) );
check( 'the Emails list counts the first send', 7 === Mailhouse_Queue::campaign_stats( $email, 0 )['sent'] && 13 === Mailhouse_Queue::campaign_stats( $email )['sent'] );

$_GET  = array( 'email' => $email, 'round' => 1 );
$html  = mhr_render( 'the second send’s report', array( new Mailhouse_Report_Screen(), 'render' ) );
check( 'it can be chosen beside the first', false !== strpos( $html, 'First send' ) && false !== strpos( $html, 'Sent to everybody again' ) && false !== strpos( $html, 'aria-current="page">Sent to everybody again' ) );
check( 'the history lists both resends', false !== strpos( $html, 'to the people who had not got it, 4 queued' ) && false !== strpos( $html, 'to everybody again, 6 queued' ) );

$_GET = array( 'email' => $email, 'resend' => 'all', 'queued' => 6 );
$html = mhr_render( 'the report after a resend', array( new Mailhouse_Report_Screen(), 'render' ) );
check( 'it says what was queued, and at what speed', false !== strpos( $html, 'Queued to send to everybody again: 6 people.' ) );

$cell = mhr_render( 'the Results column after a resend', static function () use ( $emails, $email ) { $emails->column( 'mailhouse_stats', $email ); } );
check( 'the Emails list shows the first send and the send to everybody again', false !== strpos( $cell, '7 sent' ) && false !== strpos( $cell, 'Sent to everybody again: 6 sent' ), $cell );

// Without rounds in the table, only the people who have not got it.
$wpdb->query( "DELETE FROM {$mhr_queue} WHERE campaign_id = " . (int) $email . ' AND send_round > 0' ); // phpcs:ignore
$wpdb->query( "ALTER TABLE {$mhr_queue} ADD UNIQUE KEY campaign_subscriber (campaign_id,subscriber_id)" ); // phpcs:ignore
Mailhouse_Resend::flush_key_check();
check( 'with the old key back, everybody again is not offered', 'schema' === Mailhouse_Resend::unavailable( $email, Mailhouse_Resend::ALL ) && '' === Mailhouse_Resend::unavailable( $email, Mailhouse_Resend::MISSED ) );
Mailhouse_Install::drop_old_queue_key();
Mailhouse_Resend::flush_key_check();

// ---------------------------------------------------------------------------
echo "== Not for campaigns from Mailhouse Central, or automatic emails ==\n";

$central = wp_insert_post(
	array(
		'post_type'   => Mailhouse_Emails::POST_TYPE,
		'post_status' => 'publish',
		'post_title'  => 'Resend test central',
	)
);
$mhr_posts[] = $central;
update_post_meta( $central, '_mailhouse_type', 'newsletter' );
update_post_meta( $central, '_mailhouse_status', 'sent' );
update_post_meta( $central, Mailhouse_Central_Campaigns::META, wp_generate_uuid4() );

check( 'a campaign from the centre cannot be resent', 'central' === Mailhouse_Resend::unavailable( $central ) );
$refused = Mailhouse_Resend::start( $central, Mailhouse_Resend::MISSED, 0 );
check( 'and starting one anyway is refused', is_wp_error( $refused ) && 'central' === $refused->get_error_code() );
check( 'it has no Resend action', ! isset( $emails->row_actions( array(), get_post( $central ) )['mailhouse_resend'] ) );

$_GET = array( 'email' => $central );
$html = mhr_render( 'the report of a campaign from the centre', array( new Mailhouse_Report_Screen(), 'render' ) );
check( 'its report says resend is off, and why', false !== strpos( $html, 'Resend is off for campaigns from Mailhouse Central' ) && false === strpos( $html, 'mailhouse_resend_mode' ) );

$welcome = wp_insert_post(
	array(
		'post_type'   => Mailhouse_Emails::POST_TYPE,
		'post_status' => 'publish',
		'post_title'  => 'Resend test welcome',
	)
);
$mhr_posts[] = $welcome;
update_post_meta( $welcome, '_mailhouse_type', 'welcome' );
check( 'an automatic email cannot be resent', 'automatic' === Mailhouse_Resend::unavailable( $welcome ) );

$_GET = array();

mailhouse_test_results();
