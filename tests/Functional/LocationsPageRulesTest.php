<?php
/**
 * The Locations screen's rules, called directly.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use WaitCast\Access\Roles;
use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\Menu;
use WaitCast\Issuer\PaperHeader;
use WaitCast\Issuer\PaperNotes;
use WaitCast\Model\Closures;
use WaitCast\Model\Desks;
use WaitCast\Model\Locations;
use WaitCast\Model\OpeningHours;
use WaitCast\Model\Queues;
use WaitCast\Model\Services;
use WaitCast\Push\TicketAlerts;
use WaitCast\Queue\DayClose;
use WP_UnitTestCase;

/**
 * What the Locations screen (#844) does at its edges: the 403 a visitor
 * gets, a form for a location that is gone, each action it routes, the
 * list's counts and notices, the general form's notes and the line each
 * refusal names, the tickets-ahead alert's range, and the ids it reads.
 *
 * @covers \WaitCast\Admin\LocationsPage
 */
final class LocationsPageRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( LocationsPage::NONCE );
		self::reset();
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		self::reset();
		parent::tear_down();
	}

	/**
	 * Empty the screen's state between requests.
	 */
	private static function reset(): void {
		foreach ( array( 'errors', 'old' ) as $name ) {
			( new ReflectionProperty( LocationsPage::class, $name ) )->setValue( null, array() );
		}
	}

	/**
	 * The errors the last form left.
	 *
	 * @return array<string, string>
	 */
	private static function errors(): array {
		return ( new ReflectionProperty( LocationsPage::class, 'errors' ) )->getValue();
	}

	/**
	 * The screen as a query renders it.
	 *
	 * @param array<string, string> $query The address's query.
	 */
	private function render( array $query = array() ): string {
		$_GET = $query + array(
			'page'    => Menu::SLUG,
			'section' => Menu::LOCATIONS,
		);
		ob_start();
		LocationsPage::render();
		return (string) ob_get_clean();
	}

	/**
	 * The general form, with fields changed.
	 *
	 * @param array<string, string> $fields Fields to change.
	 * @return array<string, string>
	 */
	private function general( array $fields = array() ): array {
		return $fields + array(
			'waitcast_action' => 'save_general',
			'location'        => (string) $this->location,
			'name'            => 'Reception',
			'active'          => '1',
		);
	}

	public function test_a_visitor_gets_a_403_from_the_form_and_the_screen(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		add_filter(
			'wp_die_handler',
			static fn(): callable => static function ( $message, $title, $args ): void {
				unset( $message, $title );
				throw new RuntimeException( (string) ( $args['response'] ?? '' ) );
			}
		);
		foreach ( array( 'process' => static fn() => LocationsPage::process( array() ), 'render' => static fn() => LocationsPage::render() ) as $what => $call ) {
			try {
				$call();
				self::fail( $what );
			} catch ( RuntimeException $refused ) {
				self::assertSame( '403', $refused->getMessage(), $what );
			}
		}
	}

	public function test_a_form_for_a_location_that_is_gone_tries_nothing(): void {
		self::assertNull( LocationsPage::process( array( 'waitcast_action' => 'save_general' ) + $this->general( array( 'location' => '999999' ) ) ) );
		self::assertSame( array( 'form' ), array_keys( self::errors() ) );
	}

	public function test_each_action_is_routed(): void {
		self::assertStringContainsString( 'done=saved', (string) LocationsPage::process( $this->general() ) );

		LocationsPage::process(
			array(
				'waitcast_action'    => 'save_call_order',
				'location'           => (string) $this->location,
				'follow_alert_ahead' => '5',
			)
		);
		self::assertSame( 5, (int) Locations::find( $this->location )['follow_alert_ahead'] );

		$url = (string) LocationsPage::process(
			array(
				'waitcast_action' => 'delete_location',
				'location'        => (string) $this->location,
			)
		);
		self::assertNull( Locations::find( $this->location ) );
		self::assertStringContainsString( 'done=deleted', $url );
		self::assertStringNotContainsString( 'location=', $url );
	}

	public function test_a_kept_value_is_said_unless_the_form_has_its_own_error(): void {
		$kept = 'A value out of its range kept its saved setting.';
		self::assertStringContainsString( $kept, $this->render( array( 'kept' => '1' ) ) );
		self::assertStringNotContainsString( $kept, $this->render() );

		( new ReflectionProperty( LocationsPage::class, 'errors' ) )->setValue( null, array( 'form' => 'fake-own-error' ) );
		$html = $this->render( array( 'kept' => '1' ) );
		self::assertStringContainsString( 'fake-own-error', $html );
		self::assertStringNotContainsString( $kept, $html );
	}

	public function test_the_list_and_a_location_that_is_gone_are_drawn_once(): void {
		self::assertSame( 1, substr_count( $this->render(), 'class="wc-section wc-locations"' ) );
		self::assertSame( 1, substr_count( $this->render( array( 'location' => '999999' ) ), 'class="wc-section wc-locations"' ) );
	}

	public function test_a_close_past_its_undo_window_settles_before_the_card(): void {
		for ( $day = 0; $day < 7; $day++ ) {
			OpeningHours::insert(
				array(
					'location_id' => $this->location,
					'weekday'     => $day,
					'opens'       => '00:00',
					'closes'      => '23:59',
					'last_issue'  => '23:58',
				)
			);
		}
		$manager = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$closed  = DayClose::closeAt( $manager, $this->location, 0, Locations::LEFTOVER_DISCARD, time() - DayClose::UNDO_SECONDS - 5 );
		self::assertTrue( $closed );
		self::assertNotNull( DayClose::pending( $this->location ) );
		$this->render( array( 'location' => (string) $this->location ) );
		self::assertNull( DayClose::pending( $this->location ) );
	}

	public function test_an_address_names_a_location_only_when_there_is_one(): void {
		self::assertStringNotContainsString( 'location=', LocationsPage::url() );
		self::assertStringNotContainsString( 'location=', LocationsPage::url( 0 ) );
		self::assertStringContainsString( 'location=7', LocationsPage::url( 7 ) );
	}

	public function test_the_list_counts_each_location_s_own_and_the_closures_from_today(): void {
		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		$queue = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		Services::insert(
			array(
				'location_id' => $this->location,
				'queue_id'    => $queue,
				'name'        => 'Help',
			)
		);
		Desks::insert(
			array(
				'location_id' => $this->location,
				'label'       => 'Desk 1',
			)
		);
		$today = (string) wp_date( 'Y-m-d' );
		foreach ( array( '-1 day', '+0 day', '+1 day' ) as $shift ) {
			Closures::insert(
				array(
					'location_id' => $this->location,
					'day'         => (string) wp_date( 'Y-m-d', (int) strtotime( $today . ' 12:00 ' . $shift ) ),
				)
			);
		}
		$rows = array_column( LocationsPage::summaries(), null, 'name' );
		self::assertCount( 2, $rows );
		self::assertSame( array( 1, 1, 2 ), array( $rows['Reception']['services'], $rows['Reception']['desks'], $rows['Reception']['closures'] ) );
		self::assertSame( array( 0, 0, 0 ), array( $rows['Annex']['services'], $rows['Annex']['desks'], $rows['Annex']['closures'] ) );
		self::assertSame( $other, $rows['Annex']['id'] );
	}

	public function test_the_general_form_saves_the_notes(): void {
		$post = $this->general();
		foreach ( PaperNotes::COLUMNS as $column ) {
			$post[ $column ] = ' Note ' . $column . ' ';
		}
		LocationsPage::process( $post );
		$row = Locations::find( $this->location );
		foreach ( PaperNotes::COLUMNS as $column ) {
			self::assertSame( 'Note ' . $column, $row[ $column ], $column );
		}
	}

	public function test_each_refused_line_of_the_general_form_is_named(): void {
		$refusals = array(
			'longitude' => array(
				'latitude'  => '10',
				'longitude' => '999',
			),
			'place'     => array( 'place' => str_repeat( 'p', 151 ) ),
			'paper_header' => array( 'paper_header' => implode( "\n", array_fill( 0, PaperHeader::LINES + 1, 'Line' ) ) ),
			'name'      => array( 'name' => '' ),
		);
		foreach ( PaperNotes::COLUMNS as $column ) {
			$refusals[ $column ] = array( $column => str_repeat( 'n', PaperNotes::MAX + 1 ) );
		}
		foreach ( $refusals as $key => $fields ) {
			self::reset();
			self::assertNull( LocationsPage::process( $this->general( $fields ) ), $key );
			self::assertSame( array( $key ), array_keys( self::errors() ), $key );
		}
	}

	public function test_the_tickets_ahead_alert_keeps_its_range(): void {
		$ahead = static fn( string $value ): array => ( new ReflectionMethod( LocationsPage::class, 'alertField' ) )->invoke( null, array( 'follow_alert_ahead' => $value ) );
		self::assertSame( array( 'follow_alert_ahead' => 1 ), $ahead( '1' ) );
		self::assertSame( array( 'follow_alert_ahead' => TicketAlerts::AHEAD_MAX ), $ahead( (string) TicketAlerts::AHEAD_MAX ) );
		foreach ( array( '', '0', (string) ( TicketAlerts::AHEAD_MAX + 1 ), 'a1', '1a', '100', '01x', '+5' ) as $refused ) {
			self::assertSame( array(), $ahead( $refused ), $refused );
		}
		self::assertSame( array(), ( new ReflectionMethod( LocationsPage::class, 'alertField' ) )->invoke( null, array() ) );
	}

	public function test_every_notice_has_its_words(): void {
		$notice = static fn( string $done ): string => ( new ReflectionMethod( LocationsPage::class, 'notice' ) )->invoke( null, $done, 0 );
		$words  = array(
			'added'           => 'Location added, with one queue. Set its hours next.',
			'imported'        => 'Location created from the file. It has no screens yet: pair its devices, and link again the booking calendars the preview listed.',
			'saved'           => 'Location saved.',
			'deleted'         => 'Location deleted. Its figures stay in the reports.',
			'hours'           => 'Opening hours saved.',
			'closure-added'   => 'Closed day added.',
			'closure-deleted' => 'Closed day removed.',
			'holiday-added'   => 'Holiday added. Every location is closed that day.',
			'holiday-deleted' => 'Holiday removed.',
			'desks'           => 'Desks saved.',
			'day-closing'     => 'Day closed. Issuing and calling stopped; you can still undo it for a few seconds.',
			'day-undone'      => 'Close undone. The day goes on.',
		);
		foreach ( $words as $done => $text ) {
			self::assertSame( $text, $notice( $done ), $done );
		}
		self::assertNotSame( '', $notice( 'queues' ) );
	}

	public function test_an_id_is_digits_only(): void {
		self::assertSame( 12, LocationsPage::int( '12' ) );
		foreach ( array( 'a12', '12a', '-1', '1.5', '' ) as $refused ) {
			self::assertSame( 0, LocationsPage::int( $refused ), $refused );
		}
		self::assertSame( 0, LocationsPage::int( array( '12' ) ) );
		self::assertSame( '-23.5', LocationsPage::coordinate( ' -23,5 ' ) );
	}
}
