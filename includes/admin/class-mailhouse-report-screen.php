<?php
/**
 * One email's report: its totals, when people opened and clicked it, and
 * who did what.
 *
 * Reached from the dashboard, the Emails list and a subscriber's history.
 * It has no menu item of its own: in the menu it belongs to Emails.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints an email's report.
 */
class Mailhouse_Report_Screen {

	/**
	 * The page slug.
	 */
	const PAGE = 'mailhouse-report';

	/**
	 * The address of an email's report.
	 *
	 * @param int   $email_id Email id.
	 * @param array $args     Extra query arguments.
	 * @return string
	 */
	public static function url( $email_id, $args = array() ) {
		return mailhouse_admin_url( 'report', array_merge( array( 'email' => (int) $email_id ), $args ) );
	}

	/**
	 * Print the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! mailhouse_can_manage() ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only view.
		$id     = isset( $_GET['email'] ) ? absint( $_GET['email'] ) : 0;
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'opened';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$round  = isset( $_GET['round'] ) ? absint( $_GET['round'] ) : 0;
		$notice = Mailhouse_Resend::notice(
			array(
				'resend' => isset( $_GET['resend'] ) ? sanitize_key( wp_unslash( $_GET['resend'] ) ) : '',
				'queued' => isset( $_GET['queued'] ) ? absint( $_GET['queued'] ) : 0,
				'why'    => isset( $_GET['why'] ) ? sanitize_key( wp_unslash( $_GET['why'] ) ) : '',
			)
		);
		// phpcs:enable

		$post = $id ? get_post( $id ) : null;

		if ( ! $post || Mailhouse_Emails::POST_TYPE !== $post->post_type ) {
			?>
			<div class="wrap mailhouse">
				<h1><?php esc_html_e( 'Email report', 'mailhouse' ); ?></h1>
				<p><?php esc_html_e( 'That email does not exist.', 'mailhouse' ); ?></p>
				<p><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE ) ); ?>"><?php esc_html_e( 'Back to Emails', 'mailhouse' ); ?></a></p>
			</div>
			<?php
			return;
		}

		$rounds = Mailhouse_Resend::rounds( $id );
		$round  = in_array( $round, $rounds, true ) ? $round : 0;
		$stats  = Mailhouse_Stats::campaign( $id, true, $round );
		$types  = Mailhouse_Emails::types();
		$type   = Mailhouse_Emails::type( $post );
		$opens  = Mailhouse_Stats::tracking( 'opens' );
		$clicks = Mailhouse_Stats::tracking( 'clicks' );
		$views  = Mailhouse_Stats::recipient_views();
		$view   = isset( $views[ $view ] ) ? $view : 'opened';

		?>
		<div class="wrap mailhouse" id="mailhouse-report">
			<p class="mailhouse-breadcrumb">
				<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Mailhouse_Emails::POST_TYPE ) ); ?>"><?php esc_html_e( 'Emails', 'mailhouse' ); ?></a>
				<span aria-hidden="true">/</span>
				<?php esc_html_e( 'Report', 'mailhouse' ); ?>
			</p>
			<h1 class="wp-heading-inline"><?php echo esc_html( get_the_title( $post ) ); ?></h1>
			<a class="page-title-action" href="<?php echo esc_url( (string) get_edit_post_link( $id ) ); ?>"><?php esc_html_e( 'Edit email', 'mailhouse' ); ?></a>
			<hr class="wp-header-end" />

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> inline"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<?php $this->rounds( $id, $rounds, $round ); ?>

			<p class="mailhouse-report__meta">
				<?php
				$parts = array(
					isset( $types[ $type ] ) ? $types[ $type ]['label'] : $type,
					Mailhouse_Emails::status_label( $post ),
				);

				if ( '' !== $stats['first'] ) {
					$parts[] = $stats['first'] === $stats['last'] || 'newsletter' !== $type
						? sprintf(
							/* translators: %s: date. */
							__( 'First sent %s', 'mailhouse' ),
							mailhouse_date( $stats['first'] )
						)
						: sprintf(
							/* translators: 1: date, 2: date. */
							__( 'Sent %1$s to %2$s', 'mailhouse' ),
							mailhouse_date( $stats['first'] ),
							mailhouse_date( $stats['last'] )
						);
				}

				echo esc_html( implode( ' · ', $parts ) );
				?>
			</p>

			<?php if ( ! $stats['total'] ) : ?>
				<div class="mailhouse-panel">
					<p><?php esc_html_e( 'This email has not been sent to anybody yet, so there is nothing to report.', 'mailhouse' ); ?></p>
				</div>
				<?php $this->resend( $post ); ?>
				</div>
				<?php
				return;
			endif;
			?>

			<?php $this->totals( $stats, $opens, $clicks ); ?>

			<section class="mailhouse-panel" aria-labelledby="mailhouse-timeline-title">
				<?php
				$timeline = Mailhouse_Stats::campaign_timeline( $id, $stats );
				$series   = array();

				if ( $timeline && ( $opens || $stats['opened'] ) ) {
					$series['opened'] = array(
						'label'  => __( 'First opens', 'mailhouse' ),
						'values' => $timeline['values']['opened'],
					);
				}

				if ( $timeline && ( $clicks || $stats['clicked'] ) ) {
					$series['clicked'] = array(
						'label'  => __( 'First clicks', 'mailhouse' ),
						'values' => $timeline['values']['clicked'],
					);
				}

				if ( $series ) {
					Mailhouse_Chart::line(
						array(
							'id'      => 'mailhouse-timeline',
							'title'   => __( 'Opens and clicks over time', 'mailhouse' ),
							'caption' => __( 'When each person first opened and first clicked, so a reader who comes back counts once.', 'mailhouse' ),
							'labels'  => $timeline['labels'],
							'long'    => $timeline['long'],
							'series'  => $series,
						)
					);
				} else {
					?>
					<h3 id="mailhouse-timeline-title" class="mailhouse-chart__title"><?php esc_html_e( 'Opens and clicks over time', 'mailhouse' ); ?></h3>
					<p>
						<?php esc_html_e( 'Tracking is off, so there is no record of when people opened or clicked.', 'mailhouse' ); ?>
						<a href="<?php echo esc_url( Mailhouse_Dashboard::tracking_url() ); ?>"><?php esc_html_e( 'Tracking settings', 'mailhouse' ); ?></a>
					</p>
					<?php
				}
				?>
			</section>

			<?php $this->recipients( $id, $stats, $view, $page, $opens, $clicks ); ?>

			<?php $this->missed( $post ); ?>

			<?php $this->resend( $post ); ?>
		</div>
		<?php
	}

	/**
	 * The address of one view of one send of an email's report.
	 *
	 * @param int   $id    Email id.
	 * @param int   $round The send.
	 * @param array $args  Extra query arguments.
	 * @return string
	 */
	protected static function round_url( $id, $round, $args = array() ) {
		return self::url( $id, $round ? array_merge( $args, array( 'round' => (int) $round ) ) : $args );
	}

	/**
	 * What one send of an email is called.
	 *
	 * @param int     $round   The send.
	 * @param array[] $history From Mailhouse_Resend::history().
	 * @return string
	 */
	public static function round_label( $round, $history ) {
		if ( ! $round ) {
			return __( 'First send', 'mailhouse' );
		}

		foreach ( $history as $entry ) {
			if ( Mailhouse_Resend::ALL === $entry['mode'] && (int) $entry['round'] === (int) $round ) {
				return sprintf(
					/* translators: %s: date. */
					__( 'Sent to everybody again, %s', 'mailhouse' ),
					mailhouse_date( (string) $entry['at'] )
				);
			}
		}

		/* translators: %d: which send. */
		return sprintf( __( 'Send %d', 'mailhouse' ), (int) $round + 1 );
	}

	/**
	 * Choose a send, when an email went to everybody more than once.
	 *
	 * @param int   $id     Email id.
	 * @param int[] $rounds Its sends.
	 * @param int   $round  The one shown.
	 * @return void
	 */
	protected function rounds( $id, $rounds, $round ) {
		if ( count( $rounds ) < 2 ) {
			return;
		}

		$history = Mailhouse_Resend::history( $id );
		$last    = end( $rounds );

		?>
		<nav aria-label="<?php esc_attr_e( 'Which send', 'mailhouse' ); ?>">
			<ul class="subsubsub mailhouse-views mailhouse-rounds">
				<?php foreach ( $rounds as $each ) : ?>
					<li>
						<a href="<?php echo esc_url( self::round_url( $id, $each ) ); ?>" <?php echo $each === $round ? 'class="current" aria-current="page"' : ''; ?>><?php echo esc_html( self::round_label( $each, $history ) ); ?></a><?php echo $each === $last ? '' : ' |'; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<div class="clear"></div>
		<p class="description">
			<?php esc_html_e( 'Each send to everybody has a report of its own, so the first send’s opens and clicks stay as they were. Below them is who has not got the email from any send.', 'mailhouse' ); ?>
		</p>
		<?php
	}

	/**
	 * Who has not got the email, and why.
	 *
	 * @param WP_Post $post Email.
	 * @return void
	 */
	protected function missed( $post ) {
		$why = Mailhouse_Resend::unavailable( $post );

		if ( in_array( $why, array( 'central', 'automatic', 'missing' ), true ) ) {
			return;
		}

		$missed = Mailhouse_Resend::missed( $post->ID, true );
		$labels = Mailhouse_Resend::reasons();
		$help   = Mailhouse_Resend::reason_help();

		?>
		<section class="mailhouse-panel" id="mailhouse-missed" aria-labelledby="mailhouse-missed-title">
			<h2 id="mailhouse-missed-title"><?php esc_html_e( 'Who has not got it', 'mailhouse' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of people. */
						_n( '%s person has it.', '%s people have it.', $missed['got'], 'mailhouse' ),
						number_format_i18n( $missed['got'] )
					)
				);

				echo ' ';

				echo esc_html(
					$missed['missed']
						? sprintf(
							/* translators: %s: number of people. */
							_n( '%s person on the list has not, for this reason:', '%s people on the list have not, for these reasons:', $missed['missed'], 'mailhouse' ),
							number_format_i18n( $missed['missed'] )
						)
						: __( 'Everybody on the list has it.', 'mailhouse' )
				);
				?>
			</p>

			<?php if ( $missed['missed'] ) : ?>
				<div class="mailhouse-table-scroll">
					<table class="widefat striped mailhouse-stats-table mailhouse-missed">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Why', 'mailhouse' ); ?></th>
								<th scope="col" class="num"><?php esc_html_e( 'People', 'mailhouse' ); ?></th>
								<th scope="col"><?php esc_html_e( 'What it means', 'mailhouse' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( array_filter( $missed['reasons'] ) as $reason => $count ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $labels[ $reason ] ); ?></th>
									<td class="num"><?php echo esc_html( number_format_i18n( $count ) ); ?></td>
									<td>
										<?php echo esc_html( $help[ $reason ] ); ?>
										<?php
										$details = in_array( $reason, array( 'failed', 'uncertain' ), true ) ? $missed['failures'] : ( in_array( $reason, array( 'skipped', 'cancelled' ), true ) ? $missed['skips'] : array() );
										?>
										<?php if ( $details && in_array( $reason, array( 'failed', 'skipped' ), true ) ) : ?>
											<ul class="mailhouse-reasons">
												<?php foreach ( $details as $detail ) : ?>
													<li><?php echo esc_html( number_format_i18n( $detail['count'] ) . ' × ' . $detail['reason'] ); ?></li>
												<?php endforeach; ?>
											</ul>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="description">
					<?php esc_html_e( 'Each person is counted once, under the first reason that fits. A spam complaint unsubscribes the person who made it, so complaints are counted with the unsubscribed.', 'mailhouse' ); ?>
				</p>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Send the email again: to the people who have not got it, or to everybody.
	 *
	 * @param WP_Post $post Email.
	 * @return void
	 */
	protected function resend( $post ) {
		$why = Mailhouse_Resend::unavailable( $post );

		if ( in_array( $why, array( 'automatic', 'missing' ), true ) ) {
			return;
		}

		$history = Mailhouse_Resend::history( $post->ID );

		?>
		<section class="mailhouse-panel mailhouse-resend" id="mailhouse-resend" aria-labelledby="mailhouse-resend-title">
			<h2 id="mailhouse-resend-title"><?php esc_html_e( 'Send it again', 'mailhouse' ); ?></h2>

			<?php if ( '' !== $why ) : ?>
				<p><?php echo esc_html( Mailhouse_Resend::unavailable_message( $why ) ); ?></p>
			<?php else : ?>
				<?php
				$counts = Mailhouse_Resend::counts( $post->ID );
				$all_ok = '' === Mailhouse_Resend::unavailable( $post, Mailhouse_Resend::ALL );
				$tag_id = (int) get_post_meta( $post->ID, '_mailhouse_tag', true );
				$tag    = $tag_id ? Mailhouse_Tags::get( $tag_id ) : null;
				$pace   = Mailhouse_Pace::rate();
				$asks   = array(
					Mailhouse_Resend::MISSED => sprintf(
						/* translators: %s: number of people. */
						_n( 'Send this email to the %s person who has not got it?', 'Send this email to the %s people who have not got it?', $counts['missed'], 'mailhouse' ),
						number_format_i18n( $counts['missed'] )
					),
					Mailhouse_Resend::ALL    => sprintf(
						/* translators: 1: number of people, 2: number of people. */
						__( 'Send this email to all %1$s people on the list again? %2$s of them already have it and will get it a second time. This cannot be undone.', 'mailhouse' ),
						number_format_i18n( $counts['all'] ),
						number_format_i18n( $counts['got'] )
					),
				);
				?>
				<p>
					<?php
					echo esc_html(
						$tag
							? sprintf(
								/* translators: %s: tag name. */
								__( 'Only people subscribed now and tagged %s are sent it. Nobody unconfirmed, unsubscribed or bounced is.', 'mailhouse' ),
								$tag->name
							)
							: __( 'Only people subscribed now are sent it. Nobody unconfirmed, unsubscribed or bounced is.', 'mailhouse' )
					);
					echo ' ';
					echo esc_html(
						sprintf(
							/* translators: 1: number of emails, 2: unit, such as "emails per minute". */
							__( 'It goes through the queue at this site’s sending speed, %1$s %2$s.', 'mailhouse' ),
							number_format_i18n( $pace['count'] ),
							Mailhouse_Pace::units()[ $pace['unit'] ]
						)
					);
					?>
				</p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="mailhouse-resend-form" data-asks="<?php echo esc_attr( (string) wp_json_encode( $asks ) ); ?>">
					<input type="hidden" name="action" value="mailhouse_resend_campaign" />
					<input type="hidden" name="email" value="<?php echo esc_attr( (string) $post->ID ); ?>" />
					<input type="hidden" name="mailhouse_resend_seq" value="<?php echo esc_attr( (string) count( $history ) ); ?>" />
					<?php wp_nonce_field( 'mailhouse_resend_campaign_' . $post->ID ); ?>

					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Who to send it to', 'mailhouse' ); ?></legend>
						<p>
							<label>
								<input type="radio" name="mailhouse_resend_mode" value="<?php echo esc_attr( Mailhouse_Resend::MISSED ); ?>" <?php checked( $counts['missed'] > 0 ); ?> <?php disabled( ! $counts['missed'] ); ?> />
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: number of people. */
											_n( 'Only the people who have not got it: %s person', 'Only the people who have not got it: %s people', $counts['missed'], 'mailhouse' ),
											number_format_i18n( $counts['missed'] )
										)
									);
									?>
								</strong>
							</label><br />
							<span class="description"><?php esc_html_e( 'Those whose message failed or was skipped, and those subscribed now who were never sent it, such as people who joined after it went. Nobody who has it gets it again.', 'mailhouse' ); ?></span>
						</p>
						<p>
							<label>
								<input type="radio" name="mailhouse_resend_mode" value="<?php echo esc_attr( Mailhouse_Resend::ALL ); ?>" <?php disabled( ! $all_ok || ! $counts['all'] ); ?> />
								<strong>
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: number of people. */
											_n( 'Everybody on the list: %s person', 'Everybody on the list: %s people', $counts['all'], 'mailhouse' ),
											number_format_i18n( $counts['all'] )
										)
									);
									?>
								</strong>
							</label><br />
							<?php if ( ! $all_ok ) : ?>
								<span class="description"><?php echo esc_html( Mailhouse_Resend::unavailable_message( 'schema' ) ); ?></span>
							<?php else : ?>
								<span class="description"><?php esc_html_e( 'A send of its own, with its own report. The first send’s opens, clicks and report stay as they are.', 'mailhouse' ); ?></span>
							<?php endif; ?>
						</p>
					</fieldset>

					<?php if ( $all_ok && $counts['all'] ) : ?>
						<div class="notice notice-warning inline mailhouse-resend-warning">
							<p>
								<strong><?php esc_html_e( 'Sending to everybody again sends the same email twice to people who already have it.', 'mailhouse' ); ?></strong>
								<?php
								echo esc_html(
									sprintf(
										/* translators: %s: number of people. */
										_n( '%s person already has it.', '%s people already have it.', $counts['got'], 'mailhouse' ),
										number_format_i18n( $counts['got'] )
									)
								);
								?>
								<?php esc_html_e( 'Getting the same email twice is a common reason for people to unsubscribe or mark it as spam. Keep it for a correction that everybody needs to see.', 'mailhouse' ); ?>
							</p>
							<p>
								<label>
									<input type="checkbox" name="mailhouse_resend_sure" value="1" />
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: number of people. */
											_n( 'I understand that %s person will get this email a second time.', 'I understand that %s people will get this email a second time.', $counts['got'], 'mailhouse' ),
											number_format_i18n( $counts['got'] )
										)
									);
									?>
								</label>
							</p>
						</div>
					<?php endif; ?>

					<p>
						<button type="submit" class="button button-primary" <?php disabled( ! $counts['missed'] && ( ! $all_ok || ! $counts['all'] ) ); ?>><?php esc_html_e( 'Resend', 'mailhouse' ); ?></button>
					</p>
				</form>
				<script>
					( function () {
						var form = document.querySelector( '.mailhouse-resend-form' );

						if ( ! form ) {
							return;
						}

						var asks = JSON.parse( form.getAttribute( 'data-asks' ) || '{}' );

						form.addEventListener( 'submit', function ( event ) {
							var mode = form.querySelector( 'input[name="mailhouse_resend_mode"]:checked' );
							var sure = form.querySelector( 'input[name="mailhouse_resend_sure"]' );

							if ( ! mode ) {
								event.preventDefault();
								return;
							}

							if ( 'all' === mode.value && sure && ! sure.checked ) {
								event.preventDefault();
								sure.focus();
								window.alert( <?php echo wp_json_encode( __( 'Tick the box that says who will get it a second time first.', 'mailhouse' ) ); ?> );
								return;
							}

							if ( ! window.confirm( asks[ mode.value ] || '' ) ) {
								event.preventDefault();
							}
						} );
					}() );
				</script>
			<?php endif; ?>

			<?php if ( $history ) : ?>
				<h3><?php esc_html_e( 'Sent again before', 'mailhouse' ); ?></h3>
				<ul class="mailhouse-resend-history">
					<?php foreach ( array_reverse( $history ) as $entry ) : ?>
						<li>
							<?php
							$user = ! empty( $entry['by'] ) ? get_userdata( (int) $entry['by'] ) : false;
							$text = Mailhouse_Resend::ALL === $entry['mode']
								? sprintf(
									/* translators: 1: date, 2: number of people. */
									__( '%1$s: to everybody again, %2$s queued.', 'mailhouse' ),
									mailhouse_date( (string) $entry['at'] ),
									number_format_i18n( (int) $entry['queued'] )
								)
								: sprintf(
									/* translators: 1: date, 2: number of people. */
									__( '%1$s: to the people who had not got it, %2$s queued.', 'mailhouse' ),
									mailhouse_date( (string) $entry['at'] ),
									number_format_i18n( (int) $entry['queued'] )
								);

							echo esc_html( $text );

							if ( $user ) {
								/* translators: %s: user's display name. */
								echo ' ' . esc_html( sprintf( __( 'By %s.', 'mailhouse' ), $user->display_name ) );
							}

							if ( Mailhouse_Resend::ALL === $entry['mode'] ) {
								printf( ' <a href="%s">%s</a>', esc_url( self::round_url( $post->ID, (int) $entry['round'] ) ), esc_html__( 'Its report', 'mailhouse' ) );
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The row of totals.
	 *
	 * @param array $stats  From Mailhouse_Stats::campaign().
	 * @param bool  $opens  Whether opens are tracked.
	 * @param bool  $clicks Whether clicks are tracked.
	 * @return void
	 */
	protected function totals( $stats, $opens, $clicks ) {
		$sent  = $stats['sent'];
		$cards = array(
			array(
				__( 'Sent', 'mailhouse' ),
				number_format_i18n( $sent ),
				$stats['pending']
					/* translators: %s: number of emails. */
					? sprintf( __( '%s still to send', 'mailhouse' ), number_format_i18n( $stats['pending'] ) )
					/* translators: %s: number of emails. */
					: ( $stats['failed'] ? sprintf( __( '%s could not be delivered', 'mailhouse' ), number_format_i18n( $stats['failed'] ) ) : '' ),
				null,
			),
			array( __( 'Opened', 'mailhouse' ), $stats['opened'], $sent, $opens ),
			array( __( 'Clicked', 'mailhouse' ), $stats['clicked'], $sent, $clicks ),
			array( __( 'Unsubscribed', 'mailhouse' ), $stats['unsubscribed'], $sent, true ),
			array( __( 'Bounced', 'mailhouse' ), $stats['bounced'] + $stats['complained'], $sent, true ),
		);

		?>
		<section aria-labelledby="mailhouse-report-totals">
			<h2 id="mailhouse-report-totals" class="screen-reader-text"><?php esc_html_e( 'Totals', 'mailhouse' ); ?></h2>
			<div class="mailhouse-cards mailhouse-figures">
				<?php foreach ( $cards as $card ) : ?>
					<div class="mailhouse-card mailhouse-figure-card">
						<h3><?php echo esc_html( $card[0] ); ?></h3>
						<?php if ( null === $card[3] ) : ?>
							<p class="mailhouse-figure"><?php echo esc_html( $card[1] ); ?></p>
							<?php if ( '' !== $card[2] ) : ?>
								<p class="description"><?php echo esc_html( $card[2] ); ?></p>
							<?php endif; ?>
						<?php else : ?>
							<?php $rate = Mailhouse_Stats::rate( $card[1], $card[2], $card[3] ); ?>
							<?php if ( null === $rate && $card[2] ) : ?>
								<p class="mailhouse-figure mailhouse-figure--off"><?php esc_html_e( 'Tracking is off', 'mailhouse' ); ?></p>
								<p class="description"><a href="<?php echo esc_url( Mailhouse_Dashboard::tracking_url() ); ?>"><?php esc_html_e( 'Tracking settings', 'mailhouse' ); ?></a></p>
							<?php else : ?>
								<p class="mailhouse-figure"><?php echo esc_html( null === $rate ? '—' : Mailhouse_Dashboard::percent( $rate ) ); ?></p>
								<p class="description">
									<?php
									/* translators: %s: number of people. */
									echo esc_html( sprintf( _n( '%s person', '%s people', $card[1], 'mailhouse' ), number_format_i18n( $card[1] ) ) );
									?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="description">
				<?php
				esc_html_e( 'Rates are of the emails sent. Clicks are counted per person, not per link. An unsubscribe is put down to the last email the person was sent in the 30 days before it.', 'mailhouse' );

				if ( $stats['complained'] ) {
					echo ' ' . esc_html(
						sprintf(
							/* translators: %s: number of people. */
							_n( 'Bounced includes %s spam complaint.', 'Bounced includes %s spam complaints.', $stats['complained'], 'mailhouse' ),
							number_format_i18n( $stats['complained'] )
						)
					);
				}
				?>
			</p>
		</section>
		<?php
	}

	/**
	 * Who did what, one view at a time.
	 *
	 * @param int    $id     Email id.
	 * @param array  $stats  From Mailhouse_Stats::campaign().
	 * @param string $view   One of Mailhouse_Stats::recipient_views().
	 * @param int    $page   Page.
	 * @param bool   $opens  Whether opens are tracked.
	 * @param bool   $clicks Whether clicks are tracked.
	 * @return void
	 */
	protected function recipients( $id, $stats, $view, $page, $opens, $clicks ) {
		$views    = Mailhouse_Stats::recipient_views();
		$counts   = array(
			'opened'       => $stats['opened'],
			'clicked'      => $stats['clicked'],
			'bounced'      => $stats['bounced'] + $stats['complained'],
			'unsubscribed' => $stats['unsubscribed'],
			'failed'       => $stats['failed'],
		);
		$per_page = 50;
		$result   = Mailhouse_Stats::recipients( $id, $view, $page, $per_page, $stats['round'] );
		$pages    = max( 1, (int) ceil( $result['total'] / $per_page ) );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-recipients-title">
			<h2 id="mailhouse-recipients-title"><?php esc_html_e( 'Recipients', 'mailhouse' ); ?></h2>

			<nav aria-label="<?php esc_attr_e( 'Which recipients', 'mailhouse' ); ?>">
				<ul class="subsubsub mailhouse-views">
					<?php $last = array_key_last( $views ); ?>
					<?php foreach ( $views as $key => $label ) : ?>
						<li>
							<a href="<?php echo esc_url( self::round_url( $id, $stats['round'], array( 'view' => $key ) ) . '#mailhouse-recipients-title' ); ?>" <?php echo $key === $view ? 'class="current" aria-current="page"' : ''; ?>>
								<?php echo esc_html( $label ); ?>
								<span class="count">(<?php echo esc_html( number_format_i18n( $counts[ $key ] ) ); ?>)</span>
							</a><?php echo $key === $last ? '' : ' |'; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</nav>
			<div class="clear"></div>

			<?php if ( ( 'opened' === $view && ! $opens && ! $stats['opened'] ) || ( 'clicked' === $view && ! $clicks && ! $stats['clicked'] ) ) : ?>
				<p>
					<?php esc_html_e( 'Tracking is off, so there is no record of who opened or clicked.', 'mailhouse' ); ?>
					<a href="<?php echo esc_url( Mailhouse_Dashboard::tracking_url() ); ?>"><?php esc_html_e( 'Tracking settings', 'mailhouse' ); ?></a>
				</p>
			<?php elseif ( ! $result['rows'] ) : ?>
				<p><?php esc_html_e( 'Nobody, so far.', 'mailhouse' ); ?></p>
			<?php else : ?>
				<div class="mailhouse-table-scroll">
					<table class="widefat striped mailhouse-stats-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Subscriber', 'mailhouse' ); ?></th>
								<th scope="col"><?php esc_html_e( 'When', 'mailhouse' ); ?></th>
								<th scope="col"><?php echo esc_html( 'failed' === $view || 'bounced' === $view ? __( 'What happened', 'mailhouse' ) : __( 'Opens and clicks', 'mailhouse' ) ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $result['rows'] as $row ) : ?>
								<tr>
									<th scope="row"><?php echo self::who( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in who(). ?></th>
									<td><?php echo esc_html( mailhouse_date( (string) $row->happened_at ) ); ?></td>
									<td><?php echo esc_html( self::what( $row, $view ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<?php if ( $pages > 1 ) : ?>
					<p class="mailhouse-pager">
						<?php if ( $page > 1 ) : ?>
							<a class="button" href="<?php echo esc_url( self::round_url( $id, $stats['round'], array( 'view' => $view, 'paged' => $page - 1 ) ) . '#mailhouse-recipients-title' ); ?>"><?php esc_html_e( 'Previous', 'mailhouse' ); ?></a>
						<?php endif; ?>
						<span>
							<?php
							/* translators: 1: page, 2: number of pages. */
							echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'mailhouse' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) );
							?>
						</span>
						<?php if ( $page < $pages ) : ?>
							<a class="button" href="<?php echo esc_url( self::round_url( $id, $stats['round'], array( 'view' => $view, 'paged' => $page + 1 ) ) . '#mailhouse-recipients-title' ); ?>"><?php esc_html_e( 'Next', 'mailhouse' ); ?></a>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Who a row is about, linked to them when they are still on the list.
	 *
	 * @param object $row A row from Mailhouse_Stats::recipients().
	 * @return string HTML.
	 */
	protected static function who( $row ) {
		$email = '' !== (string) $row->current_email ? (string) $row->current_email : (string) $row->email;

		if ( '' === $email ) {
			return '<span class="mailhouse-muted">' . esc_html__( 'Erased at their request', 'mailhouse' ) . '</span>';
		}

		$name  = trim( (string) $row->first_name . ' ' . (string) $row->last_name );
		$label = esc_html( $email ) . ( '' !== $name ? ' <span class="mailhouse-muted">' . esc_html( $name ) . '</span>' : '' );

		if ( '' === (string) $row->current_email ) {
			return $label;
		}

		return '<a href="' . esc_url( mailhouse_admin_url( 'subscribers', array( 'action' => 'edit', 'id' => (int) $row->subscriber_id ) ) ) . '">' . $label . '</a>';
	}

	/**
	 * The detail column of a row.
	 *
	 * @param object $row  A row from Mailhouse_Stats::recipients().
	 * @param string $view The view.
	 * @return string Plain text.
	 */
	protected static function what( $row, $view ) {
		if ( 'bounced' === $view ) {
			if ( ! empty( $row->complained_at ) ) {
				return __( 'Marked it as spam', 'mailhouse' );
			}

			$kind = 'hard' === $row->bounce_class ? __( 'Hard bounce', 'mailhouse' ) : __( 'Soft bounce', 'mailhouse' );

			return '' !== (string) $row->bounce_reason ? $kind . ': ' . $row->bounce_reason : $kind;
		}

		if ( 'failed' === $view ) {
			return '' !== (string) $row->error ? (string) $row->error : __( 'Not delivered', 'mailhouse' );
		}

		return sprintf(
			/* translators: 1: number of opens, 2: number of clicks. */
			__( '%1$s opens, %2$s clicks', 'mailhouse' ),
			number_format_i18n( (int) $row->opens ),
			number_format_i18n( (int) $row->clicks )
		);
	}
}
