<?php
/**
 * A line chart that is a table first.
 *
 * The page carries the numbers as an ordinary table, a legend, and the same
 * numbers as data for admin.js, which draws the lines at whatever width the
 * screen has and adds a crosshair that follows the pointer or the arrow keys.
 * Without the script, or for a screen reader, the table is the chart: it is
 * shown open until the drawing replaces it, and stays one click away after.
 *
 * Nothing is loaded from anywhere else, and there is nothing to build.
 *
 * @package Mailhouse
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints a chart.
 */
class Mailhouse_Chart {

	/**
	 * The colour of each series, by its place in the chart. Chosen and
	 * ordered so that neighbouring series stay apart for the common kinds
	 * of colour blindness; the legend and the table carry the names, so no
	 * series is told apart by colour alone.
	 *
	 * @var string[]
	 */
	const COLOURS = array( '#2a78d6', '#eb6834', '#1baf7a' );

	/**
	 * Print a line chart.
	 *
	 * @param array $args {
	 *     @type string   $id      Unique id on the page.
	 *     @type string   $title   What it shows.
	 *     @type string   $caption One line under the title, optional.
	 *     @type string[] $labels  Short name of each slot, for the axis.
	 *     @type string[] $long    Long name of each slot, for the table and tooltip.
	 *     @type array    $series  key => array( label, values[] ).
	 * }
	 * @return void
	 */
	public static function line( $args ) {
		$args = wp_parse_args(
			$args,
			array(
				'id'      => 'mailhouse-chart',
				'title'   => '',
				'caption' => '',
				'labels'  => array(),
				'long'    => array(),
				'series'  => array(),
			)
		);

		$series = array();
		$index  = 0;

		foreach ( $args['series'] as $key => $one ) {
			$series[] = array(
				'key'    => (string) $key,
				'label'  => (string) $one['label'],
				'colour' => self::COLOURS[ $index % count( self::COLOURS ) ],
				'values' => array_map( 'intval', (array) $one['values'] ),
			);

			++$index;
		}

		$data = array(
			'labels' => array_values( array_map( 'strval', $args['labels'] ) ),
			'long'   => array_values( array_map( 'strval', $args['long'] ) ),
			'series' => $series,
		);

		$heading = $args['id'] . '-title';
		$empty   = ! array_filter(
			$series,
			static function ( $one ) {
				return array_sum( $one['values'] ) > 0;
			}
		);

		?>
		<figure class="mailhouse-chart" id="<?php echo esc_attr( $args['id'] ); ?>" aria-labelledby="<?php echo esc_attr( $heading ); ?>">
			<figcaption>
				<h3 id="<?php echo esc_attr( $heading ); ?>" class="mailhouse-chart__title"><?php echo esc_html( $args['title'] ); ?></h3>
				<?php if ( '' !== $args['caption'] ) : ?>
					<p class="mailhouse-chart__caption"><?php echo esc_html( $args['caption'] ); ?></p>
				<?php endif; ?>
				<?php if ( count( $series ) > 1 ) : ?>
					<ul class="mailhouse-legend">
						<?php foreach ( $series as $one ) : ?>
							<li>
								<span class="mailhouse-legend__key" style="background:<?php echo esc_attr( $one['colour'] ); ?>" aria-hidden="true"></span>
								<?php echo esc_html( $one['label'] ); ?>
								<strong><?php echo esc_html( number_format_i18n( array_sum( $one['values'] ) ) ); ?></strong>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</figcaption>

			<?php if ( $empty ) : ?>
				<p class="mailhouse-chart__empty"><?php esc_html_e( 'Nothing to show for this period.', 'mailhouse' ); ?></p>
			<?php else : ?>
				<div class="mailhouse-chart__plot" data-chart="<?php echo esc_attr( (string) wp_json_encode( $data ) ); ?>"></div>
			<?php endif; ?>

			<details class="mailhouse-chart__table" <?php echo $empty ? '' : 'open'; ?>>
				<summary><?php esc_html_e( 'Show as a table', 'mailhouse' ); ?></summary>
				<div class="mailhouse-table-scroll">
					<table class="widefat striped">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Period', 'mailhouse' ); ?></th>
								<?php foreach ( $series as $one ) : ?>
									<th scope="col" class="num"><?php echo esc_html( $one['label'] ); ?></th>
								<?php endforeach; ?>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $data['long'] as $i => $label ) : ?>
								<tr>
									<th scope="row"><?php echo esc_html( $label ); ?></th>
									<?php foreach ( $series as $one ) : ?>
										<td class="num"><?php echo esc_html( number_format_i18n( isset( $one['values'][ $i ] ) ? $one['values'][ $i ] : 0 ) ); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr>
								<th scope="row"><?php esc_html_e( 'Total', 'mailhouse' ); ?></th>
								<?php foreach ( $series as $one ) : ?>
									<td class="num"><?php echo esc_html( number_format_i18n( array_sum( $one['values'] ) ) ); ?></td>
								<?php endforeach; ?>
							</tr>
						</tfoot>
					</table>
				</div>
			</details>
		</figure>
		<?php
	}
}
