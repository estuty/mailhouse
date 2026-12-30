<?php
/**
 * The "Central" tab of the settings screen: connect, see the connection,
 * disconnect.
 *
 * Everything here needs the same capability as the rest of the settings
 * and a nonce. The private key is never shown; the screen shows its
 * fingerprint, which is enough to tell one key from another.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings tab and its actions.
 */
class Mailhouse_Central_Screen {

	/**
	 * Transient holding the outcome of the last action, per user.
	 */
	const NOTICE = 'mailhouse_central_notice_';

	/**
	 * Seconds somebody who pressed "report in now" waits for a scheduled
	 * run that is in the middle of talking to the centre.
	 */
	const WAIT = 8;

	/**
	 * Register the hooks.
	 */
	public function __construct() {
		add_filter( 'mailhouse_settings_tabs', array( $this, 'tab' ) );
		add_action( 'admin_post_mailhouse_central_connect', array( $this, 'connect' ) );
		add_action( 'admin_post_mailhouse_central_disconnect', array( $this, 'disconnect' ) );
		add_action( 'admin_post_mailhouse_central_heartbeat', array( $this, 'heartbeat' ) );
		add_action( 'admin_post_mailhouse_central_compare', array( $this, 'compare' ) );
		add_action( 'admin_post_mailhouse_central_log_clear', array( $this, 'clear_log' ) );
		add_action( 'admin_post_mailhouse_central_convert', array( $this, 'convert' ) );
		add_action( 'admin_post_mailhouse_central_lists', array( $this, 'lists' ) );
	}

	/**
	 * Seconds one request goes on starting tables for, before it hands the
	 * rest to the next. Well inside the 30 or 60 seconds a web server or
	 * proxy usually allows a request.
	 */
	const CONVERT_BUDGET = 20;

	/**
	 * Transient, per user, gathering the results of one press of Convert
	 * tables across the requests it takes.
	 */
	const CONVERT_RUN = 'mailhouse_convert_run_';

	/**
	 * Add the tab.
	 *
	 * @param array $tabs Tabs.
	 * @return array
	 */
	public function tab( $tabs ) {
		$tabs['central'] = array(
			'label'    => __( 'Central', 'mailhouse' ),
			'sections' => array(),
			'render'   => array( $this, 'render' ),
		);

		return $tabs;
	}

	/**
	 * The checks made before a site may register.
	 *
	 * @param string $central The centre's address, when one has been given.
	 * @return array[] Each: label, ok, detail, blocking.
	 */
	public static function checklist( $central = '' ) {
		$checks                    = array();
		list( $site_url, $problem ) = Mailhouse_Central_Identity::site_url();
		$engine                    = Mailhouse_Central_Identity::db_engine();

		$checks[] = array(
			'label'    => __( 'This server can make signatures', 'mailhouse' ),
			'ok'       => Mailhouse_Central_Protocol::available(),
			'detail'   => __( 'Sodium is missing. WordPress 5.2 or later includes it.', 'mailhouse' ),
			'blocking' => true,
		);

		$checks[] = array(
			'label'    => __( 'This site’s address can be registered', 'mailhouse' ),
			'ok'       => null !== $site_url,
			'detail'   => null === $site_url ? Mailhouse_Central_Identity::site_url_problem( $problem ) : '',
			'blocking' => true,
		);

		$checks[] = array(
			'label'    => __( 'The plugin’s database tables use InnoDB', 'mailhouse' ),
			'ok'       => 'InnoDB' === $engine,
			'detail'   => 'InnoDB' === $engine ? '' : self::engine_detail(),
			'blocking' => true,
			'fix'      => 'InnoDB' === $engine ? '' : 'convert',
		);

		$conflicts = Mailhouse_Admin::conflicts();

		$checks[] = array(
			'label'    => __( 'No other plugin is managing mail or the list', 'mailhouse' ),
			'ok'       => empty( $conflicts ),
			/* translators: %s: plugin names. */
			'detail'   => sprintf( __( 'Also active: %s. Move its subscribers into Mailhouse and deactivate it before connecting.', 'mailhouse' ), implode( ', ', $conflicts ) ),
			'blocking' => false,
		);

		$checks[] = array(
			'label'    => __( 'Scheduled tasks run on this site', 'mailhouse' ),
			'ok'       => ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ),
			'detail'   => __( 'WP-Cron is disabled in wp-config.php. That is fine if the server calls wp-cron.php every minute by its own cron job; if it does not, this site will not report in.', 'mailhouse' ),
			'blocking' => false,
		);

		if ( '' !== $central ) {
			$answer    = Mailhouse_Central_Client::send( $central, 'GET', '/api/health', null, null, 10 );
			$reachable = ! is_wp_error( $answer ) && 200 === $answer['status'];
			$detail    = is_wp_error( $answer )
				? $answer->get_error_message()
				/* translators: %d: HTTP status. */
				: sprintf( __( 'The address answered with status %d, which is not a Mailhouse Central installation saying it is well.', 'mailhouse' ), (int) $answer['status'] );

			$checks[] = array(
				'label'    => __( 'This site can reach the centre', 'mailhouse' ),
				'ok'       => $reachable,
				'detail'   => $detail,
				'blocking' => true,
			);

			// The notice that shows this lasts a minute; the log keeps it.
			if ( ! $reachable && ! Mailhouse_Central::disabled() ) {
				Mailhouse_Central_Log::failure( 'check', $detail, Mailhouse_Central_Client::last() );
			}

			if ( $reachable && ! empty( $answer['date'] ) && false !== strtotime( $answer['date'] ) ) {
				$drift = abs( strtotime( $answer['date'] ) - time() );

				$checks[] = array(
					'label'    => __( 'This server’s clock agrees with the centre’s', 'mailhouse' ),
					'ok'       => $drift <= MINUTE_IN_SECONDS,
					/* translators: %d: seconds. */
					'detail'   => sprintf( __( 'The clocks differ by %d seconds. The connector allows for this, but a server whose clock is wrong has other problems too; ask the host to fix it.', 'mailhouse' ), $drift ),
					'blocking' => false,
				);
			}
		}

		return $checks;
	}

	/**
	 * What the engine check says when it fails: which tables, and whether
	 * they can be converted here.
	 *
	 * @return string
	 */
	public static function engine_detail() {
		$names = array();

		foreach ( Mailhouse_Tables::status() as $table ) {
			if ( 'innodb' === strtolower( $table['engine'] ) ) {
				continue;
			}

			/* translators: 1: table name, 2: storage engine name. */
			$names[] = sprintf( __( '%1$s (%2$s)', 'mailhouse' ), $table['table'], '' === $table['engine'] ? __( 'unknown', 'mailhouse' ) : $table['engine'] );
		}

		/* translators: %s: table names with their storage engines. */
		$detail = sprintf( _n( 'This table uses another storage engine: %s.', 'These tables use another storage engine: %s.', max( 1, count( $names ) ), 'mailhouse' ), implode( ', ', $names ) );

		if ( false === Mailhouse_Tables::innodb_available() ) {
			return $detail . ' ' . __( 'This database server does not offer InnoDB, so they cannot be converted here. Ask the host to turn InnoDB on.', 'mailhouse' );
		}

		return $detail;
	}

	/**
	 * The Convert tables button, with what it does. Nothing when there is
	 * nothing to convert, or the server cannot.
	 *
	 * @return string HTML.
	 */
	protected function convert_form() {
		$left = Mailhouse_Tables::to_convert();

		if ( ! $left || false === Mailhouse_Tables::innodb_available() ) {
			return '';
		}

		$bytes   = array_sum( wp_list_pluck( $left, 'bytes' ) );
		$sending = Mailhouse_Tables::sending();
		$words   = sprintf(
			/* translators: %d: number of tables. */
			_n( 'Convert tables switches this Mailhouse table to InnoDB, keeping all its rows; no other table in the database is touched. Take a backup of the site first.', 'Convert tables switches these %d Mailhouse tables to InnoDB, keeping all their rows; no other table in the database is touched. Take a backup of the site first.', count( $left ), 'mailhouse' ),
			count( $left )
		);

		if ( $bytes > Mailhouse_Tables::LARGE ) {
			/* translators: %s: a size, e.g. "120 MB". */
			$words .= ' ' . sprintf( __( 'They hold %s, so it may take several minutes; newsletters wait until it is done.', 'mailhouse' ), size_format( $bytes ) );
		}

		$attributes = array( 'onclick' => 'return confirm(' . wp_json_encode( __( 'Have you taken a backup of this site? Convert the tables now?', 'mailhouse' ) ) . ');' );

		if ( '' !== $sending ) {
			/* translators: %s: what is being sent. */
			$words                 .= ' ' . sprintf( __( 'Not now: a newsletter is being sent (%s) Convert once it has finished, or pause it.', 'mailhouse' ), $sending );
			$attributes['disabled'] = 'disabled';
		}

		ob_start();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mailhouse-central-convert" style="margin:.5em 0 0">
			<input type="hidden" name="action" value="mailhouse_central_convert" />
			<?php wp_nonce_field( 'mailhouse_central_convert' ); ?>
			<?php submit_button( __( 'Convert tables', 'mailhouse' ), 'secondary', 'mailhouse_central_convert', false, $attributes ); ?>
			<span class="description" style="display:block;margin-top:.3em;max-width:50em"><?php echo esc_html( $words ); ?></span>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Convert the plugin's tables to InnoDB.
	 *
	 * Works through the tables for CONVERT_BUDGET seconds, then hands what
	 * is left to a fresh request by sending the browser straight back here,
	 * so that a site with a large log does not run into a time limit
	 * part-way. What each request did is gathered until the last one says
	 * how it all went, and writes that in the connection log.
	 *
	 * @return void
	 */
	public function convert() {
		$this->guard( 'mailhouse_central_convert' );

		$key = self::CONVERT_RUN . get_current_user_id();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard().
		$run = isset( $_GET['continue'] ) ? get_transient( $key ) : false;
		$run = is_array( $run ) ? $run : array(
			'done'   => array(),
			'failed' => array(),
		);

		// A table that has started is finished by the database whatever
		// happens to this request; this request should stay to see it.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		ignore_user_abort( true );

		/**
		 * Filter how many seconds one request goes on starting tables for
		 * before handing the rest to the next. Lower it on a host that ends
		 * requests sooner than usual.
		 *
		 * @param int $seconds Seconds; 20 by default.
		 */
		$budget        = max( 0, (int) apply_filters( 'mailhouse_convert_budget', self::CONVERT_BUDGET ) );
		$outcome       = Mailhouse_Tables::convert( $budget );
		$run['done']   = array_merge( $run['done'], $outcome['done'] );
		$run['failed'] = array_merge( $run['failed'], $outcome['failed'] );

		if ( '' === $outcome['refused'] && $outcome['left'] ) {
			set_transient( $key, $run, HOUR_IN_SECONDS );

			wp_safe_redirect(
				add_query_arg(
					array(
						'action'   => 'mailhouse_central_convert',
						'continue' => 1,
						'_wpnonce' => wp_create_nonce( 'mailhouse_central_convert' ),
					),
					admin_url( 'admin-post.php' )
				)
			);
			exit;
		}

		delete_transient( $key );

		if ( '' !== $outcome['refused'] && ! $run['done'] && ! $run['failed'] ) {
			/* translators: %s: why. */
			Mailhouse_Central_Log::failure( 'convert', sprintf( __( 'Not started. %s', 'mailhouse' ), $outcome['refused'] ) );

			$this->finish( 'error', $outcome['refused'] );
		}

		if ( ! $run['done'] && ! $run['failed'] ) {
			$this->finish( 'success', __( 'Every Mailhouse table uses InnoDB already. Nothing was changed.', 'mailhouse' ) );
		}

		list( $message, $logged ) = self::convert_report( $run, $outcome['refused'] );

		if ( $run['failed'] || '' !== $outcome['refused'] ) {
			Mailhouse_Central_Log::failure( 'convert', $logged );

			$this->finish( 'error', $message );
		}

		Mailhouse_Central_Log::success( 'convert', 'converted', $logged );

		$this->finish( 'success', $message );
	}

	/**
	 * What a conversion did, for the person who asked and for the log.
	 *
	 * @param array  $run     done and failed: results of Mailhouse_Tables::convert_one().
	 * @param string $refused Why it stopped before the end, if it did.
	 * @return string[] The message, and the shorter line for the log.
	 */
	public static function convert_report( array $run, $refused = '' ) {
		$parts  = array();
		$logged = array();
		$rows   = 0;
		$names  = array();
		$short  = array();
		$moved  = array();

		foreach ( $run['failed'] as $result ) {
			$error = rtrim( (string) $result['error'], '.' ) . '.';

			$parts[] = 'innodb' === strtolower( (string) $result['engine'] )
				/* translators: 1: table name, 2: what went wrong. */
				? sprintf( __( '%1$s was converted, but did not check out: %2$s', 'mailhouse' ), $result['table'], $error )
				/* translators: 1: table name, 2: what the database said. */
				: sprintf( __( '%1$s could not be converted: %2$s It is unchanged and works as before.', 'mailhouse' ), $result['table'], $error );

			$logged[] = $result['table'] . ': ' . $error;
		}

		foreach ( $run['done'] as $result ) {
			$rows   += (int) $result['after'];
			$names[] = $result['table'];
			$short[] = $result['name'];

			if ( $result['before'] !== $result['after'] ) {
				/* translators: 1: table name, 2: rows before, 3: rows after. */
				$moved[] = sprintf( __( '%1$s went from %2$s rows to %3$s while it was converted, because the site was in use and the database user may not lock tables.', 'mailhouse' ), $result['table'], number_format_i18n( (int) $result['before'] ), number_format_i18n( (int) $result['after'] ) );
			}
		}

		if ( $names ) {
			$parts[] = $moved
				? sprintf(
					/* translators: 1: table names, 2: number of rows. */
					_n( 'Converted: %1$s now uses InnoDB (%2$s rows).', 'Converted: %1$s now use InnoDB (%2$s rows in all).', count( $names ), 'mailhouse' ),
					implode( ', ', $names ),
					number_format_i18n( $rows )
				)
				: sprintf(
					/* translators: 1: table names, 2: number of rows. */
					_n(
						'Converted and checked: %1$s now uses InnoDB and has as many rows as before (%2$s).',
						'Converted and checked: %1$s now use InnoDB and have as many rows as before (%2$s in all).',
						count( $names ),
						'mailhouse'
					),
					implode( ', ', $names ),
					number_format_i18n( $rows )
				);
			$logged[] = sprintf(
				/* translators: 1: number of tables, 2: short table names, 3: number of rows. */
				__( 'Converted %1$d to InnoDB (%2$s); engine and rows checked, %3$s rows.', 'mailhouse' ),
				count( $names ),
				implode( ', ', $short ),
				number_format_i18n( $rows )
			);
		}

		$parts = array_merge( $parts, $moved );

		if ( '' !== $refused ) {
			/* translators: %s: why. */
			$parts[]  = sprintf( __( 'It stopped before the end: %s', 'mailhouse' ), $refused );
			$logged[] = $refused;
		}

		if ( $run['failed'] || '' !== $refused ) {
			$parts[] = __( 'Deal with what the database said (the host can help), then press Convert tables again: it only touches the tables that are still not InnoDB.', 'mailhouse' );
		} else {
			$parts[] = __( 'The InnoDB check now passes.', 'mailhouse' );
		}

		return array( implode( ' ', $parts ), implode( ' ', $logged ) );
	}

	/**
	 * Guard an action: capability and nonce.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	protected function guard( $action ) {
		check_admin_referer( $action );

		if ( ! mailhouse_can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'mailhouse' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Leave a message for the next page view, and go back to the tab.
	 *
	 * @param string $type    success, error or warning.
	 * @param string $message Message.
	 * @param array  $checks  Checklist to show with it.
	 * @return void
	 */
	protected function finish( $type, $message, $checks = array() ) {
		set_transient(
			self::NOTICE . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
				'checks'  => $checks,
			),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( mailhouse_admin_url( 'settings', array( 'tab' => 'central' ) ) );
		exit;
	}

	/**
	 * Connect this site, or only run the checks.
	 *
	 * @return void
	 */
	public function connect() {
		$this->guard( 'mailhouse_central_connect' );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in guard().
		$central    = isset( $_POST['mailhouse_central_url'] ) ? sanitize_text_field( wp_unslash( $_POST['mailhouse_central_url'] ) ) : '';
		$token      = isset( $_POST['mailhouse_central_token'] ) ? sanitize_text_field( wp_unslash( $_POST['mailhouse_central_token'] ) ) : '';
		$check_only = isset( $_POST['mailhouse_central_check'] );
		// phpcs:enable

		$url = Mailhouse_Central_Identity::central_url( $central );

		if ( is_wp_error( $url ) ) {
			if ( ! $check_only ) {
				Mailhouse_Central_Log::failure( 'register', $url->get_error_message() );
			}

			$this->finish( 'error', $url->get_error_message() );
		}

		$checks  = self::checklist( $url );
		$blocked = array_filter(
			$checks,
			static function ( $check ) {
				return $check['blocking'] && ! $check['ok'];
			}
		);

		if ( $blocked ) {
			// A centre that could not be reached is in the log already, as
			// the check; anything else that stood in the way goes in as the
			// attempt to connect.
			$others = array_diff( wp_list_pluck( $blocked, 'label' ), array( __( 'This site can reach the centre', 'mailhouse' ) ) );

			if ( ! $check_only && $others ) {
				Mailhouse_Central_Log::failure(
					'register',
					/* translators: %s: the checks that failed. */
					sprintf( __( 'Not attempted. These checks failed: %s.', 'mailhouse' ), implode( '; ', $others ) ),
					array( 'central' => $url )
				);
			}

			$this->finish( 'error', __( 'This site cannot be connected yet. See the checks below.', 'mailhouse' ), $checks );
		}

		if ( $check_only ) {
			$this->finish( 'success', __( 'Every check that matters passed. This site can be connected.', 'mailhouse' ), $checks );
		}

		$registered = Mailhouse_Central_Identity::register( $url, $token );

		if ( is_wp_error( $registered ) ) {
			$this->finish( 'error', $registered->get_error_message(), $checks );
		}

		// Report in at once, so the dashboard shows this site without
		// waiting for the next scheduled run.
		$first = Mailhouse_Central::heartbeat();

		$this->finish(
			is_wp_error( $first ) ? 'warning' : 'success',
			is_wp_error( $first )
				/* translators: %s: error message. */
				? sprintf( __( 'This site is registered, but its first report was not accepted: %s It will try again within a minute.', 'mailhouse' ), $first->get_error_message() )
				: __( 'This site is connected and has reported in.', 'mailhouse' )
		);
	}

	/**
	 * Disconnect this site.
	 *
	 * @return void
	 */
	public function disconnect() {
		$this->guard( 'mailhouse_central_disconnect' );

		$was  = Mailhouse_Central_Identity::status();
		$told = Mailhouse_Central_Identity::disconnect();

		if ( $told ) {
			$this->finish( 'success', __( 'This site is disconnected, and the centre has been told.', 'mailhouse' ) );
		}

		$this->finish(
			'connected' === $was ? 'warning' : 'success',
			'connected' === $was
				? __( 'This site is disconnected. The centre could not be told, so the website still shows as connected there until someone disconnects it in the dashboard.', 'mailhouse' )
				: __( 'This site is disconnected. Nothing was sent to the centre.', 'mailhouse' )
		);
	}

	/**
	 * Report in now.
	 *
	 * @return void
	 */
	public function heartbeat() {
		$this->guard( 'mailhouse_central_heartbeat' );

		if ( ! Mailhouse_Central_Identity::at_registered_address() ) {
			$this->finish( 'error', __( 'This site is not at the address it registered from, so nothing was sent.', 'mailhouse' ) );
		}

		$result = null;
		$push   = null;

		// One request at a time works the connection: if a scheduled run is
		// in the middle of it, this waits a few seconds for it to finish.
		$done = Mailhouse_Central::alone(
			static function () use ( &$result, &$push ) {
				$result = Mailhouse_Central::heartbeat();

				if ( is_wp_error( $result ) ) {
					return;
				}

				// Asked for by a person, so sent now rather than when the last
				// failure said to try again.
				Mailhouse_Central_Identity::update( array( 'push_next_at' => 0 ) );

				$push = Mailhouse_Central_Sync::push();
			},
			self::WAIT
		);

		if ( ! $done ) {
			$this->finish( 'warning', __( 'This site is in the middle of a scheduled report to the centre, so nothing more was sent. Try again in a moment.', 'mailhouse' ) );
		}

		if ( is_wp_error( $result ) ) {
			$this->finish( 'error', $result->get_error_message() );
		}

		if ( '' !== $push['error'] ) {
			/* translators: %s: what went wrong. */
			$this->finish( 'error', sprintf( __( 'The centre answered, but would not take this site’s changes: %s', 'mailhouse' ), $push['error'] ) );
		}

		$this->finish(
			'success',
			$push['sent'] > 0
				/* translators: %d: number of changes. */
				? sprintf( _n( 'The centre answered, and was sent %d change.', 'The centre answered, and was sent %d changes.', $push['sent'], 'mailhouse' ), $push['sent'] )
				: __( 'The centre answered. This site is connected.', 'mailhouse' )
		);
	}

	/**
	 * Ask for this site's list to be compared with the centre's copy.
	 *
	 * Nothing is compared here and now: the comparison is made a page at a
	 * time on the scheduled runs that follow.
	 *
	 * @return void
	 */
	public function compare() {
		$this->guard( 'mailhouse_central_compare' );

		if ( 'connected' !== Mailhouse_Central_Identity::status() ) {
			$this->finish( 'error', __( 'This site is not connected, so there is nothing to compare with.', 'mailhouse' ) );
		}

		if ( '' === (string) Mailhouse_Central_Identity::get( 'needs_reconcile' ) ) {
			Mailhouse_Central_Identity::update( array( 'needs_reconcile' => 'requested' ) );
		}

		$this->finish( 'success', __( 'This site’s list will be compared with the centre’s copy over the next few minutes. Nothing on this site is changed by it.', 'mailhouse' ) );
	}

	/**
	 * Print the outcome of the last action, once.
	 *
	 * @return void
	 */
	protected function notice() {
		$key    = self::NOTICE . get_current_user_id();
		$notice = get_transient( $key );

		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( $key );

		printf(
			'<div class="notice notice-%s"><p>%s</p></div>',
			esc_attr( in_array( $notice['type'], array( 'success', 'error', 'warning' ), true ) ? $notice['type'] : 'info' ),
			esc_html( $notice['message'] )
		);

		if ( ! empty( $notice['checks'] ) ) {
			$this->checks( $notice['checks'] );
		}
	}

	/**
	 * Print a checklist.
	 *
	 * @param array[] $checks Checks.
	 * @return void
	 */
	protected function checks( $checks ) {
		echo '<table class="widefat striped" style="max-width:60em;margin:1em 0"><tbody>';

		foreach ( $checks as $check ) {
			$state = $check['ok'] ? __( 'Yes', 'mailhouse' ) : ( $check['blocking'] ? __( 'No', 'mailhouse' ) : __( 'Check', 'mailhouse' ) );

			printf(
				'<tr><td style="width:5em"><strong>%s</strong></td><td>%s%s%s</td></tr>',
				esc_html( $state ),
				esc_html( $check['label'] ),
				$check['ok'] || '' === $check['detail'] ? '' : '<br /><span class="description">' . esc_html( $check['detail'] ) . '</span>',
				! $check['ok'] && isset( $check['fix'] ) && 'convert' === $check['fix'] ? $this->convert_form() : '' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * A point in time, for a person.
	 *
	 * @param int $timestamp Unix time, or zero.
	 * @return string
	 */
	protected function when( $timestamp ) {
		if ( ! $timestamp ) {
			return __( 'never', 'mailhouse' );
		}

		/* translators: %s: a length of time, e.g. "2 minutes". */
		return sprintf( __( '%s ago', 'mailhouse' ), human_time_diff( (int) $timestamp, time() ) );
	}

	/**
	 * Print the tab.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! mailhouse_can_manage() ) {
			return;
		}

		$state  = Mailhouse_Central_Identity::state();
		$status = $state['status'];

		$this->notice();

		echo '<h2>' . esc_html__( 'Mailhouse Central', 'mailhouse' ) . '</h2>';
		echo '<p class="description" style="max-width:60em">' . esc_html__( 'Optional. Connects this site to a Mailhouse Central installation, so that its newsletters can be seen and managed from one dashboard alongside other sites. This site keeps its own subscribers and keeps working by itself whether or not the centre can be reached.', 'mailhouse' ) . '</p>';

		if ( Mailhouse_Central::disabled() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The connector is switched off by MAILHOUSE_CENTRAL_DISABLED in wp-config.php. Nothing is sent to the centre and nothing is received, whatever is shown below.', 'mailhouse' ) . '</p></div>';
		}

		if ( '' === $status ) {
			$this->render_connect();
		} else {
			$this->render_connection( $state );
		}

		// Whether the centre may send to its Central lists through this site:
		// set here before connecting, too.
		$this->render_lists_switch();

		$this->render_log();
	}

	/**
	 * Forget the connection log.
	 *
	 * @return void
	 */
	public function lists() {
		$this->guard( 'mailhouse_central_lists' );

		if ( Mailhouse_Central_Lists::refused_in_config() ) {
			$this->finish( 'error', __( 'Sending to Central lists is turned off in wp-config.php (MAILHOUSE_CENTRAL_NO_LISTS), and can only be turned on there.', 'mailhouse' ) );
		}

		$allow   = isset( $_POST['allow'] ) && 'yes' === sanitize_key( wp_unslash( $_POST['allow'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked by guard().
		$stopped = Mailhouse_Central_Lists::set_allowed( $allow );

		// The centre hears at once, rather than at the next report.
		Mailhouse_Central::heartbeat();

		$this->finish(
			'success',
			$allow
				? __( 'The centre may send campaigns to people on its Central lists through this site.', 'mailhouse' )
				: ( $stopped
					/* translators: %d: a number of campaigns. */
					? sprintf( _n( 'Turned off. %d campaign to a Central list was called off; what had been sent stays sent.', 'Turned off. %d campaigns to Central lists were called off; what had been sent stays sent.', $stopped, 'mailhouse' ), $stopped )
					: __( 'Turned off. The centre will not offer this site for campaigns to its Central lists.', 'mailhouse' ) )
		);
	}

	/**
	 * Clear the connection log.
	 *
	 * @return void
	 */
	public function clear_log() {
		$this->guard( 'mailhouse_central_log_clear' );

		Mailhouse_Central_Log::clear();

		$this->finish( 'success', __( 'The connection log is empty.', 'mailhouse' ) );
	}

	/**
	 * The connection log, newest first, with a way to copy it and to clear it.
	 *
	 * @return void
	 */
	protected function render_log() {
		$entries = Mailhouse_Central_Log::entries();
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<h3 id="mailhouse-central-log">' . esc_html__( 'Connection log', 'mailhouse' ) . '</h3>';
		echo '<p class="description" style="max-width:60em">' . esc_html(
			sprintf(
				/* translators: %d: number of entries kept. */
				__( 'Failed checks, connection attempts, reports and syncs, conversions of the tables to InnoDB, and when this site connected, disconnected or began reaching the centre again. Ordinary reports that are accepted are not listed. A failure that repeats is counted on one line. The newest %d are kept. Tokens, keys, signatures and subscriber details are never recorded.', 'mailhouse' ),
				Mailhouse_Central_Log::MAX
			)
		) . '</p>';

		if ( ! $entries ) {
			echo '<p>' . esc_html__( 'Nothing recorded yet.', 'mailhouse' ) . '</p>';
			return;
		}

		echo '<table class="widefat striped mailhouse-central-log" style="max-width:80em"><thead><tr>';
		echo '<th scope="col" style="width:11em">' . esc_html__( 'When', 'mailhouse' ) . '</th>';
		echo '<th scope="col" style="width:14em">' . esc_html__( 'What', 'mailhouse' ) . '</th>';
		echo '<th scope="col" style="width:22%">' . esc_html__( 'Central address', 'mailhouse' ) . '</th>';
		echo '<th scope="col" style="width:40%">' . esc_html__( 'Result', 'mailhouse' ) . '</th>';
		echo '<th scope="col" style="width:6em">' . esc_html__( 'Took', 'mailhouse' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$count  = isset( $entry['count'] ) ? (int) $entry['count'] : 1;
			$failed = 'failed' === $entry['outcome'];
			$when   = esc_html( wp_date( $format, (int) $entry['time'] ) );

			if ( $count > 1 ) {
				$when .= '<br /><span class="description">' . esc_html(
					sprintf(
						/* translators: 1: number of times, 2: a date and time. */
						__( '%1$s times since %2$s', 'mailhouse' ),
						number_format_i18n( $count ),
						wp_date( $format, (int) $entry['first'] )
					)
				) . '</span>';
			}

			$result = '<strong>' . esc_html( Mailhouse_Central_Log::outcome_label( $entry ) ) . '</strong>';
			$text   = Mailhouse_Central_Log::result_label( $entry );

			if ( '' !== $text ) {
				$result .= '<br />' . esc_html( $text );
			}

			if ( '' !== (string) $entry['ip'] && (string) wp_parse_url( $entry['central'], PHP_URL_HOST ) !== $entry['ip'] ) {
				/* translators: %s: IP addresses. */
				$result .= '<br /><span class="description">' . esc_html( sprintf( __( 'The name resolved to %s.', 'mailhouse' ), $entry['ip'] ) ) . '</span>';
			}

			$hint = $failed ? Mailhouse_Central_Log::hint( $entry ) : '';

			if ( '' !== $hint ) {
				$result .= '<br /><span class="description">' . esc_html( $hint ) . '</span>';
			}

			printf(
				'<tr class="mailhouse-central-log__%1$s"><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td></tr>',
				esc_attr( $failed ? 'failed' : 'ok' ),
				$when, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				esc_html( Mailhouse_Central_Log::action_label( $entry ) ),
				'' === (string) $entry['central'] ? '&mdash;' : '<code style="word-break:break-all">' . esc_html( $entry['central'] . $entry['path'] ) . '</code>',
				$result, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				! empty( $entry['ms'] ) ? esc_html( number_format_i18n( (int) $entry['ms'] ) . ' ms' ) : '&mdash;'
			);
		}

		echo '</tbody></table>';
		?>
		<p class="description" style="margin-top:1em"><label for="mailhouse-central-log-text"><?php esc_html_e( 'The same, as text to send with a support request:', 'mailhouse' ); ?></label></p>
		<textarea id="mailhouse-central-log-text" class="large-text code" rows="6" readonly onclick="this.select()"><?php echo esc_textarea( Mailhouse_Central_Log::text() ); ?></textarea>
		<p>
			<button type="button" class="button" data-mailhouse-copy="mailhouse-central-log-text" data-mailhouse-copied="<?php esc_attr_e( 'Copied', 'mailhouse' ); ?>"><?php esc_html_e( 'Copy for support', 'mailhouse' ); ?></button>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mailhouse_central_log_clear" />
			<?php wp_nonce_field( 'mailhouse_central_log_clear' ); ?>
			<?php submit_button( __( 'Clear the connection log', 'mailhouse' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * The form for a site that is not connected.
	 *
	 * @return void
	 */
	protected function render_connect() {
		?>
		<h3><?php esc_html_e( 'Before connecting', 'mailhouse' ); ?></h3>
		<?php $this->checks( self::checklist() ); ?>

		<h3><?php esc_html_e( 'Connect this site', 'mailhouse' ); ?></h3>
		<p class="description" style="max-width:60em">
			<?php esc_html_e( 'In the dashboard, add this website with the address shown here, exactly. It gives you an enrolment token, which works once and for one hour.', 'mailhouse' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mailhouse_central_connect" />
			<?php wp_nonce_field( 'mailhouse_central_connect' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'This site’s address', 'mailhouse' ); ?></th>
					<td><code><?php echo esc_html( home_url() ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><label for="mailhouse-central-url"><?php esc_html_e( 'Central address', 'mailhouse' ); ?></label></th>
					<td>
						<input type="url" class="regular-text" id="mailhouse-central-url" name="mailhouse_central_url" placeholder="https://" required />
						<p class="description"><?php esc_html_e( 'Where the dashboard is. It cannot be changed afterwards without connecting again.', 'mailhouse' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="mailhouse-central-token"><?php esc_html_e( 'Enrolment token', 'mailhouse' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="mailhouse-central-token" name="mailhouse_central_token" autocomplete="off" spellcheck="false" />
						<p class="description"><?php esc_html_e( 'Starts with mhe_. It is used once and not kept.', 'mailhouse' ); ?></p>
					</td>
				</tr>
			</table>
			<p class="submit">
				<?php submit_button( __( 'Connect', 'mailhouse' ), 'primary', 'mailhouse_central_go', false, Mailhouse_Central::disabled() ? array( 'disabled' => 'disabled' ) : array() ); ?>
				<?php submit_button( __( 'Only run the checks', 'mailhouse' ), 'secondary', 'mailhouse_central_check', false, Mailhouse_Central::disabled() ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * The state of a site that is connected, or was.
	 *
	 * @param array $state Connection state.
	 * @return void
	 */
	protected function render_connection( $state ) {
		$status = $state['status'];

		$words = array(
			'connected' => 'paused' === $state['centre_status']
				? __( 'Connected. The centre has paused this website: it is given no work, and keeps reporting in.', 'mailhouse' )
				: __( 'Connected.', 'mailhouse' ),
			'suspended' => Mailhouse_Central::suspension( $state['suspended_reason'] ),
			'gone'      => __( 'The centre says this website has been removed there. Nothing more is sent. Disconnect here to tidy up.', 'mailhouse' ),
			/* translators: 1: address registered, 2: address now. */
			'clone'     => sprintf( __( 'This site registered as %1$s and is now at %2$s, so it is treated as a copy: nothing is sent to the centre from here. If this is a staging copy, disconnect it; that affects only this copy. If the site has really moved, disconnect and connect again with a new token.', 'mailhouse' ), $state['registered_url'], home_url() ),
		);

		printf(
			'<div class="notice notice-%s inline"><p><strong>%s</strong></p></div>',
			'connected' === $status ? 'success' : 'warning',
			esc_html( $words[ $status ] )
		);

		// Connected before inbox and remote_campaigns were checked, say.
		if ( 'InnoDB' !== Mailhouse_Central_Identity::db_engine() ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s %s</p>%s</div>',
				esc_html__( 'Not every Mailhouse table uses InnoDB, which the connector relies on.', 'mailhouse' ),
				esc_html( self::engine_detail() ),
				$this->convert_form() // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
			);
		}

		if ( '' !== $state['last_error'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s %s</p></div>',
				esc_html__( 'The last attempt to reach the centre failed:', 'mailhouse' ),
				esc_html( $state['last_error'] )
			);
		}

		if ( '' !== $state['push_error'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s %s</p></div>',
				esc_html__( 'The last attempt to send this site’s changes failed:', 'mailhouse' ),
				esc_html( $state['push_error'] )
			);
		}

		if ( '' !== $state['command_error'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s %s</p></div>',
				esc_html__( 'Something the centre asked this site to do was not done:', 'mailhouse' ),
				esc_html( $state['command_error'] )
			);
		}

		if ( '' !== $state['needs_reconcile'] && 'requested' !== $state['needs_reconcile'] ) {
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html__( 'Some of this site’s changes did not reach the centre one by one. Nothing is lost here: this site’s list is about to be compared with the centre’s copy, which brings it up to date.', 'mailhouse' )
			);
		}

		$backfill = (array) $state['backfill'];
		$compare  = (array) $state['reconcile'];
		$last     = (array) $state['last_reconcile'];

		if ( $backfill && 'done' !== $backfill['phase'] ) {
			/* translators: %s: a subscriber id. */
			$copying = sprintf( __( 'under way: subscribers up to number %s have been sent', 'mailhouse' ), number_format_i18n( (int) $backfill['cursor'] ) );
		} else {
			$copying = $backfill && ! empty( $backfill['completed_at'] ) ? $this->when( (int) $backfill['completed_at'] ) : __( 'done', 'mailhouse' );
		}

		if ( $compare ) {
			/* translators: %s: number of subscribers. */
			$comparing = sprintf( __( 'under way: %s subscribers checked so far', 'mailhouse' ), number_format_i18n( (int) $compare['checked'] ) );
		} elseif ( '' !== $state['needs_reconcile'] || $state['want_reconcile'] ) {
			$comparing = __( 'about to start', 'mailhouse' );
		} elseif ( $state['last_reconcile_at'] && $last ) {
			$comparing = sprintf(
				/* translators: 1: a length of time ago, 2: subscribers checked, 3: subscribers sent again. */
				__( '%1$s: %2$s checked, %3$s sent again', 'mailhouse' ),
				$this->when( (int) $state['last_reconcile_at'] ),
				number_format_i18n( (int) $last['checked'] ),
				number_format_i18n( (int) $last['sent'] )
			);
		} else {
			$comparing = __( 'not yet', 'mailhouse' );
		}

		$waiting = Mailhouse_Central_Outbox::waiting();

		if ( ! Mailhouse_Central_Commands::accepting() ) {
			$changes = defined( 'MAILHOUSE_CENTRAL_READ_ONLY' ) && MAILHOUSE_CENTRAL_READ_ONLY
				? __( 'refused: switched off in wp-config.php (MAILHOUSE_CENTRAL_READ_ONLY)', 'mailhouse' )
				: __( 'refused', 'mailhouse' );
		} else {
			$dealt = Mailhouse_Central_Commands::counts();
			$total = $dealt['applied'] + $dealt['rejected'] + $dealt['failed'];

			$changes = 0 === $total
				? __( 'accepted; none asked for yet', 'mailhouse' )
				: sprintf(
					/* translators: 1: number carried out, 2: number refused, 3: number that failed. */
					__( 'accepted: %1$s carried out, %2$s refused, %3$s failed', 'mailhouse' ),
					number_format_i18n( $dealt['applied'] ),
					number_format_i18n( $dealt['rejected'] ),
					number_format_i18n( $dealt['failed'] )
				);
		}

		$rows = array(
			__( 'Central address', 'mailhouse' )        => $state['central_url'],
			__( 'This website’s id there', 'mailhouse' ) => $state['website_id'],
			__( 'Registered as', 'mailhouse' )          => $state['registered_url'],
			__( 'Connected', 'mailhouse' )              => $this->when( $state['registered_at'] ),
			__( 'Last report accepted', 'mailhouse' )   => $this->when( $state['last_heartbeat_at'] ),
			__( 'Changes waiting to be sent', 'mailhouse' ) => 0 === $waiting['depth']
				? __( 'none', 'mailhouse' )
				/* translators: 1: number of changes, 2: a length of time ago. */
				: sprintf( __( '%1$s, the oldest from %2$s', 'mailhouse' ), number_format_i18n( $waiting['depth'] ), $this->when( strtotime( $waiting['oldest'] . ' UTC' ) ) ),
			__( 'Changes last sent', 'mailhouse' )      => $this->when( $state['last_push_at'] ),
			__( 'First copy of the list', 'mailhouse' ) => $copying,
			__( 'Last compared', 'mailhouse' )          => $comparing,
			__( 'Changes asked for by the centre', 'mailhouse' ) => $changes,
			__( 'Email template sent to the centre', 'mailhouse' ) => '' !== (string) $state['template_error']
				/* translators: %s: what the centre said. */
				? sprintf( __( 'not kept: %s', 'mailhouse' ), $state['template_error'] )
				: $this->when( $state['template_published_at'] ),
			__( 'Newsletters sent for the centre', 'mailhouse' ) => $this->campaigns(),
			__( 'Campaigns to Central lists', 'mailhouse' ) => $this->lists_state(),
			__( 'What became of each message', 'mailhouse' ) => Mailhouse_Central_Delivery::summary(),
			/* translators: %s: key fingerprint. */
			__( 'This site’s key', 'mailhouse' )         => sprintf( __( '%s (the private half never leaves this site)', 'mailhouse' ), $state['key_id'] ),
		);

		echo '<table class="form-table" role="presentation">';

		foreach ( $rows as $label => $value ) {
			printf( '<tr><th scope="row">%s</th><td><code>%s</code></td></tr>', esc_html( $label ), esc_html( $value ) );
		}

		echo '</table>';

		if ( in_array( $status, array( 'connected', 'suspended' ), true ) && ! Mailhouse_Central::disabled() ) {
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1em">
				<input type="hidden" name="action" value="mailhouse_central_heartbeat" />
				<?php wp_nonce_field( 'mailhouse_central_heartbeat' ); ?>
				<?php submit_button( __( 'Report in now', 'mailhouse' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:1em">
				<input type="hidden" name="action" value="mailhouse_central_compare" />
				<?php wp_nonce_field( 'mailhouse_central_compare' ); ?>
				<?php submit_button( __( 'Compare with the centre', 'mailhouse' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
			<input type="hidden" name="action" value="mailhouse_central_disconnect" />
			<?php wp_nonce_field( 'mailhouse_central_disconnect' ); ?>
			<?php submit_button( __( 'Disconnect this site', 'mailhouse' ), 'delete', 'submit', false ); ?>
		</form>
		<p class="description" style="max-width:60em">
			<?php esc_html_e( 'Disconnecting removes this site’s key and stops everything the connector does. Subscribers, tags, campaigns and mail settings are not touched. The website’s history stays at the centre, and it can be connected again with a new token.', 'mailhouse' ); ?>
		</p>
		<?php
	}

	/**
	 * Whether this site sends to the centre's Central lists, in a line.
	 *
	 * @return string
	 */
	protected function lists_state() {
		if ( ! Mailhouse_Central_Lists::allowed() ) {
			return Mailhouse_Central_Lists::refused_in_config()
				? __( 'refused: switched off in wp-config.php (MAILHOUSE_CENTRAL_NO_LISTS)', 'mailhouse' )
				: __( 'refused by this site', 'mailhouse' );
		}

		if ( ! Mailhouse_Central_Commands::accepting() ) {
			return __( 'not offered: this site takes no requests from the centre', 'mailhouse' );
		}

		if ( ! Mailhouse_Central_Lists::lists_ready() ) {
			return __( 'not offered: this site’s tables are not ready for it yet', 'mailhouse' );
		}

		$held = Mailhouse_Central_Lists::held_count();

		return $held
			/* translators: %s: a number of people. */
			? sprintf( __( 'allowed; holding the details of %s people for campaigns not yet finished', 'mailhouse' ), number_format_i18n( $held ) )
			: __( 'allowed', 'mailhouse' );
	}

	/**
	 * The switch for campaigns to Central lists, with what it means.
	 *
	 * @return void
	 */
	protected function render_lists_switch() {
		$allowed = Mailhouse_Central_Lists::allowed();

		echo '<h3>' . esc_html__( 'Campaigns to Central lists', 'mailhouse' ) . '</h3>';
		echo '<p class="description" style="max-width:60em">' . esc_html__( 'Mailhouse Central keeps lists of people who are on no website’s list. It can send a campaign to one of them through this site: in this site’s template, from its campaign address, by its own mail setup. Those people do not become this site’s subscribers and get nothing else from it. Their link to unsubscribe is the centre’s, and this site keeps what it was given about them only until the campaign is over and reported. Anybody this site holds as unsubscribed or bounced is not written to.', 'mailhouse' ) . '</p>';

		if ( Mailhouse_Central_Lists::refused_in_config() ) {
			echo '<p>' . esc_html__( 'Turned off in wp-config.php (MAILHOUSE_CENTRAL_NO_LISTS).', 'mailhouse' ) . '</p>';

			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mailhouse_central_lists" />
			<input type="hidden" name="allow" value="<?php echo esc_attr( $allowed ? 'no' : 'yes' ); ?>" />
			<?php wp_nonce_field( 'mailhouse_central_lists' ); ?>
			<p>
				<strong><?php echo esc_html( $allowed ? __( 'Allowed.', 'mailhouse' ) : __( 'Refused.', 'mailhouse' ) ); ?></strong>
				<?php submit_button( $allowed ? __( 'Refuse campaigns to Central lists', 'mailhouse' ) : __( 'Allow campaigns to Central lists', 'mailhouse' ), 'secondary', 'submit', false ); ?>
			</p>
			<?php if ( $allowed ) : ?>
				<p class="description"><?php esc_html_e( 'Refusing calls off any such campaign this site holds and has not finished sending.', 'mailhouse' ); ?></p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * The campaigns the centre has handed to this site, in a line.
	 *
	 * @return string
	 */
	protected function campaigns() {
		$counts = Mailhouse_Central_Campaigns::counts();

		if ( ! $counts ) {
			return __( 'none', 'mailhouse' );
		}

		$labels = array(
			'preparing' => __( 'fetching recipients', 'mailhouse' ),
			'ready'     => __( 'ready, waiting for the time', 'mailhouse' ),
			'sending'   => __( 'being sent', 'mailhouse' ),
			'completed' => __( 'finished', 'mailhouse' ),
			'cancelled' => __( 'called off', 'mailhouse' ),
			'failed'    => __( 'not sent: could not be prepared', 'mailhouse' ),
		);
		$parts  = array();

		foreach ( $labels as $state => $label ) {
			if ( ! empty( $counts[ $state ] ) ) {
				$parts[] = number_format_i18n( $counts[ $state ] ) . ' ' . $label;
			}
		}

		// What became of each message is owed to the centre until it has heard.
		$owed = Mailhouse_Central_Campaigns::unreported();

		if ( $owed ) {
			/* translators: %s: a number of messages. */
			$parts[] = sprintf( __( 'the centre has yet to be told what became of %s messages', 'mailhouse' ), number_format_i18n( $owed ) );
		}

		return implode( '; ', $parts );
	}
}
