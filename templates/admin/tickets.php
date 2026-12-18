<?php
/**
 * WaitCast → Tickets.
 *
 * Printed by Admin\TicketsPage::render(), which hands it the checked
 * `$filter`, the page's `$tickets` as rows to show, the `$total` that match
 * and the `$pages` they fill, the kept `$days`, and the `$locations` and
 * `$services` to filter by, and the `$export` state of the download
 * (TicketsPage::exportState()).
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Admin\TicketsPage;
use WaitCast\Icons;
use WaitCast\Queue\DailyJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var array{day: string, location: int, service: int, status: string, name: string, name_hash: string, page: int} $filter
 * @var list<array{code: string, name: string, service: string, kind: string, status: string, issued: string, called: string, finished: string, wait: string, serving: string, desk: string, operator: string, source: string}> $tickets
 * @var int $total
 * @var int $pages
 * @var list<string> $days
 * @var list<array<string, mixed>> $locations
 * @var list<array<string, mixed>> $services
 * @var string $export
 */
$waitcast_icon     = static fn( string $name ): string => Icons::svg( $name );
$waitcast_location = array();
foreach ( $locations as $waitcast_row ) {
	$waitcast_location[ (int) $waitcast_row['id'] ] = (string) $waitcast_row['name'];
}
?>
<div class="wc-section wc-tickets">
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'ticket' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Tickets', 'waitcast' ); ?></span>
	</h2>

	<form class="wc-admin-card wc-tickets-filter" method="post" action="<?php echo esc_url( Menu::url( Menu::TICKETS ) ); ?>">
		<?php wp_nonce_field( TicketsPage::NONCE, '_wpnonce', false ); ?>
		<h2>
			<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Filter', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-reports-fields">
			<label>
				<span><?php esc_html_e( 'Day', 'waitcast' ); ?></span>
				<select name="day">
					<?php foreach ( $days as $waitcast_day ) : ?>
						<option value="<?php echo esc_attr( $waitcast_day ); ?>" <?php selected( $filter['day'], $waitcast_day ); ?>><?php echo esc_html( ReportsPage::day( $waitcast_day ) ); ?></option>
					<?php endforeach; ?>
				</select>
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
				<span><?php esc_html_e( 'Status', 'waitcast' ); ?></span>
				<select name="status">
					<option value=""><?php esc_html_e( 'All', 'waitcast' ); ?></option>
					<?php foreach ( TicketsPage::statuses() as $waitcast_key => $waitcast_label ) : ?>
						<option value="<?php echo esc_attr( $waitcast_key ); ?>" <?php selected( $filter['status'], $waitcast_key ); ?>><?php echo esc_html( $waitcast_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>
				<span><?php esc_html_e( 'Full name', 'waitcast' ); ?></span>
				<input type="search" name="name" value="<?php echo esc_attr( $filter['name'] ); ?>" autocomplete="off">
			</label>
		</div>
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary wc-btn-inline" name="page" value="1">
				<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Show', 'waitcast' ); ?></span>
			</button>
			<?php if ( '' === $export ) : ?>
				<button type="submit" class="wc-btn wc-btn-neutral" formaction="<?php echo esc_url( add_query_arg( 'action', TicketsPage::CSV_ACTION, admin_url( 'admin-post.php' ) ) ); ?>">
					<?php echo $waitcast_icon( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Download CSV', 'waitcast' ); ?></span>
				</button>
			<?php endif; ?>
		</div>
		<?php if ( 'unavailable' === $export ) : ?>
			<p class="description"><?php echo esc_html( TicketsPage::unavailable() ); ?></p>
		<?php elseif ( '' === $export ) : ?>
			<p class="description"><?php esc_html_e( 'The download holds every ticket of the filtered day with its full name, and is written to the activity log.', 'waitcast' ); ?></p>
		<?php endif; ?>
		<p class="description">
			<?php
			/* translators: %d: how many days a ticket is kept. */
			echo esc_html( sprintf( __( 'Tickets are kept for %d days, then only the daily totals in Reports remain. The name search finds the full name as it was typed, in any case and with or without accents.', 'waitcast' ), DailyJob::RETENTION_DAYS ) );
			?>
		</p>

		<section class="wc-tickets-result" aria-labelledby="waitcast-tickets-title">
			<h2 id="waitcast-tickets-title">
				<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					/* translators: 1: a day, 2: how many tickets match. */
					echo esc_html( sprintf( _n( '%1$s: %2$s ticket', '%1$s: %2$s tickets', $total, 'waitcast' ), ReportsPage::day( $filter['day'] ), number_format_i18n( $total ) ) );
					?>
				</span>
			</h2>
			<?php if ( array() === $tickets ) : ?>
				<p class="wc-reports-empty"><?php esc_html_e( 'No tickets match.', 'waitcast' ); ?></p>
			<?php else : ?>
				<div class="wc-reports-scroll">
					<table class="widefat striped wc-tickets-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Ticket', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Name', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Service', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Kind', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Status', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Issued', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Called', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Finished', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Wait', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Service time', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Desk', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Operator', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Source', 'waitcast' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $tickets as $waitcast_ticket ) : ?>
								<tr>
									<th scope="row" class="wc-tickets-code"><?php echo esc_html( $waitcast_ticket['code'] ); ?></th>
									<?php foreach ( array( 'name', 'service', 'kind', 'status', 'issued', 'called', 'finished', 'wait', 'serving', 'desk', 'operator', 'source' ) as $waitcast_key ) : ?>
										<td><?php echo esc_html( $waitcast_ticket[ $waitcast_key ] ); ?></td>
									<?php endforeach; ?>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php if ( $pages > 1 ) : ?>
					<nav class="wc-admin-actions wc-tickets-pages" aria-label="<?php esc_attr_e( 'Pages', 'waitcast' ); ?>">
						<button type="submit" class="wc-btn wc-btn-neutral" name="page" value="<?php echo esc_attr( (string) ( $filter['page'] - 1 ) ); ?>" <?php disabled( $filter['page'] <= 1 ); ?>>
							<?php echo $waitcast_icon( 'chevron-left' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
							<span><?php esc_html_e( 'Previous', 'waitcast' ); ?></span>
						</button>
						<span class="wc-admin-note">
							<?php
							/* translators: 1: the page shown, 2: how many pages there are. */
							echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'waitcast' ), $filter['page'], $pages ) );
							?>
						</span>
						<button type="submit" class="wc-btn wc-btn-neutral" name="page" value="<?php echo esc_attr( (string) ( $filter['page'] + 1 ) ); ?>" <?php disabled( $filter['page'] >= $pages ); ?>>
							<span><?php esc_html_e( 'Next', 'waitcast' ); ?></span>
							<?php echo $waitcast_icon( 'chevron-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
						</button>
					</nav>
				<?php endif; ?>
			<?php endif; ?>
		</section>
	</form>
</div>
