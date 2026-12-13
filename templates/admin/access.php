<?php
/**
 * WaitCast → Access records.
 *
 * Printed by Admin\AccessPage::render(), which hands it whether Free Form
 * Certificate answers (`$available`), the checked `$filter`, the page's
 * `$entries` as masked rows, the `$total` that match and the `$pages` they
 * fill, the `$locations` to filter by, and the report's `$period`, its
 * `$report` rows (Access\EntryReport::rows()) and the `$csv` address of
 * its download.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Access\Retention;
use WaitCast\Access\Roles;
use WaitCast\Admin\AccessPage;
use WaitCast\Access\EntryReport;
use WaitCast\Admin\Menu;
use WaitCast\Admin\ReportsPage;
use WaitCast\Icons;
use WaitCast\Issuer\Purpose;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var bool $available
 * @var array{location: int, document: string, document_hash: string, page: int} $filter
 * @var list<array{visitor: int, when: string, location: string, station: string, name: string, document: string, email: string, photo: bool, account: string, creatable: bool}> $entries
 * @var int $total
 * @var int $pages
 * @var list<array<string, mixed>> $locations
 * @var array{from: string, to: string, location: int} $period
 * @var list<array{day: string, location_id: int, location: string, issuer_id: int, station: string, entries: int, visitors: int}> $report
 * @var string $csv
 */
$waitcast_icon   = static fn( string $name ): string => Icons::svg( $name );
$waitcast_create = $available && current_user_can( Roles::CREATE_ACCESS_USERS );
?>
<div class="wc-section wc-access" data-wc-access-list>
	<h2 class="wc-admin-title wc-section-title">
		<?php echo $waitcast_icon( 'id-card' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Access records', 'waitcast' ); ?></span>
	</h2>

	<?php if ( ! $available ) : ?>
		<div class="wc-admin-state is-warning wc-admin-notice" role="alert">
			<p><?php echo esc_html( Purpose::unavailable() ); ?></p>
		</div>
	<?php endif; ?>

	<form class="wc-admin-card wc-tickets-filter" method="post" action="<?php echo esc_url( Menu::url( Menu::ACCESS ) ); ?>">
		<?php wp_nonce_field( AccessPage::NONCE, '_wpnonce', false ); ?>
		<h2>
			<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Filter', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-reports-fields">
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
				<span><?php esc_html_e( 'CPF or RF', 'waitcast' ); ?></span>
				<input type="search" name="document" value="<?php echo esc_attr( $filter['document'] ); ?>" inputmode="numeric" autocomplete="off">
			</label>
		</div>
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary" name="page" value="1">
				<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Show', 'waitcast' ); ?></span>
			</button>
		</div>
		<p class="description">
			<?php
			/* translators: %d: the fewest days an issuer keeps its records. */
			echo esc_html( sprintf( __( 'Each issuer keeps its records for the days set on its Configure screen, %d at least. The list masks every record; Reveal shows one in full and is written to Free Form Certificate\'s activity log under your name.', 'waitcast' ), Retention::MIN ) );
			?>
		</p>

		<section class="wc-tickets-result" aria-labelledby="waitcast-access-title">
			<h2 id="waitcast-access-title">
				<?php echo $waitcast_icon( 'list' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span>
					<?php
					/* translators: %s: how many entries match. */
					echo esc_html( sprintf( _n( '%s entry', '%s entries', $total, 'waitcast' ), number_format_i18n( $total ) ) );
					?>
				</span>
			</h2>
			<p class="wc-admin-state is-warning" role="alert" data-wc-access-error data-wc-failed="<?php esc_attr_e( 'The record could not be revealed. Try again.', 'waitcast' ); ?>" data-wc-photo-alt="<?php esc_attr_e( 'The visitor\'s photo', 'waitcast' ); ?>" data-wc-link-label="<?php esc_attr_e( 'Link to that account', 'waitcast' ); ?>" hidden></p>
			<p class="wc-admin-state is-success" role="status" data-wc-access-done data-wc-created="<?php esc_attr_e( 'Account created. WordPress sent the person an e-mail to set a password.', 'waitcast' ); ?>" data-wc-linked="<?php esc_attr_e( 'Record linked to the account.', 'waitcast' ); ?>" hidden></p>
			<?php if ( array() === $entries ) : ?>
				<p class="wc-reports-empty"><?php esc_html_e( 'No entries match.', 'waitcast' ); ?></p>
			<?php else : ?>
				<div class="wc-reports-scroll">
					<table class="widefat striped wc-tickets-table wc-access-table">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'Entered', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Station', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Name', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'CPF or RF', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'E-mail', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Photo', 'waitcast' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Account', 'waitcast' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'waitcast' ); ?></span></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $entries as $waitcast_entry ) : ?>
								<tr data-wc-visitor="<?php echo esc_attr( (string) $waitcast_entry['visitor'] ); ?>">
									<td><?php echo esc_html( $waitcast_entry['when'] ); ?></td>
									<td><?php echo esc_html( $waitcast_entry['location'] ); ?></td>
									<td><?php echo esc_html( $waitcast_entry['station'] ); ?></td>
									<td data-wc-field="name"><?php echo esc_html( $waitcast_entry['name'] ); ?></td>
									<td data-wc-field="document"><?php echo esc_html( $waitcast_entry['document'] ); ?></td>
									<td data-wc-field="email"><?php echo esc_html( $waitcast_entry['email'] ); ?></td>
									<td data-wc-field="photo"><?php echo esc_html( $waitcast_entry['photo'] ? __( 'Yes', 'waitcast' ) : '—' ); ?></td>
									<td data-wc-field="account"><?php echo esc_html( $waitcast_entry['account'] ); ?></td>
									<td class="wc-access-actions">
										<button type="button" class="wc-btn wc-btn-caution" data-wc-reveal="<?php echo esc_attr( (string) $waitcast_entry['visitor'] ); ?>" <?php disabled( ! $available ); ?>>
											<?php echo $waitcast_icon( 'eye' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
											<span><?php esc_html_e( 'Reveal', 'waitcast' ); ?></span>
										</button>
										<?php if ( $waitcast_create && $waitcast_entry['creatable'] ) : ?>
											<button type="button" class="wc-btn wc-btn-create" data-wc-account="<?php echo esc_attr( (string) $waitcast_entry['visitor'] ); ?>">
												<?php echo $waitcast_icon( 'user-plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
												<span><?php esc_html_e( 'Create user', 'waitcast' ); ?></span>
											</button>
										<?php endif; ?>
									</td>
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

	<form class="wc-admin-card wc-reports-filter wc-access-report" method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
		<input type="hidden" name="page" value="<?php echo esc_attr( Menu::SLUG ); ?>">
		<input type="hidden" name="section" value="<?php echo esc_attr( Menu::ACCESS ); ?>">
		<h2>
			<?php echo $waitcast_icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			<span><?php esc_html_e( 'Entries per station and day', 'waitcast' ); ?></span>
		</h2>
		<div class="wc-reports-fields">
			<label>
				<span><?php esc_html_e( 'From', 'waitcast' ); ?></span>
				<input type="date" name="report_from" value="<?php echo esc_attr( $period['from'] ); ?>" required>
			</label>
			<label>
				<span><?php esc_html_e( 'To', 'waitcast' ); ?></span>
				<input type="date" name="report_to" value="<?php echo esc_attr( $period['to'] ); ?>" required>
			</label>
			<label>
				<span><?php esc_html_e( 'Location', 'waitcast' ); ?></span>
				<select name="report_location">
					<option value="0"><?php esc_html_e( 'All locations', 'waitcast' ); ?></option>
					<?php foreach ( $locations as $waitcast_row ) : ?>
						<option value="<?php echo esc_attr( (string) $waitcast_row['id'] ); ?>" <?php selected( $period['location'], (int) $waitcast_row['id'] ); ?>><?php echo esc_html( (string) $waitcast_row['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</div>
		<div class="wc-admin-actions">
			<button type="submit" class="wc-btn wc-btn-primary">
				<?php echo $waitcast_icon( 'filter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Show', 'waitcast' ); ?></span>
			</button>
			<?php if ( $available ) : ?>
				<a class="wc-btn wc-btn-neutral" href="<?php echo esc_url( $csv ); ?>">
					<?php echo $waitcast_icon( 'download' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
					<span><?php esc_html_e( 'Download CSV', 'waitcast' ); ?></span>
				</a>
			<?php endif; ?>
		</div>
		<p class="description">
			<?php
			/* translators: %d: the longest period the report covers, in days. */
			echo esc_html( sprintf( __( 'Counts only: how many entries each station recorded on each day, and how many people they were. Nobody is named, here or in the CSV. A period covers %d days at most, today included. Each download is written to Free Form Certificate\'s activity log under your name.', 'waitcast' ), EntryReport::MAX_DAYS ) );
			?>
		</p>
		<?php if ( array() === $report ) : ?>
			<p class="wc-reports-empty"><?php esc_html_e( 'No entries in this period.', 'waitcast' ); ?></p>
		<?php else : ?>
			<div class="wc-reports-scroll">
				<table class="widefat striped wc-reports-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Day', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Location', 'waitcast' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Station', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'Entries', 'waitcast' ); ?></th>
							<th scope="col" class="wc-reports-number"><?php esc_html_e( 'People', 'waitcast' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $report as $waitcast_row ) : ?>
							<tr>
								<td><?php echo esc_html( ReportsPage::day( $waitcast_row['day'] ) ); ?></td>
								<td><?php echo esc_html( $waitcast_row['location'] ); ?></td>
								<td><?php echo esc_html( $waitcast_row['station'] ); ?></td>
								<td class="wc-reports-number"><?php echo esc_html( number_format_i18n( $waitcast_row['entries'] ) ); ?></td>
								<td class="wc-reports-number"><?php echo esc_html( number_format_i18n( $waitcast_row['visitors'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr>
							<th scope="row" colspan="3"><?php esc_html_e( 'Total', 'waitcast' ); ?></th>
							<td class="wc-reports-number"><?php echo esc_html( number_format_i18n( array_sum( array_column( $report, 'entries' ) ) ) ); ?></td>
							<td></td>
						</tr>
					</tfoot>
				</table>
			</div>
		<?php endif; ?>
	</form>
</div>
