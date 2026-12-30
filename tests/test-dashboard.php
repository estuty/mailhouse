<?php
/**
 * The dashboard, the email reports, a subscriber's history and the menu
 * they hang off (1.8.0).
 *
 * The statistics are checked against a small world laid down in March 2020,
 * where no other suite leaves anything: every figure below is worked out by
 * hand from the fixtures, including what lands on which day when the clocks
 * change, and in a time zone half an hour off UTC. Then the screens are
 * rendered with tracking on and off, the old Tags and Tools addresses are
 * followed, and the queries are run against a list of a few hundred thousand
 * sends to see that they stay on their indexes.
 *
 * Usage: php tests/test-dashboard.php
 *
 * @package Mailhouse
 */

define( 'WP_ADMIN', true );

require __DIR__ . '/bootstrap.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

global $wpdb;

$mhd_issues = array();

set_error_handler(
	function ( $no, $string, $file, $line ) use ( &$mhd_issues ) {
		if ( false !== strpos( str_replace( '\\', '/', $file ), '/mailhouse/' ) ) {
			$mhd_issues[] = "$string in $file:$line";
		}

		return true;
	}
);

// Nothing should actually be sent while this runs.
add_filter(
	'pre_wp_mail',
	function () {
		return true;
	},
	1
);

$mhd_admin = get_users( array( 'role' => 'administrator', 'number' => 1 ) );

if ( ! $mhd_admin ) {
	exit( "No administrator on this site; the admin screens cannot be tested.\n" );
}

wp_set_current_user( $mhd_admin[0]->ID );

$mhd_saved = array(
	'timezone_string' => get_option( 'timezone_string' ),
	'gmt_offset'      => get_option( 'gmt_offset' ),
	'start_of_week'   => get_option( 'start_of_week' ),
	'track_opens'     => mailhouse_option( 'track_opens' ),
	'track_clicks'    => mailhouse_option( 'track_clicks' ),
);

$mhd_subscribers = Mailhouse_Subscribers::table();
$mhd_queue       = Mailhouse_Queue::table();
$mhd_posts       = array();

/**
 * A subscriber with exactly the dates given.
 *
 * @param string $slug   Short name, used in the address.
 * @param array  $fields Columns to set.
 * @return int Id.
 */
function mhd_subscriber( $slug, $fields = array() ) {
	global $wpdb;

	$wpdb->insert(
		Mailhouse_Subscribers::table(),
		array_merge(
			array(
				'email'      => $slug . '@dash.test',
				'first_name' => ucfirst( $slug ),
				'status'     => 'subscribed',
				'source'     => 'form',
				'manage_key' => mailhouse_token( 16 ),
				'created_at' => '2020-03-01 00:00:00',
				'updated_at' => '2020-03-01 00:00:00',
			),
			$fields
		)
	);

	return (int) $wpdb->insert_id;
}

/**
 * One send of one email to one subscriber.
 *
 * @param int   $campaign   Email id.
 * @param int   $subscriber Subscriber id.
 * @param array $fields     Columns to set.
 * @return int Id.
 */
function mhd_send( $campaign, $subscriber, $fields = array() ) {
	global $wpdb;

	$row = Mailhouse_Subscribers::get( $subscriber );

	$wpdb->insert(
		Mailhouse_Queue::table(),
		array_merge(
			array(
				'campaign_id'   => $campaign,
				'subscriber_id' => $subscriber,
				'email'         => $row ? $row->email : '',
				'status'        => 'sent',
				'scheduled_at'  => '2020-03-26 09:00:00',
				'sent_at'       => '2020-03-26 09:00:00',
			),
			$fields
		)
	);

	return (int) $wpdb->insert_id;
}

/**
 * An email of a given type.
 *
 * @param string $title  Title.
 * @param string $type   newsletter, welcome...
 * @param string $status Send status.
 * @return int Id.
 */
function mhd_email( $title, $type = 'newsletter', $status = 'sent' ) {
	$id = wp_insert_post(
		array(
			'post_type'   => Mailhouse_Emails::POST_TYPE,
			'post_status' => 'publish',
			'post_title'  => $title,
		)
	);

	update_post_meta( $id, '_mailhouse_type', $type );

	if ( $status ) {
		update_post_meta( $id, '_mailhouse_status', $status );
	}

	$GLOBALS['mhd_posts'][] = $id;

	return $id;
}

/**
 * Render something and return the HTML, failing on anything it raised.
 *
 * @param string   $label  What it is.
 * @param callable $render Prints it.
 * @return string
 */
function mhd_render( $label, $render ) {
	global $mhd_issues;

	$mhd_issues = array();
	ob_start();

	try {
		$render();
		$html = (string) ob_get_clean();
	} catch ( Throwable $e ) {
		ob_end_clean();
		$html         = '';
		$mhd_issues[] = get_class( $e ) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
	}

	check( "$label renders cleanly", '' !== $html && ! $mhd_issues, $mhd_issues ? implode( ' | ', $mhd_issues ) : 'empty output' );

	return $html;
}

/**
 * Whatever this run left behind.
 *
 * @return void
 */
function mhd_cleanup() {
	global $wpdb;

	$subscribers = Mailhouse_Subscribers::table();
	$queue       = Mailhouse_Queue::table();

	$ids = array_map( 'intval', $wpdb->get_col( "SELECT id FROM {$subscribers} WHERE email LIKE '%@dash.test' OR email LIKE '%@scale.dash.test'" ) ); // phpcs:ignore

	if ( $ids ) {
		foreach ( array_chunk( $ids, 5000 ) as $chunk ) {
			$wpdb->query( "DELETE FROM {$queue} WHERE subscriber_id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore
			$wpdb->query( "DELETE FROM {$subscribers} WHERE id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore
		}
	}

	$wpdb->query( "DELETE FROM {$queue} WHERE campaign_id >= 900000000 OR email LIKE '%@dash.test'" ); // phpcs:ignore

	foreach ( $GLOBALS['mhd_posts'] as $id ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$queue} WHERE campaign_id = %d", $id ) ); // phpcs:ignore
		delete_transient( 'mailhouse_cstats_' . $id );
		wp_delete_post( $id, true );
	}

	foreach ( range( 900000000, 900000009 ) as $fake ) {
		delete_transient( 'mailhouse_cstats_' . $fake );
	}

	$GLOBALS['mhd_posts'] = array();
}

mhd_cleanup();

update_option( 'timezone_string', 'Europe/London' );
update_option( 'start_of_week', 1 );

// ---------------------------------------------------------------------------
echo "== Schema ==\n";

check( 'the schema version is 1.14.0', '1.14.0' === Mailhouse_Install::DB_VERSION && '1.14.0' === get_option( Mailhouse_Install::DB_OPTION ) );

$mhd_columns = static function ( $table ) use ( $wpdb ) {
	return $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore
};

$mhd_indexes = static function ( $table ) use ( $wpdb ) {
	$out = array();

	foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM {$table}" ) as $row ) { // phpcs:ignore
		$out[ $row->Key_name ][] = $row->Column_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	return $out;
};

check( 'subscribers have a bounced_at column', in_array( 'bounced_at', $mhd_columns( $mhd_subscribers ), true ) );
check( 'the queue has an unsubscribed_at column', in_array( 'unsubscribed_at', $mhd_columns( $mhd_queue ), true ) );

$mhd_qi = $mhd_indexes( $mhd_queue );
$mhd_si = $mhd_indexes( $mhd_subscribers );

check( 'queue: (subscriber_id, sent_at) index', isset( $mhd_qi['subscriber_sent'] ) && array( 'subscriber_id', 'sent_at' ) === $mhd_qi['subscriber_sent'] );
check( 'queue: (campaign_id, sent_at) index', isset( $mhd_qi['campaign_sent'] ) && array( 'campaign_id', 'sent_at' ) === $mhd_qi['campaign_sent'] );
check( 'queue: (sent_at, opened_at, clicked_at) index covers the open and click rates', isset( $mhd_qi['sent_at'] ) && array( 'sent_at', 'opened_at', 'clicked_at' ) === $mhd_qi['sent_at'] );
check( 'queue: opened_at, clicked_at and bounced_at indexes', isset( $mhd_qi['opened_at'], $mhd_qi['clicked_at'], $mhd_qi['bounced_at'] ) );
check( 'subscribers: confirmed_at, unsubscribed_at and bounced_at indexes', isset( $mhd_si['confirmed_at'], $mhd_si['unsubscribed_at'], $mhd_si['bounced_at'] ) );
check( 'the indexes that were there are still there', isset( $mhd_qi['campaign_subscriber_guest_round'], $mhd_qi['status_scheduled'], $mhd_qi['provider_message'], $mhd_si['created_at'], $mhd_si['email'] ) );

// An upgrade from 1.7.1 dates the addresses already retired.
$mhd_old = mhd_subscriber(
	'retired',
	array(
		'status'     => 'bounced',
		'updated_at' => '2020-02-02 02:02:02',
	)
);
$mhd_live = mhd_subscriber( 'notretired', array( 'updated_at' => '2020-02-03 03:03:03' ) );

update_option( Mailhouse_Install::DB_OPTION, '1.7.1' );
Mailhouse_Install::install();

check( 'upgrading from 1.7.1 records the new schema version', '1.14.0' === get_option( Mailhouse_Install::DB_OPTION ) );
check( 'and dates a retired address by when its row last changed', '2020-02-02 02:02:02' === Mailhouse_Subscribers::get( $mhd_old )->bounced_at );
check( 'and leaves everybody else undated', null === Mailhouse_Subscribers::get( $mhd_live )->bounced_at );

Mailhouse_Subscribers::delete( array( $mhd_old, $mhd_live ) );

// ---------------------------------------------------------------------------
echo "== The period ==\n";

// Noon on 31 March 2020 in London: two days after the clocks went forward.
$mhd_now = strtotime( '2020-03-31 11:00:00 UTC' );

$r7 = Mailhouse_Stats::range( array( 'range' => '7' ), $mhd_now );

check( 'the last 7 days are 7 days ending today', 7 === $r7['days'] && '2020-03-25' === $r7['from'] && '2020-03-31' === $r7['to'] );
check( 'and start and end at local midnight, in UTC', '2020-03-25 00:00:00' === $r7['start_utc'] && '2020-03-31 23:00:00' === $r7['end_utc'] );
check( 'the period before is as long and ends where this one starts', array( '2020-03-18 00:00:00', '2020-03-25 00:00:00' ) === $r7['prev_utc'] );
check( 'grouped by day unless asked otherwise, and compared by default', 'day' === $r7['group'] && true === $r7['compare'] && false === $r7['adjusted'] );

$r = Mailhouse_Stats::range( array(), $mhd_now );
check( 'nothing asked for is the last 30 days', '30' === $r['preset'] && 30 === $r['days'] );

$r = Mailhouse_Stats::range( array( 'range' => '365' ), $mhd_now );
check( 'a period that is not offered falls back to 30 days', '30' === $r['preset'] );

$r = Mailhouse_Stats::range( array( 'range' => '90' ), $mhd_now );
check( '90 days is still grouped by day unless asked', 90 === $r['days'] && 'day' === $r['group'] );

$r = Mailhouse_Stats::range( array( 'range' => 'custom', 'from' => '2020-03-20', 'to' => '2020-03-10' ), $mhd_now );
check( 'custom dates the wrong way round are swapped', '2020-03-10' === $r['from'] && '2020-03-20' === $r['to'] && 11 === $r['days'] );

$r = Mailhouse_Stats::range( array( 'range' => 'custom', 'from' => '2020-03-28', 'to' => '2020-05-01' ), $mhd_now );
check( 'a custom end in the future stops at today', '2020-03-31' === $r['to'] && '2020-03-28' === $r['from'] );

$r = Mailhouse_Stats::range( array( 'range' => 'custom', 'from' => '2015-01-01', 'to' => '2020-03-31' ), $mhd_now );
check( 'a custom period is two years at most', Mailhouse_Stats::MAX_DAYS === $r['days'] );
check( 'and a long one asked for by day is grouped by month instead, and says so', 'month' === $r['group'] && $r['adjusted'] );

$r = Mailhouse_Stats::range( array( 'range' => 'custom', 'from' => '2020-02-30', 'to' => 'yesterday' ), $mhd_now );
check( 'dates that are not dates fall back to 30 days', '30' === $r['preset'] );

$r = Mailhouse_Stats::range( array( 'range' => '90', 'group' => 'month', 'compare' => '0' ), $mhd_now );
check( 'group by month and no comparison, when asked', 'month' === $r['group'] && false === $r['compare'] );

check( 'without a comparison there is no previous period in the figures', null === Mailhouse_Stats::summary( $r )['previous'] );

$r30 = Mailhouse_Stats::range( array( 'range' => '30', 'group' => 'week' ), $mhd_now );
$b   = Mailhouse_Stats::buckets( $r30['start'], $r30['end'], 'week' );
check( 'weeks start on Monday when the site says so', array( '2020-03-02', '2020-03-09', '2020-03-16', '2020-03-23', '2020-03-30' ) === array_keys( $b ) );

update_option( 'start_of_week', 0 );
$b = Mailhouse_Stats::buckets( $r30['start'], $r30['end'], 'week' );
check( 'and on Sunday when it says that, the first week being part of one', array( '2020-03-01', '2020-03-08', '2020-03-15', '2020-03-22', '2020-03-29' ) === array_keys( $b ) && 'Mar 2' === reset( $b )['label'] );
update_option( 'start_of_week', 1 );

$b = Mailhouse_Stats::buckets( $r7['start'], $r7['end'], 'day' );
check( 'a day slot for each of the 7 days, across the change of clocks', 7 === count( $b ) && '2020-03-29' === array_keys( $b )[4] );

check( 'range_label names a preset', 'Last 7 days' === Mailhouse_Stats::range_label( $r7 ) );

// ---------------------------------------------------------------------------
echo "== Statistics ==\n";

Mailhouse_Settings::set(
	array(
		'track_opens'  => true,
		'track_clicks' => true,
	)
);

$a = mhd_subscriber( 'ann', array( 'created_at' => '2020-03-26 10:00:00', 'confirmed_at' => '2020-03-26 10:05:00', 'last_name' => 'Able' ) );
$b = mhd_subscriber( 'bob', array( 'created_at' => '2020-03-27 08:00:00', 'confirmed_at' => '2020-03-27 08:10:00', 'unsubscribed_at' => '2020-03-29 12:00:00', 'status' => 'unsubscribed' ) );
$c = mhd_subscriber( 'cat', array( 'created_at' => '2020-03-10 08:00:00', 'confirmed_at' => '2020-03-10 08:00:00', 'bounced_at' => '2020-03-30 07:00:00', 'status' => 'bounced', 'source' => 'csv' ) );
$d = mhd_subscriber( 'dan', array( 'created_at' => '2020-03-28 08:00:00', 'status' => 'pending', 'source' => 'block' ) );
$e = mhd_subscriber( 'eve', array( 'created_at' => '2020-03-20 08:00:00', 'confirmed_at' => '2020-03-20 08:00:00', 'source' => 'admin' ) );
// 23:30 UTC on the 30th is half past midnight on the 31st in London.
$f = mhd_subscriber( 'fay', array( 'created_at' => '2020-03-30 23:30:00', 'confirmed_at' => '2020-03-30 23:30:00' ) );

$n1 = mhd_email( 'Dash spring issue' );
$n0 = mhd_email( 'Dash winter issue' );
$w  = mhd_email( 'Dash welcome', 'welcome', '' );

mhd_send( $n1, $a, array( 'opened_at' => '2020-03-26 12:00:00', 'clicked_at' => '2020-03-26 12:01:00', 'opens' => 2, 'clicks' => 1 ) );
mhd_send( $n1, $b, array( 'opened_at' => '2020-03-27 15:00:00', 'opens' => 1, 'unsubscribed_at' => '2020-03-29 12:00:00' ) );
mhd_send( $n1, $c, array( 'bounced_at' => '2020-03-26 10:00:00', 'bounce_class' => 'hard', 'bounce_reason' => 'No such mailbox' ) );
mhd_send( $n1, $e, array( 'status' => 'failed', 'sent_at' => null, 'error' => 'Refused' ) );
mhd_send( $w, $a, array( 'sent_at' => '2020-03-26 10:06:00', 'scheduled_at' => '2020-03-26 10:06:00' ) );
mhd_send( $n0, $e, array( 'sent_at' => '2020-03-19 09:00:00', 'opened_at' => '2020-03-19 10:00:00', 'scheduled_at' => '2020-03-19 09:00:00' ) );

$t = Mailhouse_Stats::totals( $r7['start_utc'], $r7['end_utc'] );

check( 'signups in the period', 4 === $t['signups'], wp_json_encode( $t ) );
check( 'joined (confirmed) in the period', 3 === $t['joined'] );
check( 'unsubscribes and bounces in the period', 1 === $t['unsubscribes'] && 1 === $t['bounces'] );
check( 'net growth is joined less unsubscribed less bounced', 1 === $t['net'] );
check( 'emails sent, newsletters and automated alike, failures not', 4 === $t['sent'] );
check( 'opened and clicked, of the emails sent in the period', 2 === $t['opened'] && 1 === $t['clicked'] );

$p = Mailhouse_Stats::totals( $r7['prev_utc'][0], $r7['prev_utc'][1] );
check( 'and the period before, counted the same way', 1 === $p['signups'] && 1 === $p['joined'] && 1 === $p['sent'] && 1 === $p['opened'] && 1 === $p['net'] );

$s = Mailhouse_Stats::summary( $r7 );
check( 'the summary carries both periods', $s['current'] === $t && $s['previous'] === $p );

$g = Mailhouse_Stats::subscriber_growth( $r7 );
check( 'subscriber growth has one slot a day', 7 === count( $g['labels'] ) && 7 === count( $g['values']['signups'] ) );
check( 'signups land on their local day', array( 0, 1, 1, 1, 0, 0, 1 ) === $g['values']['signups'], wp_json_encode( $g['values']['signups'] ) );
check( 'a signup at 23:30 UTC after the clocks change counts on the next day', 1 === $g['values']['signups'][6] && 1 === $g['values']['confirmations'][6] );
check( 'unsubscribes on their day', array( 0, 0, 0, 0, 1, 0, 0 ) === $g['values']['unsubscribes'] );

$act = Mailhouse_Stats::email_activity( $r7 );
check( 'sends by day', array( 0, 3 + 1, 0, 0, 0, 0, 0 ) === $act['values']['sent'] );
check( 'first opens by the day they happened', array( 0, 1, 1, 0, 0, 0, 0 ) === $act['values']['opened'] );
check( 'first clicks likewise', array( 0, 1, 0, 0, 0, 0, 0 ) === $act['values']['clicked'] );

$rw = Mailhouse_Stats::range( array( 'range' => '30', 'group' => 'week' ), $mhd_now );
$gw = Mailhouse_Stats::subscriber_growth( $rw );
check( 'grouped by week, the same signups add up per week', array( 0, 1, 1, 3, 1 ) === $gw['values']['signups'], wp_json_encode( $gw['values']['signups'] ) );

$rm = Mailhouse_Stats::range( array( 'range' => '90', 'group' => 'month' ), $mhd_now );
$gm = Mailhouse_Stats::subscriber_growth( $rm );
check( 'grouped by month, all of March in one slot', 6 === end( $gm['values']['signups'] ) && 'Mar 2020' === end( $gm['labels'] ) );

// Half an hour off UTC: midnight in Kolkata is 18:30 the day before in UTC.
update_option( 'timezone_string', 'Asia/Kolkata' );
$k  = mhd_subscriber( 'kolkata-in', array( 'created_at' => '2020-03-24 18:45:00' ) );
$k2 = mhd_subscriber( 'kolkata-out', array( 'created_at' => '2020-03-24 18:15:00' ) );
$rk = Mailhouse_Stats::range( array( 'range' => '7' ), $mhd_now );
$gk = Mailhouse_Stats::subscriber_growth( $rk );
check( 'in a half-hour zone the period starts at local midnight', '2020-03-24 18:30:00' === $rk['start_utc'] );
check( 'and a signup at 00:15 local is on the first day, one at 23:45 the day before is not counted', 1 === $gk['values']['signups'][0] && 5 === array_sum( $gk['values']['signups'] ), wp_json_encode( $gk['values']['signups'] ) );
Mailhouse_Subscribers::delete( array( $k, $k2 ) );
update_option( 'timezone_string', 'Europe/London' );

check( 'a rate when tracked', 50.0 === Mailhouse_Stats::rate( 2, 4, true ) );
check( 'zero when tracked and nobody opened', 0.0 === Mailhouse_Stats::rate( 0, 4, true ) );
check( 'no rate when not tracked and nothing recorded: never 0%', null === Mailhouse_Stats::rate( 0, 4, false ) );
check( 'a rate from what was recorded while tracking was on', 50.0 === Mailhouse_Stats::rate( 2, 4, false ) );
check( 'no rate when nothing was sent', null === Mailhouse_Stats::rate( 0, 0, true ) );

$rc = Mailhouse_Stats::recent_campaigns( $r7 );
check( 'recent newsletters: only the one sent in the period, not the automated email', 1 === count( $rc ) && $n1 === $rc[0]['id'] && $rc[0]['post'] instanceof WP_Post );

$cs = Mailhouse_Stats::campaign( $n1, true );
check( 'an email\'s totals', 4 === $cs['total'] && 3 === $cs['sent'] && 1 === $cs['failed'] && 2 === $cs['opened'] && 1 === $cs['clicked'], wp_json_encode( $cs ) );
check( 'with its unsubscribes and bounces', 1 === $cs['unsubscribed'] && 1 === $cs['bounced'] && 1 === $cs['hard'] && 0 === $cs['complained'] );
check( 'and when it went out', '2020-03-26 09:00:00' === $cs['first'] && '2020-03-26 09:00:00' === $cs['last'] );
check( 'a finished email\'s totals are kept for a few minutes', is_array( get_transient( 'mailhouse_cstats_' . $n1 ) ) );

$tl = Mailhouse_Stats::campaign_timeline( $n1, $cs, $mhd_now );
check( 'its timeline is by the hour for the first days', 'hour' === $tl['group'] && 1 === $tl['values']['opened'][3] && 2 === array_sum( $tl['values']['opened'] ) && 1 === array_sum( $tl['values']['clicked'] ), wp_json_encode( $tl['values'] ) );
check( 'nothing sent, no timeline', null === Mailhouse_Stats::campaign_timeline( $w, array( 'first' => '' ) ) );

$rows = Mailhouse_Stats::recipients( $n1, 'opened' );
check( 'who opened it, latest first', 2 === $rows['total'] && 'bob@dash.test' === $rows['rows'][0]->current_email );
$rows = Mailhouse_Stats::recipients( $n1, 'opened', 2, 1 );
check( 'a page at a time', 2 === $rows['total'] && 1 === count( $rows['rows'] ) && 'ann@dash.test' === $rows['rows'][0]->current_email );
$rows = Mailhouse_Stats::recipients( $n1, 'bounced' );
check( 'who bounced, and how', 1 === $rows['total'] && 'hard' === $rows['rows'][0]->bounce_class && 'No such mailbox' === $rows['rows'][0]->bounce_reason );
$rows = Mailhouse_Stats::recipients( $n1, 'unsubscribed' );
check( 'who unsubscribed after it', 1 === $rows['total'] && (int) $rows['rows'][0]->subscriber_id === $b );
$rows = Mailhouse_Stats::recipients( $n1, 'failed' );
check( 'who it could not reach', 1 === $rows['total'] && 'Refused' === $rows['rows'][0]->error );
$rows = Mailhouse_Stats::recipients( $n1, 'nonsense' );
check( 'an unknown view is the opened one', 2 === $rows['total'] );

$h = Mailhouse_Stats::subscriber_history( $a );
check( 'a subscriber\'s history: sent, opened, clicked', 2 === $h['sent'] && 1 === $h['opened'] && 1 === $h['clicked'] );
check( 'newest email first', 2 === count( $h['rows'] ) && $w === (int) $h['rows'][0]->campaign_id );
$h = Mailhouse_Stats::subscriber_history( $e );
check( 'a failed send is not in it', 1 === $h['sent'] && 1 === count( $h['rows'] ) && $n0 === (int) $h['rows'][0]->campaign_id );

$src = Mailhouse_Stats::sources( $r7 );
check( 'top signup sources, biggest first, in words', 'form' === $src[0]['source'] && 3 === $src[0]['count'] && 'Signup form' === $src[0]['label'] && 'block' === $src[1]['source'] );

$eng = Mailhouse_Stats::engaged( $r7 );
check( 'most engaged: clicks first, then opens', 2 === count( $eng ) && $a === $eng[0]['id'] && 1 === $eng[0]['clicked'] && $b === $eng[1]['id'] && 'Ann Able' === $eng[0]['name'] );

$feed = Mailhouse_Stats::activity( $r7, $rc );
check( 'recent activity, newest first', 'signup' === $feed[0]['type'] && $f === $feed[0]['id'] && 'bounced' === $feed[1]['type'] && 'unsubscribed' === $feed[2]['type'] );
check( 'somebody added already confirmed is one event, not two', 1 === count( array_filter( $feed, static function ( $event ) use ( $f ) {
	return 'campaign' !== $event['type'] && $f === $event['id'];
} ) ) );
check( 'a newsletter going out is in it', (bool) array_filter( $feed, static function ( $event ) use ( $n1 ) {
	return 'campaign' === $event['type'] && $n1 === $event['id'] && 3 === $event['sent'];
} ) );

// ---------------------------------------------------------------------------
echo "== Recording ==\n";

$now_sql = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
$old_sql = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
$live    = mhd_email( 'Dash live issue' );

$g1 = mhd_subscriber( 'gil', array( 'created_at' => $old_sql, 'confirmed_at' => $old_sql ) );
$g2 = mhd_subscriber( 'hal', array( 'created_at' => $old_sql, 'confirmed_at' => $old_sql ) );
$g3 = mhd_subscriber( 'ivy', array( 'created_at' => $old_sql, 'confirmed_at' => $old_sql ) );

$older = mhd_send( $n0, $g1, array( 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ) );
$q1    = mhd_send( $live, $g1, array( 'sent_at' => $now_sql, 'provider_message_id' => 'dash-msg-1' ) );
$q2    = mhd_send( $live, $g2, array( 'sent_at' => $old_sql ) );
$q3    = mhd_send( $live, $g3, array( 'sent_at' => $now_sql, 'provider_message_id' => 'dash-msg-3' ) );

Mailhouse_Subscribers::unsubscribe( Mailhouse_Subscribers::get( $g1 ), 'link' );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT unsubscribed_at FROM {$mhd_queue} WHERE id = %d", $q1 ) ); // phpcs:ignore
check( 'leaving by the link marks the last email they were sent', null !== $row->unsubscribed_at );
check( 'and not an earlier one', null === $wpdb->get_var( $wpdb->prepare( "SELECT unsubscribed_at FROM {$mhd_queue} WHERE id = %d", $older ) ) ); // phpcs:ignore

Mailhouse_Subscribers::unsubscribe( Mailhouse_Subscribers::get( $g2 ), 'one_click' );
check( 'an email more than 30 days before is not blamed', null === $wpdb->get_var( $wpdb->prepare( "SELECT unsubscribed_at FROM {$mhd_queue} WHERE id = %d", $q2 ) ) ); // phpcs:ignore

Mailhouse_Subscribers::set_status( Mailhouse_Subscribers::get( $g3 ), 'unsubscribed', 'admin' );
check( 'an administrator taking somebody off is not put down to an email', null === $wpdb->get_var( $wpdb->prepare( "SELECT unsubscribed_at FROM {$mhd_queue} WHERE id = %d", $q3 ) ) ); // phpcs:ignore

$j = mhd_subscriber( 'jay', array( 'created_at' => $old_sql ) );
Mailhouse_Subscribers::mark_bounced( Mailhouse_Subscribers::get( $j ), 'No such user' );
$jr = Mailhouse_Subscribers::get( $j );
check( 'retiring an address dates it', 'bounced' === $jr->status && null !== $jr->bounced_at && abs( strtotime( $jr->bounced_at . ' UTC' ) - time() ) < 60 );

$event = static function ( $type, $message, $email ) {
	return array(
		'email'       => $email,
		'type'        => $type,
		'reason'      => 'Mailbox full',
		'message_id'  => $message,
		'event_id'    => '',
		'occurred_at' => time() - 60,
	);
};

do_action( 'mailhouse_webhook_event', $event( 'soft', 'dash-msg-3', 'ivy@dash.test' ), null );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT bounced_at, bounce_class, bounce_reason, complained_at FROM {$mhd_queue} WHERE id = %d", $q3 ) ); // phpcs:ignore
check( 'a provider\'s soft bounce is written beside this site\'s own message', null !== $row->bounced_at && 'soft' === $row->bounce_class && 'Mailbox full' === $row->bounce_reason );

do_action( 'mailhouse_webhook_event', $event( 'hard', 'dash-msg-3', 'ivy@dash.test' ), null );
check( 'a hard bounce replaces it', 'hard' === $wpdb->get_var( $wpdb->prepare( "SELECT bounce_class FROM {$mhd_queue} WHERE id = %d", $q3 ) ) ); // phpcs:ignore

do_action( 'mailhouse_webhook_event', $event( 'soft', 'dash-msg-3', 'ivy@dash.test' ), null );
check( 'and nothing replaces a hard one', 'hard' === $wpdb->get_var( $wpdb->prepare( "SELECT bounce_class FROM {$mhd_queue} WHERE id = %d", $q3 ) ) ); // phpcs:ignore

do_action( 'mailhouse_webhook_event', $event( 'complaint', 'dash-msg-3', 'ivy@dash.test' ), null );
check( 'a complaint is written too', null !== $wpdb->get_var( $wpdb->prepare( "SELECT complained_at FROM {$mhd_queue} WHERE id = %d", $q3 ) ) ); // phpcs:ignore

check( 'a report that names somebody else is not about this message', false === Mailhouse_Queue::note_report( $event( 'hard', 'dash-msg-1', 'stranger@dash.test' ) ) );
check( 'a report without a message id is about no message', false === Mailhouse_Queue::note_report( $event( 'hard', '', 'gil@dash.test' ) ) );
check( 'a delivery is not a bounce', false === Mailhouse_Queue::note_report( $event( 'delivered', 'dash-msg-1', 'gil@dash.test' ) ) );

$wpdb->update( $mhd_queue, array( 'remote_job_id' => wp_generate_uuid4() ), array( 'id' => $q1 ) );
check( 'a Mailhouse Central message is left to the Central code', false === Mailhouse_Queue::note_report( $event( 'hard', 'dash-msg-1', 'gil@dash.test' ) ) );
$wpdb->update( $mhd_queue, array( 'remote_job_id' => null ), array( 'id' => $q1 ) );

// ---------------------------------------------------------------------------
echo "== Menu and addresses ==\n";

global $submenu, $menu, $_registered_pages, $_parent_pages;

$submenu           = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$menu              = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$_registered_pages = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

$mhd_admin_module = mailhouse()->module( 'admin' );

// WordPress adds the post type's item from its own admin_menu hook, which
// runs first.
_add_post_type_submenus();
$mhd_admin_module->menu();
$mhd_admin_module->order_menu();

$slugs = wp_list_pluck( $submenu['mailhouse'], 2 );
check( 'the menu has five items, in order', array( 'mailhouse', 'edit.php?post_type=mailhouse_email', 'mailhouse-subscribers', 'mailhouse-log', 'mailhouse-settings' ) === array_values( $slugs ), wp_json_encode( $slugs ) );
check( 'Tags, Tools and the report have no item', ! array_intersect( array( 'mailhouse-tags', 'mailhouse-tools', 'mailhouse-report' ), $slugs ) );
check( 'but their pages are still registered, so the old addresses open', isset( $_registered_pages[ get_plugin_page_hookname( 'mailhouse-tags', '' ) ], $_registered_pages[ get_plugin_page_hookname( 'mailhouse-tools', '' ) ], $_registered_pages[ get_plugin_page_hookname( 'mailhouse-report', '' ) ] ) );

$submenu['mailhouse'][] = array( 'Other', 'manage_options', 'other-plugin-page' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
array_unshift( $submenu['mailhouse'], array( 'Early', 'manage_options', 'early-plugin-page' ) );
$mhd_admin_module->order_menu();
check( 'another plugin\'s items keep their order, after ours', array( 'early-plugin-page', 'other-plugin-page' ) === array_slice( array_values( wp_list_pluck( $submenu['mailhouse'], 2 ) ), 5 ) );

check( 'the old Tags address goes to the Tags tab of Subscribers, carrying its arguments', admin_url( 'admin.php?page=mailhouse-subscribers&tab=tags&edit=7&mailhouse_notice=tag_saved' ) === Mailhouse_Admin::moved_url( array( 'page' => 'mailhouse-tags', 'edit' => '7', 'mailhouse_notice' => 'tag_saved' ) ) );
check( 'the old Tools address goes to the Tools tab of Settings', admin_url( 'admin.php?page=mailhouse-settings&tab=tools&mailhouse_notice=imported&imported=3&skipped=1' ) === Mailhouse_Admin::moved_url( array( 'page' => 'mailhouse-tools', 'mailhouse_notice' => 'imported', 'imported' => '3', 'skipped' => '1' ) ) );
check( 'what is carried along is cleaned', false === strpos( Mailhouse_Admin::moved_url( array( 'page' => 'mailhouse-tags', 'x"><script>' => '"><b>' ) ), '<' ) );
check( 'an address that has not moved stays put', '' === Mailhouse_Admin::moved_url( array( 'page' => 'mailhouse-subscribers' ) ) && '' === Mailhouse_Admin::moved_url( array() ) );
check( 'mailhouse_admin_url( tags ) names the new place', admin_url( 'admin.php?page=mailhouse-subscribers&tab=tags' ) === mailhouse_admin_url( 'tags' ) );
check( 'mailhouse_admin_url( tools ) likewise, with arguments after the tab', admin_url( 'admin.php?page=mailhouse-settings&tab=tools&x=1' ) === mailhouse_admin_url( 'tools', array( 'x' => 1 ) ) );

// What admin.php asks before it shows a page: a page taken out of the menu
// the wrong way is answered with "Sorry, you are not allowed".
$GLOBALS['pagenow'] = 'admin.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$GLOBALS['_wp_menu_nopriv']    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- what menu.php leaves for an administrator.
$GLOBALS['_wp_submenu_nopriv'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

foreach ( array_merge( Mailhouse_Admin::HIDDEN_PAGES, array( 'mailhouse', 'mailhouse-subscribers', 'mailhouse-settings' ) ) as $mhd_page ) {
	$GLOBALS['plugin_page'] = $mhd_page;
	check( "WordPress lets an administrator open $mhd_page", user_can_access_admin_page() );
}

// What admin.php and admin-header.php do next: run the page's load hook, ask
// for its title, and pass it to strip_tags(). A page WordPress finds no title
// for leaves it null, and on PHP 8.1 and later that is a deprecation printed
// at the top of the page, before the headers that follow it can be sent.
foreach ( array_merge( Mailhouse_Admin::HIDDEN_PAGES, array( 'mailhouse', 'mailhouse-subscribers', 'mailhouse-log', 'mailhouse-settings' ) ) as $mhd_page ) {
	$GLOBALS['plugin_page'] = $mhd_page;
	$GLOBALS['title']       = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['typenow']     = ''; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$mhd_hook               = get_plugin_page_hook( $mhd_page, 'admin.php' );
	$mhd_hook               = $mhd_hook ? $mhd_hook : get_plugin_page_hook( $mhd_page, $mhd_page );
	$mhd_raised             = array();

	set_error_handler(
		function ( $no, $string ) use ( &$mhd_raised ) {
			$mhd_raised[] = $string;

			return true;
		}
	);

	if ( $mhd_hook ) {
		do_action( "load-{$mhd_hook}" ); // phpcs:ignore WordPress.NamingConventions.ValidHookName
	}

	$mhd_title = get_admin_page_title();
	strip_tags( $GLOBALS['title'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- what admin-header.php does.
	restore_error_handler();

	check( "$mhd_page has a title, so the admin header raises nothing", is_string( $mhd_title ) && '' !== $mhd_title && ! $mhd_raised, wp_json_encode( array( 'title' => $mhd_title, 'raised' => $mhd_raised ) ) );
}

$GLOBALS['title'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

$GLOBALS['plugin_page'] = 'mailhouse-report';
$submenu[''] = array( array( 'Email report', 'manage_options', 'mailhouse-report' ), array( 'Other hidden', 'manage_options', 'other-hidden-page' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
check( 'the Mailhouse menu stays open on a page with no item', 'mailhouse' === $mhd_admin_module->parent_menu( '' ) );
check( 'by taking only its own pages out of the empty parent WordPress would otherwise find them under', array( 'other-hidden-page' ) === array_values( wp_list_pluck( $submenu[''], 2 ) ) );
check( 'Emails stays lit while a report is open', 'edit.php?post_type=mailhouse_email' === $mhd_admin_module->highlight_menu( null ) );
$GLOBALS['plugin_page'] = 'mailhouse-log';
check( 'and other pages are left alone', 'x' === $mhd_admin_module->highlight_menu( 'x' ) );
unset( $GLOBALS['plugin_page'] );

// The Emails list: newsletters and automated emails as views.
$GLOBALS['pagenow']          = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$_GET['mailhouse_view']      = 'automated';
$mhd_saved_query             = isset( $GLOBALS['wp_the_query'] ) ? $GLOBALS['wp_the_query'] : null;
$mhd_query                   = new WP_Query();
$GLOBALS['wp_the_query']     = $mhd_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$found                       = $mhd_query->query( array( 'post_type' => Mailhouse_Emails::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );
check( 'the Automated view lists the emails that send themselves', in_array( $w, $found, true ) && ! in_array( $n1, $found, true ) );

$_GET['mailhouse_view'] = 'newsletters';
$mhd_query              = new WP_Query();
$GLOBALS['wp_the_query'] = $mhd_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$found                  = $mhd_query->query( array( 'post_type' => Mailhouse_Emails::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );
$untyped                = wp_insert_post( array( 'post_type' => Mailhouse_Emails::POST_TYPE, 'post_status' => 'draft', 'post_title' => 'Dash untyped' ) );
$mhd_posts[]            = $untyped;
$mhd_query              = new WP_Query();
$GLOBALS['wp_the_query'] = $mhd_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
$found                  = $mhd_query->query( array( 'post_type' => Mailhouse_Emails::POST_TYPE, 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ) );
check( 'the Newsletters view lists broadcasts, including one with no type saved', in_array( $n1, $found, true ) && in_array( $untyped, $found, true ) && ! in_array( $w, $found, true ) );

$views = mailhouse()->module( 'emails' )->views( array( 'all' => '<a href="x" class="current" aria-current="page">All</a>', 'publish' => '<a href="y">Published</a>' ) );
check( 'the views come straight after All', array( 'all', 'mailhouse_newsletters', 'mailhouse_automated', 'publish' ) === array_keys( $views ) );
check( 'the one being looked at is marked, and All is not', false !== strpos( $views['mailhouse_newsletters'], 'aria-current="page"' ) && false === strpos( $views['all'], 'current' ) );

$GLOBALS['wp_the_query'] = $mhd_saved_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
unset( $_GET['mailhouse_view'] );

$actions = mailhouse()->module( 'emails' )->row_actions( array(), get_post( $n1 ) );
check( 'every email has a Report link', isset( $actions['mailhouse_report'] ) && false !== strpos( $actions['mailhouse_report'], 'page=mailhouse-report' ) );

// ---------------------------------------------------------------------------
echo "== Screens ==\n";

set_current_screen( 'toplevel_page_mailhouse' );

// The report below uses the live issue, sent yesterday and opened by nobody.
// The dashboard is looked at over a quiet week of June 2019, where the only
// thing that happened is one send of another issue, opened by nobody: so
// what it shows does not depend on what else is on this site.
$z = mhd_subscriber( 'zed', array( 'created_at' => $old_sql, 'confirmed_at' => $old_sql ) );
mhd_send( $live, $z, array( 'sent_at' => $now_sql ) );
$quiet = mhd_email( 'Dash quiet issue' );
mhd_send( $quiet, $z, array( 'sent_at' => '2019-06-03 10:00:00', 'scheduled_at' => '2019-06-03 10:00:00' ) );
update_post_meta( $live, '_mailhouse_status', 'sent' );
delete_transient( 'mailhouse_cstats_' . $live );

Mailhouse_Settings::set(
	array(
		'track_opens'  => false,
		'track_clicks' => false,
	)
);

$mhd_quiet = array( 'page' => 'mailhouse', 'range' => 'custom', 'from' => '2019-06-01', 'to' => '2019-06-07' );
$_GET      = $mhd_quiet;
$html = mhd_render(
	'The dashboard with tracking off',
	function () {
		mailhouse()->module( 'admin' )->dashboard();
	}
);

check( 'it is a wrapped screen', false !== strpos( $html, 'class="wrap mailhouse"' ) );
check( 'the open rate says tracking is off, not 0%', 1 === preg_match( '#Open rate</h3>\s*<p class="mailhouse-figure mailhouse-figure--off">Tracking is off#', $html ) );
check( 'so does the click rate', 1 === preg_match( '#Click rate</h3>\s*<p class="mailhouse-figure mailhouse-figure--off">Tracking is off#', $html ) );
check( 'and it links to the setting', false !== strpos( $html, esc_url( Mailhouse_Dashboard::tracking_url() ) ) );
check( 'the newsletter row says Tracking off rather than a rate', false !== strpos( $html, 'Dash quiet issue' ) && false !== strpos( $html, '>Tracking off</a>' ) );
check( 'the activity chart leaves out the lines nobody is counting', false === strpos( $html, '&quot;key&quot;:&quot;opened&quot;' ) && false !== strpos( $html, '&quot;key&quot;:&quot;sent&quot;' ) );
check( 'the health strip says tracking is off', false !== strpos( $html, 'Open and click tracking are off' ) );
check( 'most engaged says why it is empty', false !== strpos( $html, 'Tracking is off, so there is no record of who opens or clicks.' ) );
check( 'the period controls are there', false !== strpos( $html, 'id="mailhouse-range"' ) && false !== strpos( $html, 'id="mailhouse-group"' ) && false !== strpos( $html, 'id="mailhouse-compare"' ) );
check( 'every chart has a table of the same numbers', 2 === substr_count( $html, 'Show as a table' ) && 2 === substr_count( $html, '<details class="mailhouse-chart__table"' ) );
check( 'every form control has a label', ! preg_match_all( '#<(?:input|select)(?![^>]*type="hidden")(?![^>]*type="submit")[^>]*id="([^"]+)"#', $html, $ids ) || count( $ids[1] ) === count( array_filter( $ids[1], static function ( $id ) use ( $html ) {
	return false !== strpos( $html, 'for="' . $id . '"' );
} ) ) );
check( 'send a test and the form shortcode are at the bottom', strpos( $html, 'Send a test' ) > strpos( $html, 'Recent activity' ) && strpos( $html, '[mailhouse_form]' ) > strpos( $html, 'Most engaged' ) );
check( 'what needs attention comes before the figures', strpos( $html, 'mailhouse-health' ) < strpos( $html, 'Active subscribers' ) );

Mailhouse_Settings::set(
	array(
		'track_opens'  => true,
		'track_clicks' => true,
	)
);

$html = mhd_render(
	'The dashboard with tracking on',
	function () {
		mailhouse()->module( 'admin' )->dashboard();
	}
);

check( 'the open rate is a real figure now, even at zero', 1 === preg_match( '#Open rate</h3>\s*<p class="mailhouse-figure">\s*0%#', $html ) );
check( 'and the activity chart has all three lines', false !== strpos( $html, '&quot;key&quot;:&quot;opened&quot;' ) && false !== strpos( $html, '&quot;key&quot;:&quot;clicked&quot;' ) );

foreach ( array( array( 'range' => 'custom', 'from' => '2020-03-01', 'to' => '2020-03-31', 'group' => 'week' ), array( 'range' => '90', 'group' => 'month', 'compare' => '0' ), array( 'range' => 'custom', 'from' => '<script>', 'to' => '"' ) ) as $mhd_args ) {
	$_GET = array_merge( array( 'page' => 'mailhouse' ), $mhd_args );
	$html = mhd_render(
		'The dashboard for ' . wp_json_encode( $mhd_args ),
		function () {
			mailhouse()->module( 'admin' )->dashboard();
		}
	);
	check( '... and nothing asked for is printed back unescaped', false === strpos( $html, '<script>' ) );
}

$_GET = array( 'page' => 'mailhouse', 'range' => 'custom', 'from' => '2020-03-25', 'to' => '2020-03-31' );
$html = mhd_render(
	'The dashboard over the March fixtures',
	function () {
		mailhouse()->module( 'admin' )->dashboard();
	}
);
check( 'the spring issue is listed, linking to its report', false !== strpos( $html, esc_url( Mailhouse_Report_Screen::url( $n1 ) ) ) );
check( 'with its open rate of the three it reached', false !== strpos( $html, '67%' ) );
check( 'a comparison with the period before is shown', false !== strpos( $html, 'mailhouse-delta' ) );

$_GET = array( 'page' => 'mailhouse-report', 'email' => (string) $n1 );
$html = mhd_render(
	'An email report',
	function () {
		mailhouse()->module( 'admin' )->report();
	}
);
check( 'it names the email and its totals', false !== strpos( $html, 'Dash spring issue' ) && false !== strpos( $html, 'Opened' ) && false !== strpos( $html, '67%' ) );
check( 'it has opens and clicks over time, with a table', false !== strpos( $html, 'Opens and clicks over time' ) && false !== strpos( $html, 'Show as a table' ) );
check( 'and who opened it, by default', false !== strpos( $html, 'bob@dash.test' ) && false !== strpos( $html, 'aria-current="page"' ) );

$_GET = array( 'page' => 'mailhouse-report', 'email' => (string) $n1, 'view' => 'bounced' );
$html = mhd_render(
	'The bounced recipients of a report',
	function () {
		mailhouse()->module( 'admin' )->report();
	}
);
check( 'it says how each bounced', false !== strpos( $html, 'cat@dash.test' ) && false !== strpos( $html, 'Hard bounce: No such mailbox' ) );

Mailhouse_Settings::set( array( 'track_opens' => false, 'track_clicks' => false ) );
$_GET = array( 'page' => 'mailhouse-report', 'email' => (string) $live );
$html = mhd_render(
	'A report with tracking off and nothing recorded',
	function () {
		mailhouse()->module( 'admin' )->report();
	}
);
check( 'its open and click figures say tracking is off', 2 === substr_count( $html, 'mailhouse-figure--off' ) && false === strpos( $html, '>0%<' ) );
check( 'and so does the timeline', false !== strpos( $html, 'Tracking is off, so there is no record of when people opened or clicked.' ) );
Mailhouse_Settings::set( array( 'track_opens' => true, 'track_clicks' => true ) );

foreach ( array( 'Missing' => '999999999', 'Not an email' => (string) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Dash not an email' ) ) ) as $mhd_label => $mhd_id ) {
	if ( 'Not an email' === $mhd_label ) {
		$mhd_posts[] = (int) $mhd_id;
	}

	$_GET = array( 'page' => 'mailhouse-report', 'email' => $mhd_id );
	$html = mhd_render(
		"A report for something that is not an email ($mhd_label)",
		function () {
			mailhouse()->module( 'admin' )->report();
		}
	);
	check( '... says so, and shows nothing of it', false !== strpos( $html, 'That email does not exist.' ) && false === strpos( $html, 'Dash not an email' ) );
}

$_GET = array( 'page' => 'mailhouse-subscribers', 'action' => 'edit', 'id' => (string) $a );
$html = mhd_render(
	'A subscriber with their history',
	function () {
		mailhouse()->module( 'admin' )->subscribers();
	}
);
check( 'their page lists what they were sent, linking to each report', false !== strpos( $html, 'Emails sent to them' ) && false !== strpos( $html, esc_url( Mailhouse_Report_Screen::url( $n1 ) ) ) && false !== strpos( $html, 'Dash welcome' ) );
check( 'with how often they opened it', false !== strpos( $html, '(2 times)' ) );

$_GET = array( 'page' => 'mailhouse-subscribers', 'action' => 'edit', 'id' => (string) $b );
$html = mhd_render(
	'A subscriber who left after an email',
	function () {
		mailhouse()->module( 'admin' )->subscribers();
	}
);
check( 'the email they left after is marked', false !== strpos( $html, 'Unsubscribed after this' ) );

$_GET = array( 'page' => 'mailhouse-subscribers', 'tab' => 'tags' );
$html = mhd_render(
	'The Tags tab of Subscribers',
	function () {
		mailhouse()->module( 'admin' )->subscribers();
	}
);
check( 'it is the tags screen, with both tabs and Tags current', false !== strpos( $html, 'Add tag' ) && 1 === preg_match( '#class="nav-tab nav-tab-active"[^>]*>Tags<#', $html ) );

$_GET = array( 'page' => 'mailhouse-subscribers' );
$html = mhd_render(
	'The Subscribers tab',
	function () {
		mailhouse()->module( 'admin' )->subscribers();
	}
);
check( 'it has both tabs with Subscribers current, and Import / export goes to the Tools tab', 1 === preg_match( '#class="nav-tab nav-tab-active"[^>]*>Subscribers<#', $html ) && false !== strpos( $html, esc_url( mailhouse_admin_url( 'tools' ) ) ) );

$_GET = array( 'page' => 'mailhouse-settings', 'tab' => 'tools' );
$html = mhd_render(
	'The Tools tab of Settings',
	function () {
		$settings = new Mailhouse_Admin_Settings();
		$settings->render();
	}
);
check( 'it has the tools, under the settings tabs, in one wrap', false !== strpos( $html, 'Import subscribers from a CSV' ) && 1 === preg_match( '#nav-tab nav-tab-active[^>]*>\s*Tools#', $html ) && 1 === substr_count( $html, 'class="wrap mailhouse"' ) && substr_count( $html, '<div' ) === substr_count( $html, '</div>' ) );
check( 'and the status table can be linked to', false !== strpos( $html, 'id="mailhouse-status"' ) );

// Somebody without the capability sees nothing of any of it.
wp_set_current_user( 0 );

foreach ( array( 'dashboard', 'report' ) as $mhd_screen ) {
	$_GET = array( 'email' => (string) $n1 );
	ob_start();
	mailhouse()->module( 'admin' )->$mhd_screen();
	check( "the $mhd_screen shows nothing to somebody who may not manage the plugin", '' === trim( (string) ob_get_clean() ) );
}

wp_set_current_user( $mhd_admin[0]->ID );
$_GET = array();

// ---------------------------------------------------------------------------
echo "== Health strip ==\n";

$mhd_next     = wp_next_scheduled( 'mailhouse_process_queue' );
$mhd_schedule = wp_get_schedule( 'mailhouse_process_queue' );

$pending = mhd_send( $live, $j, array( 'status' => 'pending', 'sent_at' => null ) );
wp_clear_scheduled_hook( 'mailhouse_process_queue' );

$items = Mailhouse_Dashboard::health_items( $r7, Mailhouse_Stats::summary( $r7 ) );
check( 'mail waiting with no queue run is said first', 'error' === $items[0]['level'] && false !== strpos( $items[0]['text'], 'no queue run is scheduled' ) );

$levels = wp_list_pluck( $items, 'level' );
$rank   = array( 'error' => 0, 'warning' => 1, 'info' => 2, 'ok' => 3 );
$sorted = $levels;
usort(
	$sorted,
	static function ( $x, $y ) use ( $rank ) {
		return $rank[ $x ] - $rank[ $y ];
	}
);
check( 'worst first, all the way down', $sorted === $levels );

if ( $mhd_next ) {
	wp_schedule_event( $mhd_next, $mhd_schedule ? $mhd_schedule : 'hourly', 'mailhouse_process_queue' );
} else {
	wp_schedule_single_event( time() + 60, 'mailhouse_process_queue' );
}

$items = Mailhouse_Dashboard::health_items( $r7, Mailhouse_Stats::summary( $r7 ) );
check( 'with a run scheduled, waiting mail is a note, not an error', in_array( 'info', wp_list_pluck( $items, 'level' ), true ) && ! in_array( 'error', wp_list_pluck( $items, 'level' ), true ) || Mailhouse_Webhooks::missing_signing_keys() );

$wpdb->delete( $mhd_queue, array( 'id' => $pending ) );

if ( ! $mhd_next ) {
	wp_clear_scheduled_hook( 'mailhouse_process_queue' );
}

check( 'a rise that is good news is marked good, with an arrow and words', false !== strpos( Mailhouse_Dashboard::delta( 10, 5, true ), 'is-good' ) && false !== strpos( Mailhouse_Dashboard::delta( 10, 5, true ), '+100%' ) && false !== strpos( Mailhouse_Dashboard::delta( 10, 5, true ), 'Up:' ) );
check( 'a rise in unsubscribes is bad news', false !== strpos( Mailhouse_Dashboard::delta( 10, 5, false ), 'is-bad' ) );
check( 'a fall in them is good news', false !== strpos( Mailhouse_Dashboard::delta( 2, 5, false ), 'is-good' ) && false !== strpos( Mailhouse_Dashboard::delta( 2, 5, false ), 'Down:' ) );
check( 'no change says so', false !== strpos( Mailhouse_Dashboard::delta( 5, 5, true ), 'No change' ) );
check( 'from nothing, the earlier figure rather than an infinite percentage', false !== strpos( Mailhouse_Dashboard::delta( 3, 0, true ), 'was 0 the period before' ) );
check( 'rates move in points', false !== strpos( Mailhouse_Dashboard::delta( 30.5, 25, true, 'points' ), '+5.5 points' ) );
check( 'an unknown earlier rate, nothing', '' === Mailhouse_Dashboard::delta( 30, null, true, 'points' ) );
check( 'percentages read naturally', '50%' === Mailhouse_Dashboard::percent( 50.0 ) && '67%' === Mailhouse_Dashboard::percent( 66.7 ) && '6.5%' === Mailhouse_Dashboard::percent( 6.5 ) && '0.25%' === Mailhouse_Dashboard::percent( 0.25 ) && '0%' === Mailhouse_Dashboard::percent( 0.0 ) );

// ---------------------------------------------------------------------------
echo "== A large list ==\n";

// 20,000 subscribers and 200,000 sends: ten newsletters to all of them,
// spread over sixty days of 2021.
$base = 900000000;
$wpdb->query( 'CREATE TEMPORARY TABLE mhd_digits (d INT)' );
$wpdb->query( 'INSERT INTO mhd_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)' );
$wpdb->query( 'CREATE TEMPORARY TABLE mhd_n (n INT PRIMARY KEY)' );
$wpdb->query( 'INSERT INTO mhd_n SELECT a.d + 10*b.d + 100*c.d + 1000*d.d + 10000*e.d FROM mhd_digits a, mhd_digits b, mhd_digits c, mhd_digits d, mhd_digits e' );

$started = microtime( true );

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query(
	"INSERT INTO {$mhd_subscribers} (email, status, source, manage_key, created_at, confirmed_at, unsubscribed_at, updated_at)
	 SELECT CONCAT('s', n, '@scale.dash.test'), IF(n % 50 = 0, 'unsubscribed', 'subscribed'), IF(n % 3 = 0, 'csv', 'form'), MD5(n),
		DATE_ADD('2021-01-01', INTERVAL (n * 259) % 5184000 SECOND), DATE_ADD('2021-01-01', INTERVAL (n * 259) % 5184000 SECOND),
		IF(n % 50 = 0, DATE_ADD('2021-01-01', INTERVAL (n * 263) % 5184000 SECOND), NULL), '2021-01-01'
	 FROM mhd_n WHERE n < 20000"
);
$first_scale = (int) $wpdb->get_var( "SELECT MIN(id) FROM {$mhd_subscribers} WHERE email LIKE '%@scale.dash.test'" );

foreach ( range( 0, 9 ) as $issue ) {
	$wpdb->query(
		$wpdb->prepare(
			"INSERT INTO {$mhd_queue} (campaign_id, subscriber_id, email, status, scheduled_at, sent_at, opened_at, clicked_at)
			 SELECT %d, %d + n, CONCAT('s', n, '@scale.dash.test'), 'sent', DATE_ADD('2021-01-01', INTERVAL %d DAY), DATE_ADD(DATE_ADD('2021-01-01', INTERVAL %d DAY), INTERVAL n SECOND),
				IF(MOD(n, 3) = 0, DATE_ADD(DATE_ADD('2021-01-01', INTERVAL %d DAY), INTERVAL n + 3600 SECOND), NULL), IF(MOD(n, 10) = 0, DATE_ADD(DATE_ADD('2021-01-01', INTERVAL %d DAY), INTERVAL n + 3700 SECOND), NULL)
			 FROM mhd_n WHERE n < 20000",
			$base + $issue,
			$first_scale,
			$issue * 6,
			$issue * 6,
			$issue * 6,
			$issue * 6
		)
	);
}
// phpcs:enable

$sends = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mhd_queue} WHERE campaign_id >= {$base}" ); // phpcs:ignore
check( '200,000 sends laid down', 200000 === $sends, (string) $sends );
printf( "  ..   (built in %.1fs)\n", microtime( true ) - $started );

$mhd_wide = Mailhouse_Stats::range( array( 'range' => '90' ), strtotime( '2021-03-01 12:00:00 UTC' ) );
$mhd_week = Mailhouse_Stats::range( array( 'range' => '7' ), strtotime( '2021-01-14 12:00:00 UTC' ) );

$timings = array(
	'totals (90 days)'          => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::summary( $mhd_wide );
	},
	'subscriber growth'         => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::subscriber_growth( $mhd_wide );
	},
	'email activity'            => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::email_activity( $mhd_wide );
	},
	'sources'                   => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::sources( $mhd_wide );
	},
	'most engaged'              => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::engaged( $mhd_wide );
	},
	'recent activity'           => static function () use ( $mhd_wide ) {
		return Mailhouse_Stats::activity( $mhd_wide );
	},
	'one email\'s totals'       => static function () use ( $base ) {
		return Mailhouse_Stats::campaign( $base, true );
	},
	'one email\'s openers'      => static function () use ( $base ) {
		return Mailhouse_Stats::recipients( $base, 'opened', 100 );
	},
	'a subscriber\'s history'   => static function () use ( $first_scale ) {
		return Mailhouse_Stats::subscriber_history( $first_scale + 1234 );
	},
);

$results = array();

foreach ( $timings as $label => $run ) {
	$t0                = microtime( true );
	$results[ $label ] = $run();
	$took              = microtime( true ) - $t0;

	printf( "  ..   %-26s %6.0f ms\n", $label, $took * 1000 );
	check( "$label stays under two seconds", $took < 2 );
}

check( 'the 90-day totals add up', 200000 === $results['totals (90 days)']['current']['sent'] && 66670 === $results['totals (90 days)']['current']['opened'] && 20000 === $results['totals (90 days)']['current']['clicked'] );
check( 'the growth adds up', 20000 === array_sum( $results['subscriber growth']['values']['signups'] ) && 400 === array_sum( $results['subscriber growth']['values']['unsubscribes'] ) );
check( 'one email\'s totals add up', 20000 === $results['one email\'s totals']['sent'] && 6667 === $results['one email\'s totals']['opened'] && 2000 === $results['one email\'s totals']['clicked'] );
check( 'a subscriber\'s history has all ten emails', 10 === $results['a subscriber\'s history']['sent'] );

$explain = static function ( $sql ) use ( $wpdb ) {
	$rows = (array) $wpdb->get_results( 'EXPLAIN ' . $sql ); // phpcs:ignore

	return $rows ? (string) $rows[0]->key : '';
};

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
check( 'a week\'s sends are read from the sent_at index', 'sent_at' === $explain( $wpdb->prepare( "SELECT COUNT(*), SUM(opened_at IS NOT NULL), SUM(clicked_at IS NOT NULL) FROM {$mhd_queue} WHERE sent_at >= %s AND sent_at < %s", $mhd_week['start_utc'], $mhd_week['end_utc'] ) ) );
check( 'a week\'s opens from the opened_at index', 'opened_at' === $explain( $wpdb->prepare( "SELECT COUNT(*) FROM {$mhd_queue} WHERE opened_at >= %s AND opened_at < %s", $mhd_week['start_utc'], $mhd_week['end_utc'] ) ) );
check( 'a subscriber\'s history from the subscriber index', 'subscriber_sent' === $explain( $wpdb->prepare( "SELECT campaign_id FROM {$mhd_queue} WHERE subscriber_id = %d AND sent_at IS NOT NULL ORDER BY sent_at DESC, id DESC LIMIT 25", $first_scale + 5 ) ) );
check( 'a week\'s unsubscribes from the unsubscribed_at index', 'unsubscribed_at' === $explain( $wpdb->prepare( "SELECT COUNT(*) FROM {$mhd_subscribers} WHERE unsubscribed_at >= %s AND unsubscribed_at < %s", $mhd_week['start_utc'], $mhd_week['end_utc'] ) ) );
check( 'an email\'s first and last send from the campaign index', in_array( $explain( "SELECT campaign_id, MIN(sent_at), MAX(sent_at) FROM {$mhd_queue} WHERE campaign_id IN ({$base}, " . ( $base + 1 ) . ') AND sent_at IS NOT NULL GROUP BY campaign_id' ), array( 'campaign_sent' ), true ) );
// phpcs:enable

// ---------------------------------------------------------------------------
echo "== Cleanup ==\n";

mhd_cleanup();
Mailhouse_Settings::set(
	array(
		'track_opens'  => (bool) $mhd_saved['track_opens'],
		'track_clicks' => (bool) $mhd_saved['track_clicks'],
	)
);
update_option( 'timezone_string', $mhd_saved['timezone_string'] );
update_option( 'gmt_offset', $mhd_saved['gmt_offset'] );
update_option( 'start_of_week', $mhd_saved['start_of_week'] );

check( 'cleaned up', 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mhd_subscribers} WHERE email LIKE '%dash.test'" ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$mhd_queue} WHERE campaign_id >= 900000000" ) ); // phpcs:ignore

mailhouse_test_results();
