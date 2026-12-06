<?php
/**
 * WaitCast → Reports.
 *
 * Printed by Admin\ReportsPage::render(), which hands it the checked
 * `$filter`, its `$rows` and `$totals`, the `$locations` and `$services` to
 * filter by and the `$csv` address of the download.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Icons;
use WaitCast\Reports\Report;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{from: string, to: string, location: int, service: int, group: string} $filter
 * @var list<array{day: string, location_id: int, location: string, service_id: int, service: string, issued: int, served: int, absent: int, unattended: int, wait: int|null, service_time: int|null}> $rows
 * @var array{issued: int, served: int, absent: int, unattended: int, wait: int|null, service_time: int|null} $totals
 * @var list<array<string, mixed>> $locations
 * @var list<array<string, mixed>> $services
 * @var string $csv
 */
$waitcast_icon       = static fn( string $name ): string => Icons::svg( $name );
$waitcast_by_day     = Report::GROUP_SERVICE !== $filter['group'];
$waitcast_by_service = Report::GROUP_DAY !== $filter['group'];
$waitcast_location   = array();
foreach ( $locations as $waitcast_row ) {
	$waitcast_location[ (int) $waitcast_row['id'] ] = (string) $waitcast_row['name'];
}
$waitcast_figures = static function ( array $figures ): void {
	foreach ( array( 'issued', 'served', 'absent', 'unattended' ) as $waitcast_key ) {
		echo '<td class="wc-reports-number">' . esc_html( number_format_i18n( (int) $figures[ $waitcast_key ] ) ) . '</td>';
	}
	echo '<td class="wc-reports-number">' . esc_html( ReportsPage::duration( $figures['wait'] ) ) . '</td>';
	echo '<td class="wc-reports-number">' . esc_html( ReportsPage::duration( $figures['service_time'] ) ) . '</td>';
};
?>
<div class="wc-section wc-reports">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Reports', 'waitcast' ); ?></span>
	</h2>

	<form class="wc-admin-card wc-reports-filter" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
		<input type="hidden" name="section" value="<?php echo esc_attr( Menu::REPORTS ); ?>">
		<h2>
			<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Filter', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-reports-fields">
			<label>
				<span><?php esc_html_e( 'From', 'waitcast' ); ?></span>
				<input type="date" name="from" value="<?php echo esc_attr( $filter['from'] ); ?>" required>
			</label>
			<label>
				<span><?php esc_html_e( 'To', 'waitcast' ); ?></span>
				<input type="date" name="to" value="<?php echo esc_attr( $filter['to'] ); ?>" required>
			</label>
			<label>
				<span><?php esc_html_e( 'Location', 'waitcast' ); ?></span>
				<select name="location">
					<option value="0"><?php esc_html_e( 'All locations', 'waitcast' ); ?></option>
					<?php foreach ( $locations as $waitcast_row ) : ?>
						<option value="<?php echo esc_attr( (string) $waitcast_row['id'] ); ?>" <?php selected( $filter['location'], (int) $waitcast_row['id'] ); ?>><?php echo esc_html( (string) $waitcast_row['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<span><?php esc_html_e( 'Service', 'waitcast' ); ?></span>
				<select name="service">
					<option value="0"><?php esc_html_e( 'All services', 'waitcast' ); ?></option>
					<?php foreach ( $services as $waitcast_row ) : ?>
						<option value="<?php echo esc_attr( (string) $waitcast_row['id'] ); ?>" <?php selected( $filter['service'], (int) $waitcast_row['id'] ); ?>>
							<?php
							$waitcast_where = $waitcast_location[ (int) $waitcast_row['location_id'] ] ?? '';
							/* translators: 1: a service's name, 2: its location's name. */
							echo esc_html( '' !== $waitcast_where ? sprintf( __( '%1$s (%2$s)', 'waitcast' ), (string) $waitcast_row['name'], $waitcast_where ) : (string) $waitcast_row['name'] );
							?>
						</option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<span><?php esc_html_e( 'Group by', 'waitcast' ); ?></span>
				<select name="group">
					<option value="<?php echo esc_attr( Report::GROUP_DAY ); ?>" <?php selected( $filter['group'], Report::GROUP_DAY ); ?>><?php esc_html_e( 'Day', 'waitcast' ); ?></option>
					<option value="<?php echo esc_attr( Report::GROUP_SERVICE ); ?>" <?php selected( $filter['group'], Report::GROUP_SERVICE ); ?>><?php esc_html_e( 'Service', 'waitcast' ); ?></option>
					<option value="<?php echo esc_attr( Report::GROUP_BOTH ); ?>" <?php selected( $filter['group'], Report::GROUP_BOTH ); ?>><?php esc_html_e( 'Day and service', 'waitcast' ); ?></option>
				</select>
			</label>
		</div>
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary">
				<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Show', 'waitcast' ); ?></span>
			</button>
			<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( $csv ); ?>">
				<?php echo $waitcast_icon( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Download CSV', 'waitcast' ); ?></span>
			</a>
		</div>
		<p class="description">
			<?php
			/* translators: %d: the longest period a report covers, in days. */
			echo esc_html( sprintf( __( 'A report covers %d days at most. A day\'s figures appear once the day is closed, early the next morning; the names of the people served are never kept here.', 'waitcast' ), Report::MAX_DAYS ) );
			?>
		</p>
	</form>

	<section class="wc-admin-card wc-reports-result" aria-labelledby="waitcast-reports-title">
		<h2 id="waitcast-reports-title">
			<?php echo $waitcast_icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span>
				<?php
				/* translators: 1: the first day of the period, 2: its last day. */
				echo esc_html( sprintf( __( 'From %1$s to %2$s', 'waitcast' ), ReportsPage::day( $filter['from'] ), ReportsPage::day( $filter['to'] ) ) );
				?>
			</span>
		</h2>
		<?php if ( array() === $rows ) : ?>
			<p class="wc-reports-empty"><?php esc_html_e( 'No figures for this period.', 'waitcast' ); ?></p>
		<?php else : ?>
			<div class="wc-reports-scroll">
				<table class="widefat striped wc-reports-table">
					<thead>
						<tr>
							<?php if ( $waitcast_by_day ) : ?>
								<th scope="col"><?php esc_html_e( 'Day', 'waitcast' ); ?></th>
							<?php endif; ?>
							<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
							<?php if ( $waitcast_by_service ) : ?>
								<th scope="col"><?php esc_html_e( 'Service', 'waitcast' ); ?></th>
							<?php endif; ?>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Issued', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Served', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php echo esc_html_x( 'Absent', 'tickets counted', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Unattended', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Mean wait', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Mean service', 'waitcast' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $waitcast_row ) : ?>
							<tr>
								<?php if ( $waitcast_by_day ) : ?>
									<td><?php echo esc_html( ReportsPage::day( $waitcast_row['day'] ) ); ?></td>
								<?php endif; ?>
								<td><?php echo esc_html( ReportsPage::name( $waitcast_row['location'], $waitcast_row['location_id'] ) ); ?></td>
								<?php if ( $waitcast_by_service ) : ?>
									<td><?php echo esc_html( ReportsPage::name( $waitcast_row['service'], $waitcast_row['service_id'] ) ); ?></td>
								<?php endif; ?>
								<?php $waitcast_figures( $waitcast_row ); ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<th scope="row" colspan="<?php echo esc_attr( (string) ( 1 + (int) $waitcast_by_day + (int) $waitcast_by_service ) ); ?>"><?php esc_html_e( 'Total', 'waitcast' ); ?></th>
							<?php $waitcast_figures( $totals ); ?>
						</tr>
					</tfoot>
				</table>
			</div>
			<p class="description"><?php esc_html_e( 'The wait runs from the issue to the call; the service from the call to the finish, the walk to the desk included. Each mean weighs every ticket alike.', 'waitcast' ); ?></p>
		<?php endif; ?>
	</section>
</div>
