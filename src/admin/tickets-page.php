<?php
/**
 * WaitCast → Tickets.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\Services;
use WaitCast\Plugin;
use WaitCast\Privacy\Encryption;
use WaitCast\Queue\DailyJob;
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
 * stored one is encrypted. There is no download: the screen looks a person
 * up, it does not extract the list.
 *
 * @phpstan-import-type Ticket from Tickets
 * @phpstan-type Filter array{day: string, location: int, service: int, status: string, name: string, name_hash: string, page: int}
 */
final class TicketsPage {

	public const SLUG = 'waitcast-tickets';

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
	 * Hook the entry on `admin_menu` at 11, with the plugin's other screens
	 * after {@see ContentPage} adds the menu at 10, and the stylesheet on
	 * `admin_enqueue_scripts`, at the default priority.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 11 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Add WaitCast → Tickets.
	 */
	public static function menu(): void {
		add_submenu_page( ContentPage::SLUG, __( 'Tickets', 'waitcast' ), __( 'Tickets', 'waitcast' ), self::CAPABILITY, self::SLUG, array( self::class, 'render' ) );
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
			wp_die( esc_html__( 'You do not have permission to view tickets.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$filter    = self::requested();
		$found     = Tickets::search( $filter, self::PER_PAGE, ( $filter['page'] - 1 ) * self::PER_PAGE );
		$tickets   = array_map( array( self::class, 'row' ), $found['rows'] );
		$total     = $found['total'];
		$pages     = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$days      = self::days();
		$locations = Locations::where( array(), 'name' );
		$services  = Services::where( array(), 'name' );
		require Plugin::dir() . 'templates/admin/tickets.php';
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
	 * @return array{code: string, name: string, service: string, kind: string, status: string, issued: string, called: string, finished: string, desk: string, operator: string, source: string}
	 */
	public static function row( array $ticket ): array {
		$service  = Services::find( $ticket['service_id'] );
		$desk     = null === $ticket['desk_id'] ? null : Desks::find( $ticket['desk_id'] );
		$operator = null === $ticket['called_by'] ? false : get_userdata( $ticket['called_by'] );
		$name     = '' === $ticket['name_encrypted'] ? null : Encryption::decrypt( $ticket['name_encrypted'] );
		return array(
			'code'     => $ticket['code'],
			'name'     => null === $name || '' === $name ? '—' : $name,
			'service'  => null === $service ? '—' : (string) $service['name'],
			'kind'     => TicketService::TYPE_PRIORITY === $ticket['type'] ? __( 'Priority', 'waitcast' ) : __( 'General', 'waitcast' ),
			'status'   => self::statuses()[ $ticket['status'] ] ?? $ticket['status'],
			'issued'   => self::time( $ticket['issued_at'] ),
			'called'   => self::time( $ticket['called_at'] ),
			'finished' => self::time( $ticket['finished_at'] ),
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
