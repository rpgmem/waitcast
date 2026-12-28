<?php
/**
 * An issuer's settings form at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Retention;
use WaitCast\Admin\IssuerSettings;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Display;
use WaitCast\Issuer\Printing;
use WaitCast\Issuer\Purpose;
use WaitCast\Issuer\QueueChoice;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\Queues;
use WP_UnitTestCase;

/**
 * What an issuer's settings form (#919) answers at its edges: what an absent
 * field saves, where a length or a table number turns, that a switch posted
 * as a number is on, which field a refusal names, which purpose a retention
 * is read against, that a form with one purpose asks nothing of the access
 * fields, that a post naming no issuer reaches none, and what a refused post
 * shows back.
 *
 * @covers \WaitCast\Admin\IssuerSettings
 */
final class IssuerSettingsRulesTest extends WP_UnitTestCase {

	private int $location;

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_filters( Retention::AUDIT_FILTER );
		add_filter( Retention::AUDIT_FILTER, static fn(): int => 365 );
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		remove_all_filters( Retention::AUDIT_FILTER );
		parent::tear_down();
	}

	/**
	 * A paired issuer's id.
	 */
	private function issuer(): int {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$device = DeviceAuth::authenticate( $claim['token'], time() );
		self::assertIsArray( $device );
		return (int) $device['device']['id'];
	}

	/**
	 * The issuer, renumbered to id 1, so a default of 1 would reach it.
	 */
	private function issuerOne(): int {
		global $wpdb;
		$id    = $this->issuer();
		$table = Schema::table( Schema::DEVICES );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the fixture needs id 1, whatever ran before.
		$wpdb->delete( $table, array( 'id' => 1 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the same.
		$wpdb->update( $table, array( 'id' => 1 ), array( 'id' => $id ) );
		wp_cache_flush();
		return 1;
	}

	/**
	 * Save a post for an issuer.
	 *
	 * @param int                  $id   The issuer.
	 * @param array<string, mixed> $post What the form adds.
	 * @return array{0: string|null, 1: array<string, string>}
	 */
	private function save( int $id, array $post = array() ): array {
		$errors = array();
		$url    = IssuerSettings::process( array( 'device' => (string) $id ) + $post, $errors );
		return array( $url, $errors );
	}

	/**
	 * The issuer's row.
	 *
	 * @param int $id The issuer.
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		return (array) Devices::find( $id );
	}

	public function test_an_absent_field_saves_the_first_choice(): void {
		$id = $this->issuer();
		self::assertTrue( Display::save( $id, Display::of( $this->row( $id ) ), 'user' ) );
		self::assertTrue( Printing::save( $id, false, 'bridge', 58, 'cp850' ) );
		self::assertSame( array(), $this->save( $id )[1] );
		$row = $this->row( $id );
		self::assertSame( 'environment', Display::camera( $row ) );
		self::assertSame( array( 'usb', 80, 'cp860' ), array( Printing::of( $row )['connection'], Printing::of( $row )['width'], Printing::of( $row )['codepage'] ) );
	}

	public function test_a_title_turns_at_its_length_in_characters_and_a_table_number_at_its_highest(): void {
		$id = $this->issuer();
		self::assertSame( array(), $this->save( $id, array( Display::CLOSED_TITLE => str_repeat( 'é', Display::CLOSED_TITLE_MAX ) ) )[1] );
		self::assertSame( array( Display::CLOSED_TITLE ), array_keys( $this->save( $id, array( Display::CLOSED_TITLE => str_repeat( 'é', Display::CLOSED_TITLE_MAX + 1 ) ) )[1] ) );
		self::assertSame( array(), $this->save( $id, array( Printing::CODEPAGE_NUMBER => (string) Printing::CODEPAGE_NUMBER_MAX ) )[1] );
		self::assertSame( Printing::CODEPAGE_NUMBER_MAX, Printing::of( $this->row( $id ) )['codepage_number'] );
	}

	public function test_a_switch_posted_as_a_number_is_on(): void {
		$id = $this->issuer();
		$this->save(
			$id,
			array(
				Printing::PRINT       => 1,
				Display::CAMERA_SWITCH => 1,
			)
		);
		self::assertTrue( Printing::of( $this->row( $id ) )['print'] );
		self::assertTrue( Display::cameraSwitch( $this->row( $id ) ) );
		$this->save(
			$id,
			array(
				Printing::PRINT       => 0,
				Display::CAMERA_SWITCH => 0,
			)
		);
		self::assertFalse( Printing::of( $this->row( $id ) )['print'] );
		self::assertFalse( Display::cameraSwitch( $this->row( $id ) ) );
	}

	public function test_a_refusal_names_its_own_field(): void {
		$id = $this->issuer();
		self::assertSame( array( 'mode' ), array_keys( $this->save( $id, array( 'mode' => 'fake-mode' ) )[1] ) );
		self::assertSame( array( 'location' ), array_keys( $this->save( $id, array( 'location' => '999999' ) )[1] ) );
		self::assertSame( $this->location, $this->row( $id )['location_id'] );
	}

	public function test_the_queues_are_read_as_numbers(): void {
		$id    = $this->issuer();
		$queue = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		self::assertSame(
			array(),
			$this->save(
				$id,
				array(
					'queues_posted'  => '1',
					QueueChoice::KEY => array( '0' . $queue ),
				)
			)[1]
		);
		self::assertSame( array( $queue ), QueueChoice::of( $this->row( $id ) ) );
	}

	public function test_with_one_purpose_the_access_fields_are_not_read_and_a_purpose_is_not_saved(): void {
		$id = $this->issuer();
		self::assertTrue( Purpose::save( $id, Purpose::QUEUE ) );
		self::assertSame( array(), $this->save( $id, array( CaptureSettings::NOTICE_KEY => str_repeat( 'a', CaptureSettings::NOTICE_MAX + 1 ) ) )[1] );

		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		self::assertTrue( Purpose::save( $id, Purpose::ACCESS ) );
		remove_all_filters( Identity::FILTER );
		self::assertSame( array(), $this->save( $id, array( 'purpose' => Purpose::QUEUE ) )[1] );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		self::assertSame( Purpose::ACCESS, Purpose::stored( $this->row( $id ) ), 'One purpose offered: the posted one is not saved over the stored.' );
	}

	public function test_with_both_purposes_a_notice_turns_at_its_length(): void {
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$id = $this->issuer();
		self::assertSame( array(), $this->save( $id, array( CaptureSettings::NOTICE_KEY => str_repeat( 'é', 10 ) . str_repeat( 'a', CaptureSettings::NOTICE_MAX - 10 ) ) )[1] );
		self::assertSame( array( CaptureSettings::NOTICE_KEY ), array_keys( $this->save( $id, array( CaptureSettings::NOTICE_KEY => str_repeat( 'a', CaptureSettings::NOTICE_MAX + 1 ) ) )[1] ) );
	}

	public function test_every_text_at_its_length_in_accented_characters_saves_together(): void {
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$id     = $this->issuer();
		$queues = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$queues[] = (string) Queues::insert(
				array(
					'location_id' => $this->location,
					'name'        => 'Fila ' . $i,
				)
			);
		}
		$notice = str_repeat( 'é', CaptureSettings::NOTICE_MAX );
		$title  = str_repeat( 'ã', Display::CLOSED_TITLE_MAX );
		self::assertSame(
			array(),
			$this->save(
				$id,
				array(
					CaptureSettings::NOTICE_KEY => $notice,
					Display::CLOSED_TITLE       => $title,
					'queues_posted'             => '1',
					QueueChoice::KEY            => $queues,
				)
			)[1],
			'A notice and a title within their lengths save, whatever their accents.'
		);
		$settings = (string) $this->row( $id )['settings'];
		self::assertStringContainsString( $notice, $settings, 'An accent is stored as itself, not as an escape.' );
		self::assertStringContainsString( $title, $settings );
		// The `settings` column's limit, in characters (Devices::COLUMNS).
		self::assertLessThanOrEqual( 2000, mb_strlen( $settings ) );
	}

	public function test_a_retention_is_read_against_the_posted_purpose_and_the_same_days_need_no_confirmation(): void {
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$id = $this->issuer();
		self::assertTrue( Purpose::save( $id, Purpose::QUEUE ) );
		self::assertSame(
			array( Retention::KEY ),
			array_keys(
				$this->save(
					$id,
					array(
						'purpose'      => Purpose::ACCESS,
						Retention::KEY => '50',
					)
				)[1]
			)
		);
		self::assertSame(
			array(),
			$this->save(
				$id,
				array(
					'purpose'      => Purpose::ACCESS,
					Retention::KEY => (string) Retention::days( $this->row( $id ) ),
				)
			)[1]
		);
	}

	public function test_a_post_naming_no_issuer_reaches_none(): void {
		$id     = $this->issuerOne();
		$errors = array();
		self::assertNull( IssuerSettings::process( array( Printing::PRINT => '1' ), $errors ) );
		self::assertSame( array( 'form' ), array_keys( $errors ) );
		self::assertFalse( Printing::of( $this->row( $id ) )['print'] );
		$errors = array();
		IssuerSettings::setup( array(), $errors );
		self::assertNull( IssuerSettings::madeCode() );
	}

	public function test_a_refused_post_is_shown_back_and_a_stored_issuer_as_stored(): void {
		$id     = $this->issuer();
		$queue  = (int) Queues::insert(
			array(
				'location_id' => $this->location,
				'name'        => 'Main',
			)
		);
		$stored = IssuerSettings::values( $this->row( $id ), array() );
		self::assertSame( (string) Retention::DEFAULT, $stored['access_retention'] );
		$field  = (string) array_key_first( CaptureSettings::DEFAULTS );
		$values = IssuerSettings::values(
			$this->row( $id ),
			array(
				'location'                  => '7',
				'queues_posted'             => '1',
				QueueChoice::KEY            => array( 3 => '0' . $queue ),
				CaptureSettings::FIELDS_KEY => array( $field => 'fake-state' ),
				Display::CAMERA_SWITCH      => '1',
				Printing::PRINT             => '1',
				Printing::WIDTH             => '58',
				Printing::CODEPAGE_NUMBER   => '12',
			)
		);
		self::assertSame( 7, $values['location'] );
		self::assertSame( array( $queue ), $values['queues'] );
		self::assertSame( 'fake-state', $values['access_fields'][ $field ] );
		self::assertSame( array( true, true, 58, '12' ), array( $values['camera_switch'], $values['print'], $values['print_width'], $values['print_codepage_number'] ) );
		self::assertSame( (string) Retention::DEFAULT, $values['access_retention'] );

		$bare = IssuerSettings::values( $this->row( $id ), array( 'mode' => 'fake-mode' ) );
		self::assertSame( array( false, false ), array( $bare['camera_switch'], $bare['print'] ) );
		self::assertSame( array(), $bare['queues'] );
		self::assertSame( '', $bare['print_codepage_number'] );
		self::assertTrue( Printing::save( $id, false, 'usb', 80, 'cp860', Printing::QRS[0], 0, 12 ) );
		self::assertSame( '12', IssuerSettings::values( $this->row( $id ), array( 'mode' => 'fake-mode' ) )['print_codepage_number'], 'A refused post that sent no number shows the stored one.' );
	}
}
