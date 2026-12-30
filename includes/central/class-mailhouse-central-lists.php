<?php
/**
 * The connector to Mailhouse Central: a campaign to people on a Central
 * list, sent by this site (since 1.14.0).
 *
 * A Central list is held by the centre. The people on it are not this
 * site's subscribers, and this site never makes them so: they are not added
 * to its list, never sent its own newsletters, new-post emails or
 * automations, and nothing about them is reported to the centre as a
 * change of this site's. The centre chooses this site to send one campaign
 * to them, in this site's name, template and transport, and this is what
 * becomes of it:
 *
 * 1. The request (`campaign.prepare_list`) is taken in as any campaign from
 *    the centre is: its content checked against its hash and cleaned again.
 * 2. Its recipients are fetched a page at a time: a job id, an address,
 *    the names, the custom fields the content uses, and each reader's own
 *    link off the list, which is at the centre. They are counted and
 *    hashed, and must be what the centre fixed.
 * 3. Before each message goes, this site checks again: somebody it holds as
 *    unsubscribed or bounced is not written to through it, whatever list
 *    they are on; somebody the centre has since withdrawn is not written
 *    to at all.
 * 4. Each message carries the centre's link to leave the list, in the body
 *    and as the one-click `List-Unsubscribe` header, so that leaving works
 *    for somebody this site has never held, and takes them off the list
 *    whichever website sent it.
 * 5. Once the campaign is over and the centre has been told what became of
 *    every message, the addresses, names, fields and links go. The queue
 *    keeps its rows, by job id, for the campaign's counts and for anything
 *    a provider says of a message later.
 *
 * It is offered (`campaigns.central_lists.v1`) only by a site that takes
 * requests from the centre and whose administrator has not refused it, on
 * Settings > Central or with `MAILHOUSE_CENTRAL_NO_LISTS` in wp-config.php.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Campaigns to Central lists.
 */
class Mailhouse_Central_Lists extends Mailhouse_Central_Campaigns {

	/**
	 * What this site announces when it will send to a Central list.
	 */
	const CAPABILITY = 'campaigns.central_lists.v1';

	/**
	 * The option an administrator refuses this kind of sending with.
	 */
	const OPTION = 'mailhouse_central_lists';

	/**
	 * `error_class` of a message not sent because this site holds its
	 * reader as unsubscribed or bounced.
	 */
	const OPTED_OUT = 'opted_out';

	/**
	 * `error_class` of a message not sent because what this site was given
	 * is not one address.
	 */
	const NOT_AN_ADDRESS = 'not_addr';

	/**
	 * The table of the people a campaign to a Central list is sent to.
	 *
	 * @return string
	 */
	public static function guests_table() {
		return Mailhouse_Install::table( 'list_recipients' );
	}

	// ---- whether this site sends to Central lists ---------------------------------------

	/**
	 * Whether this site's administrator lets the centre send campaigns to
	 * people on its Central lists through this site. Yes, unless refused.
	 *
	 * @return bool
	 */
	public static function allowed() {
		if ( defined( 'MAILHOUSE_CENTRAL_NO_LISTS' ) && MAILHOUSE_CENTRAL_NO_LISTS ) {
			return false;
		}

		/**
		 * Filter whether this site sends campaigns to people on the centre's
		 * Central lists: people it does not hold.
		 *
		 * @param bool $allowed Whether it does.
		 */
		return (bool) apply_filters( 'mailhouse_central_lists_allowed', 'no' !== get_option( self::OPTION, 'yes' ) );
	}

	/**
	 * Whether it is refused in wp-config.php, where the screen cannot
	 * change it.
	 *
	 * @return bool
	 */
	public static function refused_in_config() {
		return defined( 'MAILHOUSE_CENTRAL_NO_LISTS' ) && MAILHOUSE_CENTRAL_NO_LISTS;
	}

	/**
	 * Whether this site's tables are ready for it: the table that holds the
	 * people, and the queue's key of 1.14.0 in place of the narrower one.
	 *
	 * @var bool|null
	 */
	protected static $ready = null;

	/**
	 * Whether this site's tables can hold a campaign to a Central list.
	 *
	 * @return bool
	 */
	public static function lists_ready() {
		if ( null === self::$ready ) {
			global $wpdb;

			$queue  = Mailhouse_Queue::table();
			$guests = self::guests_table();

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$keys  = array_map( 'strval', (array) $wpdb->get_col( "SHOW INDEX FROM {$queue}", 2 ) );
			$table = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $guests ) );
			// phpcs:enable

			self::$ready = $table === $guests
				&& in_array( 'campaign_subscriber_guest_round', $keys, true )
				&& ! in_array( 'campaign_subscriber_round', $keys, true )
				&& ! in_array( 'campaign_subscriber', $keys, true );
		}

		return self::$ready;
	}

	/**
	 * Forget what was found, so that it is looked at again. For tests.
	 *
	 * @return void
	 */
	public static function forget_readiness() {
		self::$ready = null;
	}

	/**
	 * Whether this site says it can send to Central lists: it takes requests
	 * from the centre, its administrator has not refused it, and its tables
	 * are ready.
	 *
	 * @return bool
	 */
	public static function offered() {
		return Mailhouse_Central_Commands::accepting() && self::allowed() && self::lists_ready();
	}

	/**
	 * Let, or refuse, the centre send to its Central lists through this site.
	 * Refusing calls off whatever of the kind this site holds and has not
	 * sent: the administrator's word is the last.
	 *
	 * @param bool $allow Whether to let it.
	 * @return int How many campaigns were called off.
	 */
	public static function set_allowed( $allow ) {
		update_option( self::OPTION, $allow ? 'yes' : 'no', false );

		if ( $allow ) {
			return 0;
		}

		global $wpdb;

		$table   = self::table();
		$stopped = 0;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( "SELECT * FROM {$table} WHERE kind = 'list' AND state IN ('preparing', 'ready', 'sending') ORDER BY id ASC" );

		foreach ( $rows as $row ) {
			if ( self::cancel( $row, __( 'This site’s administrator turned off sending to Central lists.', 'mailhouse' ) ) >= 0 ) {
				++$stopped;
			}
		}

		return $stopped;
	}

	// ---- taking a campaign in --------------------------------------------------------

	/**
	 * Carry out `campaign.prepare_list`.
	 *
	 * @param array $payload Decoded payload.
	 * @return array array( status, result ).
	 */
	public static function prepare_list( array $payload ) {
		// The administrator's word: refused here as well as not announced,
		// for a request issued before they refused.
		if ( ! self::allowed() ) {
			return array( 'rejected', array( 'reason' => 'refused' ) );
		}

		if ( ! self::lists_ready() ) {
			return array( 'failed', array( 'reason' => 'not_ready' ) );
		}

		$list = isset( $payload['list_name'] ) && is_string( $payload['list_name'] ) ? sanitize_text_field( $payload['list_name'] ) : '';

		if ( '' === $list ) {
			return array( 'rejected', array( 'reason' => 'malformed' ) );
		}

		return self::take_in( $payload, 'list', $list );
	}

	/**
	 * What the record among this site's emails says in place of a body.
	 *
	 * @param string $list_name The Central list's name.
	 * @return string
	 */
	public static function record_text_for( $list_name ) {
		return sprintf(
			/* translators: %s: the name of a list kept by Mailhouse Central. */
			__( 'This newsletter was written in Mailhouse Central and is sent by this site to the people on its Central list “%s”, who are not this site’s subscribers. Its content is kept by the connector and cannot be edited here.', 'mailhouse' ),
			$list_name
		);
	}

	// ---- fetching its recipients ---------------------------------------------------------

	/**
	 * The hash that names a Central list's recipients.
	 *
	 * SHA-256 over the line `MH1-LIST-RECIPIENTS`, then for each recipient,
	 * by job id ascending: the job id in lower case, a colon, the address in
	 * lower case, and a line feed.
	 *
	 * @param iterable $pairs Each array( job id, address ), already in order.
	 * @return string Lower-case hex.
	 */
	public static function list_hash( $pairs ) {
		$context = hash_init( 'sha256' );

		hash_update( $context, "MH1-LIST-RECIPIENTS\n" );

		foreach ( $pairs as $pair ) {
			hash_update( $context, strtolower( (string) $pair[0] ) . ':' . self::lower( (string) $pair[1] ) . "\n" );
		}

		return hash_final( $context );
	}

	/**
	 * An address in small letters, as the centre writes one.
	 *
	 * @param string $text The address.
	 * @return string
	 */
	protected static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Whether a link the centre gave is one of its own: at the address this
	 * site is registered with, and nowhere else.
	 *
	 * @param string $url The link.
	 * @return bool
	 */
	public static function centre_link( $url ) {
		$given = wp_parse_url( (string) $url );

		if ( ! is_array( $given ) || empty( $given['host'] ) || empty( $given['scheme'] ) || empty( $given['path'] ) || ! empty( $given['user'] ) ) {
			return false;
		}

		// A link is one word: nothing in it could end an attribute or a header.
		if ( 0 !== strpos( (string) $given['path'], '/u/' ) || preg_match( '/[\s"\'<>\\\\]/', (string) $url ) ) {
			return false;
		}

		$origin = strtolower( (string) $given['scheme'] ) . '://' . strtolower( (string) $given['host'] ) . ( isset( $given['port'] ) ? ':' . (int) $given['port'] : '' );

		// The address this site reaches the centre at, or the one the centre
		// gave for itself when this site registered (since 1.14.0).
		foreach ( array( (string) Mailhouse_Central_Identity::get( 'central_url' ), (string) Mailhouse_Central_Identity::get( 'public_origin' ) ) as $known ) {
			$parts = '' !== $known ? wp_parse_url( $known ) : false;

			if ( is_array( $parts ) && ! empty( $parts['host'] ) && ! empty( $parts['scheme'] )
				&& strtolower( (string) $parts['scheme'] ) . '://' . strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) === $origin
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Fetch a Central list's recipients, as far as the time allows; and when
	 * they are all here, count them and hash them.
	 *
	 * @param object $row      The campaign.
	 * @param int    $deadline When to stop.
	 * @return object|null The campaign as it now is, or null if the centre could not be asked.
	 */
	public static function fetch_list( $row, $deadline ) {
		global $wpdb;

		$queue  = Mailhouse_Queue::table();
		$guests = self::guests_table();
		$after  = (string) $row->fetch_job;
		$done   = (bool) $row->fetched;
		$uuid   = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

		while ( ! $done && time() < $deadline ) {
			$query = array( array( 'limit', (string) self::PAGE ) );

			if ( '' !== $after ) {
				array_unshift( $query, array( 'after', $after ) );
			}

			$answer = Mailhouse_Central_Client::signed(
				'GET',
				'/api/v1/connector/executions/' . $row->execution_id . '/list-recipients',
				null,
				max( 1, min( Mailhouse_Central::TICK_TIMEOUT, $deadline - time() ) ),
				$query
			);

			if ( is_wp_error( $answer ) ) {
				self::set( (int) $row->id, array( 'next_at' => time() + self::RETRY_AFTER ) );

				return null;
			}

			$body    = is_array( $answer['body'] ) ? $answer['body'] : array();
			$gone    = 404 === (int) $answer['status'] && isset( $body['code'] ) && 'not_found' === $body['code'];
			$stopped = 409 === (int) $answer['status'] && isset( $body['reason'] ) && 'stopped' === $body['reason'];

			if ( $gone || $stopped ) {
				self::stop( $row, $gone ? __( 'The centre no longer knows this campaign.', 'mailhouse' ) : __( 'The centre called this campaign off.', 'mailhouse' ) );

				return self::get( (int) $row->id );
			}

			if ( 200 !== (int) $answer['status'] || ! isset( $body['data'] ) || ! is_array( $body['data'] ) ) {
				self::set( (int) $row->id, array( 'next_at' => time() + self::RETRY_AFTER ) );

				return null;
			}

			$page = array();

			foreach ( $body['data'] as $item ) {
				$job = is_array( $item ) && isset( $item['job_id'] ) && is_string( $item['job_id'] ) ? strtolower( $item['job_id'] ) : '';

				if (
					! preg_match( $uuid, $job ) || ! isset( $item['email'] ) || ! is_string( $item['email'] )
					|| ( '' !== $after && strcmp( $job, $after ) <= 0 )
				) {
					$page = null;
					break;
				}

				$withdrawn = ! empty( $item['withdrawn'] );
				$link      = isset( $item['unsubscribe_url'] ) && is_string( $item['unsubscribe_url'] ) ? $item['unsubscribe_url'] : '';

				// Somebody to write to comes with the centre's own link off
				// the list, and no other: a link that leads anywhere else is
				// not one this site will put in a message.
				if ( ! $withdrawn && ! self::centre_link( $link ) ) {
					$page = null;
					break;
				}

				$fields = array();

				foreach ( isset( $item['fields'] ) && is_array( $item['fields'] ) ? $item['fields'] : array() as $key => $value ) {
					if ( is_string( $key ) && preg_match( '/^[a-z0-9_]{1,60}$/', strtolower( $key ) ) && is_scalar( $value ) ) {
						$fields[ strtolower( $key ) ] = substr( (string) $value, 0, 2000 );
					}
				}

				$page[ $job ] = array(
					'email'     => substr( (string) $item['email'], 0, 191 ),
					'first'     => sanitize_text_field( isset( $item['first_name'] ) && is_string( $item['first_name'] ) ? $item['first_name'] : '' ),
					'last'      => sanitize_text_field( isset( $item['last_name'] ) && is_string( $item['last_name'] ) ? $item['last_name'] : '' ),
					'fields'    => $fields,
					'link'      => $withdrawn ? '' : $link,
					'withdrawn' => $withdrawn,
				);
			}

			if ( null === $page ) {
				self::fail( (int) $row->id, __( 'The centre’s list of recipients could not be read.', 'mailhouse' ) );

				return self::get( (int) $row->id );
			}

			$now = mailhouse_now();

			foreach ( $page as $job => $guest ) {
				// INSERT IGNORE: a page fetched twice is a page stored once.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						"INSERT IGNORE INTO {$guests} (remote_id, job_id, email, first_name, last_name, fields, unsubscribe_url, withdrawn, created_at) VALUES (%d, %s, %s, %s, %s, %s, %s, %d, %s)",
						(int) $row->id,
						$job,
						$guest['email'],
						substr( $guest['first'], 0, 100 ),
						substr( $guest['last'], 0, 100 ),
						wp_json_encode( (object) $guest['fields'] ),
						$guest['link'],
						$guest['withdrawn'] ? 1 : 0,
						$now
					)
				);

				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$stored = $wpdb->get_row( $wpdb->prepare( "SELECT id, remote_id, email FROM {$guests} WHERE job_id = %s", $job ) );

				if ( ! $stored || (int) $stored->remote_id !== (int) $row->id ) {
					// The same job id for another campaign: the two ends disagree.
					self::fail( (int) $row->id, __( 'The centre’s list of recipients could not be read.', 'mailhouse' ) );

					return self::get( (int) $row->id );
				}

				$address = mailhouse_clean_email( (string) $stored->email );
				$status  = self::WAITING;
				$error   = null;
				$class   = null;
				$owed    = 0;

				if ( $guest['withdrawn'] ) {
					$status = 'skipped';
					$error  = __( 'Withdrawn by the centre: they left the list, or may not be written to.', 'mailhouse' );
					$owed   = 1;
				} elseif ( '' === $address ) {
					$status = 'skipped';
					$error  = __( 'What the centre gave is not one email address.', 'mailhouse' );
					$class  = self::NOT_AN_ADDRESS;
					$owed   = 1;
				}

				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					$wpdb->prepare(
						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						"INSERT IGNORE INTO {$queue} (campaign_id, subscriber_id, guest_id, email, status, scheduled_at, remote_job_id, error, error_class, reported) VALUES (%d, 0, %d, %s, %s, %s, %s, %s, %s, %d)",
						(int) $row->post_id,
						(int) $stored->id,
						$address,
						$status,
						$row->start_at,
						$job,
						(string) $error,
						(string) $class,
						$owed
					)
				);
				// NULL, not an empty class, where there is none.
				if ( null === $class ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
					$wpdb->query( $wpdb->prepare( "UPDATE {$queue} SET error_class = NULL WHERE remote_job_id = %s AND error_class = ''", $job ) );
				}

				$after = $job;
			}

			$done = ! isset( $body['next_after'] ) || null === $body['next_after'];

			self::set(
				(int) $row->id,
				array(
					'fetch_job' => $after,
					'fetched'   => $done ? 1 : 0,
				)
			);
		}

		if ( ! $done ) {
			return self::get( (int) $row->id );
		}

		// All here. Counted and hashed from what this site actually holds.
		$row = self::get( (int) $row->id );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$guests} WHERE remote_id = %d", (int) $row->id ) );

		if ( $count !== (int) $row->recipient_count || $count !== self::stored( (int) $row->post_id ) || ! hash_equals( (string) $row->recipients_hash, self::list_hash( self::guest_pairs( (int) $row->id ) ) ) ) {
			self::fail( (int) $row->id, __( 'The recipients this site fetched are not the ones the centre fixed. Nothing was sent.', 'mailhouse' ) );

			return self::get( (int) $row->id );
		}

		self::set( (int) $row->id, array( 'state' => 'ready' ) );

		return self::get( (int) $row->id );
	}

	/**
	 * Every recipient of a campaign to a Central list, as ( job id, address ),
	 * in order of job id.
	 *
	 * @param int $remote_id The campaign's row.
	 * @return Generator
	 */
	protected static function guest_pairs( $remote_id ) {
		global $wpdb;

		$guests = self::guests_table();
		$after  = '';

		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$page = (array) $wpdb->get_results( $wpdb->prepare( "SELECT job_id, email FROM {$guests} WHERE remote_id = %d AND job_id > %s ORDER BY job_id ASC LIMIT %d", (int) $remote_id, $after, self::HASH_PAGE ) );

			foreach ( $page as $guest ) {
				yield array( (string) $guest->job_id, (string) $guest->email );
				$after = (string) $guest->job_id;
			}
		} while ( count( $page ) === self::HASH_PAGE );
	}

	// ---- sending -----------------------------------------------------------------------

	/**
	 * Who a message of a campaign to a Central list is for, as the renderer
	 * and the mailer take a subscriber; or why it is not to be sent.
	 *
	 * Looked at again before each message: somebody the centre has
	 * withdrawn, or whose details have gone, is not written to; nor is
	 * somebody this site holds as unsubscribed or bounced, whatever list
	 * they are on.
	 *
	 * @param object $row A row of the queue.
	 * @return object|array A subscriber-like object, or array( error, error_class ).
	 */
	public static function recipient( $row ) {
		global $wpdb;

		$guests = self::guests_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$guest = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$guests} WHERE id = %d", (int) $row->guest_id ) );

		if ( ! $guest || (int) $guest->withdrawn || '' === (string) $guest->email || ! self::centre_link( (string) $guest->unsubscribe_url ) ) {
			return array( __( 'Withdrawn by the centre: they left the list, or may not be written to.', 'mailhouse' ), null );
		}

		if ( ! self::allowed() ) {
			return array( __( 'This site’s administrator turned off sending to Central lists.', 'mailhouse' ), null );
		}

		$email = mailhouse_clean_email( (string) $guest->email );

		if ( '' === $email ) {
			return array( __( 'What the centre gave is not one email address.', 'mailhouse' ), self::NOT_AN_ADDRESS );
		}

		// What somebody told this site stands, whichever list they are on.
		$held = Mailhouse_Subscribers::get_by_email( $email );

		if ( $held && in_array( (string) $held->status, array( 'unsubscribed', 'bounced' ), true ) ) {
			return array( __( 'This site holds them as unsubscribed or bounced.', 'mailhouse' ), self::OPTED_OUT );
		}

		return (object) array(
			'id'                      => 0,
			'email'                   => $email,
			'first_name'              => (string) $guest->first_name,
			'last_name'               => (string) $guest->last_name,
			'fields'                  => (string) $guest->fields,
			'status'                  => 'subscribed',
			'manage_key'              => '',
			'confirm_key'             => '',
			'sent'                    => 0,
			// Their link off the list is the centre's: Mailhouse_Optin.
			'central_unsubscribe_url' => (string) $guest->unsubscribe_url,
			'central_list'            => true,
		);
	}

	// ---- withdrawn, and forgotten ---------------------------------------------------------

	/**
	 * Carry out `campaign.withdraw`: do not send these messages.
	 *
	 * @param array $payload Decoded payload.
	 * @return array array( status, result ).
	 */
	public static function withdraw( array $payload ) {
		$row  = self::named( $payload );
		$jobs = isset( $payload['job_ids'] ) && is_array( $payload['job_ids'] ) ? $payload['job_ids'] : array();

		if ( ! $jobs || count( $jobs ) > 200 ) {
			return array( 'rejected', array( 'reason' => 'malformed' ) );
		}

		if ( ! $row || 'list' !== (string) $row->kind ) {
			return array( 'rejected', array( 'reason' => 'not_found' ) );
		}

		$count = self::withdraw_jobs( $row, $jobs, ! empty( $payload['forget'] ) );

		return array( 'applied', $count ? array( 'withdrawn' => $count ) : array( 'noop' => true ) );
	}

	/**
	 * Mark messages of a campaign to a Central list as not to be sent. What
	 * has gone has gone; what has not is `skipped`, and the centre is told.
	 *
	 * @param object $row    The campaign.
	 * @param array  $jobs   Job ids.
	 * @param bool   $forget Whether to let go of what was given about them at once.
	 * @return int Messages that will now not be sent.
	 */
	public static function withdraw_jobs( $row, array $jobs, $forget ) {
		global $wpdb;

		$ids = array();

		foreach ( $jobs as $job ) {
			if ( is_string( $job ) && preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower( $job ) ) ) {
				$ids[] = strtolower( $job );
			}
		}

		$ids = array_slice( array_unique( $ids ), 0, 1000 );

		if ( ! $ids ) {
			return 0;
		}

		$queue  = Mailhouse_Queue::table();
		$guests = self::guests_table();
		$in     = implode( ',', array_fill( 0, count( $ids ), '%s' ) );

		unset( self::$cache[ (int) $row->post_id ] );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$changed = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$queue} SET status = 'skipped', error = %s, reported = 1, claim_token = NULL, claimed_at = NULL WHERE campaign_id = %d AND guest_id > 0 AND status IN ('waiting', 'pending', 'paused') AND remote_job_id IN ({$in})",
				array_merge( array( __( 'Withdrawn by the centre: they left the list, or may not be written to.', 'mailhouse' ), (int) $row->post_id ), $ids )
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				$forget
					? "UPDATE {$guests} SET withdrawn = 1, email = '', first_name = '', last_name = '', fields = NULL, unsubscribe_url = NULL WHERE remote_id = %d AND job_id IN ({$in})"
					: "UPDATE {$guests} SET withdrawn = 1 WHERE remote_id = %d AND job_id IN ({$in})",
				array_merge( array( (int) $row->id ), $ids )
			)
		);

		if ( $forget ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$queue} SET email = '' WHERE campaign_id = %d AND guest_id > 0 AND remote_job_id IN ({$in})", array_merge( array( (int) $row->post_id ), $ids ) ) );
		}
		// phpcs:enable

		return $changed;
	}

	/**
	 * Let go of what this site was given about the people of every campaign
	 * to a Central list that is over, once the centre has been told what
	 * became of each message. The queue keeps its rows, by job id, without
	 * an address: the campaign's counts stand, and what a provider says of
	 * one of them later is still matched to it by its message id.
	 *
	 * @return int Campaigns let go of.
	 */
	public static function forget_finished() {
		global $wpdb;

		if ( ! self::lists_ready() ) {
			return 0;
		}

		$table  = self::table();
		$queue  = Mailhouse_Queue::table();
		$guests = self::guests_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( "SELECT id, post_id FROM {$table} WHERE kind = 'list' AND forgotten = 0 AND state IN ('completed', 'cancelled', 'failed') ORDER BY id ASC LIMIT 20" );
		$done = 0;

		foreach ( $rows as $row ) {
			// Something still to tell the centre: kept until it has been.
			if ( self::unreported( (int) $row->post_id ) > 0 || self::unsent( (int) $row->post_id ) > 0 ) {
				continue;
			}

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$guests} WHERE remote_id = %d", (int) $row->id ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$queue} SET email = '' WHERE campaign_id = %d AND guest_id > 0", (int) $row->post_id ) );
			// phpcs:enable

			self::set( (int) $row->id, array( 'forgotten' => 1 ) );
			++$done;
		}

		return $done;
	}

	/**
	 * How many people on Central lists this site holds the details of just
	 * now, for its settings screen.
	 *
	 * @return int
	 */
	public static function held_count() {
		global $wpdb;

		if ( ! self::lists_ready() ) {
			return 0;
		}

		$guests = self::guests_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$guests} WHERE email <> ''" );
	}
}
