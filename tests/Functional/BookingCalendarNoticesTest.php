<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\DevicesPage;
use WaitCast\Admin\IssuerSettings;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\LocationStructure;
use WaitCast\Admin\Menu;
use WaitCast\Bookings\Sources;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Booking;
use WaitCast\Issuer\Mode;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\QueueTerm;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WP_UnitTestCase;

/**
 * Why a linked calendar does not show on the issuers (#436): the reason per
 * calendar on the Queues and services tab, and the issuer screen's notice.
 *
 * @covers \WaitCast\Issuer\Booking
 * @covers \WaitCast\Admin\LocationStructure
 * @covers \WaitCast\Admin\IssuerSettings
 * @covers \WaitCast\Admin\LocationsPage
 * @covers \WaitCast\Admin\DevicesPage
 */
final class BookingCalendarNoticesTest extends WP_UnitTestCase {

	private int $location;
	private int $queue;

	public function set_up(): void {
		parent::set_up();
		Sources::reset();
		add_action( Sources::ACTION, array( self::class, 'register' ), 10, 2 );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->queue    = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
	}

	public function tear_down(): void {
		$_GET = array();
		remove_all_actions( Sources::ACTION );
		Sources::reset();
		parent::tear_down();
	}

	/**
	 * A source that books calendar 7 and refuses 8, and one that only reads
	 * codes.
	 *
	 * @param Sources $sources The registry.
	 * @param int     $api     The contract's version.
	 */
	public static function register( Sources $sources, int $api ): void {
		if ( Sources::API_VERSION !== $api ) {
			return;
		}
		$sources->add(
			'shop',
			array(
				'label'     => 'Shop',
				'calendars' => static fn(): array => array(
					'7' => 'Visits',
					'8' => 'Members only',
				),
				'resolve'   => static fn(): mixed => null,
				'attended'  => static function (): void {},
				'terms'     => static fn( string $calendar ): ?array => '7' === $calendar ? array( 'consent' => 'I agree.' ) : null,
				'days'      => static fn(): array => array(),
				'slots'     => static fn(): array => array(),
				'book'      => static fn(): array => array(),
			)
		);
		$sources->add(
			'codes',
			array(
				'label'     => 'Codes',
				'calendars' => static fn(): array => array( '1' => 'Front desk' ),
				'resolve'   => static fn(): mixed => null,
				'attended'  => static function (): void {},
			)
		);
	}

	public function test_it_names_why_each_calendar_is_left_out(): void {
		self::assertSame( '', Booking::unbookable( 'shop:7' ) );
		self::assertSame( Booking::UNBOOKABLE_REFUSED, Booking::unbookable( 'shop:8' ) );
		self::assertSame( Booking::UNBOOKABLE_READS_ONLY, Booking::unbookable( 'codes:1' ) );
		self::assertSame( Booking::UNBOOKABLE_GONE, Booking::unbookable( 'shop:9' ) );
		self::assertSame( Booking::UNBOOKABLE_GONE, Booking::unbookable( 'gone:1' ) );
		self::assertSame( Booking::UNBOOKABLE_GONE, Booking::unbookable( 'no-colon' ) );
	}

	public function test_the_tab_names_each_calendar_once_with_its_reason(): void {
		$this->service( 'Off', 'shop:8', false );
		$this->service( 'Members', 'shop:8' );
		$this->service( 'Members again', 'shop:8' );
		$this->service( 'Desk', 'codes:1' );
		$this->service( 'Old', 'shop:9' );
		$this->service( 'Walk-in', '' );

		$notices = $this->notices();

		self::assertCount( 3, $notices );
		self::assertStringContainsString( 'Shop: Members only, linked to Members:', $notices[0] );
		self::assertStringContainsString( 'does not let an issuer book it', $notices[0] );
		self::assertStringContainsString( 'Codes: Front desk, linked to Desk:', $notices[1] );
		self::assertStringContainsString( 'reads booking codes but does not book', $notices[1] );
		self::assertStringContainsString( 'shop:9, linked to Old, is no longer offered', $notices[2] );
	}

	public function test_a_bookable_calendar_with_no_issuer_that_books_says_so(): void {
		$this->service( 'Visits', 'shop:7' );
		self::assertSame( array( $this->noIssuer() ), $this->notices() );

		$tickets = $this->issuer( Mode::TICKETS );
		self::assertSame( array( $this->noIssuer() ), $this->notices() );

		$both = $this->issuer( Mode::BOTH );
		self::assertSame( array(), $this->notices() );

		Devices::update( $both, array( 'revoked_at' => time() ) );
		self::assertSame( array( $this->noIssuer() ), $this->notices(), 'A revoked issuer books nothing.' );
		self::assertGreaterThan( 0, $tickets );
	}

	public function test_no_issuer_notice_without_a_bookable_calendar(): void {
		$this->service( 'Members', 'shop:8' );
		self::assertNotContains( $this->noIssuer(), $this->notices() );
		self::assertSame( array(), LocationStructure::calendarNotices( $this->location, array() ) );
	}

	public function test_the_issuer_screen_warns_when_it_books_with_nothing_bookable(): void {
		$this->service( 'Members', 'shop:8' );
		$tickets  = $this->device( $this->issuer( Mode::TICKETS ) );
		$bookings = $this->device( $this->issuer( Mode::BOOKINGS ) );

		self::assertSame( '', IssuerSettings::bookingNotice( $tickets ) );
		self::assertStringContainsString( 'does not show "Book another day"', IssuerSettings::bookingNotice( $bookings ) );
		self::assertFalse( Booking::offersCalendar( $this->location ) );

		$this->service( 'Visits', 'shop:7' );
		self::assertTrue( Booking::offersCalendar( $this->location ) );
		self::assertSame( '', IssuerSettings::bookingNotice( $bookings ) );
	}

	public function test_the_screens_print_the_warnings(): void {
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->service( 'Members', 'shop:8' );
		$issuer = $this->issuer( Mode::BOOKINGS );

		$queues = $this->screen( LocationsPage::class, Menu::LOCATIONS, array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_QUEUES ) );
		self::assertStringContainsString( 'data-wc-calendar-notice', $queues );
		self::assertStringContainsString( 'Some booking calendars do not show on the issuers', $queues );
		self::assertStringContainsString( 'Shop: Members only, linked to Members:', $queues );
		$desks = $this->screen( LocationsPage::class, Menu::LOCATIONS, array( 'location' => (string) $this->location, 'tab' => LocationsPage::TAB_DESKS ) );
		self::assertStringNotContainsString( 'data-wc-calendar-notice', $desks, 'Only the Queues and services tab reads the calendars.' );

		$screen = $this->screen( DevicesPage::class, Menu::DEVICES, array( 'issuer' => (string) $issuer ) );
		self::assertStringContainsString( 'data-wc-booking-notice', $screen );
		self::assertStringContainsString( 'tab=' . LocationsPage::TAB_QUEUES, $screen );
		self::assertStringContainsString( 'Open Queues and services', $screen );
		Locations::update( $this->location, array( 'queue_term' => QueueTerm::AREA ) );
		self::assertStringContainsString( 'Open Areas and services', $this->screen( DevicesPage::class, Menu::DEVICES, array( 'issuer' => (string) $issuer ) ), 'The link names the location\'s term (#583).' );

		$this->service( 'Visits', 'shop:7' );
		self::assertStringNotContainsString( 'data-wc-booking-notice', $this->screen( DevicesPage::class, Menu::DEVICES, array( 'issuer' => (string) $issuer ) ) );
	}

	/**
	 * Print a section for a query.
	 *
	 * @param class-string         $page    The section's class.
	 * @param string               $section The section.
	 * @param array<string, string> $query  More GET arguments.
	 */
	private function screen( string $page, string $section, array $query ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => $section,
		);
		ob_start();
		$page::render();
		return (string) ob_get_clean();
	}

	/**
	 * Add a service linked to a calendar.
	 *
	 * @param string $name     The name.
	 * @param string $calendar `<source>:<calendar>`, or ''.
	 * @param bool   $active   Whether it is active.
	 */
	private function service( string $name, string $calendar, bool $active = true ): void {
		static $position = 0;
		++$position;
		Services::insert(
			array(
				'location_id'      => $this->location,
				'queue_id'         => $this->queue,
				'name'             => $name,
				'prefix_general'   => chr( 64 + ( $position % 26 ) + 1 ),
				'position'         => $position,
				'active'           => $active,
				'booking_calendar' => $calendar,
			)
		);
	}

	/**
	 * The tab's notices.
	 *
	 * @return list<string>
	 */
	private function notices(): array {
		return LocationStructure::calendarNotices( $this->location, LocationStructure::queues( $this->location, array() ) );
	}

	/**
	 * The sentence for a location with no issuer that books.
	 */
	private function noIssuer(): string {
		return 'A calendar here can be booked, but no issuer of this location offers bookings. On Devices, open an issuer\'s Configure and set What this issuer offers to Bookings or Tickets and bookings.';
	}

	/**
	 * A paired issuer of the location in a mode, by id.
	 *
	 * @param string $mode The mode.
	 */
	private function issuer( string $mode ): int {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$device = DeviceAuth::authenticate( $claim['token'], time() );
		self::assertIsArray( $device );
		$id = (int) $device['device']['id'];
		if ( Mode::TICKETS !== $mode ) {
			self::assertTrue( Mode::save( $id, $mode ) );
		}
		return $id;
	}

	/**
	 * A device's row.
	 *
	 * @param int $id The id.
	 * @return array<string, mixed>
	 */
	private function device( int $id ): array {
		$device = Devices::find( $id );
		self::assertIsArray( $device );
		return $device;
	}
}
