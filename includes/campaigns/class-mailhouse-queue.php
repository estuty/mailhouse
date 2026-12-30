<?php
/**
 * The send queue.
 *
 * Nothing is sent during the request that asks for it. A campaign is written
 * to a table one row per recipient, and a cron job drains it a batch at a
 * time. That is the difference between a list of 5,000 arriving and a PHP
 * timeout halfway through with no record of who already got it.
 *
 * Rows survive the send: they are what the open and click counts hang off, and
 * what tells you whether a particular person actually received the last issue.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues recipients and sends them in batches.
 */
class Mailhouse_Queue {

	/**
	 * Register the hooks.
	 */
	public function __construct() {
		add_action( 'mailhouse_process_queue', array( __CLASS__, 'process' ) );

		add_action( 'wp_ajax_nopriv_mailhouse_run_queue', array( __CLASS__, 'ajax_process' ) );
		add_action( 'wp_ajax_mailhouse_run_queue', array( __CLASS__, 'ajax_process' ) );

		// What a provider says of one of this site's own messages, beside it.
		add_action( 'mailhouse_webhook_event', array( __CLASS__, 'note_report' ), 10, 1 );

		if ( is_admin() ) {
			add_action( 'admin_post_mailhouse_send_campaign', array( $this, 'handle_send' ) );
			add_action( 'admin_post_mailhouse_pause_campaign', array( $this, 'handle_pause' ) );
			add_action( 'admin_post_mailhouse_resume_campaign', array( $this, 'handle_resume' ) );
			add_action( 'admin_post_mailhouse_cancel_campaign', array( $this, 'handle_cancel' ) );
		}
	}

	/**
	 * The queue table.
	 *
	 * @return string
	 */
	public static function table() {
		return Mailhouse_Install::table( 'queue' );
	}

	/**
	 * How many subscribers a campaign would go to.
	 *
	 * @param int $tag_id Tag to limit to, or 0 for everyone.
	 * @return int
	 */
	public static function recipient_count( $tag_id = 0 ) {
		return Mailhouse_Subscribers::count(
			array(
				'status' => 'subscribed',
				'tag'    => (int) $tag_id,
			)
		);
	}

	/**
	 * Queue every recipient of a campaign.
	 *
	 * @param int $post_id Campaign id.
	 * @param int $when    Unix timestamp to send at, or 0 for as soon as possible.
	 * @return int Number of rows queued.
	 */
	public static function enqueue_campaign( $post_id, $when = 0 ) {
		global $wpdb;

		$post = get_post( $post_id );

		if ( ! $post || Mailhouse_Emails::POST_TYPE !== $post->post_type ) {
			return 0;
		}

		// A campaign from the centre goes to who the centre listed, when
		// the centre said. It is never queued from here.
		if ( Mailhouse_Central_Campaigns::is_central( $post_id ) ) {
			return 0;
		}

		$tag_id     = (int) get_post_meta( $post_id, '_mailhouse_tag', true );
		$subscribers = Mailhouse_Subscribers::query(
			array(
				'status'   => 'subscribed',
				'tag'      => $tag_id,
				'per_page' => 0,
			)
		);

		if ( ! $subscribers ) {
			return 0;
		}

		$scheduled = $when ? gmdate( 'Y-m-d H:i:s', $when ) : mailhouse_now();
		$table     = self::table();
		$queued    = 0;

		// Chunked so a large list does not build one enormous query.
		foreach ( array_chunk( $subscribers, 200 ) as $chunk ) {
			$values = array();
			$params = array();

			foreach ( $chunk as $subscriber ) {
				$values[] = '(%d, %d, %s, %s, %s)';
				$params[] = (int) $post_id;
				$params[] = (int) $subscriber->id;
				$params[] = $subscriber->email;
				$params[] = 'pending';
				$params[] = $scheduled;
			}

			// INSERT IGNORE: the unique key on (campaign, subscriber) is what
			// stops a double click on Send from mailing everybody twice.
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$queued += (int) $wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					"INSERT IGNORE INTO {$table} (campaign_id, subscriber_id, email, status, scheduled_at) VALUES " . implode( ', ', $values ),
					$params
				)
			);
		}

		update_post_meta( $post_id, '_mailhouse_status', $when ? 'scheduled' : 'sending' );

		// When the list was read: whoever joined after it was not on it.
		// Kept for the report's account of who did not get the email.
		if ( $queued ) {
			add_post_meta( $post_id, '_mailhouse_queued_at', mailhouse_now(), true );
		}

		if ( $when ) {
			update_post_meta( $post_id, '_mailhouse_send_at', $scheduled );
		}

		/**
		 * Fires once a campaign has been queued.
		 *
		 * @param int $post_id Campaign id.
		 * @param int $queued  Rows queued.
		 */
		do_action( 'mailhouse_campaign_queued', $post_id, $queued );

		if ( ! $when ) {
			self::kick();
		}

		return $queued;
	}

	/**
	 * Queue a single email to one subscriber, outside any campaign.
	 *
	 * @param int    $post_id       Email id.
	 * @param int    $subscriber_id Subscriber id.
	 * @param string $email         Address.
	 * @param int    $when          Timestamp, or 0 for now.
	 * @return bool
	 */
	public static function enqueue_one( $post_id, $subscriber_id, $email, $when = 0 ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'INSERT IGNORE INTO ' . self::table() . ' (campaign_id, subscriber_id, email, status, scheduled_at) VALUES (%d, %d, %s, %s, %s)',
				(int) $post_id,
				(int) $subscriber_id,
				$email,
				'pending',
				$when ? gmdate( 'Y-m-d H:i:s', $when ) : mailhouse_now()
			)
		);

		if ( $inserted && ! $when ) {
			self::kick();
		}

		return (bool) $inserted;
	}

	/**
	 * Ask the site to start working through the queue now.
	 *
	 * A non-blocking loopback request, so the visitor who triggered the send
	 * is not the one waiting for it. If the request never lands -- some hosts
	 * block loopbacks -- the minute cron picks the work up anyway.
	 *
	 * @return void
	 */
	public static function kick() {
		if ( get_transient( 'mailhouse_queue_lock' ) || Mailhouse_Tables::converting() ) {
			return;
		}

		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => false,
				'body'      => array(
					'action' => 'mailhouse_run_queue',
					'token'  => self::token(),
				),
			)
		);
	}

	/**
	 * The shared secret the loopback request proves it knows.
	 *
	 * @return string
	 */
	protected static function token() {
		return hash_hmac( 'sha256', 'mailhouse_queue', wp_salt( 'mailhouse_queue' ) );
	}

	/**
	 * The loopback endpoint.
	 *
	 * @return void
	 */
	public static function ajax_process() {
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

		if ( ! hash_equals( self::token(), $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		self::process();

		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * Whether the row being sent was handed to the transport.
	 *
	 * @var bool
	 */
	protected static $handed = false;

	/**
	 * How many rows one claim takes at most.
	 */
	const CLAIM_CHUNK = 50;

	/**
	 * The name of the database lock one run holds while it sends.
	 *
	 * @return string
	 */
	protected static function lock_name() {
		global $wpdb;

		return 'mailhouse_queue_' . md5( DB_NAME . '|' . $wpdb->prefix );
	}

	/**
	 * Send what is due, at the sending speed.
	 *
	 * One run sends for up to Mailhouse_Pace::time_budget() seconds. Before
	 * each email it asks the pace whether it may go: if not yet, and the
	 * wait fits in what is left of the run, it waits; otherwise the run ends
	 * and the next one carries on. Rows are claimed a few at a time, as they
	 * are about to be sent, and whatever was claimed and not reached goes
	 * back for the next run.
	 *
	 * @return int Number of messages sent.
	 */
	public static function process() {
		global $wpdb;

		if ( get_transient( 'mailhouse_queue_lock' ) ) {
			return 0;
		}

		// The transient tells kick(), and a conversion of the tables, that a
		// run is under way. It is not what stops two runs sending the same
		// message: claim() is. Nor is it what stops two runs sending at
		// twice the speed: the database lock below is.
		set_transient( 'mailhouse_queue_lock', 1, 2 * MINUTE_IN_SECONDS );

		// A check followed by a write leaves a gap two runs can arrive in
		// together. GET_LOCK does not: one of them gets it, and the other
		// leaves the sending to it. A database that does not offer it
		// (null) is left with the transient, as before.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );

		if ( null !== $got && '1' !== (string) $got ) {
			return 0;
		}

		// Not while the tables are being converted. Asked after the lock is
		// taken, as a conversion asks about the lock after saying it has
		// begun: of the two, whichever comes second sees the other.
		if ( Mailhouse_Tables::converting() ) {
			self::unlock();

			return 0;
		}

		self::reap_stale();

		$pace     = Mailhouse_Pace::start();
		$budget   = Mailhouse_Pace::time_budget();
		$start    = Mailhouse_Pace::now();
		$sent     = 0;
		$rows     = array();
		$tokens   = array();
		$campaign = array();

		while ( true ) {
			$now = Mailhouse_Pace::now();

			// Leave time for the response to finish rather than being
			// killed mid-send by max_execution_time.
			if ( ( $now - $start ) >= $budget ) {
				break;
			}

			$wait = $pace->wait( $now );

			if ( $wait > 0 ) {
				// Not worth waiting for past the end of the run: the next
				// run starts with what this one sent, and carries on.
				if ( ( $now + $wait - $start ) >= $budget ) {
					break;
				}

				Mailhouse_Pace::sleep( $wait );
				continue;
			}

			if ( ! $rows ) {
				$rows = self::claim( min( self::CLAIM_CHUNK, $pace->left( $now ), $pace->ready( $now, min( 1.0, $budget - ( $now - $start ) ) ) ) );

				if ( ! $rows ) {
					break;
				}

				$tokens[] = $rows[0]->claim_token;
			}

			$row = array_shift( $rows );

			$campaign[ (int) $row->campaign_id ] = true;

			self::$handed = false;
			$began        = Mailhouse_Pace::now();

			if ( self::send_row( $row ) ) {
				$sent++;
			}

			// Counted when it reached the transport, whatever the transport
			// said: a provider's limit counts what it was offered. A row
			// that was skipped -- unsubscribed, held, past its deadline --
			// took nobody's turn.
			if ( self::$handed ) {
				$pace->note( $began, Mailhouse_Pace::now() - $began );
			}
		}

		$pace->finish();

		// Whatever the time budget did not reach goes back for the next run.
		foreach ( $tokens as $token ) {
			self::release( $token );
		}

		foreach ( array_keys( $campaign ) as $campaign_id ) {
			self::maybe_finish( (int) $campaign_id );
		}

		self::unlock();

		return $sent;
	}

	/**
	 * Let go of the run's locks.
	 *
	 * @return void
	 */
	protected static function unlock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );

		delete_transient( 'mailhouse_queue_lock' );
	}

	/**
	 * How long a claimed row may sit unsent before it is taken to have been
	 * abandoned by a process that died.
	 */
	const STALE_AFTER = 600; // 10 minutes.

	/**
	 * Take the next batch of due rows, and nobody else's.
	 *
	 * One UPDATE decides which rows belong to this run: it marks them as
	 * being sent and stamps them with a token, and the database guarantees
	 * that two runs arriving together come away with different rows. Reading
	 * the rows first and marking them afterwards -- which is what this did
	 * before -- leaves a gap in which both read the same ones.
	 *
	 * It also means a row says `sending` before anything is handed to a
	 * transport, so a process that dies part-way leaves evidence of where
	 * it was.
	 *
	 * @param int $limit Batch size.
	 * @return object[] The claimed rows, each carrying the batch's claim_token.
	 */
	public static function claim( $limit ) {
		global $wpdb;

		$table = self::table();
		$token = mailhouse_token( 16 );
		$now   = mailhouse_now();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'sending', claim_token = %s, claimed_at = %s
				 WHERE status = 'pending' AND scheduled_at <= %s
				 ORDER BY scheduled_at ASC, id ASC LIMIT %d",
				$token,
				$now,
				$now,
				max( 1, (int) $limit )
			)
		);

		if ( ! $claimed ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE claim_token = %s ORDER BY scheduled_at ASC, id ASC", $token )
		);
	}

	/**
	 * Hand back rows that were claimed and never attempted.
	 *
	 * @param string $token The claim to release; empty releases every claim,
	 *                      which is only right when nothing can be sending.
	 * @return int Rows returned to the queue.
	 */
	public static function release( $token = '' ) {
		global $wpdb;

		$table = self::table();

		if ( '' === (string) $token ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->query( "UPDATE {$table} SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE status = 'sending'" );
		}

		// A message for the centre whose sending was begun stays as it is:
		// if what became of it could not be written down, nobody knows
		// whether it went, and it is not to be sent again as though it had
		// not. reap_stale() finds it later and holds it.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE status = 'sending' AND claim_token = %s AND ( remote_job_id IS NULL OR attempt_started_at IS NULL )", $token )
		);
	}

	/**
	 * Recover rows claimed by a run that never finished.
	 *
	 * They go back to pending and are tried again, which is what happened to
	 * them before claims existed: a run that died left its rows untouched,
	 * and the next one picked them up.
	 *
	 * @return int Rows recovered.
	 */
	public static function reap_stale() {
		global $wpdb;

		$table = self::table();
		$stale = gmdate( 'Y-m-d H:i:s', time() - self::STALE_AFTER );

		// A message for the centre that was being handed to the transport
		// when its process died may have gone, or may not. Nothing here can
		// tell. It is held, and a person decides: sent again, it might
		// arrive twice.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				// It was handed to the transport: that was a try, and is counted
				// as one. Sent again on the centre's word, it is the next.
				"UPDATE {$table} SET status = 'uncertain', attempts = attempts + 1, error = %s, reported = 1, claim_token = NULL, claimed_at = NULL, attempt_started_at = NULL
				 WHERE status = 'sending' AND remote_job_id IS NOT NULL AND attempt_started_at IS NOT NULL AND claimed_at < %s",
				__( 'The process sending it stopped before it could record what happened. It may or may not have gone.', 'mailhouse' ),
				$stale
			)
		);

		// Everything else was claimed and never begun, or is this site's
		// own, and goes back to be tried: as it always has.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'pending', claim_token = NULL, claimed_at = NULL WHERE status = 'sending' AND claimed_at < %s",
				$stale
			)
		);
	}

	/**
	 * Send one queued message.
	 *
	 * @param object $row Queue row.
	 * @return bool
	 */
	protected static function send_row( $row ) {
		// A message of a campaign written at the centre. It is sent like any
		// other, and what is unclear about it is treated differently: see
		// below, and reap_stale().
		$remote = isset( $row->remote_job_id ) && '' !== (string) $row->remote_job_id;

		// After its deadline, by this site's own clock, nothing more of a
		// campaign from the centre is sent.
		if ( $remote && Mailhouse_Central_Campaigns::past_deadline( (int) $row->campaign_id ) ) {
			self::settle(
				$row,
				array(
					'status' => 'cancelled',
					'error'  => __( 'Its time had passed.', 'mailhouse' ),
				)
			);

			return false;
		}

		// Held, by this site's administrator or by the centre: it waits
		// with the rest of its campaign until whoever holds it lets it go.
		if ( $remote && Mailhouse_Central_Campaigns::held( (int) $row->campaign_id ) ) {
			self::settle( $row, array( 'status' => 'paused' ) );

			return false;
		}

		// A copy of the site at another address, or a site whose connector
		// is switched off, holds these rows and sends none of them. They
		// wait: a deadline ends the waiting.
		if ( $remote && ! Mailhouse_Central_Campaigns::may_send() ) {
			self::settle(
				$row,
				array(
					'status'       => 'pending',
					'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS ),
				)
			);

			return false;
		}

		// Somebody on a Central list, whom this site does not hold (1.14.0).
		// Looked at again now: withdrawn by the centre, or held here as
		// unsubscribed or bounced, they are not written to.
		$guest = $remote && ! empty( $row->guest_id );

		if ( $guest ) {
			$subscriber = Mailhouse_Central_Lists::recipient( $row );

			if ( is_array( $subscriber ) ) {
				self::settle(
					$row,
					array(
						'status'      => 'skipped',
						'error'       => (string) $subscriber[0],
						'error_class' => $subscriber[1],
					)
				);

				return false;
			}
		} else {
			$subscriber = Mailhouse_Subscribers::get( (int) $row->subscriber_id );
		}

		// Somebody who unsubscribed after the campaign was queued must not get
		// it. This is the check that makes that true.
		if ( ! $subscriber || 'subscribed' !== $subscriber->status ) {
			self::settle(
				$row,
				array(
					'status' => 'skipped',
					'error'  => __( 'No longer subscribed.', 'mailhouse' ),
				)
			);

			return false;
		}

		$message = Mailhouse_Emails::render( (int) $row->campaign_id, $subscriber );

		if ( '' === $message['subject'] ) {
			self::settle(
				$row,
				array(
					'status' => 'failed',
					'error'  => __( 'The email no longer exists.', 'mailhouse' ),
				)
			);

			return false;
		}

		$html    = Mailhouse_Tracking::prepare( $message['html'], (int) $row->id );
		$headers = self::headers( $subscriber );

		if ( $remote ) {
			// The centre's name for this message, so that whatever a
			// provider says of it later can be matched to it.
			$headers[] = 'X-MH-Job: ' . $row->remote_job_id;

			// Written down before the transport is called: from here on,
			// a process that dies leaves a message that may have gone.
			global $wpdb;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( self::table(), array( 'attempt_started_at' => mailhouse_now() ), array( 'id' => (int) $row->id ) );
		}

		// From here it counts against the sending speed.
		self::$handed = true;

		$sent = Mailhouse_Mailer::send(
			$subscriber->email,
			$message['subject'],
			$html,
			array(
				'text'          => $message['text'],
				'headers'       => $headers,
				// The backup transport is this site's own arrangement for
				// its own mail. A message for the centre goes by the route
				// that was chosen for it, or not at all.
				'no_fallback'   => $remote,
				'from'          => mailhouse_clean_email( mailhouse_option( 'campaign_from_email' ) ),
				'from_name'     => (string) mailhouse_option( 'campaign_from_name' ),
				'reply_to'      => mailhouse_clean_email( mailhouse_option( 'campaign_reply_to' ) ),
				'campaign_id'   => (int) $row->campaign_id,
				'subscriber_id' => (int) $subscriber->id,
			)
		);

		if ( $sent ) {
			$result = Mailhouse_Mailer::last_result();

			self::settle(
				$row,
				array(
					'status'              => 'sent',
					'sent_at'             => mailhouse_now(),
					'attempts'            => (int) $row->attempts + 1,
					'error'               => '',
					// What the transport called this message, where it said.
					// It is the only thing a bounce reported hours later can
					// be matched back to.
					'provider_message_id' => '' !== $result['message_id'] ? substr( $result['message_id'], 0, 191 ) : null,
				)
			);

			// Counted against a subscriber of this site's; somebody on a
			// Central list is not one.
			if ( ! $guest ) {
				Mailhouse_Subscribers::update( (int) $subscriber->id, array( 'sent' => (int) $subscriber->sent + 1 ) );
			}

			return true;
		}

		$attempts = (int) $row->attempts + 1;

		if ( $remote ) {
			$result = Mailhouse_Mailer::last_result();

			// It may or may not have gone. Held, and never tried again
			// from here: a second attempt could be a second copy.
			if ( 'ambiguous' === $result['outcome'] ) {
				self::settle(
					$row,
					array(
						'status'   => 'uncertain',
						'attempts' => $attempts,
						'error'    => '' !== (string) $result['error'] ? substr( (string) $result['error'], 0, 500 ) : __( 'The transport did not say whether it took the message.', 'mailhouse' ),
					)
				);

				return false;
			}

			// Refused for good: an address that does not exist is not
			// asked about twice more.
			if ( ! empty( $result['permanent'] ) ) {
				self::settle(
					$row,
					array(
						'status'      => 'failed',
						'attempts'    => $attempts,
						'error'       => '' !== (string) $result['error'] ? substr( (string) $result['error'], 0, 500 ) : __( 'The transport refused the message.', 'mailhouse' ),
						'error_class' => 'permanent',
					)
				);

				return false;
			}
		}

		$failed = $attempts >= 3;
		$reason = (string) Mailhouse_Mailer::last_result()['error'];
		$fields = array(
			'status'       => $failed ? 'failed' : 'pending',
			'attempts'     => $attempts,
			// What the transport said, where it said anything: the report
			// shows it beside the person. It was redacted when recorded.
			'error'        => '' !== $reason ? substr( $reason, 0, 500 ) : __( 'Delivery failed. See the email log for the reason.', 'mailhouse' ),
			// Back off rather than hammering a transport that is refusing
			// everything.
			'scheduled_at' => gmdate( 'Y-m-d H:i:s', time() + ( $attempts * 5 * MINUTE_IN_SECONDS ) ),
		);

		if ( $remote ) {
			// The centre is told the real reason at the time, so that it
			// does not die with this site's log (above); and that the
			// refusal was one that might have passed, tried as often as it
			// is tried.
			if ( $failed ) {
				$fields['error_class'] = 'transient';
			}
		}

		self::settle( $row, $fields );

		return false;
	}

	/**
	 * Take people out of whatever the centre's campaigns still hold for
	 * them, and keep the record.
	 *
	 * A row of this site's own campaign is simply deleted when its
	 * subscriber unsubscribes or is removed: nobody else is waiting to hear
	 * of it. A row of a campaign from the centre is one the centre counted,
	 * and is owed an answer. It becomes `skipped`, and stays.
	 *
	 * @param int|int[] $subscriber_ids Subscriber ids.
	 * @param string    $reason         Why, in words.
	 * @return int Rows marked.
	 */
	public static function withdraw_remote( $subscriber_ids, $reason = '' ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', (array) $subscriber_ids ) );

		if ( ! $ids ) {
			return 0;
		}

		$table  = self::table();
		$reason = '' !== $reason ? $reason : __( 'No longer subscribed.', 'mailhouse' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE {$table} SET status = 'skipped', error = %s, reported = 1, claim_token = NULL, claimed_at = NULL WHERE remote_job_id IS NOT NULL AND status IN ('waiting', 'pending', 'paused') AND subscriber_id IN (" . implode( ',', $ids ) . ')',
				$reason
			)
		);
	}

	/**
	 * Record what became of a claimed row, and let go of the claim.
	 *
	 * @param object $row    Queue row.
	 * @param array  $fields Column/value pairs.
	 * @return void
	 */
	protected static function settle( $row, $fields ) {
		global $wpdb;

		$fields['claim_token'] = null;
		$fields['claimed_at']  = null;

		if ( ! empty( $row->remote_job_id ) ) {
			$fields['attempt_started_at'] = null;

			// What became of a message for the centre is owed to the centre.
			if ( isset( $fields['status'] ) && in_array( $fields['status'], array( 'sent', 'failed', 'skipped', 'uncertain', 'cancelled' ), true ) ) {
				$fields['reported'] = 1;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), $fields, array( 'id' => (int) $row->id ) );
	}

	/**
	 * The headers every bulk message carries.
	 *
	 * List-Unsubscribe is what puts the unsubscribe button in Gmail's own
	 * interface. Providers now expect it on bulk mail, and its absence counts
	 * against deliverability.
	 *
	 * @param object $subscriber Recipient.
	 * @return string[]
	 */
	protected static function headers( $subscriber ) {
		$url     = Mailhouse_Optin::unsubscribe_url( $subscriber );
		$headers = array(
			'List-Unsubscribe: <' . $url . '>',
			'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
			'Precedence: bulk',
		);

		/**
		 * Filter the headers added to campaign email.
		 *
		 * @param string[] $headers    Headers.
		 * @param object   $subscriber Recipient.
		 */
		return apply_filters( 'mailhouse_campaign_headers', $headers, $subscriber );
	}

	/**
	 * Mark a campaign finished once nothing is left pending.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return void
	 */
	protected static function maybe_finish( $campaign_id ) {
		$stats = self::campaign_stats( $campaign_id );

		if ( $stats['pending'] > 0 ) {
			return;
		}

		$status = Mailhouse_Emails::status( $campaign_id );

		if ( in_array( $status, array( 'sending', 'scheduled' ), true ) ) {
			update_post_meta( $campaign_id, '_mailhouse_status', 'sent' );
			update_post_meta( $campaign_id, '_mailhouse_sent_count', self::campaign_stats( $campaign_id, 0 )['sent'] );

			Mailhouse_Resend::flush( $campaign_id );

			/**
			 * Fires when the last message of a campaign has gone out.
			 *
			 * Again after each resend (Mailhouse_Resend) has gone out: the
			 * totals are then over every send.
			 *
			 * @param int   $campaign_id Campaign id.
			 * @param array $stats       Campaign totals.
			 */
			do_action( 'mailhouse_campaign_finished', $campaign_id, $stats );
		}
	}

	/**
	 * Totals for one campaign.
	 *
	 * @param int      $campaign_id Campaign id.
	 * @param int|null $round       One send only: 0 the first, 1 and up each
	 *                              resend to everybody. Null for every send.
	 * @return array{total:int,pending:int,sent:int,failed:int,skipped:int,opened:int,clicked:int}
	 */
	public static function campaign_stats( $campaign_id, $round = null ) {
		global $wpdb;

		$table = self::table();
		$only  = null === $round ? '' : $wpdb->prepare( ' AND send_round = %d', (int) $round );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					SUM(status IN ('pending', 'sending')) AS pending,
					SUM(status = 'sent') AS sent,
					SUM(status = 'failed') AS failed,
					SUM(status = 'skipped') AS skipped,
					SUM(status = 'uncertain') AS uncertain,
					SUM(status = 'cancelled') AS cancelled,
					SUM(opened_at IS NOT NULL) AS opened,
					SUM(clicked_at IS NOT NULL) AS clicked
				 FROM {$table} WHERE campaign_id = %d{$only}",
				(int) $campaign_id
			),
			ARRAY_A
		);

		$stats = array_fill_keys( array( 'total', 'pending', 'sent', 'failed', 'skipped', 'uncertain', 'cancelled', 'opened', 'clicked' ), 0 );

		foreach ( (array) $row as $key => $value ) {
			$stats[ $key ] = (int) $value;
		}

		return $stats;
	}

	/**
	 * How many messages are waiting across the whole site.
	 *
	 * @return int
	 */
	public static function pending_count() {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('pending', 'sending')" );
	}

	/**
	 * How long after an email an unsubscribe is still put down to it: thirty days, in seconds.
	 */
	const UNSUBSCRIBE_WINDOW = 2592000;

	/**
	 * Put an unsubscribe down to the last email the subscriber was sent.
	 *
	 * The unsubscribe link names the person, not the email, so this is the
	 * email they most probably left from: the newest one sent to them in the
	 * last thirty days. Nothing is marked when there is none.
	 *
	 * @param int $subscriber_id Subscriber id.
	 * @return bool Whether an email was marked.
	 */
	public static function note_unsubscribe( $subscriber_id ) {
		global $wpdb;

		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - self::UNSUBSCRIBE_WINDOW );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE subscriber_id = %d AND sent_at >= %s ORDER BY sent_at DESC, id DESC LIMIT 1", (int) $subscriber_id, $since ) );

		if ( ! $id ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET unsubscribed_at = %s WHERE id = %d AND unsubscribed_at IS NULL", mailhouse_now(), $id ) );
	}

	/**
	 * Write a provider's bounce or complaint beside the message it is about.
	 *
	 * For this site's own campaigns. Messages of a Mailhouse Central campaign
	 * are written by Mailhouse_Central_Delivery, which also owes the centre
	 * an answer, and are left alone here. Matched by the provider's id for
	 * the message, and only when the address agrees: a report without one is
	 * about no message in particular.
	 *
	 * @param array $event A normalised webhook event.
	 * @return bool Whether anything was written.
	 */
	public static function note_report( $event ) {
		global $wpdb;

		if ( ! is_array( $event ) || empty( $event['message_id'] ) || ! is_string( $event['message_id'] ) ) {
			return false;
		}

		$type = isset( $event['type'] ) ? (string) $event['type'] : '';

		if ( ! in_array( $type, array( 'hard', 'soft', 'complaint' ), true ) ) {
			return false;
		}

		$table = self::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, email FROM {$table} WHERE provider_message_id = %s AND remote_job_id IS NULL AND status = 'sent' ORDER BY id DESC LIMIT 1", substr( $event['message_id'], 0, 191 ) ) );

		if ( ! $row ) {
			return false;
		}

		$named = isset( $event['email'] ) ? mailhouse_clean_email( $event['email'] ) : '';

		if ( '' !== (string) $row->email && '' !== $named && strtolower( (string) $row->email ) !== $named ) {
			return false;
		}

		$when = isset( $event['occurred_at'] ) ? (int) $event['occurred_at'] : 0;
		$when = gmdate( 'Y-m-d H:i:s', $when > 0 && $when <= time() ? $when : time() );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		if ( 'complaint' === $type ) {
			$done = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET complained_at = %s WHERE id = %d AND complained_at IS NULL", $when, (int) $row->id ) );
		} else {
			// A bounce that will not pass replaces one that might; nothing replaces it.
			$unless = 'hard' === $type ? "( bounce_class IS NULL OR bounce_class <> 'hard' )" : 'bounced_at IS NULL';
			$reason = isset( $event['reason'] ) ? substr( Mailhouse_Log::redact( (string) $event['reason'] ), 0, 300 ) : '';
			$done   = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET bounced_at = %s, bounce_class = %s, bounce_reason = NULLIF(%s, '') WHERE id = %d AND {$unless}", $when, $type, $reason, (int) $row->id ) );
		}
		// phpcs:enable

		return (bool) $done;
	}

	/**
	 * Start a campaign from the editor.
	 *
	 * @return void
	 */
	public function handle_send() {
		$post_id = $this->authorise( 'mailhouse_send_campaign' );

		// Not this site's to start: the centre said who and when.
		if ( Mailhouse_Central_Campaigns::is_central( $post_id ) ) {
			$this->redirect_back( $post_id, 'central' );
		}

		$send_at = (string) get_post_meta( $post_id, '_mailhouse_send_at', true );
		$when    = 0;

		// A schedule in the past is treated as "now", not as an error.
		if ( $send_at ) {
			$timestamp = strtotime( $send_at . ' UTC' );

			if ( $timestamp > time() ) {
				$when = $timestamp;
			}
		}

		$queued = self::enqueue_campaign( $post_id, $when );

		$this->redirect_back( $post_id, $queued ? 'queued' : 'empty' );
	}

	/**
	 * Hold a campaign that is part-way through.
	 *
	 * @return void
	 */
	public function handle_pause() {
		$post_id = $this->authorise( 'mailhouse_pause_campaign' );

		// A campaign from the centre is held by its own rules: who holds it
		// is remembered, and the centre is told.
		if ( Mailhouse_Central_Campaigns::is_central( $post_id ) ) {
			Mailhouse_Central_Campaigns::hold_locally( $post_id );

			$this->redirect_back( $post_id, 'paused' );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( self::table(), array( 'status' => 'paused' ), array( 'campaign_id' => $post_id, 'status' => 'pending' ) );

		update_post_meta( $post_id, '_mailhouse_status', 'paused' );

		$this->redirect_back( $post_id, 'paused' );
	}

	/**
	 * Carry on with a paused campaign.
	 *
	 * @return void
	 */
	public function handle_resume() {
		$post_id = $this->authorise( 'mailhouse_resume_campaign' );

		// This site's administrator lifts this site's hold. One the centre
		// put on stays until the centre lifts it.
		if ( Mailhouse_Central_Campaigns::is_central( $post_id ) ) {
			$free = Mailhouse_Central_Campaigns::release_locally( $post_id );

			if ( $free ) {
				self::kick();
			}

			$this->redirect_back( $post_id, $free ? 'resumed' : 'paused' );
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			self::table(),
			array(
				'status'       => 'pending',
				'scheduled_at' => mailhouse_now(),
			),
			array(
				'campaign_id' => $post_id,
				'status'      => 'paused',
			)
		);

		update_post_meta( $post_id, '_mailhouse_status', 'sending' );

		self::kick();

		$this->redirect_back( $post_id, 'resumed' );
	}

	/**
	 * Abandon whatever has not gone out yet.
	 *
	 * @return void
	 */
	public function handle_cancel() {
		$post_id = $this->authorise( 'mailhouse_cancel_campaign' );

		global $wpdb;

		// A campaign from the centre is called off, not deleted: what was
		// not sent is kept as the record, and the centre is told.
		if ( Mailhouse_Central_Campaigns::is_central( $post_id ) ) {
			Mailhouse_Central_Campaigns::cancel_locally( $post_id );

			$stats = self::campaign_stats( $post_id );

			update_post_meta( $post_id, '_mailhouse_status', $stats['sent'] ? 'sent' : '' );

			$this->redirect_back( $post_id, 'cancelled' );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'DELETE FROM ' . self::table() . ' WHERE campaign_id = %d AND status IN (%s, %s)',
				$post_id,
				'pending',
				'paused'
			)
		);

		$stats = self::campaign_stats( $post_id );

		update_post_meta( $post_id, '_mailhouse_status', $stats['sent'] ? 'sent' : '' );
		delete_post_meta( $post_id, '_mailhouse_send_at' );

		$this->redirect_back( $post_id, 'cancelled' );
	}

	/**
	 * Check the nonce and capability for a campaign action.
	 *
	 * @param string $action Action name.
	 * @return int Campaign id.
	 */
	protected function authorise( $action ) {
		$post_id = isset( $_GET['email'] ) ? absint( $_GET['email'] ) : 0;

		check_admin_referer( $action . '_' . $post_id );

		if ( ! mailhouse_can_manage() || ! $post_id ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mailhouse' ), '', array( 'response' => 403 ) );
		}

		return $post_id;
	}

	/**
	 * Return to the campaign editor with a notice.
	 *
	 * @param int    $post_id Campaign id.
	 * @param string $notice  Notice key.
	 * @return void
	 */
	protected function redirect_back( $post_id, $notice ) {
		wp_safe_redirect(
			add_query_arg( 'mailhouse_notice', $notice, get_edit_post_link( $post_id, 'raw' ) )
		);
		exit;
	}
}
