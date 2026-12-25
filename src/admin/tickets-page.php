<?php
/**
 * WaitCast → Tickets.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Capture;
use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketSearch;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;

/**
 * The tickets still kept, one day at a time, with the full name (#109): how
 * a manager confirms whether and when someone was served, during the
 * {@see DailyJob::RETENTION_DAYS} days a ticket lives.
 *
 * The filter form posts with a nonce and the screen answers the same
 * request, so a searched name never reaches an address, a server log or the
 * browser history; the name is matched by its keyed hash, because the
 * stored one is encrypted.
 *
 * The day can be downloaded as CSV (#573) by whoever may audit personal
 * data ({@see EXPORT_CAPABILITY}), posted from the same form so the name
 * still never reaches an address; every download is written to Free Form
 * Certificate's activity log, without the name, and refused while that log
 * cannot be written.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Filter array{day: string, location: int, service: int, status: string, name: string, name_hash: string, page: int}
 */
final class TicketsPage {

	public const CAPABILITY = Roles::VIEW_TICKETS;

	/**
	 * The nonce's action.
	 */
	public const NONCE = 'waitcast_tickets';

	/**
	 * Tickets a page.
	 */
	public const PER_PAGE = 50;

	/**
	 * The capability the download needs on top of {@see CAPABILITY}: the
	 * audit's, since the file takes names out of the site (#573).
	 */
	public const EXPORT_CAPABILITY = Roles::VIEW_ACCESS;

	/**
	 * The download's `admin_post_` action.
	 */
	public const CSV_ACTION = 'waitcast_tickets_csv';

	/**
	 * The activity log's action for a download.
	 */
	public const LOG_EXPORTED = 'tickets_exported';

	/**
	 * Tickets read at a time while the CSV is written.
	 */
	public const CSV_CHUNK = 500;

	/**
	 * Hook the download on its `admin_post_` action.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::CSV_ACTION, array( self::class, 'download' ) );
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view tickets.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$filter    = self::requested();
		$found     = TicketSearch::search( $filter, self::PER_PAGE, ( $filter['page'] - 1 ) * self::PER_PAGE );
		$tickets   = array_map( array( self::class, 'row' ), $found['rows'] );
		$total     = $found['total'];
		$pages     = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$days      = self::days();
		$locations = Locations::where( array(), 'name' );
		$services  = Services::where( array(), 'name' );
		$export    = self::exportState();
		require Plugin::dir() . 'templates/admin/tickets.php';
	}

	/**
	 * What the screen offers for the download: `''` when it may be used,
	 * `'unavailable'` while the log that records it cannot be written, and
	 * `'hidden'` for whoever may not audit.
	 */
	public static function exportState(): string {
		if ( ! current_user_can( self::EXPORT_CAPABILITY ) ) {
			return 'hidden';
		}
		return Identity::available() ? '' : 'unavailable';
	}

	/**
	 * Why the download is refused while the log cannot be written.
	 */
	public static function unavailable(): string {
		return __( 'The download needs Free Form Certificate, active and in a version that offers access records, because every download is written to its activity log.', 'waitcast' );
	}

	/**
	 * Send the filtered day as CSV, write the download to Free Form
	 * Certificate's activity log, and stop.
	 */
	public static function download(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( self::EXPORT_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to download tickets.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		if ( ! Identity::available() ) {
			wp_die( esc_html( self::unavailable() ), '', array( 'response' => 503 ) );
		}
		$filter = self::requested();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename( $filter ) . '"' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			self::log( $filter, self::csv( $out, $filter ) );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output, which WP_Filesystem does not write.
		}
		exit;
	}

	/**
	 * Write every ticket of a filter, all its pages, as CSV: a byte-order
	 * mark, `;`-separated like the other reports, durations in whole
	 * seconds, an empty cell where the screen shows a dash, and every cell
	 * neutralised by {@see ReportsPage::cell()},
	 * since names are typed by people.
	 *
	 * @param resource             $out    An open stream.
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @return int How many tickets were written.
	 */
	public static function csv( $out, array $filter ): int {
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream handed in, php://output in use.
		self::line(
			$out,
			array(
				__( 'Day', 'waitcast' ),
				__( 'Ticket', 'waitcast' ),
				__( 'Name', 'waitcast' ),
				__( 'Service', 'waitcast' ),
				__( 'Kind', 'waitcast' ),
				__( 'Status', 'waitcast' ),
				__( 'Issued', 'waitcast' ),
				__( 'Called', 'waitcast' ),
				__( 'Finished', 'waitcast' ),
				__( 'Wait (seconds)', 'waitcast' ),
				__( 'Service time (seconds)', 'waitcast' ),
				__( 'Desk', 'waitcast' ),
				__( 'Operator', 'waitcast' ),
				__( 'Source', 'waitcast' ),
			)
		);
		$written = 0;
		do {
			$found = TicketSearch::search( $filter, self::CSV_CHUNK, $written );
			foreach ( $found['rows'] as $ticket ) {
				// The screen's dash for "nothing" is an empty cell here.
				$row       = array_map( static fn( string $value ): string => '—' === $value ? '' : $value, self::row( $ticket ) );
				$durations = self::durations( $ticket );
				self::line(
					$out,
					array(
						$filter['day'],
						$row['code'],
						$row['name'],
						$row['service'],
						$row['kind'],
						$row['status'],
						$row['issued'],
						$row['called'],
						$row['finished'],
						(string) $durations['wait'],
						(string) $durations['serving'],
						$row['desk'],
						$row['operator'],
						$row['source'],
					)
				);
				++$written;
			}
		} while ( array() !== $found['rows'] && $written < $found['total'] );
		return $written;
	}

	/**
	 * Write the download to Free Form Certificate's activity log: the day,
	 * the filters, whether a name was searched and how many tickets, never
	 * the name.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 * @param int                  $rows   How many tickets the file holds.
	 */
	public static function log( array $filter, int $rows ): void {
		do_action(
			'ffc_log_external_activity', // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Free Form Certificate's action, which writes its activity log.
			Capture::LOG_SOURCE,
			self::LOG_EXPORTED,
			array(
				'day'      => $filter['day'],
				'location' => $filter['location'],
				'service'  => $filter['service'],
				'status'   => $filter['status'],
				'by_name'  => '' !== $filter['name'],
				'rows'     => $rows,
			),
			get_current_user_id()
		);
	}

	/**
	 * The download's file name, from the day.
	 *
	 * @param array<string, mixed> $filter A filter from {@see filter()}.
	 * @phpstan-param Filter $filter
	 */
	public static function filename( array $filter ): string {
		return 'waitcast-tickets-' . $filter['day'] . '.csv';
	}

	/**
	 * How long a ticket waited to be called and how long it was served, in
	 * seconds, or null where a time is missing.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 * @return array{wait: int|null, serving: int|null}
	 */
	public static function durations( array $ticket ): array {
		$called   = $ticket['called_at'];
		$finished = $ticket['finished_at'];
		return array(
			'wait'    => null === $called ? null : max( 0, $called - $ticket['issued_at'] ),
			'serving' => null === $called || null === $finished ? null : max( 0, $finished - $called ),
		);
	}

	/**
	 * The filter of this request: what the form posted, when its nonce
	 * holds; otherwise today with nothing else set.
	 *
	 * @return Filter
	 */
	public static function requested(): array {
		$posted = array();
		if ( isset( $_POST['_wpnonce'] ) && false !== wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE ) ) {
			$posted = wp_unslash( $_POST );
		}
		return self::filter( is_array( $posted ) ? $posted : array() );
	}

	/**
	 * A filter checked: a day among the kept ones (today otherwise), ids,
	 * a known status, the name cleaned and hashed, a page from 1.
	 *
	 * @param array<mixed> $values What was posted.
	 * @return Filter
	 */
	public static function filter( array $values ): array {
		$day    = is_string( $values['day'] ?? null ) ? $values['day'] : '';
		$status = is_string( $values['status'] ?? null ) ? sanitize_key( $values['status'] ) : '';
		$name   = is_string( $values['name'] ?? null ) ? TicketService::cleanName( $values['name'] ) : '';
		$page   = absint( is_scalar( $values['page'] ?? null ) ? $values['page'] : 1 );
		return array(
			'day'       => in_array( $day, self::days(), true ) ? $day : self::days()[0],
			'location'  => absint( is_scalar( $values['location'] ?? null ) ? $values['location'] : 0 ),
			'service'   => absint( is_scalar( $values['service'] ?? null ) ? $values['service'] : 0 ),
			'status'    => isset( self::statuses()[ $status ] ) ? $status : '',
			'name'      => $name,
			'name_hash' => TicketService::nameHash( $name ),
			'page'      => max( 1, $page ),
		);
	}

	/**
	 * The days whose tickets are still kept, newest first, in the site's
	 * timezone: today and the {@see DailyJob::RETENTION_DAYS} before it.
	 *
	 * @return non-empty-list<string>
	 */
	public static function days(): array {
		$today = new \DateTimeImmutable( 'now', wp_timezone() );
		$days  = array();
		for ( $i = 0; $i <= DailyJob::RETENTION_DAYS; $i++ ) {
			$days[] = $today->modify( '-' . $i . ' days' )->format( 'Y-m-d' );
		}
		return $days;
	}

	/**
	 * Each status a ticket may have, and its label.
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return array(
			TicketService::STATUS_ISSUED     => __( 'Waiting', 'waitcast' ),
			TicketService::STATUS_CALLED     => __( 'Called', 'waitcast' ),
			TicketService::STATUS_FINISHED   => __( 'Finished', 'waitcast' ),
			TicketService::STATUS_ABSENT     => __( 'Absent', 'waitcast' ),
			TicketService::STATUS_UNATTENDED => __( 'Unattended', 'waitcast' ),
		);
	}

	/**
	 * A ticket as the list shows it.
	 *
	 * @param array<string, mixed> $ticket The ticket.
	 * @phpstan-param Ticket $ticket
	 * @return array{code: string, name: string, service: string, kind: string, status: string, issued: string, called: string, finished: string, wait: string, serving: string, desk: string, operator: string, source: string}
	 */
	public static function row( array $ticket ): array {
		$durations = self::durations( $ticket );
		$service   = Services::find( $ticket['service_id'] );
		$desk      = null === $ticket['desk_id'] ? null : Desks::find( $ticket['desk_id'] );
		$operator  = null === $ticket['called_by'] ? false : get_userdata( $ticket['called_by'] );
		$name      = '' === $ticket['name_encrypted'] ? null : Encryption::decrypt( $ticket['name_encrypted'] );
		return array(
			'code'     => Codes::full( $ticket ),
			'name'     => null === $name || '' === $name ? '—' : $name,
			'service'  => null === $service ? '—' : (string) $service['name'],
			'kind'     => TicketService::TYPE_PRIORITY === $ticket['type'] ? __( 'Priority', 'waitcast' ) : __( 'General', 'waitcast' ),
			'status'   => self::statuses()[ $ticket['status'] ] ?? $ticket['status'],
			'issued'   => self::time( $ticket['issued_at'] ),
			'called'   => self::time( $ticket['called_at'] ),
			'finished' => self::time( $ticket['finished_at'] ),
			'wait'     => ReportsPage::duration( $durations['wait'] ),
			'serving'  => ReportsPage::duration( $durations['serving'] ),
			'desk'     => null === $desk ? '—' : (string) $desk['label'],
			'operator' => $operator instanceof \WP_User ? $operator->display_name : '—',
			'source'   => self::source( $ticket['source'] ),
		);
	}

	/**
	 * A time of the day in the site's format, or a dash.
	 *
	 * @param int|null $at Unix UTC timestamp.
	 */
	private static function time( ?int $at ): string {
		return null === $at ? '—' : (string) wp_date( (string) get_option( 'time_format' ), $at );
	}

	/**
	 * Write one CSV line with every cell neutralised.
	 *
	 * @param resource           $out   An open stream.
	 * @param array<int, string> $cells The cells.
	 * @phpstan-param list<string> $cells
	 */
	private static function line( $out, array $cells ): void {
		fputcsv( $out, array_map( array( ReportsPage::class, 'cell' ), $cells ), ReportsPage::CSV_SEPARATOR, '"', '' );
	}

	/**
	 * Where a ticket was issued.
	 *
	 * @param string $source The stored source.
	 */
	private static function source( string $source ): string {
		$labels = array(
			TicketService::SOURCE_ISSUER  => __( 'Issuer', 'waitcast' ),
			TicketService::SOURCE_CONSOLE => __( 'Console', 'waitcast' ),
			TicketService::SOURCE_BOOKING => __( 'Booking', 'waitcast' ),
		);
		return $labels[ $source ] ?? $source;
	}
}
