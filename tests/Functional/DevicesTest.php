<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Model\DevicePairings;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WP_Error;
use WP_UnitTestCase;

/**
 * Pairing a device, rotating its token and revoking it.
 *
 * @covers \WaitCast\Devices\Pairing
 * @covers \WaitCast\Devices\DeviceAuth
 * @covers \WaitCast\Model\Devices
 * @covers \WaitCast\Model\DevicePairings
 */
final class DevicesTest extends WP_UnitTestCase {

	private const NOW     = 1796637600;
	private const ADDRESS = '203.0.113.7';

	private int $location;

	public function set_up(): void {
		parent::set_up();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
	}

	/**
	 * A fresh pairing's code.
	 *
	 * @param string $kind The device's kind.
	 */
	private function code( string $kind = Devices::KIND_PANEL ): string {
		$pairing = Pairing::create( $kind, $this->location, 'Hall panel', 1, self::NOW );
		self::assertIsArray( $pairing );
		return $pairing['code'];
	}

	/**
	 * A paired device and its token.
	 *
	 * @return array{device: array<string, mixed>, token: string}
	 */
	private function paired(): array {
		$claim = Pairing::claim( $this->code(), self::ADDRESS, self::NOW + 10 );
		self::assertIsArray( $claim );
		return $claim;
	}

	/**
	 * An error's code.
	 *
	 * @param mixed $result A result.
	 */
	private static function errorCode( mixed $result ): string {
		self::assertInstanceOf( WP_Error::class, $result );
		return (string) $result->get_error_code();
	}

	public function test_a_pairing_stores_only_a_keyed_hash_of_its_code(): void {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Entrance', 1, self::NOW );
		self::assertIsArray( $pairing );
		self::assertMatchesRegularExpression( '/^[A-HJKMNP-Z2-9]{8}$/', $pairing['code'] );
		self::assertSame( self::NOW + Pairing::CODE_TTL, $pairing['expires_at'] );

		$row = DevicePairings::find( $pairing['id'] );
		self::assertNotNull( $row );
		self::assertSame( Encryption::hash( $pairing['code'], 'pairing' ), $row['code_hash'] );
		self::assertNotContains( $pairing['code'], array_map( 'strval', $row ) );
	}

	public function test_a_pairing_refuses_an_unknown_kind_or_location(): void {
		self::assertSame( 'waitcast_invalid', self::errorCode( Pairing::create( 'printer', $this->location, 'X', 1, self::NOW ) ) );
		self::assertSame( 'waitcast_invalid', self::errorCode( Pairing::create( Devices::KIND_PANEL, 999999, 'X', 1, self::NOW ) ) );
		self::assertSame( 'waitcast_invalid', self::errorCode( Pairing::create( Devices::KIND_PANEL, $this->location, '  ', 1, self::NOW ) ) );
	}

	public function test_a_claim_returns_the_token_once_and_stores_its_hash(): void {
		$code  = $this->code();
		$claim = Pairing::claim( strtolower( substr( $code, 0, 4 ) . '-' . substr( $code, 4 ) ), self::ADDRESS, self::NOW + 10 );
		self::assertIsArray( $claim );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $claim['token'] );
		self::assertSame( hash( 'sha256', $claim['token'] ), $claim['device']['token_hash'] );
		self::assertSame( Devices::KIND_PANEL, $claim['device']['kind'] );
		self::assertSame( 'Hall panel', $claim['device']['label'] );
		self::assertSame( 1, $claim['device']['paired_by'] );

		$pairing = DevicePairings::where( array( 'code_hash' => Encryption::hash( $code, 'pairing' ) ) )[0];
		self::assertSame( self::NOW + 10, $pairing['used_at'] );
		self::assertSame( $claim['device']['id'], $pairing['device_id'] );
	}

	public function test_a_code_is_spent_once(): void {
		$code = $this->code();
		self::assertIsArray( Pairing::claim( $code, self::ADDRESS, self::NOW + 10 ) );
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( $code, self::ADDRESS, self::NOW + 20 ) ) );
		self::assertCount( 1, Devices::where() );
	}

	public function test_a_code_expires(): void {
		$code = $this->code();
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( $code, self::ADDRESS, self::NOW + Pairing::CODE_TTL ) ) );
		self::assertSame( array(), Devices::where() );
	}

	public function test_a_pairing_whose_location_is_gone_pairs_nothing(): void {
		$code = $this->code();
		Locations::delete( $this->location );
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( $code, self::ADDRESS, self::NOW + 10 ) ) );
	}

	public function test_wrong_codes_lock_the_address_out_for_the_window(): void {
		$code = $this->code();
		for ( $i = 0; $i < Pairing::MAX_FAILURES; $i++ ) {
			self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( 'WRONG' . $i, self::ADDRESS, self::NOW + $i ) ) );
		}
		$locked = Pairing::claim( $code, self::ADDRESS, self::NOW + 60 );
		self::assertSame( 'waitcast_pair_locked', self::errorCode( $locked ) );
		self::assertSame( array( 'status' => 429 ), $locked->get_error_data() );

		// Another address is not affected, and the window ends an hour after
		// the first wrong code.
		self::assertIsArray( Pairing::claim( $code, '198.51.100.1', self::NOW + 60 ) );
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( 'WRONGAGAIN', self::ADDRESS, self::NOW + Pairing::LOCKOUT_WINDOW ) ) );
	}

	public function test_the_lockout_names_no_address(): void {
		Pairing::claim( 'WRONG', self::ADDRESS, self::NOW );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a test reading what was stored.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( Pairing::LOCKOUT_PREFIX ) . '%' ) );
		$cached = wp_using_ext_object_cache();
		if ( ! $cached ) {
			self::assertNotEmpty( $names );
		}
		foreach ( $names as $name ) {
			self::assertStringNotContainsString( self::ADDRESS, (string) $name );
		}
	}

	public function test_old_pairings_are_pruned_when_a_new_one_is_made(): void {
		$this->code();
		Pairing::create( Devices::KIND_PANEL, $this->location, 'Later', 1, self::NOW + Pairing::CODE_TTL + DAY_IN_SECONDS + 1 );
		self::assertCount( 1, DevicePairings::where() );
	}

	public function test_a_token_names_its_device(): void {
		$claim = $this->paired();
		$auth  = DeviceAuth::authenticate( $claim['token'], self::NOW + 60 );
		self::assertIsArray( $auth );
		self::assertSame( $claim['device']['id'], $auth['device']['id'] );
		self::assertNull( $auth['next'] );
	}

	public function test_an_unknown_or_malformed_token_is_refused(): void {
		$this->paired();
		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( str_repeat( 'a', 64 ), self::NOW ) ) );
		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( 'not-a-token', self::NOW ) ) );
		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( '', self::NOW ) ) );
	}

	public function test_the_token_rotates_after_a_day(): void {
		$claim = $this->paired();
		$day   = self::NOW + 10 + DeviceAuth::ROTATE_AFTER;

		$auth = DeviceAuth::authenticate( $claim['token'], $day );
		self::assertIsArray( $auth );
		self::assertSame( DeviceAuth::next( $claim['token'] ), $auth['next'] );

		// A lost answer: the same next token is offered again.
		$again = DeviceAuth::authenticate( $claim['token'], $day + 5 );
		self::assertIsArray( $again );
		self::assertSame( $auth['next'], $again['next'] );

		// The first request with it promotes it.
		$next     = (string) $auth['next'];
		$promoted = DeviceAuth::authenticate( $next, $day + 10 );
		self::assertIsArray( $promoted );
		self::assertNull( $promoted['next'] );
		$row = Devices::find( (int) $claim['device']['id'] );
		self::assertNotNull( $row );
		self::assertSame( hash( 'sha256', $next ), $row['token_hash'] );
		self::assertSame( hash( 'sha256', $claim['token'] ), $row['previous_token_hash'] );
		self::assertNull( $row['next_token_hash'] );
		self::assertSame( $day + 10, $row['rotated_at'] );

		// The old token survives the grace, then is refused.
		self::assertIsArray( DeviceAuth::authenticate( $claim['token'], $day + 10 + DeviceAuth::GRACE ) );
		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( $claim['token'], $day + 11 + DeviceAuth::GRACE ) ) );

		// Refusing it ends nothing: the new token still works.
		self::assertIsArray( DeviceAuth::authenticate( $next, $day + 600 ) );
	}

	public function test_a_promotion_raced_by_another_request_still_answers(): void {
		$claim = $this->paired();
		$day   = self::NOW + 10 + DeviceAuth::ROTATE_AFTER;
		$auth  = DeviceAuth::authenticate( $claim['token'], $day );
		self::assertIsArray( $auth );
		$hash = hash( 'sha256', (string) $auth['next'] );

		self::assertTrue( Devices::promote( (int) $claim['device']['id'], $hash, $day ) );
		self::assertFalse( Devices::promote( (int) $claim['device']['id'], $hash, $day ) );
		self::assertIsArray( DeviceAuth::authenticate( (string) $auth['next'], $day + 1 ) );
	}

	public function test_a_revoked_device_is_refused_with_every_token(): void {
		$claim = $this->paired();
		$day   = self::NOW + 10 + DeviceAuth::ROTATE_AFTER;
		$auth  = DeviceAuth::authenticate( $claim['token'], $day );
		self::assertIsArray( $auth );

		self::assertTrue( Pairing::revoke( (int) $claim['device']['id'], 1, $day + 1 ) );
		$refused = DeviceAuth::authenticate( $claim['token'], $day + 2 );
		self::assertSame( 'waitcast_device_revoked', self::errorCode( $refused ) );
		self::assertSame( array( 'status' => 401 ), $refused->get_error_data() );
		self::assertSame( 'waitcast_device_revoked', self::errorCode( DeviceAuth::authenticate( (string) $auth['next'], $day + 2 ) ) );

		// Revoking again keeps the first revocation.
		self::assertTrue( Pairing::revoke( (int) $claim['device']['id'], 2, $day + 3 ) );
		$row = Devices::find( (int) $claim['device']['id'] );
		self::assertNotNull( $row );
		self::assertSame( $day + 1, $row['revoked_at'] );
		self::assertSame( 1, $row['revoked_by'] );
	}

	public function test_a_revoked_device_is_refused_with_its_previous_token(): void {
		$claim = $this->paired();
		$day   = self::NOW + 10 + DeviceAuth::ROTATE_AFTER;
		$auth  = DeviceAuth::authenticate( $claim['token'], $day );
		self::assertIsArray( $auth );
		self::assertIsArray( DeviceAuth::authenticate( (string) $auth['next'], $day + 1 ) );
		Pairing::revoke( (int) $claim['device']['id'], 1, $day + 2 );
		self::assertSame( 'waitcast_device_revoked', self::errorCode( DeviceAuth::authenticate( $claim['token'], $day + 3 ) ) );
	}

	public function test_revoking_an_unknown_device_is_a_404(): void {
		$result = Pairing::revoke( 999999, 1, self::NOW );
		self::assertSame( 'waitcast_not_found', self::errorCode( $result ) );
		self::assertSame( array( 'status' => 404 ), $result->get_error_data() );
	}

	public function test_the_public_shape_names_no_hash(): void {
		$claim  = $this->paired();
		$public = Devices::public( $claim['device'] );
		self::assertSame( array( 'id', 'location_id', 'kind', 'label', 'paired_at', 'rotated_at', 'revoked_at' ), array_keys( $public ) );
		self::assertNull( $public['revoked_at'] );
	}

	public function test_deleting_a_location_deletes_its_devices_and_pairings(): void {
		$this->paired();
		$this->code();
		$other = (int) Locations::insert( array( 'name' => 'Annex' ) );
		Pairing::create( Devices::KIND_ISSUER, $other, 'Annex issuer', 1, self::NOW );

		Locations::delete( $this->location );
		self::assertSame( array(), Devices::where( array( 'location_id' => $this->location ) ) );
		self::assertSame( array(), DevicePairings::where( array( 'location_id' => $this->location ) ) );
		self::assertCount( 1, DevicePairings::where( array( 'location_id' => $other ) ) );
	}

	public function test_a_device_is_paired_again_as_itself(): void {
		$claim = $this->paired();
		$id    = (int) $claim['device']['id'];
		Devices::update( $id, array( 'settings' => '{"layout":"b"}' ) );
		$day  = self::NOW + 10 + DeviceAuth::ROTATE_AFTER;
		$auth = DeviceAuth::authenticate( $claim['token'], $day );
		self::assertIsArray( $auth );

		$again = Pairing::repair( $id, 7, $day + 1 );
		self::assertIsArray( $again );
		$pairing = DevicePairings::find( $again['id'] );
		self::assertNotNull( $pairing );
		self::assertSame( $id, $pairing['device_id'], 'the code names its device before the claim' );

		$new = Pairing::claim( $again['code'], self::ADDRESS, $day + 2 );
		self::assertIsArray( $new );
		self::assertSame( $id, $new['device']['id'] );
		self::assertCount( 1, Devices::where(), 'no second row' );
		self::assertSame( 'Hall panel', $new['device']['label'] );
		self::assertSame( $this->location, $new['device']['location_id'] );
		self::assertSame( '{"layout":"b"}', $new['device']['settings'] );
		self::assertSame( 7, $new['device']['paired_by'] );
		self::assertSame( $day + 2, $new['device']['paired_at'] );
		self::assertNotSame( $claim['token'], $new['token'] );

		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( $claim['token'], $day + 3 ) ), 'the old token stops' );
		self::assertSame( 'waitcast_device_unknown', self::errorCode( DeviceAuth::authenticate( (string) $auth['next'], $day + 3 ) ), 'so does the pending next one' );
		self::assertIsArray( DeviceAuth::authenticate( $new['token'], $day + 3 ) );
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( $again['code'], self::ADDRESS, $day + 4 ) ), 'spent once' );
	}

	public function test_a_revoked_device_comes_back_when_paired_again(): void {
		$claim = $this->paired();
		$id    = (int) $claim['device']['id'];
		self::assertTrue( Pairing::revoke( $id, 1, self::NOW + 20 ) );

		$again = Pairing::repair( $id, 1, self::NOW + 30 );
		self::assertIsArray( $again );
		$new = Pairing::claim( $again['code'], self::ADDRESS, self::NOW + 40 );
		self::assertIsArray( $new );
		self::assertNull( $new['device']['revoked_at'] );
		self::assertNull( $new['device']['revoked_by'] );
		self::assertIsArray( DeviceAuth::authenticate( $new['token'], self::NOW + 50 ) );
	}

	public function test_pairing_again_a_device_that_is_gone_pairs_nothing(): void {
		self::assertSame( 'waitcast_not_found', self::errorCode( Pairing::repair( 999999, 1, self::NOW ) ) );

		$claim = $this->paired();
		$again = Pairing::repair( (int) $claim['device']['id'], 1, self::NOW + 20 );
		self::assertIsArray( $again );
		Devices::delete( (int) $claim['device']['id'] );
		self::assertSame( 'waitcast_pair_invalid', self::errorCode( Pairing::claim( $again['code'], self::ADDRESS, self::NOW + 30 ) ) );
		self::assertSame( array(), Devices::where() );
	}
}
