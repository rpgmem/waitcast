<?php
/**
 * The tickets of an account, for WordPress's privacy tools.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Privacy;

use WaitCast\Model\Services;
use WaitCast\Queue\Codes;
use WaitCast\Queue\DailyJob;
use WaitCast\Queue\TicketSearch;
use WaitCast\Queue\Tickets;
use WaitCast\Queue\TicketService;

/**
 * The personal data exporter and eraser for the tickets tied to an account
 * (#104). A ticket has an account only when another plugin issued it for one
 * (`TicketService::issue()`'s `user_id`); a ticket taken at the issuer or the
 * console has none, so only its 30 days remove it.
 *
 * The export lists each ticket with its name. The erasure removes the name and
 * the link to the account and keeps the ticket, because the daily job still
 * counts it in the day's totals, which hold no name; it is deleted with the
 * rest after 30 days.
 */
final class TicketPersonalData {

	/**
	 * The exporter's and eraser's key.
	 */
	public const KEY = 'waitcast-tickets';

	/**
	 * Tickets per page; WordPress asks for the next page while `done` is
	 * false.
	 */
	public const PAGE = 50;

	/**
	 * Add the exporter and the eraser to WordPress's lists; default priority,
	 * since the order of the lists means nothing.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array<string, mixed> $exporters The exporters.
	 * @return array<string, mixed>
	 */
	public static function exporters( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'WaitCast tickets', 'waitcast' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, mixed> $erasers The erasers.
	 * @return array<string, mixed>
	 */
	public static function erasers( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'WaitCast tickets', 'waitcast' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of an account's tickets, as the exporter answers.
	 *
	 * @param string $email The account's address.
	 * @param int    $page  The page, from 1.
	 * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof \WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$tickets = TicketSearch::forUser( $user->ID, self::PAGE, self::PAGE * ( max( 1, $page ) - 1 ) );
		$data    = array();
		foreach ( $tickets as $ticket ) {
			$service = Services::find( $ticket['service_id'] );
			$data[]  = array(
				'group_id'    => self::KEY,
				'group_label' => __( 'Service tickets', 'waitcast' ),
				'item_id'     => 'waitcast-ticket-' . $ticket['id'],
				'data'        => self::fields(
					array(
						__( 'Ticket', 'waitcast' )   => Codes::full( $ticket ),
						__( 'Day', 'waitcast' )      => $ticket['day'],
						__( 'Service', 'waitcast' )  => null === $service ? '' : (string) $service['name'],
						__( 'Kind', 'waitcast' )     => TicketService::TYPE_PRIORITY === $ticket['type'] ? __( 'Priority service', 'waitcast' ) : __( 'General service', 'waitcast' ),
						__( 'Name', 'waitcast' )     => (string) Encryption::decrypt( $ticket['name_encrypted'] ),
						__( 'Issued', 'waitcast' )   => self::when( $ticket['issued_at'] ),
						__( 'Called', 'waitcast' )   => self::when( $ticket['called_at'] ),
						__( 'Finished', 'waitcast' ) => self::when( $ticket['finished_at'] ),
					)
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $tickets ) < self::PAGE,
		);
	}

	/**
	 * Remove the names of an account's tickets and their link to it.
	 *
	 * Each pass forgets the first page, which then no longer belongs to the
	 * account, so the next pass reads from the start again.
	 *
	 * @param string $email The account's address.
	 * @param int    $page  The page WordPress asks for; unused, see above.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WordPress passes the page; a forgotten ticket leaves the account, so the first page is always the next.
		$user = get_user_by( 'email', $email );
		$done = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		if ( ! $user instanceof \WP_User ) {
			return $done;
		}
		$tickets = TicketSearch::forUser( $user->ID, self::PAGE, 0 );
		$blank   = Encryption::encrypt( '' );
		$removed = 0;
		foreach ( $tickets as $ticket ) {
			$removed += TicketSearch::forget( $ticket['id'], $blank ) ? 1 : 0;
		}
		if ( $removed > 0 ) {
			$done['items_removed']  = true;
			$done['items_retained'] = true;
			$done['messages'][]     = sprintf(
				/* translators: %d: how many days a ticket is kept. */
				__( 'The names on WaitCast tickets were removed. The tickets themselves stay, without a name, until they are deleted %d days after their day.', 'waitcast' ),
				DailyJob::RETENTION_DAYS
			);
		}
		$done['done'] = count( $tickets ) < self::PAGE || $removed < count( $tickets );
		return $done;
	}

	/**
	 * The export's name/value pairs, leaving out the empty ones.
	 *
	 * @param array<string, string> $fields Label => value.
	 * @return list<array{name: string, value: string}>
	 */
	private static function fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $name => $value ) {
			if ( '' !== $value ) {
				$out[] = array(
					'name'  => $name,
					'value' => $value,
				);
			}
		}
		return $out;
	}

	/**
	 * An instant in the site's date and time format, or empty.
	 *
	 * @param int|null $at Unix UTC timestamp.
	 */
	private static function when( ?int $at ): string {
		return null === $at ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $at );
	}
}
