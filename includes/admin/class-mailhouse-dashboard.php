<?php
/**
 * The dashboard: how the list and the mail are doing over a period.
 *
 * One period, chosen at the top, scopes every figure, chart and list on the
 * page, and each headline figure is compared with the same length of time
 * just before it. What needs attention comes first, in one strip; the
 * shortcuts that used to fill the page sit at the bottom.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the dashboard.
 */
class Mailhouse_Dashboard {

	/**
	 * The period being shown.
	 *
	 * @var array
	 */
	protected $range;

	/**
	 * Print the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! mailhouse_can_manage() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only view.
		$this->range = Mailhouse_Stats::range( wp_unslash( $_GET ) );

		$range     = $this->range;
		$summary   = Mailhouse_Stats::summary( $range );
		$campaigns = Mailhouse_Stats::recent_campaigns( $range );

		?>
		<div class="wrap mailhouse" id="mailhouse-dashboard">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Mailhouse', 'mailhouse' ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . Mailhouse_Emails::POST_TYPE ) ); ?>"><?php esc_html_e( 'Write a newsletter', 'mailhouse' ); ?></a>
			<hr class="wp-header-end" />

			<?php $this->filters(); ?>
			<?php $this->health( $summary ); ?>
			<?php $this->figures( $summary ); ?>

			<div class="mailhouse-columns">
				<section class="mailhouse-panel" aria-labelledby="mailhouse-growth-title">
					<?php
					$growth = Mailhouse_Stats::subscriber_growth( $range );

					Mailhouse_Chart::line(
						array(
							'id'     => 'mailhouse-growth',
							'title'  => __( 'Subscriber growth', 'mailhouse' ),
							'labels' => $growth['labels'],
							'long'   => $growth['long'],
							'series' => array(
								'signups'       => array(
									'label'  => __( 'Signups', 'mailhouse' ),
									'values' => $growth['values']['signups'],
								),
								'confirmations' => array(
									'label'  => __( 'Confirmed', 'mailhouse' ),
									'values' => $growth['values']['confirmations'],
								),
								'unsubscribes'  => array(
									'label'  => __( 'Unsubscribed', 'mailhouse' ),
									'values' => $growth['values']['unsubscribes'],
								),
							),
						)
					);
					?>
				</section>

				<section class="mailhouse-panel" aria-labelledby="mailhouse-activity-title">
					<?php
					$activity = Mailhouse_Stats::email_activity( $range );
					$series   = array(
						'sent' => array(
							'label'  => __( 'Sent', 'mailhouse' ),
							'values' => $activity['values']['sent'],
						),
					);

					// A line of zeros for something nobody is counting would
					// say that nobody opened anything.
					if ( Mailhouse_Stats::tracking( 'opens' ) || array_sum( $activity['values']['opened'] ) ) {
						$series['opened'] = array(
							'label'  => __( 'Opened', 'mailhouse' ),
							'values' => $activity['values']['opened'],
						);
					}

					if ( Mailhouse_Stats::tracking( 'clicks' ) || array_sum( $activity['values']['clicked'] ) ) {
						$series['clicked'] = array(
							'label'  => __( 'Clicked', 'mailhouse' ),
							'values' => $activity['values']['clicked'],
						);
					}

					Mailhouse_Chart::line(
						array(
							'id'      => 'mailhouse-activity',
							'title'   => __( 'Email activity', 'mailhouse' ),
							'caption' => 3 === count( $series ) ? __( 'Opens and clicks are counted once per person per email, on the day they happened.', 'mailhouse' ) : self::tracking_off_text(),
							'labels'  => $activity['labels'],
							'long'    => $activity['long'],
							'series'  => $series,
						)
					);
					?>
				</section>
			</div>

			<?php $this->campaigns( $campaigns ); ?>

			<div class="mailhouse-columns mailhouse-columns--three">
				<?php $this->activity( $campaigns ); ?>
				<?php $this->sources(); ?>
				<?php $this->engaged(); ?>
			</div>

			<div class="mailhouse-columns">
				<section class="mailhouse-panel">
					<h2><?php esc_html_e( 'Send a test', 'mailhouse' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Sends a plain message through the configured transport and reports exactly what came back.', 'mailhouse' ); ?></p>
					<p class="mailhouse-inline-form">
						<label class="screen-reader-text" for="mailhouse-test"><?php esc_html_e( 'Send the test to', 'mailhouse' ); ?></label>
						<input type="email" id="mailhouse-test" class="regular-text" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" />
						<button type="button" class="button" id="mailhouse-send-test" data-nonce="<?php echo esc_attr( wp_create_nonce( 'mailhouse_test_email' ) ); ?>">
							<?php esc_html_e( 'Send test', 'mailhouse' ); ?>
						</button>
					</p>
					<div class="mailhouse-test-result" role="status"></div>
				</section>

				<section class="mailhouse-panel">
					<h2><?php esc_html_e( 'Add a form', 'mailhouse' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Paste this shortcode into any post, page or widget. There is a Newsletter form block too.', 'mailhouse' ); ?></p>
					<p><code>[mailhouse_form]</code></p>
					<p><code>[mailhouse_form title="Stay in touch" name="first" tags="weekly"]</code></p>
				</section>
			</div>
		</div>
		<?php
	}

	// ---- the period ------------------------------------------------------------------------

	/**
	 * The row of controls that picks the period.
	 *
	 * A plain GET form: the page it produces can be bookmarked and shared,
	 * and it works without the script, which only hides the custom dates
	 * until they are wanted.
	 *
	 * @return void
	 */
	protected function filters() {
		$range = $this->range;

		?>
		<form method="get" class="mailhouse-filters" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="mailhouse" />

			<p class="mailhouse-filters__field">
				<label for="mailhouse-range"><?php esc_html_e( 'Period', 'mailhouse' ); ?></label>
				<select id="mailhouse-range" name="range">
					<?php foreach ( Mailhouse_Stats::presets() as $days ) : ?>
						<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( $range['preset'], (string) $days ); ?>>
							<?php
							/* translators: %d: number of days. */
							echo esc_html( sprintf( _n( 'Last %d day', 'Last %d days', $days, 'mailhouse' ), $days ) );
							?>
						</option>
					<?php endforeach; ?>
					<option value="custom" <?php selected( $range['preset'], 'custom' ); ?>><?php esc_html_e( 'Custom dates', 'mailhouse' ); ?></option>
				</select>
			</p>

			<p class="mailhouse-filters__field mailhouse-filters__custom" data-for="mailhouse-range">
				<label for="mailhouse-from"><?php esc_html_e( 'From', 'mailhouse' ); ?></label>
				<input type="date" id="mailhouse-from" name="from" value="<?php echo esc_attr( $range['from'] ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" />
				<label for="mailhouse-to"><?php esc_html_e( 'To', 'mailhouse' ); ?></label>
				<input type="date" id="mailhouse-to" name="to" value="<?php echo esc_attr( $range['to'] ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>" />
			</p>

			<p class="mailhouse-filters__field">
				<label for="mailhouse-group"><?php esc_html_e( 'Group by', 'mailhouse' ); ?></label>
				<select id="mailhouse-group" name="group">
					<?php foreach ( Mailhouse_Stats::groups() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $range['group'], $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>

			<p class="mailhouse-filters__field">
				<input type="hidden" name="compare" value="0" />
				<input type="checkbox" id="mailhouse-compare" name="compare" value="1" <?php checked( $range['compare'] ); ?> />
				<label for="mailhouse-compare"><?php esc_html_e( 'Compare with the period before', 'mailhouse' ); ?></label>
			</p>

			<p class="mailhouse-filters__field">
				<button type="submit" class="button"><?php esc_html_e( 'Apply', 'mailhouse' ); ?></button>
			</p>
		</form>

		<p class="mailhouse-period" role="status">
			<?php
			echo esc_html( Mailhouse_Stats::range_label( $range ) );

			if ( 'custom' !== $range['preset'] ) {
				echo ' &middot; ' . esc_html(
					sprintf(
						/* translators: 1: first day, 2: last day. */
						__( '%1$s to %2$s', 'mailhouse' ),
						wp_date( get_option( 'date_format' ), $range['start']->getTimestamp() ),
						wp_date( get_option( 'date_format' ), $range['end']->modify( '-1 day' )->getTimestamp() )
					)
				);
			}

			if ( $range['adjusted'] ) {
				echo ' &middot; ' . esc_html(
					sprintf(
						/* translators: %s: day, week or month, lower case. */
						__( 'Grouped by %s: one point a day would be too many to read.', 'mailhouse' ),
						'week' === $range['group'] ? __( 'week', 'mailhouse' ) : __( 'month', 'mailhouse' )
					)
				);
			}
			?>
		</p>
		<?php
	}

	// ---- what needs attention --------------------------------------------------------------

	/**
	 * Delivery health and the queue, worst first.
	 *
	 * @param array $summary From Mailhouse_Stats::summary().
	 * @return void
	 */
	protected function health( $summary ) {
		$items = self::health_items( $this->range, $summary );

		?>
		<section class="mailhouse-health" aria-labelledby="mailhouse-health-title">
			<h2 id="mailhouse-health-title" class="screen-reader-text"><?php esc_html_e( 'Delivery health and queue', 'mailhouse' ); ?></h2>
			<ul>
				<?php foreach ( $items as $item ) : ?>
					<li class="mailhouse-health__item is-<?php echo esc_attr( $item['level'] ); ?>">
						<span class="dashicons <?php echo esc_attr( self::level_icon( $item['level'] ) ); ?>" aria-hidden="true"></span>
						<span class="screen-reader-text"><?php echo esc_html( self::level_label( $item['level'] ) ); ?>:</span>
						<span><?php echo esc_html( $item['text'] ); ?></span>
						<?php if ( ! empty( $item['link'] ) ) : ?>
							<a href="<?php echo esc_url( $item['link'][1] ); ?>"><?php echo esc_html( $item['link'][0] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Everything the health strip says, worst first.
	 *
	 * @param array $range   A range().
	 * @param array $summary From Mailhouse_Stats::summary().
	 * @return array[] Each: level (error, warning, info, ok), text, link (label, url) or null.
	 */
	public static function health_items( $range, $summary ) {
		$items    = array();
		$provider = Mailhouse_Mailer::provider();
		$log      = Mailhouse_Stats::delivery( $range );
		$pending  = Mailhouse_Queue::pending_count();
		$next     = wp_next_scheduled( 'mailhouse_process_queue' );
		$sent     = (int) $summary['current']['sent'];

		if ( ! Mailhouse_Mailer::is_ready() || 'php' === mailhouse_option( 'mailer' ) ) {
			$items[] = array(
				'level' => 'warning',
				'text'  => __( 'Mail goes out through PHP mail(), which most inboxes distrust.', 'mailhouse' ),
				'link'  => array( __( 'Set up a transport', 'mailhouse' ), mailhouse_admin_url( 'settings' ) ),
			);
		} else {
			$items[] = array(
				'level' => 'ok',
				/* translators: %s: transport name. */
				'text'  => sprintf( __( 'Sending through %s.', 'mailhouse' ), $provider ? $provider->label() : '-' ),
				'link'  => null,
			);
		}

		foreach ( Mailhouse_Webhooks::missing_signing_keys() as $missing ) {
			$items[] = array(
				'level' => $missing['refused_at'] ? 'error' : 'warning',
				/* translators: 1: provider name, 2: what is missing, e.g. "signing key". */
				'text'  => sprintf( __( 'Bounce reports from %1$s are turned away until its %2$s is set.', 'mailhouse' ), $missing['label'], $missing['noun'] ),
				'link'  => array( sprintf( /* translators: what is missing, e.g. "signing key". */ __( 'Set the %s', 'mailhouse' ), $missing['noun'] ), mailhouse_admin_url( 'settings', array( 'tab' => 'log' ) ) ),
			);
		}

		$attempts = $log['sent'] + $log['failed'];

		if ( $log['failed'] > 0 ) {
			$items[] = array(
				'level' => $log['failed'] / max( 1, $attempts ) > 0.05 ? 'error' : 'warning',
				'text'  => sprintf(
					/* translators: 1: number failed, 2: number attempted. */
					_n( '%1$s of %2$s emails failed to send in this period.', '%1$s of %2$s emails failed to send in this period.', $log['failed'], 'mailhouse' ),
					number_format_i18n( $log['failed'] ),
					number_format_i18n( $attempts )
				),
				'link'  => array( __( 'See the failures', 'mailhouse' ), mailhouse_admin_url( 'log', array( 'status' => 'failed' ) ) ),
			);
		} elseif ( $attempts > 0 ) {
			$items[] = array(
				'level' => 'ok',
				/* translators: %s: number of emails. */
				'text'  => sprintf( _n( 'The transport accepted the %s email sent in this period.', 'The transport accepted all %s emails sent in this period.', $attempts, 'mailhouse' ), number_format_i18n( $attempts ) ),
				'link'  => null,
			);
		}

		// Mailbox providers start filtering a sender whose bounces pass a
		// couple of percent of what it sends.
		$bounces = (int) $summary['current']['bounces'];

		if ( $sent >= 50 && $bounces / $sent > 0.02 ) {
			$items[] = array(
				'level' => 'warning',
				'text'  => sprintf(
					/* translators: %s: percentage. */
					__( '%s%% of the addresses sent to in this period bounced. Above 2%%, inboxes start treating the mail with suspicion.', 'mailhouse' ),
					number_format_i18n( 100 * $bounces / $sent, 1 )
				),
				'link'  => array( __( 'See who', 'mailhouse' ), mailhouse_admin_url( 'subscribers', array( 'status' => 'bounced' ) ) ),
			);
		}

		if ( $pending > 0 && ! $next ) {
			$items[] = array(
				'level' => 'error',
				/* translators: %s: number of emails. */
				'text'  => sprintf( _n( '%s email is waiting, and no queue run is scheduled.', '%s emails are waiting, and no queue run is scheduled.', $pending, 'mailhouse' ), number_format_i18n( $pending ) ),
				'link'  => array( __( 'Check the status', 'mailhouse' ), mailhouse_admin_url( 'settings', array( 'tab' => 'tools' ) ) . '#mailhouse-status' ),
			);
		} elseif ( $pending > 0 ) {
			$items[] = array(
				'level' => 'info',
				'text'  => sprintf(
					/* translators: 1: number of emails, 2: relative time. */
					_n( '%1$s email waiting to send. Next run in %2$s.', '%1$s emails waiting to send. Next run in %2$s.', $pending, 'mailhouse' ),
					number_format_i18n( $pending ),
					human_time_diff( time(), max( time(), (int) $next ) )
				),
				'link'  => array( __( 'Emails', 'mailhouse' ), admin_url( 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE ) ),
			);
		} else {
			$items[] = array(
				'level' => 'ok',
				'text'  => __( 'Nothing waiting in the queue.', 'mailhouse' ),
				'link'  => null,
			);
		}

		if ( ! Mailhouse_Stats::tracking( 'opens' ) || ! Mailhouse_Stats::tracking( 'clicks' ) ) {
			$items[] = array(
				'level' => 'info',
				'text'  => Mailhouse_Stats::tracking( 'opens' ) || Mailhouse_Stats::tracking( 'clicks' )
					? ( Mailhouse_Stats::tracking( 'opens' ) ? __( 'Click tracking is off.', 'mailhouse' ) : __( 'Open tracking is off.', 'mailhouse' ) )
					: __( 'Open and click tracking are off, so there are no open or click rates.', 'mailhouse' ),
				'link'  => array( __( 'Tracking settings', 'mailhouse' ), self::tracking_url() ),
			);
		}

		$order = array(
			'error'   => 0,
			'warning' => 1,
			'info'    => 2,
			'ok'      => 3,
		);

		// Stable: within a level, the order above.
		$position = array_flip( array_keys( $items ) );

		uksort(
			$items,
			static function ( $a, $b ) use ( $items, $order, $position ) {
				$by_level = $order[ $items[ $a ]['level'] ] - $order[ $items[ $b ]['level'] ];

				return $by_level ? $by_level : $position[ $a ] - $position[ $b ];
			}
		);

		return array_values( $items );
	}

	/**
	 * The icon for a level.
	 *
	 * @param string $level error, warning, info or ok.
	 * @return string
	 */
	protected static function level_icon( $level ) {
		$icons = array(
			'error'   => 'dashicons-dismiss',
			'warning' => 'dashicons-warning',
			'info'    => 'dashicons-info-outline',
			'ok'      => 'dashicons-yes-alt',
		);

		return isset( $icons[ $level ] ) ? $icons[ $level ] : 'dashicons-info-outline';
	}

	/**
	 * A level in words, for screen readers.
	 *
	 * @param string $level error, warning, info or ok.
	 * @return string
	 */
	protected static function level_label( $level ) {
		$labels = array(
			'error'   => __( 'Needs attention', 'mailhouse' ),
			'warning' => __( 'Warning', 'mailhouse' ),
			'info'    => __( 'Note', 'mailhouse' ),
			'ok'      => __( 'Fine', 'mailhouse' ),
		);

		return isset( $labels[ $level ] ) ? $labels[ $level ] : '';
	}

	// ---- the figures -----------------------------------------------------------------------

	/**
	 * The row of headline figures.
	 *
	 * @param array $summary From Mailhouse_Stats::summary().
	 * @return void
	 */
	protected function figures( $summary ) {
		$now  = $summary['current'];
		$then = $summary['previous'];

		$opens  = Mailhouse_Stats::tracking( 'opens' );
		$clicks = Mailhouse_Stats::tracking( 'clicks' );

		$open_rate  = Mailhouse_Stats::rate( $now['opened'], $now['sent'], $opens );
		$click_rate = Mailhouse_Stats::rate( $now['clicked'], $now['sent'], $clicks );

		?>
		<section aria-labelledby="mailhouse-figures-title">
			<h2 id="mailhouse-figures-title" class="screen-reader-text"><?php esc_html_e( 'Headline figures', 'mailhouse' ); ?></h2>
			<div class="mailhouse-cards mailhouse-figures">
				<?php
				$this->figure(
					__( 'Active subscribers', 'mailhouse' ),
					number_format_i18n( $summary['active'] ),
					sprintf(
						/* translators: %s: signed number, e.g. +12. */
						__( '%s net in this period', 'mailhouse' ),
						self::signed( $now['net'] )
					),
					$then ? self::delta( $now['net'], $then['net'], true, 'net' ) : '',
					mailhouse_admin_url( 'subscribers', array( 'status' => 'subscribed' ) )
				);

				$this->figure(
					__( 'Emails sent', 'mailhouse' ),
					number_format_i18n( $now['sent'] ),
					__( 'Newsletters and automated emails', 'mailhouse' ),
					$then ? self::delta( $now['sent'], $then['sent'], true ) : ''
				);

				$this->figure(
					__( 'Open rate', 'mailhouse' ),
					null === $open_rate ? '' : self::percent( $open_rate ),
					null === $open_rate
						? ( $now['sent'] ? '' : __( 'Nothing sent in this period', 'mailhouse' ) )
						: sprintf(
							/* translators: %s: number of emails opened. */
							_n( '%s email opened', '%s emails opened', $now['opened'], 'mailhouse' ),
							number_format_i18n( $now['opened'] )
						),
					$then && null !== $open_rate ? self::delta( $open_rate, Mailhouse_Stats::rate( $then['opened'], $then['sent'], $opens ), true, 'points' ) : '',
					'',
					null === $open_rate && $now['sent'] && ! $opens
				);

				$this->figure(
					__( 'Click rate', 'mailhouse' ),
					null === $click_rate ? '' : self::percent( $click_rate ),
					null === $click_rate
						? ( $now['sent'] ? '' : __( 'Nothing sent in this period', 'mailhouse' ) )
						: sprintf(
							/* translators: %s: number of emails clicked. */
							_n( '%s email clicked', '%s emails clicked', $now['clicked'], 'mailhouse' ),
							number_format_i18n( $now['clicked'] )
						),
					$then && null !== $click_rate ? self::delta( $click_rate, Mailhouse_Stats::rate( $then['clicked'], $then['sent'], $clicks ), true, 'points' ) : '',
					'',
					null === $click_rate && $now['sent'] && ! $clicks
				);

				$this->figure(
					__( 'Unsubscribes', 'mailhouse' ),
					number_format_i18n( $now['unsubscribes'] ),
					$now['sent'] && $now['unsubscribes']
						? sprintf(
							/* translators: %s: percentage. */
							__( '%s of emails sent', 'mailhouse' ),
							self::percent( round( 100 * $now['unsubscribes'] / $now['sent'], 2 ) )
						)
						: '',
					$then ? self::delta( $now['unsubscribes'], $then['unsubscribes'], false ) : '',
					mailhouse_admin_url( 'subscribers', array( 'status' => 'unsubscribed' ) )
				);

				$this->figure(
					__( 'Bounces', 'mailhouse' ),
					number_format_i18n( $now['bounces'] ),
					__( 'Addresses retired as undeliverable', 'mailhouse' ),
					$then ? self::delta( $now['bounces'], $then['bounces'], false ) : '',
					mailhouse_admin_url( 'subscribers', array( 'status' => 'bounced' ) )
				);
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * One headline figure.
	 *
	 * @param string $label        What it is.
	 * @param string $value        The figure, formatted.
	 * @param string $detail       One line under it.
	 * @param string $delta        HTML from delta(), already escaped.
	 * @param string $link         Where it leads, optional.
	 * @param bool   $tracking_off Show "tracking is off" instead of a figure.
	 * @return void
	 */
	protected function figure( $label, $value, $detail, $delta, $link = '', $tracking_off = false ) {
		?>
		<div class="mailhouse-card mailhouse-figure-card">
			<h3><?php echo esc_html( $label ); ?></h3>
			<?php if ( $tracking_off ) : ?>
				<p class="mailhouse-figure mailhouse-figure--off"><?php esc_html_e( 'Tracking is off', 'mailhouse' ); ?></p>
				<p class="description"><a href="<?php echo esc_url( self::tracking_url() ); ?>"><?php esc_html_e( 'Tracking settings', 'mailhouse' ); ?></a></p>
			<?php else : ?>
				<p class="mailhouse-figure">
					<?php if ( $link ) : ?>
						<a href="<?php echo esc_url( $link ); ?>"><?php echo esc_html( '' !== $value ? $value : '—' ); ?></a>
					<?php else : ?>
						<?php echo esc_html( '' !== $value ? $value : '—' ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $delta ) : ?>
					<p class="mailhouse-delta-line"><?php echo $delta; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts in delta(). ?></p>
				<?php endif; ?>
				<?php if ( '' !== $detail ) : ?>
					<p class="description"><?php echo esc_html( $detail ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * How a figure moved since the period before, in words and an arrow.
	 *
	 * The colour says whether the move is good news -- fewer unsubscribes is
	 * -- and the words say which way it went, so neither leans on the other.
	 *
	 * @param float      $now        This period.
	 * @param float|null $then       The period before. Null when unknown.
	 * @param bool       $up_is_good Whether a rise is good news.
	 * @param string     $kind       count, points (for a rate) or net (a signed count).
	 * @return string HTML.
	 */
	public static function delta( $now, $then, $up_is_good, $kind = 'count' ) {
		if ( null === $then ) {
			return '';
		}

		$diff = $now - $then;

		if ( abs( $diff ) < 0.05 ) {
			return '<span class="mailhouse-delta is-flat">' . esc_html__( 'No change from the period before', 'mailhouse' ) . '</span>';
		}

		$up    = $diff > 0;
		$class = $up === (bool) $up_is_good ? 'is-good' : 'is-bad';
		$arrow = $up ? '&#9650;' : '&#9660;';

		if ( 'points' === $kind ) {
			/* translators: %s: signed number of percentage points, e.g. +1.5. */
			$text = sprintf( __( '%s points on the period before', 'mailhouse' ), self::signed( round( $diff, 1 ) ) );
		} elseif ( 'net' === $kind || 0.0 === (float) $then ) {
			/* translators: %s: the figure for the period before. */
			$text = sprintf( __( 'was %s the period before', 'mailhouse' ), 'net' === $kind ? self::signed( $then ) : number_format_i18n( $then ) );
		} else {
			/* translators: %s: signed percentage, e.g. +12%. */
			$text = sprintf( __( '%s on the period before', 'mailhouse' ), self::signed( round( 100 * $diff / abs( $then ) ) ) . '%' );
		}

		return sprintf(
			'<span class="mailhouse-delta %1$s"><span aria-hidden="true">%2$s</span> <span class="screen-reader-text">%3$s</span>%4$s</span>',
			esc_attr( $class ),
			$arrow,
			esc_html( $up ? __( 'Up:', 'mailhouse' ) : __( 'Down:', 'mailhouse' ) ),
			esc_html( $text )
		);
	}

	/**
	 * A number with its sign: +12, -3, 0.
	 *
	 * @param float $number Number.
	 * @return string
	 */
	public static function signed( $number ) {
		$decimals = floor( $number ) == $number ? 0 : 1; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual

		return ( $number > 0 ? '+' : ( $number < 0 ? '−' : '' ) ) . number_format_i18n( abs( $number ), $decimals );
	}

	/**
	 * A percentage for display.
	 *
	 * @param float $value 0 to 100.
	 * @return string
	 */
	public static function percent( $value ) {
		$decimals = $value > 0 && $value < 10 && floor( $value ) != $value ? 1 : 0; // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual

		return number_format_i18n( $value, $value < 1 && $value > 0 ? 2 : $decimals ) . '%';
	}

	/**
	 * Where open and click tracking are switched on.
	 *
	 * @return string
	 */
	public static function tracking_url() {
		return mailhouse_admin_url( 'settings', array( 'tab' => 'newsletter' ) ) . '#mailhouse-track_opens';
	}

	/**
	 * What to say where tracking would have given a figure.
	 *
	 * @return string
	 */
	public static function tracking_off_text() {
		if ( ! Mailhouse_Stats::tracking( 'opens' ) && ! Mailhouse_Stats::tracking( 'clicks' ) ) {
			return __( 'Open and click tracking are off, so only sends are shown.', 'mailhouse' );
		}

		return Mailhouse_Stats::tracking( 'opens' ) ? __( 'Click tracking is off, so clicks are not shown.', 'mailhouse' ) : __( 'Open tracking is off, so opens are not shown.', 'mailhouse' );
	}

	/**
	 * A rate for a table cell: the percentage, or "Tracking off" with a
	 * link to the setting. Never 0% for something nobody counted.
	 *
	 * @param int  $part    Opened or clicked.
	 * @param int  $whole   Sent.
	 * @param bool $tracked Whether it is being counted.
	 * @return string HTML.
	 */
	public static function rate_cell( $part, $whole, $tracked ) {
		$rate = Mailhouse_Stats::rate( $part, $whole, $tracked );

		if ( null !== $rate ) {
			return esc_html( self::percent( $rate ) ) . ' <span class="mailhouse-muted">(' . esc_html( number_format_i18n( $part ) ) . ')</span>';
		}

		if ( $whole > 0 ) {
			return '<a href="' . esc_url( self::tracking_url() ) . '">' . esc_html__( 'Tracking off', 'mailhouse' ) . '</a>';
		}

		return '&mdash;';
	}

	// ---- the lists -------------------------------------------------------------------------

	/**
	 * The newsletters sent in the period.
	 *
	 * @param array[] $campaigns From Mailhouse_Stats::recent_campaigns().
	 * @return void
	 */
	protected function campaigns( $campaigns ) {
		$opens  = Mailhouse_Stats::tracking( 'opens' );
		$clicks = Mailhouse_Stats::tracking( 'clicks' );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-campaigns-title">
			<h2 id="mailhouse-campaigns-title"><?php esc_html_e( 'Recent newsletters', 'mailhouse' ); ?></h2>
			<?php if ( $campaigns ) : ?>
				<div class="mailhouse-table-scroll">
					<table class="widefat striped mailhouse-stats-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Newsletter', 'mailhouse' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Sent on', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Sent', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Open rate', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Click rate', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Unsubscribes', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'Bounces', 'mailhouse' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $campaigns as $campaign ) : ?>
								<tr>
									<th scope="row">
										<a href="<?php echo esc_url( Mailhouse_Report_Screen::url( $campaign['id'] ) ); ?>"><?php echo esc_html( get_the_title( $campaign['post'] ) ); ?></a>
										<?php if ( $campaign['pending'] ) : ?>
											<span class="mailhouse-status mailhouse-status--pending"><?php echo esc_html( Mailhouse_Emails::status_label( $campaign['post'] ) ); ?></span>
										<?php endif; ?>
									</th>
									<td><?php echo esc_html( mailhouse_date( $campaign['first'] ) ); ?></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $campaign['sent'] ) ); ?></td>
									<td class="num"><?php echo self::rate_cell( $campaign['opened'], $campaign['sent'], $opens ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rate_cell(). ?></td>
									<td class="num"><?php echo self::rate_cell( $campaign['clicked'], $campaign['sent'], $clicks ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rate_cell(). ?></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $campaign['unsubscribed'] ) ); ?></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $campaign['bounced'] ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php else : ?>
				<p><?php esc_html_e( 'No newsletter went out in this period.', 'mailhouse' ); ?></p>
			<?php endif; ?>
			<p>
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE . '&mailhouse_view=newsletters' ) ); ?>"><?php esc_html_e( 'All newsletters', 'mailhouse' ); ?></a>
			</p>
		</section>
		<?php
	}

	/**
	 * What happened lately.
	 *
	 * @param array[] $campaigns From Mailhouse_Stats::recent_campaigns().
	 * @return void
	 */
	protected function activity( $campaigns ) {
		$events = Mailhouse_Stats::activity( $this->range, $campaigns );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-recent-title">
			<h2 id="mailhouse-recent-title"><?php esc_html_e( 'Recent activity', 'mailhouse' ); ?></h2>
			<?php if ( $events ) : ?>
				<ul class="mailhouse-feed">
					<?php foreach ( $events as $event ) : ?>
						<li class="mailhouse-feed__item is-<?php echo esc_attr( $event['type'] ); ?>">
							<span class="mailhouse-feed__text"><?php echo self::event_text( $event ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in event_text(). ?></span>
							<time class="mailhouse-muted" datetime="<?php echo esc_attr( gmdate( 'c', strtotime( $event['at'] . ' UTC' ) ) ); ?>" title="<?php echo esc_attr( mailhouse_date( $event['at'] ) ); ?>">
								<?php
								/* translators: %s: how long ago, e.g. 3 hours. */
								echo esc_html( sprintf( __( '%s ago', 'mailhouse' ), human_time_diff( strtotime( $event['at'] . ' UTC' ) ) ) );
								?>
							</time>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p><?php esc_html_e( 'Nothing happened in this period.', 'mailhouse' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * One line of the activity feed.
	 *
	 * @param array $event From Mailhouse_Stats::activity().
	 * @return string HTML.
	 */
	protected static function event_text( $event ) {
		if ( 'campaign' === $event['type'] ) {
			return sprintf(
				/* translators: 1: newsletter title, 2: number of people. */
				esc_html__( '%1$s went to %2$s people', 'mailhouse' ),
				'<a href="' . esc_url( Mailhouse_Report_Screen::url( $event['id'] ) ) . '">' . esc_html( $event['title'] ) . '</a>',
				esc_html( number_format_i18n( $event['sent'] ) )
			);
		}

		$who = '<a href="' . esc_url( mailhouse_admin_url( 'subscribers', array( 'action' => 'edit', 'id' => $event['id'] ) ) ) . '">' . esc_html( $event['email'] ) . '</a>';

		switch ( $event['type'] ) {
			case 'signup':
				/* translators: 1: email address, 2: where they signed up. */
				return sprintf( esc_html__( '%1$s signed up (%2$s)', 'mailhouse' ), $who, esc_html( Mailhouse_Stats::source_label( $event['source'] ) ) );

			case 'confirmed':
				/* translators: %s: email address. */
				return sprintf( esc_html__( '%s confirmed', 'mailhouse' ), $who );

			case 'unsubscribed':
				/* translators: %s: email address. */
				return sprintf( esc_html__( '%s unsubscribed', 'mailhouse' ), $who );

			case 'bounced':
				/* translators: %s: email address. */
				return sprintf( esc_html__( '%s bounced and was taken off the list', 'mailhouse' ), $who );
		}

		return $who;
	}

	/**
	 * Where the period's signups came from.
	 *
	 * @return void
	 */
	protected function sources() {
		$sources = Mailhouse_Stats::sources( $this->range );
		$total   = array_sum( wp_list_pluck( $sources, 'count' ) );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-sources-title">
			<h2 id="mailhouse-sources-title"><?php esc_html_e( 'Top signup sources', 'mailhouse' ); ?></h2>
			<?php if ( $sources ) : ?>
				<table class="mailhouse-bars">
					<thead class="screen-reader-text">
						<tr>
							<th scope="col"><?php esc_html_e( 'Source', 'mailhouse' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Signups', 'mailhouse' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $sources as $source ) : ?>
							<?php $share = $total ? round( 100 * $source['count'] / $total ) : 0; ?>
							<tr>
								<th scope="row">
									<?php echo esc_html( $source['label'] ); ?>
									<span class="mailhouse-bar" aria-hidden="true"><span style="width:<?php echo esc_attr( (string) max( 1, $share ) ); ?>%"></span></span>
								</th>
								<td class="num">
									<?php echo esc_html( number_format_i18n( $source['count'] ) ); ?>
									<span class="mailhouse-muted"><?php echo esc_html( $share . '%' ); ?></span>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p><?php esc_html_e( 'Nobody signed up in this period.', 'mailhouse' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The people who opened and clicked most in the period.
	 *
	 * @return void
	 */
	protected function engaged() {
		$tracked = Mailhouse_Stats::tracking( 'opens' ) || Mailhouse_Stats::tracking( 'clicks' );
		$people  = Mailhouse_Stats::engaged( $this->range );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-engaged-title">
			<h2 id="mailhouse-engaged-title"><?php esc_html_e( 'Most engaged subscribers', 'mailhouse' ); ?></h2>
			<?php if ( $people ) : ?>
				<table class="mailhouse-compact-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Subscriber', 'mailhouse' ); ?></th>
							<th scope="col" class="num"><?php esc_html_e( 'Opened', 'mailhouse' ); ?></th>
							<th scope="col" class="num"><?php esc_html_e( 'Clicked', 'mailhouse' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $people as $person ) : ?>
							<tr>
								<th scope="row"><a href="<?php echo esc_url( mailhouse_admin_url( 'subscribers', array( 'action' => 'edit', 'id' => $person['id'] ) ) ); ?>"><?php echo esc_html( '' !== $person['name'] ? $person['name'] : $person['email'] ); ?></a></th>
								<td class="num"><?php echo esc_html( number_format_i18n( $person['opened'] ) ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $person['clicked'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Emails opened and clicked in this period, once per email.', 'mailhouse' ); ?></p>
			<?php elseif ( ! $tracked ) : ?>
				<p><?php esc_html_e( 'Tracking is off, so there is no record of who opens or clicks.', 'mailhouse' ); ?></p>
				<p><a href="<?php echo esc_url( self::tracking_url() ); ?>"><?php esc_html_e( 'Tracking settings', 'mailhouse' ); ?></a></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Nobody opened or clicked an email in this period.', 'mailhouse' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
	}
}
