<?php
/**
 * The emergency notice at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WaitCast\Panel\Emergency;
use WaitCast\Panel\Messages;
use WP_Error;
use WP_UnitTestCase;

/**
 * What an emergency notice (#894) relies on: each refusal is a 400 that
 * says why, the longest duration is allowed, the option is never
 * autoloaded, and a stored entry is read only in shape, with the newest
 * one shown.
 *
 * @covers \WaitCast\Panel\Emergency
 */
final class EmergencyRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		delete_option( Emergency::OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	public function tear_down(): void {
		delete_option( Emergency::OPTION );
		parent::tear_down();
	}

	/**
	 * Assert a refusal is a 400 that says why.
	 *
	 * @param string $code   The expected code.
	 * @param mixed  $answer What came back.
	 */
	private static function assertRefused( string $code, mixed $answer ): void {
		self::assertInstanceOf( WP_Error::class, $answer );
		self::assertSame( $code, $answer->get_error_code() );
		self::assertSame( array( 'status' => 400 ), $answer->get_error_data(), $code );
		self::assertSame( Emergency::reasons()[ $code ], $answer->get_error_message(), $code );
	}

	public function test_each_refusal_is_a_bad_request_that_says_why(): void {
		$level = Emergency::DEFAULT_LEVEL;
		self::assertRefused( 'waitcast_emergency_title', Emergency::send( $this->location, $level, ' ', '', 5, time() ) );
		self::assertRefused( 'waitcast_emergency_minutes', Emergency::send( $this->location, $level, 'Leave', '', Messages::MINUTES_MAX + 1, time() ) );
		self::assertRefused( 'waitcast_emergency_level', Emergency::send( $this->location, 'fake-level', 'Leave', '', 5, time() ) );
		self::assertRefused( 'waitcast_emergency_location', Emergency::send( 999999, $level, 'Leave', '', 5, time() ) );
		self::assertRefused( 'waitcast_emergency_panels', Emergency::sendToPanels( array( 999999 ), $level, 'Leave', '', 5, time() ) );
		self::assertRefused( 'waitcast_emergency_where', Emergency::sendTo( false, array(), array(), $level, 'Leave', '', 5, time() ) );
	}

	public function test_the_longest_duration_is_allowed_and_nothing_is_autoloaded(): void {
		global $wpdb;
		$now  = time();
		$sent = Emergency::send( $this->location, Emergency::DEFAULT_LEVEL, 'Leave', '', Messages::MINUTES_MAX, $now );
		self::assertIsArray( $sent );
		self::assertSame( $now + Messages::MINUTES_MAX * MINUTE_IN_SECONDS, $sent['until'] );
		self::assertIsArray( Emergency::send( Emergency::EVERYWHERE, Emergency::DEFAULT_LEVEL, 'Calm', '', 5, $now ) );

		$autoload = static fn(): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Emergency::OPTION ) );
		update_option( Emergency::OPTION, get_option( Emergency::OPTION ), true );
		self::assertTrue( Emergency::end( Emergency::EVERYWHERE, $now ) );
		self::assertContains( $autoload(), array( 'no', 'off' ), 'Ending one notice.' );
		update_option( Emergency::OPTION, get_option( Emergency::OPTION ), true );
		self::assertTrue( Emergency::endNotice( $sent['id'], $now ) );
		self::assertContains( $autoload(), array( 'no', 'off' ), 'Ending a notice everywhere.' );
	}

	public function test_a_location_read_alone_ignores_a_panel_notice(): void {
		update_option(
			Emergency::OPTION,
			array(
				Emergency::panelScope( 1 ) => array(
					'id'    => 'fake-panel',
					'title' => 'Leave',
					'body'  => '',
					'until' => time() + 60,
				),
			)
		);
		self::assertNull( Emergency::current( $this->location, time() ) );
	}

	/**
	 * The notice a location shows from crafted entries.
	 *
	 * @param array<int|string, mixed> $stored The option.
	 */
	private function shown( array $stored ): ?string {
		update_option( Emergency::OPTION, $stored );
		return Emergency::current( $this->location, 1000 )['id'] ?? null;
	}

	public function test_an_entry_is_read_in_shape_and_the_newest_shows(): void {
		$entry = array(
			'title' => 'Leave',
			'body'  => '',
			'until' => 2000,
		);

		self::assertNull( $this->shown( array( $this->location => array( 'id' => 'fake-a' ) + array_diff_key( $entry, array( 'title' => 0 ) ) ) ), 'No title, out of shape.' );
		self::assertSame(
			'fake-everywhere',
			$this->shown(
				array(
					$this->location       => array( 'id' => 'fake-here' ) + $entry,
					Emergency::EVERYWHERE => array(
						'id'      => 'fake-everywhere',
						'sent_at' => 1,
					) + $entry,
				)
			),
			'Without a time, a notice is the oldest.'
		);
		self::assertSame(
			'fake-here',
			$this->shown(
				array(
					$this->location       => array( 'id' => 'fake-here' ) + $entry,
					Emergency::EVERYWHERE => array(
						'id'      => 'fake-everywhere',
						'sent_at' => 0,
					) + $entry,
				)
			)
		);
	}
}
