<?php
/**
 * The panel configuration at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Config;
use WP_Error;
use WP_UnitTestCase;

/**
 * What a panel's configuration (#912) reads and refuses at its edges: a
 * stored queue id of 0, or below 1, is left out, and a value that does not
 * fit is a 400 naming its setting, and a panel's own volumes (#1019).
 *
 * @covers \WaitCast\Panel\Config
 */
final class ConfigRulesTest extends WP_UnitTestCase {

	public function test_a_stored_queue_below_one_is_left_out(): void {
		$values = Config::of( array( 'settings' => (string) wp_json_encode( array( 'queues' => array( '0', '0.5', 3 ) ) ) ) );
		self::assertSame( array( 3 ), $values['queues'] );
	}

	public function test_a_panel_volumes_read_held_to_their_bounds_and_follow_the_site_where_absent(): void {
		self::assertSame( array( 'chime_volume' => null, 'content_volume' => null, 'stream_volume' => null ), array_intersect_key( Config::defaults(), Config::VOLUMES ) );
		$read = static fn ( array $stored ): array => Config::of( array( 'settings' => (string) wp_json_encode( $stored ) ) );
		$values = $read( array( 'chime_volume' => 120, 'content_volume' => 10, 'stream_volume' => '40' ) );
		self::assertSame( 100, $values['chime_volume'], 'Held to the most.' );
		self::assertSame( 30, $values['content_volume'], 'Held to the fewest.' );
		self::assertNull( $values['stream_volume'], 'Only a whole number is read.' );

		self::assertSame( array( 'chime' => 90, 'content' => 70, 'stream' => 45 ), Config::volumes( Config::defaults() ), 'The site\'s, where the panel has none.' );
		self::assertSame( array( 'chime' => 60, 'content' => 40, 'stream' => 40 ), Config::volumes( $read( array( 'chime_volume' => 60 ) ) ), 'A lowered chime holds the site\'s content and streams to its cap.' );
		self::assertSame( array( 'chime' => 90, 'content' => 35, 'stream' => 20 ), Config::volumes( $read( array( 'content_volume' => 35, 'stream_volume' => 20 ) ) ) );
		self::assertSame( array( 'chime' => 50, 'content' => 30, 'stream' => 30 ), Config::volumes( $read( array( 'chime_volume' => 50, 'content_volume' => 80, 'stream_volume' => 80 ) ) ), 'A stored value above the cap plays at the cap.' );
	}

	public function test_a_panel_volume_saves_empty_or_whole_within_its_bounds_and_below_the_chime(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );
		$panel = (int) $claim['device']['id'];

		$saved = Config::save( $panel, array( 'chime_volume' => '80', 'content_volume' => 60, 'stream_volume' => 15 ) );
		self::assertIsArray( $saved );
		self::assertSame( array( 80, 60, 15 ), array( $saved['chime_volume'], $saved['content_volume'], $saved['stream_volume'] ) );
		self::assertSame( 80, Config::of( (array) Devices::find( $panel ) )['chime_volume'], 'Stored.' );
		$cleared = Config::save( $panel, array( 'chime_volume' => '' ) );
		self::assertIsArray( $cleared );
		self::assertNull( $cleared['chime_volume'], 'Empty follows the site again.' );
		self::assertSame( 60, Config::of( (array) Devices::find( $panel ) )['content_volume'], 'A save without a volume keeps the stored one.' );

		$refusals = array(
			'chime_volume'   => array( 49, 101, '7.5', '-60', 'x', array( 80 ), true ),
			'content_volume' => array( 29, 81 ),
			'stream_volume'  => array( 14, 81 ),
		);
		foreach ( $refusals as $key => $values ) {
			foreach ( $values as $value ) {
				$refused = Config::save( $panel, array( $key => $value ) );
				self::assertInstanceOf( WP_Error::class, $refused, $key . ' ' . wp_json_encode( $value ) );
				self::assertSame( $key, $refused->get_error_data()['key'] ?? null );
			}
		}
		self::assertSame( 'content_volume', Config::save( $panel, array( 'chime_volume' => 70, 'content_volume' => 51 ) )->get_error_data()['key'] ?? null, 'The content stays 20 points below the panel\'s chime.' );
		self::assertSame( 'stream_volume', Config::save( $panel, array( 'chime_volume' => 70, 'content_volume' => 50, 'stream_volume' => 51 ) )->get_error_data()['key'] ?? null );
		self::assertIsArray( Config::save( $panel, array( 'chime_volume' => 70, 'content_volume' => 50, 'stream_volume' => 50 ) ), 'At the cap is allowed.' );
		self::assertSame( 'content_volume', Config::save( $panel, array( 'chime_volume' => null, 'content_volume' => 71, 'stream_volume' => null ) )->get_error_data()['key'] ?? null, 'Without a chime of its own, the site\'s chime sets the cap.' );
	}

	public function test_a_value_that_does_not_fit_is_a_400_naming_its_setting(): void {
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$pairing  = Pairing::create( Devices::KIND_PANEL, $location, 'Hall', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '', time() );
		self::assertIsArray( $claim );

		$refusal = Config::save( (int) $claim['device']['id'], array( 'layout' => 'fake-layout' ) );
		self::assertSame(
			array(
				'status' => 400,
				'key'    => 'layout',
			),
			$refusal->get_error_data()
		);
	}
}
