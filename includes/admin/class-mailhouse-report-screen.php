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
		$id   = isset( $_GET['email'] ) ? absint( $_GET['email'] ) : 0;
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'opened';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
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

		$stats  = Mailhouse_Stats::campaign( $id, true );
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
		</div>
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
		$result   = Mailhouse_Stats::recipients( $id, $view, $page, $per_page );
		$pages    = max( 1, (int) ceil( $result['total'] / $per_page ) );

		?>
		<section class="mailhouse-panel" aria-labelledby="mailhouse-recipients-title">
			<h2 id="mailhouse-recipients-title"><?php esc_html_e( 'Recipients', 'mailhouse' ); ?></h2>

			<nav aria-label="<?php esc_attr_e( 'Which recipients', 'mailhouse' ); ?>">
				<ul class="subsubsub mailhouse-views">
					<?php $last = array_key_last( $views ); ?>
					<?php foreach ( $views as $key => $label ) : ?>
						<li>
							<a href="<?php echo esc_url( self::url( $id, array( 'view' => $key ) ) . '#mailhouse-recipients-title' ); ?>" <?php echo $key === $view ? 'class="current" aria-current="page"' : ''; ?>>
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
							<a class="button" href="<?php echo esc_url( self::url( $id, array( 'view' => $view, 'paged' => $page - 1 ) ) . '#mailhouse-recipients-title' ); ?>"><?php esc_html_e( 'Previous', 'mailhouse' ); ?></a>
						<?php endif; ?>
						<span>
							<?php
							/* translators: 1: page, 2: number of pages. */
							echo esc_html( sprintf( __( 'Page %1$s of %2$s', 'mailhouse' ), number_format_i18n( $page ), number_format_i18n( $pages ) ) );
							?>
						</span>
						<?php if ( $page < $pages ) : ?>
							<a class="button" href="<?php echo esc_url( self::url( $id, array( 'view' => $view, 'paged' => $page + 1 ) ) . '#mailhouse-recipients-title' ); ?>"><?php esc_html_e( 'Next', 'mailhouse' ); ?></a>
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
