<?php
/**
 * WaitCast → Reports.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Content\Kinds;
use WaitCast\Follow\Survey;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Reports\Plays;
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
 * Every grouping is one table (#206), built once by {@see table()} for the
 * screen and the CSV alike: a header of labels and kinds, rows of typed
 * cells and a total. A cell's kind decides how it is written: a count, a
 * duration (`m:ss` on the screen, seconds in the CSV), a share (a percentage),
 * a mean score (one decimal on the screen, two in the CSV), an instant
 * (the site's date and time on the screen, `Y-m-d H:i:s` in the CSV) or text. A table
 * with no total, such as the comments, prints none.
 *
 * @phpstan-import-type Filter from Report
 * @phpstan-import-type Row from Report
 * @phpstan-type Cell array{0: string, 1: string|int|float|null}
 * @phpstan-type Column array{0: string, 1: string, 2: string}
 * @phpstan-type Table array{head: list<Column>, rows: list<list<Cell>>, total: list<Cell>}
 */
final class ReportsPage {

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
	 * Rows a page of the screen; the CSV carries them all.
	 */
	public const PER_PAGE = 15;

	/**
	 * The kinds of a cell.
	 */
	public const TEXT    = 'text';
	public const COUNT   = 'count';
	public const SECONDS = 'seconds';
	public const SHARE   = 'share';
	public const SCORE   = 'score';
	public const INSTANT = 'instant';

	/**
	 * Hook the CSV download on its `admin_post_` action, which WordPress
	 * fires only for a signed-in user.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::CSV_ACTION, array( self::class, 'download' ) );
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view reports.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$filter    = self::requested();
		$shown     = self::page( self::table( $filter ), self::requestedPage() );
		$table     = $shown['table'];
		$page      = $shown['page'];
		$pages     = $shown['pages'];
		$locations = Locations::where( array(), 'name' );
		$services  = Services::where( array(), 'name' );
		$csv       = self::csvUrl( $filter );
		require Plugin::dir() . 'templates/admin/reports.php';
	}

	/**
	 * One page of a table for the screen: at most {@see PER_PAGE} rows, the
	 * total still over the whole period. A page past the last shows the last.
	 *
	 * @param array<string, mixed> $table     A table from table().
	 * @param int                  $requested The page asked for, from 1.
	 * @phpstan-param Table $table
	 * @return array{table: Table, page: int, pages: int}
	 */
	public static function page( array $table, int $requested ): array {
		$pages         = max( 1, (int) ceil( count( $table['rows'] ) / self::PER_PAGE ) );
		$page          = min( max( 1, $requested ), $pages );
		$table['rows'] = array_slice( $table['rows'], ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		return array(
			'table' => $table,
			'page'  => $page,
			'pages' => $pages,
		);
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
		$table = self::table( $filter );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- a stream handed in, php://output in use.
		self::line( $out, array_map( static fn( array $column ): string => $column[1], $table['head'] ) );
		foreach ( $table['rows'] as $row ) {
			self::line( $out, array_map( array( self::class, 'csvCell' ), $row ) );
		}
	}

	/**
	 * A grouping's table: its header, one row per group and the total.
	 *
	 * @param array<string, mixed> $filter A filter from Report::filter().
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	public static function table( array $filter ): array {
		return match ( $filter['group'] ) {
			Report::GROUP_HOUR     => self::hourTable( $filter ),
			Report::GROUP_OPERATOR => self::operatorTable( $filter ),
			Report::GROUP_DESK     => self::deskTable( $filter ),
			Report::GROUP_PAUSES   => self::pauseTable( $filter ),
			Report::GROUP_FORWARDS => self::forwardTable( $filter ),
			Report::GROUP_SCORES   => self::scoreTable( $filter ),
			Report::GROUP_COMMENTS => self::commentTable( $filter ),
			Report::GROUP_PLAYS    => self::playTable( $filter, false ),
			Report::GROUP_PANELS   => self::playTable( $filter, true ),
			default                => self::dailyTable( $filter ),
		};
	}

	/**
	 * A cell for the screen.
	 *
	 * @param array{0: string, 1: string|int|float|null} $cell A cell.
	 */
	public static function screenCell( array $cell ): string {
		return match ( $cell[0] ) {
			self::COUNT   => null === $cell[1] ? '—' : number_format_i18n( (int) $cell[1] ),
			self::INSTANT => null === $cell[1] ? '—' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $cell[1] ),
			self::SECONDS => self::duration( null === $cell[1] ? null : (int) $cell[1] ),
			self::SHARE   => null === $cell[1] ? '—' : number_format_i18n( (float) $cell[1] * 100 ) . '%',
			self::SCORE   => null === $cell[1] ? '—' : number_format_i18n( (float) $cell[1], 1 ),
			default       => (string) $cell[1],
		};
	}

	/**
	 * A cell for the CSV: a duration in whole seconds, a share in whole
	 * percent, and an empty cell where nothing was measured.
	 *
	 * @param array{0: string, 1: string|int|float|null} $cell A cell.
	 */
	public static function csvCell( array $cell ): string {
		if ( null === $cell[1] ) {
			return '';
		}
		return match ( $cell[0] ) {
			self::SHARE => (string) (int) round( (float) $cell[1] * 100 ),
			self::SCORE   => number_format( (float) $cell[1], 2, '.', '' ),
			self::INSTANT => (string) wp_date( 'Y-m-d H:i:s', (int) $cell[1] ),
			default       => (string) $cell[1],
		};
	}

	/**
	 * Whether a column holds figures, aligned to the right.
	 *
	 * @param string $kind A cell's kind.
	 */
	public static function numeric( string $kind ): bool {
		return self::TEXT !== $kind && self::INSTANT !== $kind;
	}

	/**
	 * By day, by service or both, from the daily totals.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function dailyTable( array $filter ): array {
		$by_day     = Report::GROUP_SERVICE !== $filter['group'];
		$by_service = Report::GROUP_DAY !== $filter['group'];
		$head       = array_merge(
			$by_day ? array( self::column( __( 'Day', 'waitcast' ) ) ) : array(),
			array( self::column( __( 'Location', 'waitcast' ) ) ),
			$by_service ? array( self::column( __( 'Service', 'waitcast' ) ) ) : array(),
			array(
				self::column( __( 'Issued', 'waitcast' ), self::COUNT ),
				self::column( __( 'Served', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Absent', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Returned', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Carried', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Reclassified', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( __( 'Unattended', 'waitcast' ), self::COUNT ),
				array( __( 'Mean wait', 'waitcast' ), __( 'Mean wait (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Median wait', 'waitcast' ), __( 'Median wait (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Wait p90', 'waitcast' ), __( 'Wait p90 (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Mean service', 'waitcast' ), __( 'Mean service (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Within target', 'waitcast' ), __( 'Within target (%)', 'waitcast' ), self::SHARE ),
				array( __( 'Absent rate', 'waitcast' ), __( 'Absent rate (%)', 'waitcast' ), self::SHARE ),
			)
		);
		$figures    = static fn( array $f ): array => array(
			array( self::COUNT, $f['issued'] ),
			array( self::COUNT, $f['served'] ),
			array( self::COUNT, $f['absent'] ),
			array( self::COUNT, $f['returned'] ),
			array( self::COUNT, $f['carried'] ),
			array( self::COUNT, $f['reclassified'] ),
			array( self::COUNT, $f['unattended'] ),
			array( self::SECONDS, $f['wait'] ),
			array( self::SECONDS, $f['wait_median'] ),
			array( self::SECONDS, $f['wait_p90'] ),
			array( self::SECONDS, $f['service_time'] ),
			array( self::SHARE, $f['within'] ),
			array( self::SHARE, $f['absent_rate'] ),
		);
		$rows       = array();
		foreach ( Report::rows( $filter ) as $row ) {
			$rows[] = array_merge(
				$by_day ? array( array( self::TEXT, $row['day'] ) ) : array(),
				array( array( self::TEXT, self::name( $row['location'], $row['location_id'] ) ) ),
				$by_service ? array( array( self::TEXT, self::name( $row['service'], $row['service_id'] ) ) ) : array(),
				$figures( $row )
			);
		}
		return array(
			'head'  => $head,
			'rows'  => $rows,
			'total' => $figures( Report::totals( $filter ) ),
		);
	}

	/**
	 * By hour of issue, the peak hours.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function hourTable( array $filter ): array {
		$sum     = array_fill_keys( array( 'issued', 'served', 'absent', 'returned', 'carried', 'wait_seconds', 'wait_count', 'within_target' ), 0 );
		$figures = static fn( array $f ): array => array(
			array( self::COUNT, $f['issued'] ),
			array( self::COUNT, $f['served'] ),
			array( self::COUNT, $f['absent'] ),
			array( self::COUNT, $f['returned'] ),
			array( self::COUNT, $f['carried'] ),
			array( self::SECONDS, Report::mean( $f['wait_seconds'], $f['wait_count'] ) ),
			array( self::SHARE, Report::share( $f['within_target'], $f['issued'] ) ),
			array( self::SHARE, Report::share( $f['absent'], $f['wait_count'] ) ),
		);
		$rows    = array();
		foreach ( Report::hours( $filter ) as $row ) {
			$rows[] = array_merge( array( array( self::TEXT, sprintf( '%02d:00–%02d:59', $row['hour'], $row['hour'] ) ) ), $figures( $row ) );
			$sum    = self::add( $sum, $row );
		}
		return array(
			'head'  => array(
				self::column( __( 'Hour of issue', 'waitcast' ) ),
				self::column( __( 'Issued', 'waitcast' ), self::COUNT ),
				self::column( __( 'Served', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Absent', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Returned', 'tickets counted', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Carried', 'tickets counted', 'waitcast' ), self::COUNT ),
				array( __( 'Mean wait', 'waitcast' ), __( 'Mean wait (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Within target', 'waitcast' ), __( 'Within target (%)', 'waitcast' ), self::SHARE ),
				array( __( 'Absent rate', 'waitcast' ), __( 'Absent rate (%)', 'waitcast' ), self::SHARE ),
			),
			'rows'  => $rows,
			'total' => $figures( $sum ),
		);
	}

	/**
	 * By operator, with their pauses.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function operatorTable( array $filter ): array {
		$sum     = array_fill_keys( array( 'called', 'served', 'absent', 'service_seconds', 'service_count', 'pauses', 'pause_seconds' ), 0 );
		$figures = static fn( array $f ): array => array(
			array( self::COUNT, $f['called'] ),
			array( self::COUNT, $f['served'] ),
			array( self::COUNT, $f['absent'] ),
			array( self::SECONDS, Report::mean( $f['service_seconds'], $f['service_count'] ) ),
			array( self::SHARE, Report::share( $f['absent'], $f['called'] ) ),
			array( self::COUNT, $f['pauses'] ),
			array( self::SECONDS, $f['pause_seconds'] ),
		);
		$rows    = array();
		foreach ( Report::operators( $filter ) as $row ) {
			$rows[] = array_merge( array( array( self::TEXT, self::operator( $row['user_id'] ) ) ), $figures( $row ) );
			$sum    = self::add( $sum, $row );
		}
		return array(
			'head'  => array(
				self::column( __( 'Operator', 'waitcast' ) ),
				self::column( _x( 'Called', 'a report column: the tickets called', 'waitcast' ), self::COUNT ),
				self::column( __( 'Served', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Absent', 'tickets counted', 'waitcast' ), self::COUNT ),
				array( __( 'Mean service', 'waitcast' ), __( 'Mean service (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Absent rate', 'waitcast' ), __( 'Absent rate (%)', 'waitcast' ), self::SHARE ),
				self::column( __( 'Pauses', 'waitcast' ), self::COUNT ),
				array( __( 'Time paused', 'waitcast' ), __( 'Time paused (seconds)', 'waitcast' ), self::SECONDS ),
			),
			'rows'  => $rows,
			'total' => $figures( $sum ),
		);
	}

	/**
	 * By desk.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function deskTable( array $filter ): array {
		$sum     = array_fill_keys( array( 'called', 'served', 'absent', 'service_seconds', 'service_count' ), 0 );
		$figures = static fn( array $f ): array => array(
			array( self::COUNT, $f['called'] ),
			array( self::COUNT, $f['served'] ),
			array( self::COUNT, $f['absent'] ),
			array( self::SECONDS, Report::mean( $f['service_seconds'], $f['service_count'] ) ),
			array( self::SHARE, Report::share( $f['absent'], $f['called'] ) ),
		);
		$rows    = array();
		foreach ( Report::desks( $filter ) as $row ) {
			$desk   = 0 === $row['desk_id'] ? __( 'No desk', 'waitcast' ) : self::name( $row['desk'], $row['desk_id'] );
			$rows[] = array_merge(
				array(
					array( self::TEXT, self::name( $row['location'], $row['location_id'] ) ),
					array( self::TEXT, $desk ),
				),
				$figures( $row )
			);
			$sum    = self::add( $sum, $row );
		}
		return array(
			'head'  => array(
				self::column( __( 'Location', 'waitcast' ) ),
				self::column( __( 'Desk', 'waitcast' ) ),
				self::column( _x( 'Called', 'a report column: the tickets called', 'waitcast' ), self::COUNT ),
				self::column( __( 'Served', 'waitcast' ), self::COUNT ),
				self::column( _x( 'Absent', 'tickets counted', 'waitcast' ), self::COUNT ),
				array( __( 'Mean service', 'waitcast' ), __( 'Mean service (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Absent rate', 'waitcast' ), __( 'Absent rate (%)', 'waitcast' ), self::SHARE ),
			),
			'rows'  => $rows,
			'total' => $figures( $sum ),
		);
	}

	/**
	 * Pauses by operator and reason.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function pauseTable( array $filter ): array {
		$sum     = array(
			'pauses'  => 0,
			'seconds' => 0,
		);
		$figures = static fn( array $f ): array => array(
			array( self::COUNT, $f['pauses'] ),
			array( self::SECONDS, $f['seconds'] ),
			array( self::SECONDS, Report::mean( $f['seconds'], $f['pauses'] ) ),
		);
		$rows    = array();
		foreach ( Report::pauses( $filter ) as $row ) {
			$rows[] = array_merge(
				array(
					array( self::TEXT, self::operator( $row['user_id'] ) ),
					array( self::TEXT, '' !== $row['reason_label'] ? $row['reason_label'] : $row['reason'] ),
				),
				$figures( $row )
			);
			$sum    = self::add( $sum, $row );
		}
		return array(
			'head'  => array(
				self::column( __( 'Operator', 'waitcast' ) ),
				self::column( __( 'Reason', 'waitcast' ) ),
				self::column( __( 'Pauses', 'waitcast' ), self::COUNT ),
				array( __( 'Time paused', 'waitcast' ), __( 'Time paused (seconds)', 'waitcast' ), self::SECONDS ),
				array( __( 'Mean pause', 'waitcast' ), __( 'Mean pause (seconds)', 'waitcast' ), self::SECONDS ),
			),
			'rows'  => $rows,
			'total' => $figures( $sum ),
		);
	}

	/**
	 * Forwards by location, service left, service reached and reason (#741).
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function forwardTable( array $filter ): array {
		$total = 0;
		$rows  = array();
		foreach ( Report::forwards( $filter ) as $row ) {
			$rows[] = array(
				array( self::TEXT, self::name( $row['location'], $row['location_id'] ) ),
				array( self::TEXT, self::name( $row['from_service'], $row['from_service_id'] ) ),
				array( self::TEXT, self::name( $row['service'], $row['service_id'] ) ),
				array( self::TEXT, '' === $row['reason'] ? __( 'No reason given', 'waitcast' ) : ( '' !== $row['reason_label'] ? $row['reason_label'] : $row['reason'] ) ),
				array( self::COUNT, $row['forwards'] ),
			);
			$total += $row['forwards'];
		}
		return array(
			'head'  => array(
				self::column( __( 'Location', 'waitcast' ) ),
				self::column( _x( 'From', 'service a ticket was forwarded from', 'waitcast' ) ),
				self::column( _x( 'To', 'service a ticket was forwarded to', 'waitcast' ) ),
				self::column( __( 'Reason', 'waitcast' ) ),
				self::column( __( 'Forwards', 'waitcast' ), self::COUNT ),
			),
			'rows'  => $rows,
			'total' => array( array( self::COUNT, $total ) ),
		);
	}

	/**
	 * Satisfaction scores by location, service, desk and operator (#222):
	 * the answers, their mean and the share of each score.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function scoreTable( array $filter ): array {
		$labels  = Survey::labels();
		$sum     = array(
			'answers' => 0,
			'total'   => 0,
			'scores'  => array_fill_keys( array_keys( $labels ), 0 ),
		);
		$figures = static function ( array $f ) use ( $labels ): array {
			$cells = array(
				array( self::COUNT, $f['answers'] ),
				array( self::SCORE, $f['answers'] > 0 ? $f['total'] / $f['answers'] : null ),
			);
			foreach ( array_keys( $labels ) as $score ) {
				$cells[] = array( self::SHARE, Report::share( (int) ( $f['scores'][ $score ] ?? 0 ), $f['answers'] ) );
			}
			return $cells;
		};
		$rows    = array();
		foreach ( Report::scores( $filter ) as $row ) {
			$rows[]          = array_merge(
				array(
					array( self::TEXT, self::name( $row['location'], $row['location_id'] ) ),
					array( self::TEXT, self::name( $row['service'], $row['service_id'] ) ),
					array( self::TEXT, 0 === $row['desk_id'] ? __( 'No desk', 'waitcast' ) : self::name( $row['desk'], $row['desk_id'] ) ),
					array( self::TEXT, 0 === $row['user_id'] ? __( 'No operator', 'waitcast' ) : self::operator( $row['user_id'] ) ),
				),
				$figures( $row )
			);
			$sum['answers'] += $row['answers'];
			$sum['total']   += $row['total'];
			foreach ( $row['scores'] as $score => $count ) {
				$sum['scores'][ $score ] += $count;
			}
		}
		$head = array(
			self::column( __( 'Location', 'waitcast' ) ),
			self::column( __( 'Service', 'waitcast' ) ),
			self::column( __( 'Desk', 'waitcast' ) ),
			self::column( __( 'Operator', 'waitcast' ) ),
			self::column( __( 'Answers', 'waitcast' ), self::COUNT ),
			self::column( __( 'Mean score', 'waitcast' ), self::SCORE ),
		);
		foreach ( $labels as $score => $label ) {
			/* translators: 1: a score, 2: what it means, such as "Very bad". */
			$name   = sprintf( __( '%1$d · %2$s', 'waitcast' ), $score, $label );
			$head[] = array( $name, sprintf( '%s (%%)', $name ), self::SHARE );
		}
		return array(
			'head'  => $head,
			'rows'  => $rows,
			'total' => $figures( $sum ),
		);
	}

	/**
	 * The comments still kept, newest first, with no total.
	 *
	 * @param array<string, mixed> $filter A filter.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function commentTable( array $filter ): array {
		$rows = array();
		foreach ( Report::comments( $filter ) as $row ) {
			$rows[] = array(
				array( self::TEXT, $row['day'] ),
				array( self::TEXT, self::name( $row['location'], $row['location_id'] ) ),
				array( self::TEXT, self::name( $row['service'], $row['service_id'] ) ),
				array( self::TEXT, 0 === $row['desk_id'] ? __( 'No desk', 'waitcast' ) : self::name( $row['desk'], $row['desk_id'] ) ),
				array( self::TEXT, $row['comment'] ),
				array( self::COUNT, $row['score'] ),
			);
		}
		return array(
			'head'  => array(
				self::column( __( 'Day', 'waitcast' ) ),
				self::column( __( 'Location', 'waitcast' ) ),
				self::column( __( 'Service', 'waitcast' ) ),
				self::column( __( 'Desk', 'waitcast' ) ),
				self::column( __( 'Comment', 'waitcast' ) ),
				self::column( __( 'Score', 'waitcast' ), self::COUNT ),
			),
			'rows'  => $rows,
			'total' => array(),
		);
	}

	/**
	 * What the panels showed (#649), per item or per item and panel. A kind
	 * that counts by time has no plays, and a message or a notice neither
	 * plays nor seconds: only its first and last time on a screen, so a
	 * panel missing from a notice's rows never showed it. Rows are in order
	 * of the name printed, then of panel.
	 *
	 * @param array<string, mixed> $filter   A filter.
	 * @param bool                 $by_panel Whether each panel has its own row.
	 * @phpstan-param Filter $filter
	 * @return Table
	 */
	private static function playTable( array $filter, bool $by_panel ): array {
		$sum    = array(
			'plays'    => 0,
			'seconds'  => 0,
			'first_at' => null,
			'last_at'  => null,
			'panels'   => array(),
		);
		$timed  = static fn( string $kind ): bool => Plays::KIND_MESSAGE !== $kind && Plays::KIND_EMERGENCY !== $kind;
		$played = static fn( string $kind ): bool => $timed( $kind ) && Kinds::COUNTS_TIME !== Kinds::value( $kind, 'counts', Kinds::COUNTS_PLAYS );
		$rows   = array();
		$found  = Report::plays( $filter, $by_panel, time() );
		// By the name the screen prints, so an item with no title of its own sits among the rest.
		usort( $found, static fn( array $a, array $b ): int => strnatcasecmp( self::playTitle( $a ), self::playTitle( $b ) ) );
		foreach ( $found as $row ) {
			$cells = array(
				array( self::TEXT, self::playTitle( $row ) ),
				array( self::TEXT, self::kindTitle( $row['kind'] ) ),
			);
			if ( $by_panel ) {
				$cells[] = array( self::TEXT, self::panel( $row['device'], $row['device_id'], $row['paired'] ) );
				$cells[] = array( self::TEXT, self::name( $row['location'], $row['location_id'] ) );
			} else {
				$cells[] = array( self::COUNT, $row['panels'] );
			}
			$rows[]          = array_merge(
				$cells,
				array(
					array( self::COUNT, $played( $row['kind'] ) ? $row['plays'] : null ),
					array( self::SECONDS, $timed( $row['kind'] ) ? $row['seconds'] : null ),
					array( self::INSTANT, $row['first_at'] ),
					array( self::INSTANT, $row['last_at'] ),
				)
			);
			$sum['plays']   += $played( $row['kind'] ) ? $row['plays'] : 0;
			$sum['seconds'] += $timed( $row['kind'] ) ? $row['seconds'] : 0;
			$sum['first_at'] = null === $sum['first_at'] ? $row['first_at'] : min( $sum['first_at'], $row['first_at'] );
			$sum['last_at']  = null === $sum['last_at'] ? $row['last_at'] : max( $sum['last_at'], $row['last_at'] );
		}
		$head = array(
			self::column( __( 'Content', 'waitcast' ) ),
			self::column( __( 'Type', 'waitcast' ) ),
		);
		if ( $by_panel ) {
			$head[] = self::column( __( 'Panel', 'waitcast' ) );
			$head[] = self::column( __( 'Location', 'waitcast' ) );
		} else {
			$head[] = self::column( __( 'Panels', 'waitcast' ), self::COUNT );
		}
		$total = array(
			array( self::COUNT, $sum['plays'] ),
			array( self::SECONDS, $sum['seconds'] ),
			array( self::INSTANT, $sum['first_at'] ),
			array( self::INSTANT, $sum['last_at'] ),
		);
		if ( ! $by_panel ) {
			// The panels of the total are the ones that showed anything.
			array_unshift( $total, array( self::COUNT, count( array_unique( array_column( Report::plays( $filter, true, time() ), 'device_id' ) ) ) ) );
		}
		return array(
			'head'  => array_merge(
				$head,
				array(
					self::column( _x( 'Plays', 'what the panels showed', 'waitcast' ), self::COUNT ),
					array( __( 'Time on screen', 'waitcast' ), __( 'Time on screen (seconds)', 'waitcast' ), self::SECONDS ),
					self::column( __( 'First shown', 'waitcast' ), self::INSTANT ),
					self::column( __( 'Last shown', 'waitcast' ), self::INSTANT ),
				)
			),
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * What a kind is called, a message and an emergency notice included.
	 *
	 * @param string $kind A kind of `waitcast_plays`.
	 */
	public static function kindTitle( string $kind ): string {
		$titles = Kinds::titles() + array(
			Plays::KIND_MESSAGE   => __( 'Panel message', 'waitcast' ),
			Plays::KIND_EMERGENCY => __( 'Emergency notice', 'waitcast' ),
		);
		return $titles[ $kind ] ?? $kind;
	}

	/**
	 * A played row's name: the title the panel sent, or, for an item shown
	 * with none (a ticker, an agenda), its kind and id.
	 *
	 * @param array{kind: string, ref: string, title: string} $row A row of Report::plays().
	 */
	public static function playTitle( array $row ): string {
		if ( '' !== $row['title'] ) {
			return $row['title'];
		}
		/* translators: 1: what kind of content it is, 2: its id. */
		return sprintf( __( '%1$s #%2$s', 'waitcast' ), self::kindTitle( $row['kind'] ), strtok( $row['ref'], ':' ) );
	}

	/**
	 * A panel's name, or a note naming its id when it was removed since.
	 *
	 * @param string $label  Its label, empty when it has none.
	 * @param int    $id     Its id.
	 * @param bool   $paired Whether it still exists.
	 */
	public static function panel( string $label, int $id, bool $paired ): string {
		if ( ! $paired ) {
			/* translators: %d: the id of a panel that no longer exists. */
			return sprintf( __( 'Removed panel (#%d)', 'waitcast' ), $id );
		}
		/* translators: %d: a panel's id. */
		return '' !== $label ? $label : sprintf( __( 'Panel #%d', 'waitcast' ), $id );
	}

	/**
	 * A column whose screen and CSV labels are the same.
	 *
	 * @param string $label The label.
	 * @param string $kind  Its cells' kind.
	 * @return Column
	 */
	private static function column( string $label, string $kind = self::TEXT ): array {
		return array( $label, $label, $kind );
	}

	/**
	 * Add a row's figures to a running sum, key by key.
	 *
	 * @param array<string, int>   $sum The sum so far.
	 * @param array<string, mixed> $row A row.
	 * @return array<string, int>
	 */
	private static function add( array $sum, array $row ): array {
		foreach ( array_keys( $sum ) as $key ) {
			$sum[ $key ] += (int) ( $row[ $key ] ?? 0 );
		}
		return $sum;
	}

	/**
	 * An operator's name, or a note naming the id of an account deleted
	 * since. The figures are staff's, shown to who reads reports.
	 *
	 * @param int $user The account id.
	 */
	public static function operator( int $user ): string {
		$account = get_userdata( $user );
		/* translators: %d: the id of an operator's account that no longer exists. */
		return false !== $account ? $account->display_name : sprintf( __( 'Removed operator (#%d)', 'waitcast' ), $user );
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
	 * The page the request asks for; `paged`, because `page` names the screen.
	 */
	private static function requestedPage(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only page number, checked by page().
		return isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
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
