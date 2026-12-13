<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\Records;
use WaitCast\Access\Retention;
use WaitCast\Admin\DevicesPage;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Queue\DailyJob;
use WP_Error;
use WP_UnitTestCase;

/**
 * How long an access record is kept (#378): 90 to 366 days per issuer,
 * never past Free Form Certificate's audit, and the daily job deletes the
 * entries past it and then the visitors left with none, photo first.
 *
 * @covers \WaitCast\Access\Retention
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Admin\IssuerSettings
 * @covers \WaitCast\Queue\DailyJob
 */
final class AccessRetentionTest extends WP_UnitTestCase {

	private const NOW = 1798000000;

	private int $location;

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_filters( Retention::AUDIT_FILTER );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$this->audit( 365 );
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
	}

	public function test_the_bounds_and_the_audit_decide_what_saves(): void {
		self::assertSame( 90, Retention::check( '90' ) );
		self::assertSame( 365, Retention::check( 365 ) );
		self::assertInstanceOf( WP_Error::class, Retention::check( '89' ) );
		self::assertInstanceOf( WP_Error::class, Retention::check( '367' ) );
		self::assertInstanceOf( WP_Error::class, Retention::check( 'abc' ) );

		$over = Retention::check( '366' );
		self::assertInstanceOf( WP_Error::class, $over );
		self::assertSame( 'waitcast_access_over_audit', $over->get_error_code(), 'a record never outlives its audit' );

		$this->audit( 0 );
		$off = Retention::check( '120' );
		self::assertInstanceOf( WP_Error::class, $off );
		self::assertSame( 'waitcast_access_unaudited', $off->get_error_code() );

		remove_all_filters( Retention::AUDIT_FILTER );
		self::assertSame( 'waitcast_access_unaudited', $this->code( Retention::check( '120' ) ), 'without Free Form Certificate nothing audits' );

		$this->audit( 3650 );
		self::assertSame( 366, Retention::check( '366' ), 'a log kept indefinitely allows the longest' );
	}

	public function test_the_daily_job_never_keeps_past_the_audit(): void {
		$id = $this->issuer();
		self::assertTrue( Retention::save( $id, 300 ) );
		self::assertSame( 300, Retention::days( (array) Devices::find( $id ) ) );
		self::assertSame( 300, Retention::effective( Devices::find( $id ) ) );

		$this->audit( 120 );
		self::assertSame( 120, Retention::effective( Devices::find( $id ) ), 'the audit shortened after the save caps it' );
		self::assertSame( Retention::DEFAULT, Retention::effective( null ), 'a deleted issuer keeps the default' );
		self::assertSame( Retention::DEFAULT, Retention::days( array( 'settings' => '{"access_retention":5}' ) ), 'a stored value out of range reads as the default' );
	}

	public function test_the_purge_deletes_old_entries_then_orphans_with_their_photo(): void {
		$issuer = $this->issuer();
		self::assertTrue( Retention::save( $issuer, 100 ) );
		$photo = PhotoStore::write( 'jpeg' );
		self::assertIsString( $photo );

		$gone  = $this->visitor( $photo, self::NOW - 200 * DAY_IN_SECONDS );
		$kept  = $this->visitor( '', self::NOW - 200 * DAY_IN_SECONDS );
		$fresh = $this->visitor( '', self::NOW - 60 );
		$this->entry( $gone, $issuer, self::NOW - 101 * DAY_IN_SECONDS );
		$this->entry( $kept, $issuer, self::NOW - 101 * DAY_IN_SECONDS );
		$this->entry( $kept, $issuer, self::NOW - 99 * DAY_IN_SECONDS );
		$this->entry( $kept, 999999, self::NOW - 91 * DAY_IN_SECONDS );

		$result = Retention::purge( self::NOW );

		self::assertSame( 3, $result['entries'], 'two past the issuer\'s 100 days, one past the default of a deleted issuer' );
		self::assertSame( 1, $result['visitors'] );
		self::assertNull( Records::visitorById( $gone ) );
		self::assertNull( PhotoStore::file( $photo ), 'the photo goes with its visitor' );
		self::assertNotNull( Records::visitorById( $kept ) );
		self::assertCount( 1, Records::entries( $kept ) );
		self::assertNotNull( Records::visitorById( $fresh ), 'a visitor written a moment ago may still be waiting for its entry' );
	}

	public function test_the_daily_job_runs_the_purge(): void {
		$issuer  = $this->issuer();
		$visitor = $this->visitor( '', self::NOW - 400 * DAY_IN_SECONDS );
		$this->entry( $visitor, $issuer, self::NOW - 95 * DAY_IN_SECONDS );

		$result = DailyJob::run( self::NOW );

		self::assertSame( 1, $result['access_entries_deleted'] );
		self::assertSame( 1, $result['access_visitors_deleted'] );
	}

	public function test_the_devices_screen_saves_and_confirms_a_shorter_retention(): void {
		$id = $this->issuer();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( DevicesPage::NONCE );
		$post                 = static fn( string $days, bool $confirm = false ): array => array(
			'waitcast_action'           => 'save_issuer',
			'device'                    => (string) $id,
			'purpose'                   => Purpose::ACCESS,
			CaptureSettings::FIELDS_KEY => array(),
			CaptureSettings::NOTICE_KEY => '',
			Retention::KEY              => $days,
		) + ( $confirm ? array( Retention::CONFIRM_KEY => '1' ) : array() );

		self::assertIsString( DevicesPage::process( $post( '200' ) ) );
		self::assertSame( 200, Retention::days( (array) Devices::find( $id ) ) );

		self::assertNull( DevicesPage::process( $post( '400' ) ) );
		self::assertSame( 200, Retention::days( (array) Devices::find( $id ) ), 'a refusal writes nothing' );

		self::assertNull( DevicesPage::process( $post( '120' ) ), 'lowering asks for the confirmation' );
		self::assertSame( 200, Retention::days( (array) Devices::find( $id ) ) );

		$_GET['issuer'] = (string) $id;
		ob_start();
		DevicesPage::render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'name="' . Retention::CONFIRM_KEY . '"', $html );
		self::assertStringContainsString( 'value="120"', $html, 'a refused post shows what was posted' );

		self::assertIsString( DevicesPage::process( $post( '120', true ) ) );
		self::assertSame( 120, Retention::days( (array) Devices::find( $id ) ) );

		$this->audit( 0 );
		self::assertNull( DevicesPage::process( $post( '120' ) ), 'nothing audits: an access issuer cannot be saved' );
	}

	/**
	 * Make Free Form Certificate answer a retention for its log.
	 *
	 * @param int $days The days, 0 for nothing audited.
	 */
	private function audit( int $days ): void {
		remove_all_filters( Retention::AUDIT_FILTER );
		add_filter( Retention::AUDIT_FILTER, static fn(): int => $days );
	}

	/**
	 * A WP_Error's code, or '' for anything else.
	 *
	 * @param mixed $value The value.
	 */
	private function code( mixed $value ): string {
		return $value instanceof WP_Error ? (string) $value->get_error_code() : '';
	}

	/**
	 * A paired access issuer's id.
	 */
	private function issuer(): int {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$device = DeviceAuth::authenticate( $claim['token'], time() );
		self::assertIsArray( $device );
		$id = (int) $device['device']['id'];
		self::assertTrue( Purpose::save( $id, Purpose::ACCESS ) );
		return $id;
	}

	/**
	 * A visitor row.
	 *
	 * @param string $photo   Its photo file, or ''.
	 * @param int    $updated When it was last written.
	 */
	private function visitor( string $photo, int $updated ): int {
		static $n = 0;
		++$n;
		return Records::insertVisitor(
			array(
				'document_hash'      => hash( 'sha256', 'doc' . $n . wp_rand() ),
				'document_kind'      => 'cpf',
				'document_encrypted' => 'x',
				'name_encrypted'     => 'x',
				'email_encrypted'    => '',
				'photo_file'         => $photo,
				'created_at'         => $updated,
				'updated_at'         => $updated,
			)
		);
	}

	/**
	 * An entry row.
	 *
	 * @param int $visitor The visitor.
	 * @param int $issuer  The issuer.
	 * @param int $at      When.
	 */
	private function entry( int $visitor, int $issuer, int $at ): void {
		Records::insertEntry(
			array(
				'visitor_id'  => $visitor,
				'location_id' => $this->location,
				'issuer_id'   => $issuer,
				'declared_by' => 'visitor',
				'notice'      => '',
				'entered_at'  => $at,
			)
		);
	}
}
