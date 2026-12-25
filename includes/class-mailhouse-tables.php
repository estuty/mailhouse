<?php
/**
 * The storage engine of the plugin's own tables, and turning them into
 * InnoDB.
 *
 * Mailhouse Central will not take a site whose tables are not InnoDB: the
 * connector relies on transactions and row locks that MyISAM does not have.
 * A table ends up MyISAM when it was created on a server whose default
 * engine was MyISAM, which some hosts still set. New tables are created as
 * InnoDB wherever the server has it (see Mailhouse_Install), and the ones
 * already there can be converted from Settings > Central.
 *
 * Only the plugin's own tables are ever looked at or changed, by the names
 * Mailhouse_Install::table() gives them under this site's table prefix.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Engine checks and conversion.
 */
class Mailhouse_Tables {

	/**
	 * Option set while a conversion is under way, holding when it last
	 * moved on. The send queue does not start while it is fresh.
	 */
	const CONVERTING = 'mailhouse_tables_converting';

	/**
	 * Seconds after which a conversion that never cleared its option is
	 * taken to have died, and the queue carries on.
	 */
	const STALE = 900;

	/**
	 * Tables of more than this many bytes in all get a word about how long
	 * converting them may take.
	 */
	const LARGE = 52428800; // 50 MB.

	/**
	 * Whether this database server can store tables as InnoDB.
	 *
	 * @return bool|null True or false when the server says; null when it
	 *                   would not say, in which case the conversion is
	 *                   tried and checked afterwards.
	 */
	public static function innodb_available() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$engines = $wpdb->get_results( 'SHOW ENGINES' );
		$wpdb->suppress_errors( $suppress );

		$available = null;

		if ( is_array( $engines ) && $engines ) {
			$available = false;

			foreach ( $engines as $engine ) {
				$row = array_change_key_case( (array) $engine, CASE_LOWER );

				if ( isset( $row['engine'], $row['support'] ) && 'innodb' === strtolower( (string) $row['engine'] ) ) {
					$available = in_array( strtoupper( (string) $row['support'] ), array( 'YES', 'DEFAULT' ), true );
				}
			}
		}

		/**
		 * Filter whether the database server is taken to offer InnoDB.
		 *
		 * @param bool|null $available What SHOW ENGINES said; null if nothing.
		 */
		return apply_filters( 'mailhouse_innodb_available', $available );
	}

	/**
	 * The table options to create a table with: InnoDB where the server
	 * has it, otherwise nothing, so that the server's default is used.
	 *
	 * @return string Empty, or " ENGINE=InnoDB".
	 */
	public static function create_options() {
		return false === self::innodb_available() ? '' : ' ENGINE=InnoDB';
	}

	/**
	 * Each of the plugin's tables that exists, with its engine and size.
	 *
	 * @return array[] Keyed by short name; each: name, table, engine, rows
	 *                 (the server's estimate), bytes.
	 */
	public static function status() {
		global $wpdb;

		$tables = array();

		foreach ( Mailhouse_Install::TABLES as $name ) {
			$tables[ strtolower( Mailhouse_Install::table( $name ) ) ] = $name;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $tables ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS est, DATA_LENGTH + INDEX_LENGTH AS bytes
				 FROM information_schema.TABLES
				 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME IN ( {$placeholders} )",
				array_map( array( 'Mailhouse_Install', 'table' ), array_values( $tables ) )
			)
		);
		// phpcs:enable

		$found = array();

		foreach ( (array) $rows as $row ) {
			$key = strtolower( (string) $row->name );

			// On a server that folds table names to lower case, the names
			// come back that way; the same table either way.
			if ( ! isset( $tables[ $key ] ) ) {
				continue;
			}

			$name           = $tables[ $key ];
			$found[ $name ] = array(
				'name'   => $name,
				'table'  => Mailhouse_Install::table( $name ),
				'engine' => (string) $row->engine,
				'rows'   => (int) $row->est,
				'bytes'  => (int) $row->bytes,
			);
		}

		// In the plugin's own order.
		$ordered = array();

		foreach ( Mailhouse_Install::TABLES as $name ) {
			if ( isset( $found[ $name ] ) ) {
				$ordered[ $name ] = $found[ $name ];
			}
		}

		return $ordered;
	}

	/**
	 * The plugin's tables that are not InnoDB, smallest first.
	 *
	 * @return array[] As status().
	 */
	public static function to_convert() {
		$left = array_filter(
			self::status(),
			static function ( $table ) {
				return 'innodb' !== strtolower( $table['engine'] );
			}
		);

		uasort(
			$left,
			static function ( $a, $b ) {
				return $a['bytes'] - $b['bytes'];
			}
		);

		return $left;
	}

	/**
	 * Whether a conversion is under way, so the queue should wait.
	 *
	 * @return bool
	 */
	public static function converting() {
		$since = (int) get_option( self::CONVERTING, 0 );

		return $since > 0 && ( time() - $since ) < self::STALE;
	}

	/**
	 * Why mail being sent stands in the way of a conversion, if it does.
	 *
	 * A batch is being sent, or messages are due and waiting for the next
	 * one. Messages scheduled for later are no obstacle: they wait.
	 *
	 * @return string Empty when nothing is being sent.
	 */
	public static function sending() {
		global $wpdb;

		if ( get_transient( 'mailhouse_queue_lock' ) ) {
			return __( 'A batch of email is being sent right now.', 'mailhouse' );
		}

		$queue = Mailhouse_Install::table( 'queue' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$due = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue} WHERE status = 'sending' OR ( status = 'pending' AND scheduled_at <= %s )", mailhouse_now() ) );

		if ( $due > 0 ) {
			return sprintf(
				/* translators: %s: number of messages. */
				_n( '%s message is waiting to be sent.', '%s messages are waiting to be sent.', $due, 'mailhouse' ),
				number_format_i18n( $due )
			);
		}

		return '';
	}

	/**
	 * Whether the database is still converting one of these tables for a
	 * request that is no longer there to say so: one whose browser gave
	 * up, or that was stopped by a time limit, while the server went on.
	 *
	 * @return bool
	 */
	public static function running_on_server() {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// A connection sees its own user's queries without any privilege.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$running = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT INFO FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE %s',
				'ALTER TABLE `' . $wpdb->esc_like( $wpdb->prefix . 'mailhouse_' ) . '%'
			)
		);
		$wpdb->suppress_errors( $suppress );

		return ! empty( $running );
	}

	/**
	 * The name of the lock that lets one conversion run at a time.
	 *
	 * @return string
	 */
	protected static function lock_name() {
		global $wpdb;

		return 'mailhouse_tables_' . md5( DB_NAME . '|' . $wpdb->prefix );
	}

	/**
	 * A table name, quoted for SQL.
	 *
	 * @param string $table Table name.
	 * @return string
	 */
	protected static function quote( $table ) {
		return '`' . str_replace( '`', '``', $table ) . '`';
	}

	/**
	 * Convert the tables that are not InnoDB, smallest first, for as long
	 * as the time allowed.
	 *
	 * Every table is one ALTER TABLE, which the database does whole or not
	 * at all: a table that fails is left as it was, and still works. The
	 * others go on regardless. While a table is being copied it can be read
	 * but not written to; what would write to it waits a moment and goes
	 * on. The send queue is kept from starting meanwhile, since a batch held
	 * up half-way would hold up this request too.
	 *
	 * Before and after each, the rows are counted with the table locked, so
	 * that the two counts are of the same rows. Where the database user may
	 * not lock tables, they are counted anyway and a difference is reported
	 * rather than taken as a failure: the site may have been in use.
	 *
	 * @param int $budget Seconds to start new tables for. A table started
	 *                    is finished, however long it takes. At least one
	 *                    table is done, however long the budget.
	 * @return array refused (why it did not start, or empty), done and
	 *               failed (each a list of results from convert_one()), and
	 *               left (the tables not yet started, by short name).
	 */
	public static function convert( $budget = 20 ) {
		global $wpdb;

		$outcome = array(
			'refused' => '',
			'done'    => array(),
			'failed'  => array(),
			'left'    => array(),
		);

		if ( false === self::innodb_available() ) {
			$outcome['refused'] = __( 'This database server does not offer InnoDB, so the tables cannot be converted. Ask the host to turn InnoDB on; nothing was changed.', 'mailhouse' );
			return $outcome;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name() ) );

		if ( null !== $got && '1' !== (string) $got ) {
			$outcome['refused'] = __( 'The tables are being converted already, from another window or by another administrator. Wait for that to finish.', 'mailhouse' );
			return $outcome;
		}

		try {
			if ( self::running_on_server() ) {
				$outcome['refused'] = __( 'The database is still converting one of the tables from an earlier attempt. Wait a few minutes, then reload this page.', 'mailhouse' );
				return $outcome;
			}

			$tables = self::to_convert();

			if ( ! $tables ) {
				return $outcome;
			}

			// Said first, then the queue looked at; the queue does the same
			// the other way round. Whichever comes second sees the other.
			update_option( self::CONVERTING, time(), false );

			$sending = self::sending();

			if ( '' !== $sending ) {
				/* translators: %s: what is being sent. */
				$outcome['refused'] = sprintf( __( 'A newsletter is being sent (%s) Nothing was changed. Try again once it has finished, or pause it first.', 'mailhouse' ), $sending );
				return $outcome;
			}

			$start = time();

			foreach ( $tables as $name => $table ) {
				if ( ( $outcome['done'] || $outcome['failed'] ) && ( time() - $start ) >= $budget ) {
					$outcome['left'][] = $name;
					continue;
				}

				update_option( self::CONVERTING, time(), false );

				$result = self::convert_one( $table );

				if ( $result['ok'] ) {
					$outcome['done'][] = $result;
				} else {
					$outcome['failed'][] = $result;
				}
			}
		} finally {
			// With tables left for the next request the queue stays held, so
			// that it does not start in between. If that request never comes
			// the hold lapses after STALE seconds.
			if ( ! $outcome['left'] ) {
				delete_option( self::CONVERTING );
			}


			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name() ) );
		}

		return $outcome;
	}

	/**
	 * Convert one table and check what became of it.
	 *
	 * @param array $table As status().
	 * @return array name, table, ok, engine (now), before and after (row
	 *               counts), locked (whether both counts were made under one
	 *               lock), seconds, error.
	 */
	public static function convert_one( array $table ) {
		global $wpdb;

		$quoted   = self::quote( $table['table'] );
		$started  = microtime( true );
		$suppress = $wpdb->suppress_errors( true );
		$error    = '';

		// Nothing else may be queried while the lock is held: only the table
		// it names can be, by this connection.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$locked = false !== $wpdb->query( "LOCK TABLES {$quoted} WRITE" );

		$before = $wpdb->get_var( "SELECT COUNT(*) FROM {$quoted}" );

		if ( false === $wpdb->query( "ALTER TABLE {$quoted} ENGINE=InnoDB" ) ) {
			$error = (string) $wpdb->last_error;
		}

		$after = $wpdb->get_var( "SELECT COUNT(*) FROM {$quoted}" );

		if ( $locked ) {
			$wpdb->query( 'UNLOCK TABLES' );
		}

		$engine = (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table['table']
			)
		);
		// phpcs:enable

		$wpdb->suppress_errors( $suppress );

		$before = null === $before ? null : (int) $before;
		$after  = null === $after ? null : (int) $after;
		$ok     = '' === $error && 'innodb' === strtolower( $engine );

		if ( '' === $error && ! $ok ) {
			/* translators: %s: storage engine name. */
			$error = sprintf( __( 'The database accepted the change but the table still uses %s. The server may be swapping in its default engine for InnoDB.', 'mailhouse' ), '' === $engine ? __( 'an unknown engine', 'mailhouse' ) : $engine );
		}

		if ( $ok && ( null === $before || null === $after ) ) {
			$ok    = false;
			$error = __( 'Its rows could not be counted afterwards.', 'mailhouse' );
		}

		if ( $ok && $locked && $after !== $before ) {
			$ok    = false;
			/* translators: 1: rows before, 2: rows after. */
			$error = sprintf( __( 'It held %1$s rows before and %2$s after.', 'mailhouse' ), number_format_i18n( $before ), number_format_i18n( $after ) );
		}

		return array(
			'name'    => $table['name'],
			'table'   => $table['table'],
			'ok'      => $ok,
			'engine'  => $engine,
			'before'  => $before,
			'after'   => $after,
			'locked'  => $locked,
			'seconds' => round( microtime( true ) - $started, 1 ),
			'error'   => $error,
		);
	}
}
