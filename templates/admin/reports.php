<?php
/**
 * WaitCast → Reports.
 *
 * Printed by Admin\ReportsPage::render(), which hands it the checked
 * `$filter`, the page of the grouping's `$table` (ReportsPage::page()) with
 * the `$page` shown and the `$pages` it fills, the
 * `$locations` and `$services` to filter by and the `$csv` address of the
 * download.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Follow\Survey;
use WaitCast\Icons;
use WaitCast\Reports\Plays;
use WaitCast\Reports\Report;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{from: string, to: string, location: int, service: int, group: string} $filter
 * @var int $page
 * @var int $pages
 * @var array{head: list<array{0: string, 1: string, 2: string}>, rows: list<list<array{0: string, 1: string|int|float|null}>>, total: list<array{0: string, 1: string|int|float|null}>} $table
 * @var list<array<string, mixed>> $locations
 * @var list<array<string, mixed>> $services
 * @var string $csv
 */
$waitcast_icon     = static fn( string $name ): string => Icons::svg( $name );
$waitcast_location = array();
foreach ( $locations as $waitcast_row ) {
	$waitcast_location[ (int) $waitcast_row['id'] ] = (string) $waitcast_row['name'];
}
$waitcast_groups = array(
	Report::GROUP_DAY      => __( 'Day', 'waitcast' ),
	Report::GROUP_SERVICE  => __( 'Service', 'waitcast' ),
	Report::GROUP_BOTH     => __( 'Day and service', 'waitcast' ),
	Report::GROUP_HOUR     => __( 'Hour of issue', 'waitcast' ),
	Report::GROUP_OPERATOR => __( 'Operator', 'waitcast' ),
	Report::GROUP_DESK     => __( 'Desk', 'waitcast' ),
	Report::GROUP_PAUSES   => __( 'Pauses by reason', 'waitcast' ),
	Report::GROUP_FORWARDS => __( 'Forwards by reason', 'waitcast' ),
	Report::GROUP_SCORES   => __( 'Satisfaction scores', 'waitcast' ),
	Report::GROUP_COMMENTS => __( 'Satisfaction comments', 'waitcast' ),
	Report::GROUP_PLAYS    => __( 'Plays by content', 'waitcast' ),
	Report::GROUP_PANELS   => __( 'Plays by content and panel', 'waitcast' ),
);
// The leading text columns are the row's label; the total spans them.
$waitcast_labels = count( array_filter( $table['head'], static fn( array $column ): bool => ReportsPage::TEXT === $column[2] ) );
$waitcast_cell   = static function ( array $cell ): void {
	$waitcast_class = ReportsPage::numeric( $cell[0] ) ? ' class="wc-reports-number"' : '';
	echo '<td' . $waitcast_class . '>' . esc_html( ReportsPage::screenCell( $cell ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the class is a fixed attribute.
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
					<?php foreach ( $waitcast_groups as $waitcast_value => $waitcast_label ) : ?>
						<option value="<?php echo esc_attr( $waitcast_value ); ?>" <?php selected( $filter['group'], $waitcast_value ); ?>><?php echo esc_html( $waitcast_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline">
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
		<?php if ( array() === $table['rows'] ) : ?>
			<p class="wc-reports-empty"><?php esc_html_e( 'No figures for this period.', 'waitcast' ); ?></p>
		<?php else : ?>
			<div class="wc-reports-scroll">
				<table class="widefat striped wc-reports-table">
					<thead>
						<tr>
							<?php foreach ( $table['head'] as $waitcast_column ) : ?>
								<th scope="col"<?php echo ReportsPage::numeric( $waitcast_column[2] ) ? ' class="wc-reports-number"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a fixed attribute or nothing. ?>><?php echo esc_html( $waitcast_column[0] ); ?></th>
							<?php endforeach; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $table['rows'] as $waitcast_row ) : ?>
							<tr>
								<?php array_map( $waitcast_cell, $waitcast_row ); ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<?php if ( array() !== $table['total'] ) : ?>
						<tfoot>
							<tr>
								<th scope="row" colspan="<?php echo esc_attr( (string) $waitcast_labels ); ?>"><?php esc_html_e( 'Total', 'waitcast' ); ?></th>
								<?php array_map( $waitcast_cell, $table['total'] ); ?>
							</tr>
						</tfoot>
					<?php endif; ?>
				</table>
			</div>
			<?php if ( $pages > 1 ) : ?>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
					<input type="hidden" name="section" value="<?php echo esc_attr( Menu::REPORTS ); ?>">
					<?php foreach ( $filter as $waitcast_key => $waitcast_value ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $waitcast_key ); ?>" value="<?php echo esc_attr( (string) $waitcast_value ); ?>">
					<?php endforeach; ?>
					<?php
					$waitcast_field = 'paged';
					$waitcast_page  = $page;
					$waitcast_pages = $pages;
					require __DIR__ . '/partials/pages.php';
					?>
				</form>
			<?php endif; ?>
			<?php if ( in_array( $filter['group'], Report::PLAY_GROUPS, true ) ) : ?>
				<p class="description">
					<?php
					/* translators: %d: how many days a panel may still send a day's plays. */
					echo esc_html( sprintf( __( 'What the panels showed, as each panel counted it: a play each time an item was placed on the screen, music by the time it played, a ticker and an agenda by time alone. A panel left offline sends a day\'s plays for up to %d days, so a recent day may still grow. The service filter does not narrow plays.', 'waitcast' ), Plays::LATE_DAYS ) );
					?>
				</p>
				<p class="description"><?php esc_html_e( 'A message and an emergency notice show their first and last time on a screen; a panel missing from a notice\'s rows never showed it.', 'waitcast' ); ?></p>
			<?php elseif ( Report::GROUP_FORWARDS === $filter['group'] ) : ?>
				<p class="description"><?php esc_html_e( 'Each forwarded ticket counts once, by its last forward: the service it left, the one it reached and the reason the operator chose from the list in Console settings. A service narrows to the forwards that left it or reached it.', 'waitcast' ); ?></p>
			<?php elseif ( in_array( $filter['group'], array( Report::GROUP_SCORES, Report::GROUP_COMMENTS ), true ) ) : ?>
				<p class="description">
					<?php
					/* translators: %d: how many days a survey comment is kept. */
					echo esc_html( sprintf( __( 'The scores come from the satisfaction survey on the follow page and count as soon as they are given. Each answer is tied to the service, the desk and the operator who called the ticket, never to a name. Comments are kept for %d days, scores for good.', 'waitcast' ), Survey::COMMENT_DAYS ) );
					?>
				</p>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'The wait runs from the issue to the call; the service from the call to the finish, the walk to the desk included. Each mean weighs every ticket alike.', 'waitcast' ); ?></p>
				<p class="description"><?php esc_html_e( 'Half the tickets called waited up to the median, and nine in ten up to the p90. Both are read off bands of waits each day keeps, placed in proportion within a band; a wait of two hours or more counts as two hours. A period that includes days counted before the bands were kept shows the mean alone.', 'waitcast' ); ?></p>
				<p class="description"><?php esc_html_e( 'Within target counts the tickets called within their service\'s wait target, out of those issued, so a ticket never called counts against it. The absent rate counts the absent tickets out of those called. Pauses belong to no service, so the service filter does not narrow them.', 'waitcast' ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
	</section>
</div>
