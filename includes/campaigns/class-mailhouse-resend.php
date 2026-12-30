<?php
/**
 * Sending an email again, after it has been sent.
 *
 * Two ways, and the person sending chooses:
 *
 * - To the people who have not got it. That is anyone whose message failed
 *   or was skipped, and anyone subscribed now (and in the email's tag) who
 *   was never queued for it -- because they joined after it went, say. Their
 *   rows are this email's first send finished late: a failed row goes back
 *   to pending, a missing one is added. Nobody who has it gets it again.
 *
 * - To everybody on the list again. That is a send of its own, a "round":
 *   the queue keeps one row per person per round, so the first send's rows
 *   -- its opens, its clicks, its report -- stay as they were, and the new
 *   round has a report of its own.
 *
 * Either way only people subscribed now are reached: not the unconfirmed,
 * the unsubscribed (spam complaints unsubscribe), or the bounced. And either
 * way it goes through the queue, at the site's sending speed.
 *
 * A double click must not send twice. The form carries how many resends the
 * email had when it was shown, and a resend is only started when that is
 * still true, under a lock only one request can take (add_option is an
 * INSERT against a unique key). Behind that, the unique key on (campaign,
 * subscriber, round) refuses a second row for anybody in the same round.
 *
 * Campaigns from Mailhouse Central are never resent from here: the centre
 * says who gets them and when.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resends a sent email, and says who has not got it and why.
 */
class Mailhouse_Resend {

	/**
	 * Only the people who have not got it.
	 */
	const MISSED = 'missed';

	/**
	 * Everybody on the list, again.
	 */
	const ALL = 'all';

	/**
	 * Queue statuses of a message that went, or is still going.
	 */
	const GOT = array( 'sent', 'pending', 'sending', 'paused', 'waiting', 'uncertain' );

	/**
	 * Queue statuses of a message that did not go, and may be tried again.
	 */
	const MISSED_ROWS = array( 'failed', 'skipped', 'cancelled' );

	/**
	 * How long the account of who did not get an email is kept, in seconds.
	 */
	const CACHE = 300;

	/**
	 * Whether the queue table allows a second row per person (memo).
	 *
	 * @var bool|null
	 */
	protected static $rounds = null;

	/**
	 * Register the hooks.
	 */
	public function __construct() {
		if ( is_admin() ) {
			add_action( 'admin_post_mailhouse_resend_campaign', array( $this, 'handle' ) );
		}
	}

	/**
	 * Why an email cannot be resent, if it cannot.
	 *
	 * @param int|WP_Post $post Email.
	 * @param string      $mode MISSED or ALL; empty for either.
	 * @return string '' when it can; otherwise central, automatic, not_sent,
	 *                schema or missing.
	 */
	public static function unavailable( $post, $mode = '' ) {
		$post = get_post( $post );

		if ( ! $post || Mailhouse_Emails::POST_TYPE !== $post->post_type ) {
			return 'missing';
		}

		if ( Mailhouse_Central_Campaigns::is_central( $post->ID ) ) {
			return 'central';
		}

		if ( 'newsletter' !== Mailhouse_Emails::type( $post ) ) {
			return 'automatic';
		}

		if ( 'sent' !== Mailhouse_Emails::status( $post ) ) {
			return 'not_sent';
		}

		if ( self::ALL === $mode && ! self::rounds_supported() ) {
			return 'schema';
		}

		return '';
	}

	/**
	 * Why not, in words.
	 *
	 * @param string $code From unavailable().
	 * @return string
	 */
	public static function unavailable_message( $code ) {
		switch ( $code ) {
			case 'central':
				return __( 'Resend is off for campaigns from Mailhouse Central. The centre decides who gets them and when, so send it again from Mailhouse Central.', 'mailhouse' );

			case 'automatic':
				return __( 'This email sends itself, so there is nothing to resend.', 'mailhouse' );

			case 'not_sent':
				return __( 'An email can be resent once it has finished sending. While it is still sending, paused or scheduled, it cannot.', 'mailhouse' );

			case 'schema':
				return __( 'Sending to everybody again needs a database update that has not finished on this site. Deactivate and reactivate Mailhouse to run it, or ask your host whether the database user may change indexes.', 'mailhouse' );

			default:
				return __( 'That email does not exist.', 'mailhouse' );
		}
	}

	/**
	 * Whether the queue table takes one row per person per round.
	 *
	 * Before 1.12.0 its unique key was on (campaign, subscriber) alone, and
	 * a second send to somebody would be refused. The upgrade drops that
	 * key; this checks it is gone.
	 *
	 * @return bool
	 */
	public static function rounds_supported() {
		if ( null === self::$rounds ) {
			global $wpdb;

			$queue = Mailhouse_Queue::table();
			$keys  = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

			// The key of 1.12.0, or the one that took its place in 1.14.0,
			// which says the same of every row of this site's own.
			self::$rounds = ( in_array( 'campaign_subscriber_round', $keys, true ) || in_array( 'campaign_subscriber_guest_round', $keys, true ) ) && ! in_array( 'campaign_subscriber', $keys, true );
		}

		return self::$rounds;
	}

	/**
	 * Forget whether the queue table takes rounds. For tests and the upgrade.
	 *
	 * @return void
	 */
	public static function flush_key_check() {
		self::$rounds = null;
	}

	/**
	 * The tag an email goes to, or 0 for everybody.
	 *
	 * @param int $post_id Email id.
	 * @return int
	 */
	protected static function tag( $post_id ) {
		return (int) get_post_meta( $post_id, '_mailhouse_tag', true );
	}

	/**
	 * The people an email could go to now: FROM and WHERE, for `s`.
	 *
	 * @param int $tag_id Tag, or 0.
	 * @return array{0:string,1:string} The FROM clause and the WHERE clause.
	 */
	protected static function audience( $tag_id ) {
		global $wpdb;

		$subscribers = Mailhouse_Subscribers::table();
		$from        = "{$subscribers} s";

		if ( $tag_id ) {
			$from .= ' INNER JOIN ' . Mailhouse_Tags::pivot() . $wpdb->prepare( ' p ON p.subscriber_id = s.id AND p.tag_id = %d', $tag_id );
		}

		return array( $from, "s.status = 'subscribed'" );
	}

	/**
	 * SQL: this person has no row of the email that went or is going.
	 *
	 * @param int $post_id Email id.
	 * @return string
	 */
	protected static function not_got( $post_id ) {
		global $wpdb;

		$queue = Mailhouse_Queue::table();

		return $wpdb->prepare( "NOT EXISTS ( SELECT 1 FROM {$queue} g WHERE g.campaign_id = %d AND g.subscriber_id = s.id AND g.status IN ('" . implode( "', '", self::GOT ) . "') )", $post_id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * How many people each choice would reach, now.
	 *
	 * @param int $post_id Email id.
	 * @return array{missed:int,all:int,got:int} got: of everybody, how many have it already.
	 */
	public static function counts( $post_id ) {
		global $wpdb;

		$post_id         = (int) $post_id;
		list( $from, $where ) = self::audience( self::tag( $post_id ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$all    = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT s.id) FROM {$from} WHERE {$where}" );
		$missed = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT s.id) FROM {$from} WHERE {$where} AND " . self::not_got( $post_id ) );
		// phpcs:enable

		return array(
			'missed' => $missed,
			'all'    => $all,
			'got'    => max( 0, $all - $missed ),
		);
	}

	/**
	 * The resends an email has had, oldest first.
	 *
	 * @param int $post_id Email id.
	 * @return array[] Each: at, mode, round, queued, by.
	 */
	public static function history( $post_id ) {
		$history = get_post_meta( (int) $post_id, '_mailhouse_resends', true );

		return is_array( $history ) ? array_values( $history ) : array();
	}

	/**
	 * The sends to everybody: 0 the first, then each resend to everybody.
	 *
	 * @param int $post_id Email id.
	 * @return int[]
	 */
	public static function rounds( $post_id ) {
		global $wpdb;

		$queue = Mailhouse_Queue::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rounds = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT send_round FROM {$queue} WHERE campaign_id = %d ORDER BY send_round", (int) $post_id ) ) );

		return $rounds ? $rounds : array( 0 );
	}

	/**
	 * Send an email again.
	 *
	 * @param int    $post_id  Email id.
	 * @param string $mode     MISSED or ALL.
	 * @param int    $expected How many resends it had when the choice was
	 *                         shown; anything else means this one was
	 *                         already made, by this click or another.
	 * @return int|WP_Error Messages queued.
	 */
	public static function start( $post_id, $mode, $expected ) {
		$post_id = (int) $post_id;

		if ( ! in_array( $mode, array( self::MISSED, self::ALL ), true ) ) {
			return new WP_Error( 'mode', __( 'Choose who to send it to.', 'mailhouse' ) );
		}

		// First, so that a second click on the same form is told what it
		// is, though the first click's resend may be sending by now.
		if ( count( self::history( $post_id ) ) !== (int) $expected ) {
			return new WP_Error( 'already', __( 'That resend was already started, so nothing more was sent.', 'mailhouse' ) );
		}

		$why = self::unavailable( $post_id, $mode );

		if ( '' !== $why ) {
			return new WP_Error( $why, self::unavailable_message( $why ) );
		}

		// One request at a time, per email. A lock left by a request that
		// died is taken over after five minutes.
		$lock = 'mailhouse_resend_lock_' . $post_id;

		if ( ! add_option( $lock, time(), '', false ) ) {
			$held = (int) get_option( $lock );

			if ( $held && ( time() - $held ) < 5 * MINUTE_IN_SECONDS ) {
				return new WP_Error( 'already', __( 'That resend was already started, so nothing more was sent.', 'mailhouse' ) );
			}

			update_option( $lock, time(), false );
		}

		// Asked again under the lock: the request that held it may have
		// just finished the same resend.
		wp_cache_delete( $post_id, 'post_meta' );

		if ( count( self::history( $post_id ) ) !== (int) $expected || 'sent' !== Mailhouse_Emails::status( $post_id ) ) {
			delete_option( $lock );

			return new WP_Error( 'already', __( 'That resend was already started, so nothing more was sent.', 'mailhouse' ) );
		}

		$round  = 0;
		$queued = self::ALL === $mode ? self::queue_all( $post_id, $round ) : self::queue_missed( $post_id );

		if ( $queued ) {
			$history   = self::history( $post_id );
			$history[] = array(
				'at'     => mailhouse_now(),
				'mode'   => $mode,
				'round'  => $round,
				'queued' => $queued,
				'by'     => get_current_user_id(),
			);

			update_post_meta( $post_id, '_mailhouse_resends', $history );
			update_post_meta( $post_id, '_mailhouse_status', 'sending' );
		}

		delete_option( $lock );
		self::flush( $post_id );

		if ( $queued ) {
			/**
			 * Fires once an email has been queued to send again.
			 *
			 * @param int    $post_id Email id.
			 * @param string $mode    missed or all.
			 * @param int    $queued  Messages queued.
			 * @param int    $round   The round: 0 for the people who had not
			 *                        got it, 1 and up for everybody again.
			 */
			do_action( 'mailhouse_campaign_resent', $post_id, $mode, $queued, $round );

			Mailhouse_Queue::kick();
		}

		return $queued;
	}

	/**
	 * Queue the people who have not got an email.
	 *
	 * @param int $post_id Email id.
	 * @return int Messages queued.
	 */
	protected static function queue_missed( $post_id ) {
		global $wpdb;

		$queue                = Mailhouse_Queue::table();
		$now                  = mailhouse_now();
		list( $from, $where ) = self::audience( self::tag( $post_id ) );
		$not_got              = self::not_got( $post_id );
		$missed               = "'" . implode( "', '", self::MISSED_ROWS ) . "'";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		// A message that failed or was skipped is tried again where it is:
		// the latest of them, so that somebody who failed in two rounds is
		// still sent one email.
		$ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT MAX(q.id) FROM {$from} INNER JOIN {$queue} q ON q.subscriber_id = s.id
					 WHERE q.campaign_id = %d AND q.remote_job_id IS NULL AND q.status IN ({$missed}) AND {$where} AND {$not_got}
					 GROUP BY q.subscriber_id",
					$post_id
				)
			)
		);

		$queued = 0;

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// Still failed, skipped or cancelled: two requests reach the
			// same row, and only one of them moves it.
			$queued += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$queue} SET status = 'pending', attempts = 0, error = NULL, error_class = NULL, scheduled_at = %s, claim_token = NULL, claimed_at = NULL
					 WHERE id IN (" . implode( ',', $chunk ) . ") AND status IN ({$missed})",
					$now
				)
			);
		}

		// Somebody with no row at all was never queued: they are added to
		// the first send. INSERT IGNORE, as when it was first sent.
		$queued += (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$queue} (campaign_id, subscriber_id, email, status, scheduled_at, send_round)
				 SELECT DISTINCT %d, s.id, s.email, 'pending', %s, 0 FROM {$from}
				 WHERE {$where} AND NOT EXISTS ( SELECT 1 FROM {$queue} r WHERE r.campaign_id = %d AND r.subscriber_id = s.id )",
				$post_id,
				$now,
				$post_id
			)
		);
		// phpcs:enable

		return $queued;
	}

	/**
	 * Queue everybody on an email's list, as a new round.
	 *
	 * @param int $post_id Email id.
	 * @param int $round   Set to the round queued.
	 * @return int Messages queued.
	 */
	protected static function queue_all( $post_id, &$round ) {
		global $wpdb;

		$queue                = Mailhouse_Queue::table();
		list( $from, $where ) = self::audience( self::tag( $post_id ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$round = 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(send_round) FROM {$queue} WHERE campaign_id = %d", $post_id ) );

		if ( $round > 65535 ) {
			return 0;
		}

		return (int) $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$queue} (campaign_id, subscriber_id, email, status, scheduled_at, send_round)
				 SELECT DISTINCT %d, s.id, s.email, 'pending', %s, %d FROM {$from} WHERE {$where}",
				$post_id,
				mailhouse_now(),
				$round
			)
		);
		// phpcs:enable
	}

	/**
	 * Forget the counts kept for an email.
	 *
	 * @param int $post_id Email id.
	 * @return void
	 */
	public static function flush( $post_id ) {
		delete_transient( 'mailhouse_missed_' . (int) $post_id );

		foreach ( self::rounds( $post_id ) as $round ) {
			delete_transient( 'mailhouse_cstats_' . (int) $post_id . ( $round ? '_' . $round : '' ) );
		}
	}

	/**
	 * The reasons somebody did not get an email, in the order they are told.
	 *
	 * @return array<string,string>
	 */
	public static function reasons() {
		return array(
			'waiting'      => __( 'Still to send', 'mailhouse' ),
			'failed'       => __( 'Failed', 'mailhouse' ),
			'uncertain'    => __( 'May or may not have gone', 'mailhouse' ),
			'skipped'      => __( 'Skipped', 'mailhouse' ),
			'cancelled'    => __( 'Cancelled', 'mailhouse' ),
			'outside_tag'  => __( 'Outside the tag', 'mailhouse' ),
			'unconfirmed'  => __( 'Not confirmed', 'mailhouse' ),
			'unsubscribed' => __( 'Unsubscribed', 'mailhouse' ),
			'bounced'      => __( 'Bounced', 'mailhouse' ),
			'joined_after' => __( 'Joined after it was sent', 'mailhouse' ),
			'not_queued'   => __( 'Subscribed, but not queued', 'mailhouse' ),
		);
	}

	/**
	 * What each reason means, for the report.
	 *
	 * @return array<string,string>
	 */
	public static function reason_help() {
		return array(
			'waiting'      => __( 'Queued, and not sent yet.', 'mailhouse' ),
			'failed'       => __( 'Tried and refused, three times or for good. The reason is below.', 'mailhouse' ),
			'uncertain'    => __( 'The transport did not say whether it took the message.', 'mailhouse' ),
			'skipped'      => __( 'Queued, then not sent: usually because they unsubscribed before their turn came.', 'mailhouse' ),
			'cancelled'    => __( 'Queued, then called off.', 'mailhouse' ),
			'outside_tag'  => __( 'This email went to one tag, and they are not in it.', 'mailhouse' ),
			'unconfirmed'  => __( 'They signed up and have not clicked the link in the confirmation email.', 'mailhouse' ),
			'unsubscribed' => __( 'They left the list, or marked an email as spam.', 'mailhouse' ),
			'bounced'      => __( 'Their address was retired as undeliverable.', 'mailhouse' ),
			'joined_after' => __( 'They joined, or confirmed, after the list for this email was read.', 'mailhouse' ),
			'not_queued'   => __( 'Subscribed now and were not on the list when it was read: for example, re-subscribed later.', 'mailhouse' ),
		);
	}

	/**
	 * When the list for an email was last read.
	 *
	 * @param int $post_id Email id.
	 * @return string UTC, or '' if it never was.
	 */
	protected static function list_read_at( $post_id ) {
		global $wpdb;

		$at = '';

		foreach ( self::history( $post_id ) as $entry ) {
			if ( isset( $entry['at'] ) && (string) $entry['at'] > $at ) {
				$at = (string) $entry['at'];
			}
		}

		if ( '' !== $at ) {
			return $at;
		}

		$at = (string) get_post_meta( $post_id, '_mailhouse_queued_at', true );

		if ( '' !== $at ) {
			return $at;
		}

		// Queued before 1.12.0 kept the time: the earliest a row was due is
		// the nearest there is.
		$queue = Mailhouse_Queue::table();

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT MIN(scheduled_at) FROM {$queue} WHERE campaign_id = %d AND send_round = 0", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Who has not got an email, and why.
	 *
	 * Over everybody on the list now, and anybody no longer on it who was
	 * queued. Each person counts once, under the first reason that fits, in
	 * the order of reasons(): what became of their message first, then why
	 * they were never queued.
	 *
	 * @param int  $post_id Email id.
	 * @param bool $fresh   Count again rather than use a recent count.
	 * @return array{got:int,missed:int,reasons:array<string,int>,failures:array,skips:array,resend:int}
	 *         got: people who have it; missed: people who have not;
	 *         reasons: reason => people; failures and skips: each
	 *         {reason, count}, most common first; resend: how many of them
	 *         a resend to the people who have not got it would reach.
	 */
	public static function missed( $post_id, $fresh = false ) {
		global $wpdb;

		$post_id = (int) $post_id;
		$key     = 'mailhouse_missed_' . $post_id;
		$cached  = $fresh ? false : get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$queue       = Mailhouse_Queue::table();
		$subscribers = Mailhouse_Subscribers::table();
		$tag_id      = self::tag( $post_id );
		$read_at     = self::list_read_at( $post_id );

		$rows = "SUM(status = 'sent') > 0 AS got,
				SUM(status IN ('pending', 'sending', 'paused', 'waiting')) > 0 AS waiting,
				SUM(status = 'uncertain') > 0 AS uncertain,
				SUM(status = 'failed') > 0 AS failed,
				SUM(status = 'skipped') > 0 AS skipped,
				SUM(status = 'cancelled') > 0 AS cancelled";

		$by_row = "WHEN a.got THEN 'got'
				WHEN a.waiting THEN 'waiting'
				WHEN a.uncertain THEN 'uncertain'
				WHEN a.failed THEN 'failed'
				WHEN a.skipped THEN 'skipped'
				WHEN a.cancelled THEN 'cancelled'";

		$tag_join = $tag_id ? $wpdb->prepare( ' LEFT JOIN ' . Mailhouse_Tags::pivot() . ' p ON p.subscriber_id = s.id AND p.tag_id = %d', $tag_id ) : '';
		$tag_case = $tag_id ? "WHEN p.subscriber_id IS NULL THEN 'outside_tag'" : '';
		$joined   = '' !== $read_at ? $wpdb->prepare( "WHEN COALESCE(s.confirmed_at, s.created_at) > %s THEN 'joined_after'", $read_at ) : '';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$agg = $wpdb->prepare( "SELECT subscriber_id, {$rows} FROM {$queue} WHERE campaign_id = %d GROUP BY subscriber_id", $post_id );

		$on_list = (array) $wpdb->get_results(
			"SELECT CASE {$by_row}
					{$tag_case}
					WHEN s.status = 'pending' THEN 'unconfirmed'
					WHEN s.status = 'unsubscribed' THEN 'unsubscribed'
					WHEN s.status = 'bounced' THEN 'bounced'
					WHEN s.status <> 'subscribed' THEN 'not_queued'
					{$joined}
					ELSE 'not_queued' END AS reason, COUNT(*) AS people
			 FROM {$subscribers} s LEFT JOIN ( {$agg} ) a ON a.subscriber_id = s.id{$tag_join}
			 GROUP BY reason"
		);

		// Queued, and no longer on the list: erased, or deleted.
		$gone = (array) $wpdb->get_results(
			"SELECT CASE {$by_row} ELSE 'cancelled' END AS reason, COUNT(*) AS people
			 FROM ( {$agg} ) a LEFT JOIN {$subscribers} s ON s.id = a.subscriber_id
			 WHERE s.id IS NULL GROUP BY reason"
		);
		// phpcs:enable

		$reasons = array_fill_keys( array_keys( self::reasons() ), 0 );
		$got     = 0;

		foreach ( array_merge( $on_list, $gone ) as $row ) {
			if ( 'got' === $row->reason ) {
				$got += (int) $row->people;
			} elseif ( isset( $reasons[ $row->reason ] ) ) {
				$reasons[ $row->reason ] += (int) $row->people;
			}
		}

		$result = array(
			'got'      => $got,
			'missed'   => array_sum( $reasons ),
			'reasons'  => $reasons,
			'failures' => $reasons['failed'] || $reasons['uncertain'] ? self::why( $post_id, array( 'failed', 'uncertain' ) ) : array(),
			'skips'    => $reasons['skipped'] || $reasons['cancelled'] ? self::why( $post_id, array( 'skipped', 'cancelled' ) ) : array(),
			'resend'   => self::counts( $post_id )['missed'],
		);

		// Only an email that has finished sending is worth remembering.
		if ( ! $reasons['waiting'] ) {
			set_transient( $key, $result, self::CACHE );
		}

		return $result;
	}

	/**
	 * What was said of the messages that did not go, most common first.
	 *
	 * One per person -- the latest -- and only for people who have not got
	 * the email some other way.
	 *
	 * @param int      $post_id  Email id.
	 * @param string[] $statuses Queue statuses.
	 * @param int      $limit    How many different reasons.
	 * @return array[] Each: reason, count.
	 */
	protected static function why( $post_id, $statuses, $limit = 5 ) {
		global $wpdb;

		$queue = Mailhouse_Queue::table();
		$got   = "'" . implode( "', '", self::GOT ) . "'";
		$in    = "'" . implode( "', '", array_map( 'esc_sql', $statuses ) ) . "'";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.subscriber_id, q.error FROM {$queue} q
				 WHERE q.campaign_id = %d AND q.status IN ({$in})
				 AND NOT EXISTS ( SELECT 1 FROM {$queue} g WHERE g.campaign_id = q.campaign_id AND g.subscriber_id = q.subscriber_id AND g.status IN ({$got}) )
				 ORDER BY q.id DESC LIMIT 5000",
				$post_id
			)
		);

		$seen    = array();
		$generic = __( 'Delivery failed. See the email log for the reason.', 'mailhouse' );
		$ask     = array();

		foreach ( $rows as $row ) {
			$id = (int) $row->subscriber_id;

			if ( isset( $seen[ $id ] ) ) {
				continue;
			}

			$seen[ $id ] = trim( (string) $row->error );

			// Sent before 1.12.0 kept the reason in the email log only.
			if ( '' === $seen[ $id ] || $generic === $seen[ $id ] ) {
				$ask[] = $id;
			}
		}

		if ( $ask ) {
			$log = Mailhouse_Log::table();

			foreach ( array_chunk( $ask, 500 ) as $chunk ) {
				$found = (array) $wpdb->get_results(
					$wpdb->prepare(
						"SELECT subscriber_id, error FROM {$log} WHERE campaign_id = %d AND status = 'failed' AND subscriber_id IN (" . implode( ',', array_map( 'intval', $chunk ) ) . ') ORDER BY id ASC',
						$post_id
					)
				);

				// Oldest first, so the latest is what is left.
				foreach ( $found as $entry ) {
					if ( '' !== trim( (string) $entry->error ) ) {
						$seen[ (int) $entry->subscriber_id ] = trim( (string) $entry->error );
					}
				}
			}
		}
		// phpcs:enable

		$counts = array();

		foreach ( $seen as $reason ) {
			$reason = '' !== $reason && $generic !== $reason ? Mailhouse_Log::redact( $reason ) : __( 'No reason was recorded.', 'mailhouse' );
			$reason = function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $reason, 0, 200, '…' ) : substr( $reason, 0, 200 );

			$counts[ $reason ] = isset( $counts[ $reason ] ) ? $counts[ $reason ] + 1 : 1;
		}

		arsort( $counts );

		$out   = array();
		$other = 0;

		foreach ( $counts as $reason => $count ) {
			if ( count( $out ) < $limit ) {
				$out[] = array(
					'reason' => (string) $reason,
					'count'  => $count,
				);
			} else {
				$other += $count;
			}
		}

		if ( $other ) {
			$out[] = array(
				/* translators: Several other failure reasons, grouped. */
				'reason' => __( 'Other reasons', 'mailhouse' ),
				'count'  => $other,
			);
		}

		return $out;
	}

	/**
	 * The missed reasons that apply, as short text: "12 not confirmed, 3 failed".
	 *
	 * @param array $missed From missed().
	 * @param int   $limit  How many reasons to name.
	 * @return string Plain text.
	 */
	public static function summary( $missed, $limit = 4 ) {
		$labels = self::reasons();
		$parts  = array();
		$counts = array_filter( $missed['reasons'] );

		arsort( $counts );

		foreach ( $counts as $reason => $count ) {
			$parts[] = number_format_i18n( $count ) . ' ' . ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $labels[ $reason ] ) : strtolower( $labels[ $reason ] ) );
		}

		if ( count( $parts ) > $limit ) {
			$parts   = array_slice( $parts, 0, $limit );
			$parts[] = __( 'and more', 'mailhouse' );
		}

		return implode( ', ', $parts );
	}

	/**
	 * The resend form was sent.
	 *
	 * @return void
	 */
	public function handle() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer() below.
		$post_id  = isset( $_POST['email'] ) ? absint( $_POST['email'] ) : 0;
		$mode     = isset( $_POST['mailhouse_resend_mode'] ) ? sanitize_key( wp_unslash( $_POST['mailhouse_resend_mode'] ) ) : '';
		$expected = isset( $_POST['mailhouse_resend_seq'] ) ? absint( $_POST['mailhouse_resend_seq'] ) : -1;
		$sure     = ! empty( $_POST['mailhouse_resend_sure'] );
		// phpcs:enable

		check_admin_referer( 'mailhouse_resend_campaign_' . $post_id );

		if ( ! mailhouse_can_manage() || ! $post_id ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mailhouse' ), '', array( 'response' => 403 ) );
		}

		// Everybody again is never sent on one click: the box saying who
		// will get it twice has to be ticked.
		if ( self::ALL === $mode && ! $sure ) {
			$result = new WP_Error( 'unsure', __( 'Nothing was sent. To send it to everybody again, tick the box that says who will get it a second time.', 'mailhouse' ) );
		} else {
			$result = self::start( $post_id, $mode, $expected );
		}

		$args = is_wp_error( $result )
			? array( 'resend' => 'error', 'why' => $result->get_error_code() )
			: array(
				'resend' => $result ? $mode : 'nobody',
				'queued' => (int) $result,
			);

		wp_safe_redirect( Mailhouse_Report_Screen::url( $post_id, $args ) . '#mailhouse-resend' );
		exit;
	}

	/**
	 * What the report says after a resend was asked for.
	 *
	 * @param array $args resend, queued, why: from the address.
	 * @return array{0:string,1:string}|null The notice class and its text.
	 */
	public static function notice( $args ) {
		$what = isset( $args['resend'] ) ? (string) $args['resend'] : '';

		if ( '' === $what ) {
			return null;
		}

		$queued = isset( $args['queued'] ) ? (int) $args['queued'] : 0;
		$pace   = Mailhouse_Pace::rate();
		$speed  = sprintf(
			/* translators: 1: number of emails, 2: unit, such as "emails per minute". */
			__( 'It goes out at this site’s sending speed, %1$s %2$s.', 'mailhouse' ),
			number_format_i18n( $pace['count'] ),
			Mailhouse_Pace::units()[ $pace['unit'] ]
		);

		switch ( $what ) {
			case self::MISSED:
				return array(
					'success',
					sprintf(
						/* translators: %s: number of people. */
						_n( 'Queued for %s person who had not got it.', 'Queued for %s people who had not got it.', $queued, 'mailhouse' ),
						number_format_i18n( $queued )
					) . ' ' . $speed,
				);

			case self::ALL:
				return array(
					'success',
					sprintf(
						/* translators: %s: number of people. */
						_n( 'Queued to send to everybody again: %s person.', 'Queued to send to everybody again: %s people.', $queued, 'mailhouse' ),
						number_format_i18n( $queued )
					) . ' ' . $speed,
				);

			case 'nobody':
				return array( 'info', __( 'Nobody to send it to, so nothing was sent.', 'mailhouse' ) );
		}

		$why = isset( $args['why'] ) ? (string) $args['why'] : '';

		if ( 'already' === $why ) {
			return array( 'info', __( 'That resend was already started, so nothing more was sent.', 'mailhouse' ) );
		}

		if ( 'unsure' === $why ) {
			return array( 'error', __( 'Nothing was sent. To send it to everybody again, tick the box that says who will get it a second time.', 'mailhouse' ) );
		}

		if ( 'mode' === $why ) {
			return array( 'error', __( 'Nothing was sent. Choose who to send it to.', 'mailhouse' ) );
		}

		return array( 'error', __( 'Nothing was sent.', 'mailhouse' ) . ' ' . self::unavailable_message( $why ) );
	}
}
