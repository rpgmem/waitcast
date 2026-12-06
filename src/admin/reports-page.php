<?php
/**
 * WaitCast → Reports.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Reports\Report;

/**
 * The consolidated figures by day, location and service, and their CSV
 * (#42). The screen is printed on the server with no script: its filters are
 * a GET form, so a report has an address that can be kept or shared with
 * someone who holds the capability.
 *
 * The figures hold no personal data, but they are the reception's, so the
 * screen and the download both check {@see Roles::VIEW_REPORTS}; the
 * download also checks its nonce, through `admin-post.php`.
 *
 * @phpstan-import-type Filter from Report
 * @phpstan-import-type Row from Report
 */
final class ReportsPage {

	public const SLUG = 'waitcast-reports';

	public const CAPABILITY = Roles::VIEW_REPORTS;

	/**
	 * The `admin-post.php` action of the download, and its nonce's.
	 */
	public const CSV_ACTION = 'waitcast_reports_csv';

	/**
	 * The CSV's separator, Free Form Certificate's: a spreadsheet set to
	 * Portuguese splits on it, where it would read a comma as a decimal.
	 */
	public const CSV_SEPARATOR = ';';

	/**
	 * Hook the entry on `admin_menu` at 11, after {@see ContentPage} adds
	 * the WaitCast menu at the default 10; the download on its
	 * `admin_post_` action; the stylesheet on `admin_enqueue_scripts`.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 11 );
		add_action( 'admin_post_' . self::CSV_ACTION, array( self::class, 'download' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add WaitCast → Reports.
	 */
	public static function menu(): void {
		add_submenu_page( ContentPage::SLUG, __( 'Reports', 'waitcast' ), __( 'Reports', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
	}

	/**
	 * The admin stylesheet, on this screen only.
	 *
	 * @param string $hook The screen's hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( get_plugin_page_hookname( self::SLUG, ContentPage::SLUG ) !== $hook ) {
			return;
		}
		wp_enqueue_style( 'waitcast-admin', Plugin::asset( 'css/admin.css' ), array(), Plugin::assetVersion( 'css/admin.css' ) );
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view reports.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$filter    = self::requested();
		$rows      = Report::rows( $filter );
		$totals    = Report::totals( $filter );
		$locations = Locations::where( array(), 'name' );
		$services  = Services::where( array(), 'name' );
		$csv       = self::csvUrl( $filter );
		require Plugin::dir() . 'templates/admin/reports.php';
	}

	/**
	 * Send the CSV of the requested filter, and stop.
	 */
	public static function download(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view reports.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::CSV_ACTION );
		$filter = self::requested();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename( $filter ) . '"' );
		$out = fopen( 'php://output', 'w' );
		if ( false !== $out ) {
			self::csv( $out, $filter );
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output, which WP_Filesystem does not write.
		}
		exit;
	}

	/**
	 * Write the CSV of a filter: a byte-order mark, so a spreadsheet reads
	 * the accents, the header, then one line per row of the screen; the
	 * means in whole seconds.
	 *
	 * @param resource             $out    An open stream.
	 * @param array<string, mixed> $filter A filter from Report::filter().
	 * @phpstan-param Filter $filter
	 */
	public static function csv( $out, array $filter ): void {
		$by_day     = Report::GROUP_SERVICE !== $filter['group'];
		$by_service = Report::GROUP_DAY !== $filter['group'];
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream handed in, php://output in use.
		$header = array_merge(
			$by_day ? array( __( 'Day', 'waitcast' ) ) : array(),
			array( __( 'Location', 'waitcast' ) ),
			$by_service ? array( __( 'Service', 'waitcast' ) ) : array(),
			array(
				__( 'Issued', 'waitcast' ),
				__( 'Served', 'waitcast' ),
				_x( 'Absent', 'tickets counted', 'waitcast' ),
				__( 'Unattended', 'waitcast' ),
				__( 'Mean wait (seconds)', 'waitcast' ),
				__( 'Mean service (seconds)', 'waitcast' ),
			)
		);
		self::line( $out, $header );
		foreach ( Report::rows( $filter ) as $row ) {
			self::line(
				$out,
				array_merge(
					$by_day ? array( $row['day'] ) : array(),
					array( self::name( $row['location'], $row['location_id'] ) ),
					$by_service ? array( self::name( $row['service'], $row['service_id'] ) ) : array(),
					array(
						(string) $row['issued'],
						(string) $row['served'],
						(string) $row['absent'],
						(string) $row['unattended'],
						null === $row['wait'] ? '' : (string) $row['wait'],
						null === $row['service_time'] ? '' : (string) $row['service_time'],
					)
				)
			);
		}
	}

	/**
	 * A cell a spreadsheet will not run: one that opens with `=`, `+`, `-`,
	 * `@`, a tab or a carriage return gets a leading apostrophe. Location and
	 * service names are typed by people.
	 *
	 * @param string $value The cell.
	 */
	public static function cell( string $value ): string {
		return '' !== $value && str_contains( "=+-@\t\r", $value[0] ) ? "'" . $value : $value;
	}

	/**
	 * A location's or service's name, or a note naming its id when it was
	 * deleted since.
	 *
	 * @param string $name The stored name, empty when the row is gone.
	 * @param int    $id   Its id.
	 */
	public static function name( string $name, int $id ): string {
		/* translators: %d: the id of a location or a service that no longer exists. */
		return '' !== $name ? $name : sprintf( __( 'Deleted (#%d)', 'waitcast' ), $id );
	}

	/**
	 * A duration for the screen: `m:ss`, or `h:mm:ss` from an hour on; a
	 * dash when nothing was measured.
	 *
	 * @param int|null $seconds Whole seconds.
	 */
	public static function duration( ?int $seconds ): string {
		if ( null === $seconds ) {
			return '—';
		}
		$hours   = intdiv( $seconds, 3600 );
		$minutes = intdiv( $seconds % 3600, 60 );
		$rest    = $seconds % 60;
		return $hours > 0 ? sprintf( '%d:%02d:%02d', $hours, $minutes, $rest ) : sprintf( '%d:%02d', $minutes, $rest );
	}

	/**
	 * A day for the screen in the site's date format. The day is a wall-clock
	 * date, so it is read and written in UTC and never moves by a timezone.
	 *
	 * @param string $day A day, `Y-m-d`.
	 */
	public static function day( string $day ): string {
		$utc  = new \DateTimeZone( 'UTC' );
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $utc );
		return false === $date ? $day : (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp(), $utc );
	}

	/**
	 * The download's address for a filter, with its nonce, unescaped.
	 *
	 * @param array<string, mixed> $filter A filter from Report::filter().
	 * @phpstan-param Filter $filter
	 */
	public static function csvUrl( array $filter ): string {
		// Not wp_nonce_url(), which escapes for HTML: the template escapes.
		return add_query_arg(
			array_merge(
				array(
					'action'   => self::CSV_ACTION,
					'_wpnonce' => wp_create_nonce( self::CSV_ACTION ),
				),
				$filter
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The download's file name, from the period.
	 *
	 * @param array<string, mixed> $filter A filter from Report::filter().
	 * @phpstan-param Filter $filter
	 */
	public static function filename( array $filter ): string {
		return 'waitcast-report-' . $filter['from'] . '-' . $filter['to'] . '.csv';
	}

	/**
	 * The filter the request asks for, checked by Report::filter().
	 *
	 * @return Filter
	 */
	private static function requested(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only filter; Report::filter() checks every value, and the download checks its nonce before calling this.
		$input = wp_unslash( $_GET );
		return Report::filter( is_array( $input ) ? $input : array(), time() );
	}

	/**
	 * Write one CSV line with every cell neutralised.
	 *
	 * @param resource           $out   An open stream.
	 * @param array<int, string> $cells The cells.
	 * @phpstan-param list<string> $cells
	 */
	private static function line( $out, array $cells ): void {
		fputcsv( $out, array_map( array( self::class, 'cell' ), $cells ), self::CSV_SEPARATOR, '"', '' );
	}
}
