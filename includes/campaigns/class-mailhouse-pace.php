<?php
/**
 * The sending speed.
 *
 * Settings > Newsletter > Sending says how many emails may be handed to the
 * transport per second, per minute or per hour. This is what keeps the queue
 * to it.
 *
 * Two rules, both kept by every run of the queue:
 *
 * - **Never more than the number in any one second, minute or hour.** Not a
 *   batch per run, which is what the setting used to mean: a run started
 *   early, or a second run kicked off by a campaign being queued, would have
 *   sent a second batch inside the same minute. Each email handed to the
 *   transport is written down, and nothing goes while the last window
 *   already holds the number.
 * - **Spread out, not in a burst.** Emails are kept an even distance apart
 *   (a second, minute or hour divided by the number). A run may catch up on
 *   the minute since the last run -- the queue only runs once a minute, so
 *   without that 100 an hour could never be reached -- but it never sends
 *   ahead of the pace. Per second there is no catching up at all: every
 *   email waits its turn, so 5 a second is one every 200 ms.
 *
 * The record of what was sent lives in one small option, written at the end
 * of a run that sent something (and every ten seconds during one, per hour,
 * where a run that dies part-way would otherwise lose a count still in
 * force). Per minute and per second the window is shorter than the queue
 * lock, so what a dead run sent has expired before another can start.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the queue to the sending speed.
 */
class Mailhouse_Pace {

	/**
	 * Where the record of recent sends is kept.
	 */
	const OPTION = 'mailhouse_queue_pace';

	/**
	 * The length of each unit, in seconds.
	 */
	const UNITS = array(
		'second' => 1,
		'minute' => 60,
		'hour'   => 3600,
	);

	/**
	 * How often the queue runs, in seconds: the `mailhouse_minute` schedule.
	 */
	const RUN_INTERVAL = 60;

	/**
	 * How long one run may spend sending, in seconds, so it finishes before
	 * max_execution_time ends it mid-send.
	 */
	const TIME_BUDGET = 20;

	/**
	 * The largest number that can be saved.
	 */
	const MAX = 100000;

	/**
	 * Clock override for tests: a callable returning seconds as a float.
	 *
	 * @var callable|null
	 */
	public static $clock = null;

	/**
	 * Sleep override for tests: a callable taking seconds as a float.
	 *
	 * @var callable|null
	 */
	public static $sleeper = null;

	/**
	 * Emails allowed in one window.
	 *
	 * @var int
	 */
	protected $count;

	/**
	 * The window, in seconds.
	 *
	 * @var int
	 */
	protected $window;

	/**
	 * The unit.
	 *
	 * @var string
	 */
	protected $unit;

	/**
	 * The distance kept between two emails, in seconds.
	 *
	 * @var float
	 */
	protected $gap;

	/**
	 * How far behind the pace a run may catch up, in seconds.
	 *
	 * @var float
	 */
	protected $catch_up;

	/**
	 * Width of one bucket of the stored record, in seconds.
	 *
	 * @var int
	 */
	protected $size;

	/**
	 * Earlier runs' sends: bucket start => emails.
	 *
	 * @var int[]
	 */
	protected $buckets = array();

	/**
	 * This run's sends, to the microsecond.
	 *
	 * @var float[]
	 */
	protected $times = array();

	/**
	 * When the next email is due by the even pace (the theoretical arrival
	 * time of the generic cell rate algorithm).
	 *
	 * @var float
	 */
	protected $due = 0.0;

	/**
	 * Average seconds one email took to send, over recent runs.
	 *
	 * @var float
	 */
	protected $average = 0.0;

	/**
	 * How many emails the average is made of, capped.
	 *
	 * @var int
	 */
	protected $samples = 0;

	/**
	 * Seconds spent sending in this run, and how many.
	 *
	 * @var float[]
	 */
	protected $spent = array( 0.0, 0 );

	/**
	 * Sends since the record was last written.
	 *
	 * @var int
	 */
	protected $unsaved = 0;

	/**
	 * When the record was last written.
	 *
	 * @var float
	 */
	protected $saved_at = 0.0;

	/**
	 * Bucket starts, in order.
	 *
	 * @var int[]
	 */
	protected $keys = array();

	/**
	 * Index into $keys of the first bucket still counting.
	 *
	 * @var int
	 */
	protected $bfirst = 0;

	/**
	 * Emails in the buckets still counting.
	 *
	 * @var int
	 */
	protected $btotal = 0;

	/**
	 * Index into $times of the first send still counting.
	 *
	 * @var int
	 */
	protected $tfirst = 0;

	/**
	 * The units, for a select.
	 *
	 * @return string[] Unit => label.
	 */
	public static function units() {
		return array(
			'second' => __( 'emails per second', 'mailhouse' ),
			'minute' => __( 'emails per minute', 'mailhouse' ),
			'hour'   => __( 'emails per hour', 'mailhouse' ),
		);
	}

	/**
	 * The sending speed as set.
	 *
	 * A site that saved a number before there was a choice of unit has no
	 * `batch_unit`, and gets the default -- per minute -- which is what the
	 * number always meant.
	 *
	 * @return array{count:int,unit:string,window:int}
	 */
	public static function rate() {
		$rate = array(
			'count' => (int) mailhouse_option( 'batch_size', 20 ),
			'unit'  => (string) mailhouse_option( 'batch_unit', 'minute' ),
		);

		/**
		 * Filter the sending speed.
		 *
		 * @param array $rate count (emails) and unit (second, minute or hour).
		 */
		$rate = (array) apply_filters( 'mailhouse_sending_rate', $rate );

		return self::normalise( $rate );
	}

	/**
	 * A speed made safe to use: a whole number from 1 to MAX, a known unit.
	 *
	 * @param array $rate count and unit.
	 * @return array{count:int,unit:string,window:int}
	 */
	public static function normalise( $rate ) {
		$count = isset( $rate['count'] ) ? (int) $rate['count'] : 20;
		$unit  = isset( $rate['unit'] ) ? (string) $rate['unit'] : 'minute';

		if ( ! isset( self::UNITS[ $unit ] ) ) {
			$unit = 'minute';
		}

		return array(
			'count'  => min( self::MAX, max( 1, $count ) ),
			'unit'   => $unit,
			'window' => self::UNITS[ $unit ],
		);
	}

	/**
	 * How long one run may spend sending.
	 *
	 * @return float Seconds.
	 */
	public static function time_budget() {
		/**
		 * Filter how long one run of the queue may spend sending.
		 *
		 * @param int $seconds Seconds. 20 by default.
		 */
		return (float) max( 1, min( 300, (float) apply_filters( 'mailhouse_queue_time_budget', self::TIME_BUDGET ) ) );
	}

	/**
	 * Now, in seconds.
	 *
	 * @return float
	 */
	public static function now() {
		return self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/**
	 * Wait.
	 *
	 * @param float $seconds Seconds.
	 * @return void
	 */
	public static function sleep( $seconds ) {
		if ( $seconds <= 0 ) {
			return;
		}

		if ( self::$sleeper ) {
			call_user_func( self::$sleeper, (float) $seconds );
			return;
		}

		usleep( (int) ceil( $seconds * 1000000 ) );
	}

	/**
	 * Forget every recorded send. For tests, and for nothing else: on a live
	 * site it lets the next run go over the speed.
	 *
	 * @return void
	 */
	public static function reset() {
		delete_option( self::OPTION );
	}

	/**
	 * A pacer for one run of the queue, with what earlier runs sent.
	 *
	 * @param array|null $rate As rate(); the setting when null.
	 * @return Mailhouse_Pace
	 */
	public static function start( $rate = null ) {
		return new self( null === $rate ? self::rate() : self::normalise( $rate ) );
	}

	/**
	 * Set up.
	 *
	 * @param array $rate As rate().
	 */
	protected function __construct( $rate ) {
		$this->count  = $rate['count'];
		$this->unit   = $rate['unit'];
		$this->window = $rate['window'];
		$this->gap    = $this->window / $this->count;

		// The queue runs once a minute, so a run may make up the minute
		// since the last one. Per second it may not: that would be a burst.
		$this->catch_up = 'second' === $this->unit ? 0.0 : (float) self::RUN_INTERVAL;

		// Sixty buckets to a window, and never less than a second: precise
		// enough, and the option stays small however fast the site sends.
		$this->size = max( 1, (int) floor( $this->window / 60 ) );

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		$this->due     = isset( $stored['due'] ) ? (float) $stored['due'] : 0.0;
		$this->average = isset( $stored['average'] ) ? max( 0.0, (float) $stored['average'] ) : 0.0;
		$this->samples = isset( $stored['samples'] ) ? max( 0, (int) $stored['samples'] ) : 0;

		$size    = isset( $stored['size'] ) ? max( 1, (int) $stored['size'] ) : $this->size;
		$buckets = isset( $stored['buckets'] ) && is_array( $stored['buckets'] ) ? $stored['buckets'] : array();

		foreach ( $buckets as $start => $emails ) {
			// Recorded under another unit: each count moves to the bucket
			// holding the end of the one it was in, which is never earlier
			// than it was sent.
			$key = (int) ( floor( ( (int) $start + $size - 1 ) / $this->size ) * $this->size );

			$this->buckets[ $key ] = ( isset( $this->buckets[ $key ] ) ? $this->buckets[ $key ] : 0 ) + max( 0, (int) $emails );
		}

		$this->index();
		$this->saved_at = self::now();
	}

	/**
	 * Index the stored record: bucket starts, soonest to expire first.
	 *
	 * @return void
	 */
	protected function index() {
		ksort( $this->buckets );

		$this->keys   = array_keys( $this->buckets );
		$this->bfirst = 0;
		$this->btotal = array_sum( $this->buckets );
	}

	/**
	 * When the sends in one stored bucket stop counting.
	 *
	 * An earlier run's sends are kept by the second (or, per hour, by the
	 * minute), and each is taken to have gone at the very end of its bucket:
	 * the count lasts a little longer than it has to, never less.
	 *
	 * @param int $start Bucket start.
	 * @return float
	 */
	protected function expires( $start ) {
		return (float) ( $start + $this->size + $this->window );
	}

	/**
	 * Stop counting what has left the window.
	 *
	 * Both lists are in the order they expire -- the buckets by their start,
	 * this run's sends because they are written down as they happen -- so
	 * this only ever moves forward.
	 *
	 * @param float $now Now.
	 * @return void
	 */
	protected function prune( $now ) {
		$keys = count( $this->keys );

		while ( $this->bfirst < $keys && $this->expires( $this->keys[ $this->bfirst ] ) <= $now ) {
			$this->btotal -= $this->buckets[ $this->keys[ $this->bfirst ] ];
			$this->bfirst++;
		}

		$times = count( $this->times );

		while ( $this->tfirst < $times && $this->times[ $this->tfirst ] + $this->window <= $now ) {
			$this->tfirst++;
		}
	}

	/**
	 * Emails sent in the window that ends now.
	 *
	 * @param float $now Now.
	 * @return int
	 */
	public function used( $now ) {
		$this->prune( $now );

		return $this->btotal + count( $this->times ) - $this->tfirst;
	}

	/**
	 * How many more may go now without going over the number.
	 *
	 * @param float $now Now.
	 * @return int
	 */
	public function left( $now ) {
		return max( 0, $this->count - $this->used( $now ) );
	}

	/**
	 * How many emails the even pace lets go between now and a little later.
	 *
	 * What the queue claims at a time: enough to keep sending, not so many
	 * that most go straight back.
	 *
	 * @param float $now     Now.
	 * @param float $horizon Seconds ahead.
	 * @return int At least 1.
	 */
	public function ready( $now, $horizon ) {
		$due = max( $this->due, $now - $this->catch_up );

		return max( 1, (int) floor( ( $now + max( 0.0, (float) $horizon ) - $due ) / $this->gap ) + 1 );
	}

	/**
	 * How long until the next email may go.
	 *
	 * @param float $now Now.
	 * @return float Seconds; 0 when it may go now.
	 */
	public function wait( $now ) {
		$wait = 0.0;

		// The even pace.
		$due = max( $this->due, $now - $this->catch_up );

		if ( $due > $now ) {
			$wait = $due - $now;
		}

		// The number in the window: wait for enough of it to expire. The
		// two lists are walked together, soonest expiry first.
		$over = $this->used( $now ) - $this->count + 1;
		$b    = $this->bfirst;
		$t    = $this->tfirst;
		$keys = count( $this->keys );
		$all  = count( $this->times );

		while ( $over > 0 && ( $b < $keys || $t < $all ) ) {
			$from_bucket = $b < $keys && ( $t >= $all || $this->expires( $this->keys[ $b ] ) <= $this->times[ $t ] + $this->window );

			if ( $from_bucket ) {
				$at    = $this->expires( $this->keys[ $b ] );
				$over -= $this->buckets[ $this->keys[ $b ] ];
				$b++;
			} else {
				$at = $this->times[ $t ] + $this->window;
				$over--;
				$t++;
			}

			if ( $over <= 0 ) {
				$wait = max( $wait, $at - $now );
			}
		}

		return $wait;
	}


	/**
	 * Write down an email handed to the transport.
	 *
	 * @param float $at      When it was handed over.
	 * @param float $seconds How long sending it took.
	 * @return void
	 */
	public function note( $at, $seconds = 0.0 ) {
		$this->times[] = (float) $at;
		$this->due     = max( $this->due, $at - $this->catch_up ) + $this->gap;
		$this->spent[0] += max( 0.0, (float) $seconds );
		$this->spent[1]++;
		$this->unsaved++;

		// Per hour, a run that died would take its count with it while the
		// count still had most of an hour to run. Kept every ten seconds.
		if ( $this->window > HOUR_IN_SECONDS / 2 && ( self::now() - $this->saved_at ) >= 10 ) {
			$this->save();
		}
	}

	/**
	 * Fold this run's sends into the stored record, and write it.
	 *
	 * Nothing is written by a run that sent nothing.
	 *
	 * @return void
	 */
	public function finish() {
		if ( $this->spent[1] > 0 ) {
			$run = $this->spent[0] / $this->spent[1];

			// Recent runs count for more: a transport that slowed down
			// shows within a few minutes.
			$this->average = $this->samples > 0 ? ( 0.7 * $this->average + 0.3 * $run ) : $run;
			$this->samples = min( 1000, $this->samples + $this->spent[1] );
			$this->spent   = array( 0.0, 0 );
			$this->unsaved = max( 1, $this->unsaved );
		}

		if ( $this->unsaved > 0 ) {
			$this->save();
		}
	}

	/**
	 * Write the record.
	 *
	 * @return void
	 */
	protected function save() {
		$now = self::now();

		foreach ( $this->times as $time ) {
			$key = (int) ( floor( $time / $this->size ) * $this->size );

			$this->buckets[ $key ] = ( isset( $this->buckets[ $key ] ) ? $this->buckets[ $key ] : 0 ) + 1;
		}

		$this->times  = array();
		$this->tfirst = 0;

		foreach ( $this->buckets as $start => $emails ) {
			if ( $start + $this->size + $this->window <= $now ) {
				unset( $this->buckets[ $start ] );
			}
		}

		$this->index();

		update_option(
			self::OPTION,
			array(
				'size'    => $this->size,
				'buckets' => $this->buckets,
				'due'     => $this->due,
				'average' => round( $this->average, 4 ),
				'samples' => $this->samples,
			),
			false
		);

		$this->unsaved  = 0;
		$this->saved_at = $now;
	}

	/**
	 * Average seconds one email has taken to send on this site, or 0 when
	 * none has been timed yet.
	 *
	 * @return float
	 */
	public static function average() {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) && ! empty( $stored['samples'] ) && isset( $stored['average'] ) ? max( 0.0, (float) $stored['average'] ) : 0.0;
	}

	/**
	 * What a speed comes to, and whether this site can reach it.
	 *
	 * The queue runs once a minute and sends for at most the time budget, so
	 * one minute of sending is at most budget / seconds-per-email; per
	 * second, also at most budget x the number, since the emails are spread.
	 *
	 * @param array|null $rate    As rate(); the setting when null.
	 * @param float|null $average Seconds per email; measured when null.
	 * @return array{count:int,unit:string,per_minute:float,per_hour:float,per_day:float,reach_per_minute:float|null,reachable:bool,limit:string,average:float,budget:float}
	 *         reach_per_minute is null when nothing limits it below the speed.
	 *         limit is '', 'budget' (the run's time) or 'transport' (the time each email takes).
	 */
	public static function reach( $rate = null, $average = null ) {
		$rate    = null === $rate ? self::rate() : self::normalise( $rate );
		$average = null === $average ? self::average() : max( 0.0, (float) $average );
		$budget  = self::time_budget();

		$per_minute = $rate['count'] * 60 / $rate['window'];
		$cap        = INF;
		$limit      = '';

		// Per second, the emails are spread out: one run sends for the
		// budget at that pace, then waits for the next minute.
		if ( 'second' === $rate['unit'] ) {
			$cap   = $rate['count'] * $budget * 60 / self::RUN_INTERVAL;
			$limit = 'budget';
		}

		if ( $average > 0 ) {
			$transport = ( $budget / $average ) * 60 / self::RUN_INTERVAL;

			if ( $transport < $cap ) {
				$cap   = $transport;
				$limit = 'transport';
			}
		}

		$reachable = $cap >= $per_minute * 0.999;

		return array(
			'count'            => $rate['count'],
			'unit'             => $rate['unit'],
			'per_minute'       => $per_minute,
			'per_hour'         => $per_minute * 60,
			'per_day'          => $per_minute * 1440,
			'reach_per_minute' => $reachable ? null : $cap,
			'reachable'        => $reachable,
			'limit'            => $reachable ? '' : $limit,
			'average'          => $average,
			'budget'           => $budget,
		);
	}
}
