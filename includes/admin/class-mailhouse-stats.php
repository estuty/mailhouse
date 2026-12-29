<?php
/**
 * The numbers behind the dashboard, the email reports and a subscriber's
 * history.
 *
 * Everything here is read from history the plugin keeps anyway: the
 * subscriber table holds when each person signed up, confirmed, left or was
 * retired as undeliverable, and the queue keeps one row per recipient per
 * email, with when it was sent, first opened and first clicked. Nothing is
 * counted twice into a separate statistics table that could drift from it.
 *
 * Dates are stored in UTC and grouped here in the site's own time zone, so
 * "Tuesday" on a chart is Tuesday where the site is.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only queries for the admin's statistics.
 */
class Mailhouse_Stats {

	/**
	 * The longest custom range that can be asked for, in days.
	 */
	const MAX_DAYS = 731;

	/**
	 * How long one email's totals are kept before being counted again, in
	 * seconds. Opens arrive for days after a send; five minutes old is
	 * fresh enough to read and saves recounting a large send on every view.
	 */
	const CAMPAIGN_CACHE = 300;

	// ---- the period being looked at -------------------------------------------------------

	/**
	 * The ranges offered as presets, in days.
	 *
	 * @return int[]
	 */
	public static function presets() {
		return array( 7, 30, 90 );
	}

	/**
	 * The ways a range can be grouped.
	 *
	 * @return array<string,string>
	 */
	public static function groups() {
		return array(
			'day'   => __( 'Day', 'mailhouse' ),
			'week'  => __( 'Week', 'mailhouse' ),
			'month' => __( 'Month', 'mailhouse' ),
		);
	}

	/**
	 * Work out the period from what was asked for.
	 *
	 * Anything missing or out of bounds falls back to something sensible
	 * rather than an error: the last 30 days, grouped by day.
	 *
	 * @param array $input Usually $_GET: range (7, 30, 90 or custom), from, to (Y-m-d), group, compare.
	 * @param int   $now   Unix time to treat as now. For tests.
	 * @return array
	 */
	public static function range( $input = array(), $now = 0 ) {
		$tz    = wp_timezone();
		$now   = $now ? (int) $now : time();
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->setTime( 0, 0 );
		$input = is_array( $input ) ? $input : array();

		$preset = isset( $input['range'] ) ? sanitize_key( (string) $input['range'] ) : '30';
		$preset = in_array( $preset, array_merge( array_map( 'strval', self::presets() ), array( 'custom' ) ), true ) ? $preset : '30';

		$end   = $today->modify( '+1 day' );
		$start = $end->modify( '-30 days' );

		if ( 'custom' === $preset ) {
			$from = self::parse_day( isset( $input['from'] ) ? $input['from'] : '', $tz );
			$to   = self::parse_day( isset( $input['to'] ) ? $input['to'] : '', $tz );

			if ( ! $from || ! $to ) {
				$preset = '30';
			} else {
				if ( $from > $to ) {
					list( $from, $to ) = array( $to, $from );
				}

				// Nothing has happened tomorrow yet.
				$to    = min( $to, $today );
				$from  = min( $from, $to );
				$start = $from;
				$end   = $to->modify( '+1 day' );

				if ( self::days_between( $start, $end ) > self::MAX_DAYS ) {
					$start = $end->modify( '-' . self::MAX_DAYS . ' days' );
				}
			}
		}

		if ( 'custom' !== $preset ) {
			$start = $end->modify( '-' . (int) $preset . ' days' );
		}

		$days = self::days_between( $start, $end );

		$asked = isset( $input['group'] ) ? sanitize_key( (string) $input['group'] ) : '';
		$group = array_key_exists( $asked, self::groups() ) ? $asked : ( $days > 92 ? 'week' : 'day' );

		// A bar for every day of two years is a texture, not a chart.
		$adjusted = false;

		if ( 'day' === $group && $days > 120 ) {
			$group    = 'week';
			$adjusted = true;
		}

		if ( 'week' === $group && $days > 500 ) {
			$group    = 'month';
			$adjusted = true;
		}

		$prev_end   = $start;
		$prev_start = $start->modify( '-' . $days . ' days' );

		return array(
			'preset'     => $preset,
			'days'       => $days,
			'group'      => $group,
			'adjusted'   => $adjusted,
			'compare'    => ! isset( $input['compare'] ) || '0' !== (string) $input['compare'],
			'start'      => $start,
			'end'        => $end,
			'prev_start' => $prev_start,
			'prev_end'   => $prev_end,
			'from'       => $start->format( 'Y-m-d' ),
			'to'         => $end->modify( '-1 day' )->format( 'Y-m-d' ),
			'start_utc'  => self::utc( $start ),
			'end_utc'    => self::utc( $end ),
			'prev_utc'   => array( self::utc( $prev_start ), self::utc( $prev_end ) ),
		);
	}

	/**
	 * A period in words: "Last 30 days", or the dates of a custom one.
	 *
	 * @param array $range A range().
	 * @return string
	 */
	public static function range_label( $range ) {
		if ( 'custom' !== $range['preset'] ) {
			/* translators: %d: number of days. */
			return sprintf( _n( 'Last %d day', 'Last %d days', (int) $range['preset'], 'mailhouse' ), (int) $range['preset'] );
		}

		$format = get_option( 'date_format' );

		/* translators: 1: first day, 2: last day. */
		return sprintf( __( '%1$s to %2$s', 'mailhouse' ), wp_date( $format, $range['start']->getTimestamp() ), wp_date( $format, $range['end']->modify( '-1 day' )->getTimestamp() ) );
	}

	/**
	 * The period before, in words, for "compared with ...".
	 *
	 * @param array $range A range().
	 * @return string
	 */
	public static function previous_label( $range ) {
		/* translators: %d: number of days. */
		return sprintf( _n( 'the %d day before', 'the %d days before', (int) $range['days'], 'mailhouse' ), (int) $range['days'] );
	}

	/**
	 * A Y-m-d date in the site's time zone, or null.
	 *
	 * @param mixed        $value Text.
	 * @param DateTimeZone $tz    Site time zone.
	 * @return DateTimeImmutable|null
	 */
	protected static function parse_day( $value, $tz ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $tz );

		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/**
	 * Whole days from one local midnight to another.
	 *
	 * @param DateTimeImmutable $start Start.
	 * @param DateTimeImmutable $end   End.
	 * @return int
	 */
	protected static function days_between( $start, $end ) {
		return max( 1, (int) $start->diff( $end )->days );
	}

	/**
	 * A local date as the UTC datetime the tables hold.
	 *
	 * @param DateTimeImmutable $date Date.
	 * @return string
	 */
	protected static function utc( $date ) {
		return gmdate( 'Y-m-d H:i:s', $date->getTimestamp() );
	}

	// ---- buckets ----------------------------------------------------------------------------

	/**
	 * The slots a period is drawn in: one per hour, day, week or month.
	 *
	 * A week starts on the day the site's settings say it does, so the first
	 * and last weeks of a period can be part-weeks.
	 *
	 * @param DateTimeImmutable $start Local start, inclusive.
	 * @param DateTimeImmutable $end   Local end, exclusive.
	 * @param string            $group hour, day, week or month.
	 * @return array<string,array{key:string,label:string,long:string,start:DateTimeImmutable}>
	 */
	public static function buckets( $start, $end, $group ) {
		$buckets = array();
		$cursor  = self::bucket_start( $start, $group );
		$guard   = 0;

		while ( $cursor < $end && $guard++ < 5000 ) {
			$next  = self::bucket_next( $cursor, $group );
			$from  = max( $cursor, $start );
			$key   = self::bucket_key( $from, $group );
			$label = self::bucket_label( $from, $group, false );

			$buckets[ $key ] = array(
				'key'   => $key,
				'label' => $label,
				'long'  => self::bucket_label( $from, $group, true, min( $next, $end ) ),
				'start' => $from,
			);

			$cursor = $next;
		}

		return $buckets;
	}

	/**
	 * Which slot a moment falls in.
	 *
	 * @param DateTimeImmutable $date  Local time.
	 * @param string            $group hour, day, week or month.
	 * @return string
	 */
	public static function bucket_key( $date, $group ) {
		return self::bucket_start( $date, $group )->format( 'hour' === $group ? 'Y-m-d H' : 'Y-m-d' );
	}

	/**
	 * The start of the slot a moment falls in.
	 *
	 * @param DateTimeImmutable $date  Local time.
	 * @param string            $group hour, day, week or month.
	 * @return DateTimeImmutable
	 */
	protected static function bucket_start( $date, $group ) {
		switch ( $group ) {
			case 'hour':
				return $date->setTime( (int) $date->format( 'G' ), 0 );

			case 'week':
				$day   = $date->setTime( 0, 0 );
				$first = (int) get_option( 'start_of_week', 1 );
				$back  = ( (int) $day->format( 'w' ) - $first + 7 ) % 7;

				return $back ? $day->modify( '-' . $back . ' days' ) : $day;

			case 'month':
				return $date->setDate( (int) $date->format( 'Y' ), (int) $date->format( 'n' ), 1 )->setTime( 0, 0 );
		}

		return $date->setTime( 0, 0 );
	}

	/**
	 * The start of the slot after this one.
	 *
	 * @param DateTimeImmutable $start Start of a slot.
	 * @param string            $group hour, day, week or month.
	 * @return DateTimeImmutable
	 */
	protected static function bucket_next( $start, $group ) {
		$steps = array(
			'hour'  => '+1 hour',
			'day'   => '+1 day',
			'week'  => '+1 week',
			'month' => '+1 month',
		);

		return $start->modify( isset( $steps[ $group ] ) ? $steps[ $group ] : '+1 day' );
	}

	/**
	 * A slot's name: short for an axis, long for a table or a tooltip.
	 *
	 * @param DateTimeImmutable      $start Start of the slot.
	 * @param string                 $group hour, day, week or month.
	 * @param bool                   $long  The long form.
	 * @param DateTimeImmutable|null $end   End of the slot, for a week.
	 * @return string
	 */
	protected static function bucket_label( $start, $group, $long, $end = null ) {
		$ts = $start->getTimestamp();

		switch ( $group ) {
			case 'hour':
				return wp_date( $long ? get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) : get_option( 'time_format' ), $ts );

			case 'month':
				return wp_date( $long ? 'F Y' : 'M Y', $ts );

			case 'week':
				if ( $long && $end ) {
					/* translators: 1: first day of the week, 2: last day. */
					return sprintf( __( '%1$s to %2$s', 'mailhouse' ), wp_date( get_option( 'date_format' ), $ts ), wp_date( get_option( 'date_format' ), $end->modify( '-1 day' )->getTimestamp() ) );
				}

				return wp_date( 'M j', $ts );
		}

		return wp_date( $long ? get_option( 'date_format' ) : 'M j', $ts );
	}

	/**
	 * Count rows of a table into slots by one of its date columns.
	 *
	 * Counted by hour in the database, then sorted into slots here, where
	 * the site's time zone -- summer time and all -- is known exactly. The
	 * hours are shifted by the zone's offset at the start of the period
	 * first, so a zone half an hour off UTC still lands on its own midnight.
	 *
	 * @param string                 $table  Table.
	 * @param string                 $column Date column. Not user input.
	 * @param DateTimeImmutable      $start  Local start.
	 * @param DateTimeImmutable      $end    Local end.
	 * @param string                 $group  hour, day, week or month.
	 * @param array                  $where  Extra SQL conditions, already safe.
	 * @return array<string,int> Counts keyed by bucket_key().
	 */
	protected static function series( $table, $column, $start, $end, $group, $where = array() ) {
		global $wpdb;

		$tz     = wp_timezone();
		$offset = $tz->getOffset( $start );
		$sql    = array( "{$column} >= %s", "{$column} < %s" );
		$sql    = array_merge( $sql, $where );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(DATE_ADD({$column}, INTERVAL %d SECOND), '%%Y-%%m-%%d %%H') AS h, COUNT(*) AS c FROM {$table} WHERE " . implode( ' AND ', $sql ) . ' GROUP BY h',
				$offset,
				self::utc( $start ),
				self::utc( $end )
			)
		);
		// phpcs:enable

		$counts = array();

		foreach ( $rows as $row ) {
			$utc   = strtotime( $row->h . ':00:00 UTC' ) - $offset;
			$local = ( new DateTimeImmutable( '@' . $utc ) )->setTimezone( $tz );
			$key   = self::bucket_key( $local, $group );

			$counts[ $key ] = ( isset( $counts[ $key ] ) ? $counts[ $key ] : 0 ) + (int) $row->c;
		}

		return $counts;
	}

	/**
	 * Lay several series out over the same slots, with zeros where nothing
	 * happened.
	 *
	 * @param array $buckets From buckets().
	 * @param array $series  key => counts from series().
	 * @return array{labels:string[],long:string[],values:array<string,int[]>}
	 */
	protected static function align( $buckets, $series ) {
		$out = array(
			'labels' => array(),
			'long'   => array(),
			'values' => array(),
		);

		foreach ( $buckets as $key => $bucket ) {
			$out['labels'][] = $bucket['label'];
			$out['long'][]   = $bucket['long'];

			foreach ( $series as $name => $counts ) {
				$out['values'][ $name ][] = isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
			}
		}

		return $out;
	}

	// ---- the dashboard ---------------------------------------------------------------------

	/**
	 * Whether opens, or clicks, are being tracked.
	 *
	 * @param string $what opens or clicks.
	 * @return bool
	 */
	public static function tracking( $what ) {
		return (bool) mailhouse_option( 'clicks' === $what ? 'track_clicks' : 'track_opens' );
	}

	/**
	 * Signups, confirmations and unsubscribes over a period.
	 *
	 * @param array $range A range().
	 * @return array{labels:string[],long:string[],values:array<string,int[]>}
	 */
	public static function subscriber_growth( $range ) {
		$table = Mailhouse_Subscribers::table();
		$args  = array( $range['start'], $range['end'], $range['group'] );

		return self::align(
			self::buckets( $range['start'], $range['end'], $range['group'] ),
			array(
				'signups'       => self::series( $table, 'created_at', ...$args ),
				'confirmations' => self::series( $table, 'confirmed_at', ...$args ),
				'unsubscribes'  => self::series( $table, 'unsubscribed_at', ...$args ),
			)
		);
	}

	/**
	 * Emails sent, first opened and first clicked over a period.
	 *
	 * An open or a click is counted when it happened, not when its email
	 * was sent, and once per person per email however often they came back.
	 *
	 * @param array $range A range().
	 * @return array{labels:string[],long:string[],values:array<string,int[]>}
	 */
	public static function email_activity( $range ) {
		$table = Mailhouse_Queue::table();
		$args  = array( $range['start'], $range['end'], $range['group'] );

		return self::align(
			self::buckets( $range['start'], $range['end'], $range['group'] ),
			array(
				'sent'    => self::series( $table, 'sent_at', ...$args ),
				'opened'  => self::series( $table, 'opened_at', ...$args ),
				'clicked' => self::series( $table, 'clicked_at', ...$args ),
			)
		);
	}

	/**
	 * The headline figures for a period, and for the period before it.
	 *
	 * Open and click rates are of the emails sent in the period: of what
	 * went out between these dates, how much has been opened or clicked by
	 * now.
	 *
	 * @param array $range A range().
	 * @return array{current:array,previous:array,active:int,pending:int}
	 */
	public static function summary( $range ) {
		$counts = Mailhouse_Subscribers::counts();

		return array(
			'active'   => (int) $counts['subscribed'],
			'pending'  => (int) $counts['pending'],
			'current'  => self::totals( $range['start_utc'], $range['end_utc'] ),
			'previous' => $range['compare'] ? self::totals( $range['prev_utc'][0], $range['prev_utc'][1] ) : null,
		);
	}

	/**
	 * The figures for one stretch of time.
	 *
	 * @param string $from UTC start, inclusive.
	 * @param string $to   UTC end, exclusive.
	 * @return array{joined:int,signups:int,unsubscribes:int,bounces:int,net:int,sent:int,opened:int,clicked:int}
	 */
	public static function totals( $from, $to ) {
		global $wpdb;

		$subscribers = Mailhouse_Subscribers::table();
		$queue       = Mailhouse_Queue::table();

		// Each count is its own query so each can use its own index.
		$count = static function ( $table, $column ) use ( $wpdb, $from, $to ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$column} >= %s AND {$column} < %s", $from, $to ) );
		};

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$sent = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS sent, COALESCE(SUM(opened_at IS NOT NULL), 0) AS opened, COALESCE(SUM(clicked_at IS NOT NULL), 0) AS clicked FROM {$queue} WHERE sent_at >= %s AND sent_at < %s", $from, $to ) );

		$totals = array(
			'signups'      => $count( $subscribers, 'created_at' ),
			'joined'       => $count( $subscribers, 'confirmed_at' ),
			'unsubscribes' => $count( $subscribers, 'unsubscribed_at' ),
			'bounces'      => $count( $subscribers, 'bounced_at' ),
			'sent'         => $sent ? (int) $sent->sent : 0,
			'opened'       => $sent ? (int) $sent->opened : 0,
			'clicked'      => $sent ? (int) $sent->clicked : 0,
		);

		// Who came onto the list, less who left it either way.
		$totals['net'] = $totals['joined'] - $totals['unsubscribes'] - $totals['bounces'];

		return $totals;
	}

	/**
	 * A share as a percentage, or null when it would mislead.
	 *
	 * Null when nothing was sent, and when the thing being counted is not
	 * tracked and there is no record of it: "0%" would read as nobody
	 * opening anything, when the truth is that nobody is counting.
	 *
	 * @param int  $part    Opened or clicked.
	 * @param int  $whole   Sent.
	 * @param bool $tracked Whether it is being counted.
	 * @return float|null
	 */
	public static function rate( $part, $whole, $tracked ) {
		if ( $whole <= 0 || ( ! $tracked && $part <= 0 ) ) {
			return null;
		}

		return round( 100 * $part / $whole, 1 );
	}

	/**
	 * The newsletters with anything sent in a period, newest first.
	 *
	 * Broadcasts and the issues the new post automation writes. Automated
	 * emails -- welcome, confirmation -- are not issues and are left to
	 * their own reports.
	 *
	 * @param array $range A range().
	 * @param int   $limit How many.
	 * @return array[] Each: post, first, last, and the campaign() totals.
	 */
	public static function recent_campaigns( $range, $limit = 5 ) {
		global $wpdb;

		$ids = get_posts(
			array(
				'post_type'        => Mailhouse_Emails::POST_TYPE,
				'post_status'      => 'any',
				'posts_per_page'   => 500,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'DESC',
				'suppress_filters' => false,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_mailhouse_status',
						'value'   => array( 'sending', 'paused', 'sent' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$ids = array_map( 'intval', $ids );

		update_meta_cache( 'post', $ids );

		$ids = array_values( array_filter( $ids, static function ( $id ) {
			return 'newsletter' === Mailhouse_Emails::type( $id );
		} ) );

		if ( ! $ids ) {
			return array();
		}

		$queue = Mailhouse_Queue::table();

		// The first and last send of each, straight from the
		// (campaign_id, sent_at) index.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$spans = (array) $wpdb->get_results( "SELECT campaign_id, MIN(sent_at) AS first, MAX(sent_at) AS last FROM {$queue} WHERE campaign_id IN (" . implode( ',', $ids ) . ') AND sent_at IS NOT NULL GROUP BY campaign_id' );

		$found = array();

		foreach ( $spans as $span ) {
			if ( $span->last < $range['start_utc'] || $span->first >= $range['end_utc'] ) {
				continue;
			}

			$found[] = $span;
		}

		usort(
			$found,
			static function ( $a, $b ) {
				return strcmp( $b->last, $a->last );
			}
		);

		$out = array();

		foreach ( array_slice( $found, 0, $limit ) as $span ) {
			$out[] = array_merge(
				self::campaign( (int) $span->campaign_id ),
				array(
					'post' => get_post( (int) $span->campaign_id ),
				)
			);
		}

		return $out;
	}

	/**
	 * One email's totals, over everybody one send of it went to.
	 *
	 * @param int  $campaign_id Email id.
	 * @param bool $fresh       Count again rather than use a recent count.
	 * @param int  $round       Which send: 0 the first (with anybody it reached
	 *                          late, by a resend to the people who had not got
	 *                          it), 1 and up each resend to everybody.
	 * @return array{id:int,round:int,total:int,sent:int,pending:int,failed:int,skipped:int,opened:int,clicked:int,unsubscribed:int,bounced:int,hard:int,complained:int,first:string,last:string}
	 */
	public static function campaign( $campaign_id, $fresh = false, $round = 0 ) {
		global $wpdb;

		$round  = max( 0, (int) $round );
		$key    = 'mailhouse_cstats_' . (int) $campaign_id . ( $round ? '_' . $round : '' );
		$cached = $fresh ? false : get_transient( $key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$queue = Mailhouse_Queue::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					SUM(status = 'sent') AS sent,
					SUM(status IN ('pending', 'sending', 'waiting', 'paused')) AS pending,
					SUM(status IN ('failed', 'uncertain')) AS failed,
					SUM(status IN ('skipped', 'cancelled')) AS skipped,
					SUM(opened_at IS NOT NULL) AS opened,
					SUM(clicked_at IS NOT NULL) AS clicked,
					SUM(unsubscribed_at IS NOT NULL) AS unsubscribed,
					SUM(bounced_at IS NOT NULL) AS bounced,
					SUM(bounce_class = 'hard') AS hard,
					SUM(complained_at IS NOT NULL) AS complained,
					MIN(sent_at) AS first,
					MAX(sent_at) AS last
				 FROM {$queue} WHERE campaign_id = %d AND send_round = %d",
				(int) $campaign_id,
				$round
			),
			ARRAY_A
		);

		$stats = array(
			'id'    => (int) $campaign_id,
			'round' => $round,
		);

		foreach ( array( 'total', 'sent', 'pending', 'failed', 'skipped', 'opened', 'clicked', 'unsubscribed', 'bounced', 'hard', 'complained' ) as $name ) {
			$stats[ $name ] = isset( $row[ $name ] ) ? (int) $row[ $name ] : 0;
		}

		$stats['first'] = isset( $row['first'] ) ? (string) $row['first'] : '';
		$stats['last']  = isset( $row['last'] ) ? (string) $row['last'] : '';

		// Only an email that has finished sending is worth remembering;
		// one still going changes by the minute.
		if ( ! $stats['pending'] ) {
			set_transient( $key, $stats, self::CAMPAIGN_CACHE );
		}

		return $stats;
	}

	/**
	 * Where the people who signed up in a period came from.
	 *
	 * @param array $range A range().
	 * @param int   $limit How many sources.
	 * @return array[] Each: source, label, count.
	 */
	public static function sources( $range, $limit = 5 ) {
		global $wpdb;

		$table = Mailhouse_Subscribers::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT source, COUNT(*) AS total FROM {$table} WHERE created_at >= %s AND created_at < %s GROUP BY source ORDER BY total DESC, source ASC LIMIT %d", $range['start_utc'], $range['end_utc'], (int) $limit ) );

		return array_map(
			static function ( $row ) {
				return array(
					'source' => (string) $row->source,
					'label'  => self::source_label( (string) $row->source ),
					'count'  => (int) $row->total,
				);
			},
			$rows
		);
	}

	/**
	 * A signup source in words.
	 *
	 * @param string $source Stored source.
	 * @return string
	 */
	public static function source_label( $source ) {
		$known = array(
			''             => __( 'Not recorded', 'mailhouse' ),
			'form'         => __( 'Signup form', 'mailhouse' ),
			'block'        => __( 'Newsletter form block', 'mailhouse' ),
			'admin'        => __( 'Added by hand', 'mailhouse' ),
			'csv'          => __( 'CSV import', 'mailhouse' ),
			'noptin'       => __( 'Moved from Noptin', 'mailhouse' ),
			'comment'      => __( 'Comment form', 'mailhouse' ),
			'registration' => __( 'Site registration', 'mailhouse' ),
			'central'      => __( 'Mailhouse Central', 'mailhouse' ),
		);

		return isset( $known[ $source ] ) ? $known[ $source ] : $source;
	}

	/**
	 * The people who opened and clicked most in a period.
	 *
	 * Counted in emails, not in visits: somebody who opened one email ten
	 * times is one open.
	 *
	 * @param array $range A range().
	 * @param int   $limit How many people.
	 * @return array[] Each: id, email, name, opened, clicked.
	 */
	public static function engaged( $range, $limit = 5 ) {
		global $wpdb;

		$queue       = Mailhouse_Queue::table();
		$subscribers = Mailhouse_Subscribers::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.subscriber_id, e.opened, e.clicked, s.email, s.first_name, s.last_name
				 FROM (
					SELECT subscriber_id, COUNT(*) AS opened, SUM(clicked_at IS NOT NULL AND clicked_at >= %s AND clicked_at < %s) AS clicked
					FROM {$queue}
					WHERE opened_at >= %s AND opened_at < %s AND subscriber_id > 0
					GROUP BY subscriber_id
					ORDER BY clicked DESC, opened DESC, subscriber_id ASC
					LIMIT %d
				 ) e
				 INNER JOIN {$subscribers} s ON s.id = e.subscriber_id
				 ORDER BY e.clicked DESC, e.opened DESC, e.subscriber_id ASC",
				$range['start_utc'],
				$range['end_utc'],
				$range['start_utc'],
				$range['end_utc'],
				(int) $limit
			)
		);

		return array_map(
			static function ( $row ) {
				return array(
					'id'      => (int) $row->subscriber_id,
					'email'   => (string) $row->email,
					'name'    => trim( $row->first_name . ' ' . $row->last_name ),
					'opened'  => (int) $row->opened,
					'clicked' => (int) $row->clicked,
				);
			},
			$rows
		);
	}

	/**
	 * What happened lately, newest first: people joining, confirming,
	 * leaving and bouncing, and newsletters going out.
	 *
	 * @param array   $range     A range(): only what happened in it.
	 * @param array[] $campaigns From recent_campaigns(), to mention.
	 * @param int     $limit     How many.
	 * @return array[] Each: type, at (UTC), id, email, text.
	 */
	public static function activity( $range, $campaigns = array(), $limit = 10 ) {
		global $wpdb;

		$table  = Mailhouse_Subscribers::table();
		$events = array();
		$kinds  = array(
			'signup'       => 'created_at',
			'confirmed'    => 'confirmed_at',
			'unsubscribed' => 'unsubscribed_at',
			'bounced'      => 'bounced_at',
		);

		foreach ( $kinds as $type => $column ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, email, source, {$column} AS at FROM {$table} WHERE {$column} >= %s AND {$column} < %s ORDER BY {$column} DESC LIMIT %d", $range['start_utc'], $range['end_utc'], (int) $limit ) );

			foreach ( $rows as $row ) {
				// Somebody added already confirmed has one event, not two.
				if ( 'confirmed' === $type && isset( $events[ 'signup-' . $row->id ] ) && $events[ 'signup-' . $row->id ]['at'] === $row->at ) {
					continue;
				}

				$events[ $type . '-' . $row->id ] = array(
					'type'   => $type,
					'at'     => (string) $row->at,
					'id'     => (int) $row->id,
					'email'  => (string) $row->email,
					'source' => (string) $row->source,
				);
			}
		}

		foreach ( $campaigns as $campaign ) {
			if ( empty( $campaign['post'] ) || '' === $campaign['last'] ) {
				continue;
			}

			$events[ 'campaign-' . $campaign['id'] ] = array(
				'type'  => 'campaign',
				'at'    => $campaign['last'],
				'id'    => (int) $campaign['id'],
				'title' => get_the_title( $campaign['post'] ),
				'sent'  => (int) $campaign['sent'],
			);
		}

		uasort(
			$events,
			static function ( $a, $b ) {
				return strcmp( $b['at'], $a['at'] );
			}
		);

		return array_slice( array_values( $events ), 0, $limit );
	}

	/**
	 * How the site's own mail fared in a period, from the email log.
	 *
	 * @param array $range A range().
	 * @return array{sent:int,failed:int}
	 */
	public static function delivery( $range ) {
		global $wpdb;

		$table = Mailhouse_Log::table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS total FROM {$table} WHERE created_at >= %s AND created_at < %s AND status IN ('sent', 'failed') GROUP BY status", $range['start_utc'], $range['end_utc'] ) );

		$out = array(
			'sent'   => 0,
			'failed' => 0,
		);

		foreach ( $rows as $row ) {
			$out[ $row->status ] = (int) $row->total;
		}

		return $out;
	}

	// ---- one email -------------------------------------------------------------------------

	/**
	 * When the people an email reached first opened and first clicked it.
	 *
	 * Grouped by the hour for the first three days, by the day up to three
	 * months, and by the week after that.
	 *
	 * @param int   $campaign_id Email id.
	 * @param array $stats       From campaign().
	 * @param int   $now         Unix time to treat as now. For tests.
	 * @return array{labels:string[],long:string[],values:array<string,int[]>,group:string}|null Null before anything is sent.
	 */
	public static function campaign_timeline( $campaign_id, $stats, $now = 0 ) {
		global $wpdb;

		if ( '' === $stats['first'] ) {
			return null;
		}

		$queue = Mailhouse_Queue::table();
		$tz    = wp_timezone();
		$now   = $now ? (int) $now : time();
		$round = isset( $stats['round'] ) ? (int) $stats['round'] : 0;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$latest = (string) $wpdb->get_var( $wpdb->prepare( "SELECT GREATEST(COALESCE(MAX(opened_at), ''), COALESCE(MAX(clicked_at), ''), COALESCE(MAX(sent_at), '')) FROM {$queue} WHERE campaign_id = %d AND send_round = %d", (int) $campaign_id, $round ) );

		$first = ( new DateTimeImmutable( $stats['first'], new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
		$last  = ( new DateTimeImmutable( '' !== $latest ? $latest : $stats['last'], new DateTimeZone( 'UTC' ) ) )->setTimezone( $tz );
		$span  = max( 0, $last->getTimestamp() - $first->getTimestamp() );
		$group = $span <= 3 * DAY_IN_SECONDS ? 'hour' : ( $span <= 92 * DAY_IN_SECONDS ? 'day' : 'week' );

		$start = self::bucket_start( $first, $group );
		$end   = self::bucket_next( self::bucket_start( $last, $group ), $group );

		// At least a day of hours, so a send an hour ago is not one dot.
		if ( 'hour' === $group ) {
			$end = max( $end, min( $start->modify( '+24 hours' ), self::bucket_next( self::bucket_start( ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz ), 'hour' ), 'hour' ) ) );
		}

		$where = array( $wpdb->prepare( 'campaign_id = %d AND send_round = %d', (int) $campaign_id, $round ) );
		$out   = self::align(
			self::buckets( $start, $end, $group ),
			array(
				'opened'  => self::series( $queue, 'opened_at', $start, $end, $group, $where ),
				'clicked' => self::series( $queue, 'clicked_at', $start, $end, $group, $where ),
			)
		);

		$out['group'] = $group;

		return $out;
	}

	/**
	 * The views of one email's recipients.
	 *
	 * @return array<string,string>
	 */
	public static function recipient_views() {
		return array(
			'opened'       => __( 'Opened', 'mailhouse' ),
			'clicked'      => __( 'Clicked', 'mailhouse' ),
			'bounced'      => __( 'Bounced', 'mailhouse' ),
			'unsubscribed' => __( 'Unsubscribed', 'mailhouse' ),
			'failed'       => __( 'Not delivered', 'mailhouse' ),
		);
	}

	/**
	 * One page of an email's recipients who did one thing.
	 *
	 * @param int    $campaign_id Email id.
	 * @param string $view        One of recipient_views().
	 * @param int    $page        Page, from 1.
	 * @param int    $per_page    Rows per page.
	 * @param int    $round       Which send, as campaign().
	 * @return array{rows:object[],total:int}
	 */
	public static function recipients( $campaign_id, $view, $page = 1, $per_page = 50, $round = 0 ) {
		global $wpdb;

		$columns = array(
			'opened'       => array( 'q.opened_at IS NOT NULL', 'q.opened_at' ),
			'clicked'      => array( 'q.clicked_at IS NOT NULL', 'q.clicked_at' ),
			'bounced'      => array( '( q.bounced_at IS NOT NULL OR q.complained_at IS NOT NULL )', 'COALESCE(q.bounced_at, q.complained_at)' ),
			'unsubscribed' => array( 'q.unsubscribed_at IS NOT NULL', 'q.unsubscribed_at' ),
			'failed'       => array( "q.status IN ('failed', 'uncertain')", 'COALESCE(q.sent_at, q.scheduled_at)' ),
		);

		if ( ! isset( $columns[ $view ] ) ) {
			$view = 'opened';
		}

		list( $condition, $when ) = $columns[ $view ];

		$queue       = Mailhouse_Queue::table();
		$subscribers = Mailhouse_Subscribers::table();
		$page        = max( 1, (int) $page );
		$per_page    = max( 1, min( 200, (int) $per_page ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue} q WHERE q.campaign_id = %d AND q.send_round = %d AND {$condition}", (int) $campaign_id, (int) $round ) );

		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT q.subscriber_id, q.email, q.status, q.sent_at, q.opened_at, q.clicked_at, q.opens, q.clicks, q.bounced_at, q.bounce_class, q.bounce_reason, q.complained_at, q.unsubscribed_at, q.error, {$when} AS happened_at,
					s.email AS current_email, s.first_name, s.last_name
				 FROM {$queue} q LEFT JOIN {$subscribers} s ON s.id = q.subscriber_id
				 WHERE q.campaign_id = %d AND q.send_round = %d AND {$condition}
				 ORDER BY happened_at DESC, q.id DESC LIMIT %d OFFSET %d",
				(int) $campaign_id,
				(int) $round,
				$per_page,
				( $page - 1 ) * $per_page
			)
		);
		// phpcs:enable

		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	// ---- one subscriber -------------------------------------------------------------------

	/**
	 * What a subscriber was sent, and what they did with it.
	 *
	 * @param int $subscriber_id Subscriber id.
	 * @param int $limit         How many emails to list.
	 * @return array{rows:object[],sent:int,opened:int,clicked:int}
	 */
	public static function subscriber_history( $subscriber_id, $limit = 25 ) {
		global $wpdb;

		$queue = Mailhouse_Queue::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$totals = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(sent_at) AS sent, COALESCE(SUM(opened_at IS NOT NULL), 0) AS opened, COALESCE(SUM(clicked_at IS NOT NULL), 0) AS clicked FROM {$queue} WHERE subscriber_id = %d", (int) $subscriber_id ) );

		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT campaign_id, status, sent_at, opened_at, clicked_at, opens, clicks, bounced_at, bounce_class, complained_at, unsubscribed_at FROM {$queue} WHERE subscriber_id = %d AND sent_at IS NOT NULL ORDER BY sent_at DESC, id DESC LIMIT %d", (int) $subscriber_id, (int) $limit ) );
		// phpcs:enable

		return array(
			'rows'    => $rows,
			'sent'    => $totals ? (int) $totals->sent : 0,
			'opened'  => $totals ? (int) $totals->opened : 0,
			'clicked' => $totals ? (int) $totals->clicked : 0,
		);
	}
}
