<?php
/**
 * The panel signal at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use WP_UnitTestCase;

/**
 * The signal a state body carries (#912): its address and its heartbeat
 * while the file can be served, nothing when it cannot.
 *
 * @covers \WaitCast\Panel\Signal
 */
final class SignalRulesTest extends WP_UnitTestCase {

	public function test_a_state_carries_the_signal_while_it_can_be_served(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		self::assertSame(
			array(
				'url'       => Signal::url( $location ),
				'heartbeat' => 30,
			),
			Signal::state( $location, 30 )
		);

		$elsewhere = static function ( array $dirs ): array {
			$dirs['baseurl'] = 'https://fake-cdn.example/uploads';
			return $dirs;
		};
		add_filter( 'upload_dir', $elsewhere );
		self::assertNull( Signal::state( $location, 30 ), 'An address off the site is not served.' );
	}
}
