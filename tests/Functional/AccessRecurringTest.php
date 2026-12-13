<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Lookup;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\PhotoVersions;
use WaitCast\Access\Records;
use WaitCast\Access\Retention;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WaitCast\Rest\DevicesController;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * A recurring visitor (#379): found by the CPF or RF with the first name and
 * the photo only, every lookup logged and limited per hour; one record per
 * document; at most two photos, the previous one gone seven days after the
 * new one, through the daily job and through every read.
 *
 * @covers \WaitCast\Access\Lookup
 * @covers \WaitCast\Access\PhotoVersions
 * @covers \WaitCast\Access\Capture
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Access\Retention
 * @covers \WaitCast\Rest\IssuerController
 */
final class AccessRecurringTest extends WP_UnitTestCase {

	private const CPF    = '52998224725';
	private const NOW    = 1_800_000_000;
	private const ANSWER = array( 'found', 'first_name', 'photo', 'photo_due' );

	private int $location;

	/**
	 * What Free Form Certificate's log received.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$this->logged = array();
		add_action(
			'ffc_log_external_activity',
			function ( ...$args ): void {
				$this->logged[] = $args;
			},
			10,
			4
		);
		do_action( 'rest_api_init', rest_get_server() );
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		remove_all_filters( 'query' );
		parent::tear_down();
	}

	public function test_a_lookup_answers_the_first_name_and_the_photo_only(): void {
		$token  = $this->issuer( CaptureSettings::OPTIONAL );
		$issuer = $this->device( $token );
		self::assertIsArray( Capture::record( $issuer, $this->input( 'Maria da Silva', self::jpeg() ), 0, time() ) );
		$this->logged = array();

		$found = $this->call( '/issuer/access/lookup', $token, array( 'document' => '529.982.247-25' ) );
		self::assertSame( 200, $found->get_status() );
		self::assertSame( 'no-store', $found->get_headers()['Cache-Control'] );
		$data = $found->get_data();
		self::assertSame( self::ANSWER, array_keys( $data ), 'nothing but the first name, the photo and whether it is due' );
		self::assertTrue( $data['found'] );
		self::assertSame( 'Maria', $data['first_name'] );
		self::assertStringStartsWith( 'data:image/jpeg;base64,', (string) $data['photo'] );
		self::assertFalse( $data['photo_due'] );

		self::assertCount( 1, $this->logged );
		self::assertSame( Lookup::LOG_LOOKUP, $this->logged[0][1] );
		self::assertSame( array( 'issuer', 'location', 'visitor' ), array_keys( $this->logged[0][2] ), 'ids only' );
		self::assertSame( (int) $issuer['id'], $this->logged[0][2]['issuer'] );

		$missing = $this->call( '/issuer/access/lookup', $token, array( 'document' => '1234567' ) );
		self::assertSame( array( 'found' => false ), $missing->get_data() );
		self::assertNull( $this->logged[1][2]['visitor'], 'a lookup that finds nobody is logged too' );

		$wrong = $this->call( '/issuer/access/lookup', $token, array( 'document' => '52998224724' ) );
		self::assertSame( 400, $wrong->get_status() );
	}

	public function test_a_lookup_needs_an_issuer_that_asks_the_document(): void {
		$queue = $this->issuer( CaptureSettings::OPTIONAL, Purpose::QUEUE );
		self::assertSame( 403, $this->call( '/issuer/access/lookup', $queue, array( 'document' => self::CPF ) )->get_status() );

		$token = $this->issuer( CaptureSettings::OPTIONAL );
		CaptureSettings::save( (int) $this->device( $token )['id'], array( CaptureSettings::DOCUMENT => CaptureSettings::OFF ), '' );
		self::assertSame( 403, $this->call( '/issuer/access/lookup', $token, array( 'document' => self::CPF ) )->get_status() );

		self::assertSame( 401, $this->call( '/issuer/access/lookup', 'not-a-token', array( 'document' => self::CPF ) )->get_status() );
		self::assertSame( array(), $this->logged, 'a refused issuer looks nobody up' );
	}

	public function test_the_hourly_limit_refuses_and_logs_the_refusal(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );
		for ( $i = 0; $i < Lookup::PER_HOUR; $i++ ) {
			self::assertIsArray( Lookup::find( $issuer, self::CPF, self::NOW + $i ) );
		}
		$refused = Lookup::find( $issuer, self::CPF, self::NOW + 60 );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 429, $refused->get_error_data()['status'] );
		$last = end( $this->logged );
		self::assertIsArray( $last );
		self::assertSame( Lookup::LOG_REFUSED, $last[1] );

		self::assertIsArray( Lookup::find( $issuer, self::CPF, self::NOW + HOUR_IN_SECONDS ), 'a new hour starts again' );
	}

	public function test_a_known_visitor_is_recorded_without_typing_the_name_again(): void {
		$token = $this->issuer( CaptureSettings::OPTIONAL );
		self::assertSame( 201, $this->call( '/issuer/access', $token, array( 'name' => 'Maria da Silva', 'document' => self::CPF, 'email' => 'maria@example.org' ) )->get_status() );

		$again = $this->call( '/issuer/access', $token, array( 'document' => self::CPF ) );
		self::assertSame( 201, $again->get_status() );
		$visitor = $this->visitor();
		self::assertSame( 'Maria da Silva', Encryption::decrypt( $visitor['name_encrypted'] ) );
		self::assertSame( 'maria@example.org', Encryption::decrypt( $visitor['email_encrypted'] ), 'the e-mail stays' );
		self::assertCount( 2, Records::entries( $visitor['id'] ) );

		$stranger = $this->call( '/issuer/access', $token, array( 'document' => '1234567' ) );
		self::assertSame( 400, $stranger->get_status(), 'a new visitor types the name' );
		self::assertSame( 'name', $stranger->get_data()['data']['field'] );
	}

	public function test_a_second_capture_updates_the_record_even_in_a_race(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );

		// Another issuer records the same CPF between this one's look and its insert.
		$hash   = Encryption::hash( self::CPF, Capture::HASH_CONTEXT );
		$raced  = false;
		$racing = static function ( string $query ) use ( &$raced, $hash ): string {
			if ( ! $raced && str_starts_with( $query, 'INSERT INTO `' . Schema::table( Schema::VISITORS ) . '`' ) ) {
				$raced = true;
				Records::insertVisitor(
					array(
						'document_hash'      => $hash,
						'document_kind'      => 'cpf',
						'document_encrypted' => Encryption::encrypt( self::CPF ),
						'name_encrypted'     => Encryption::encrypt( 'Maria Silva' ),
						'email_encrypted'    => '',
						'created_at'         => self::NOW,
						'updated_at'         => self::NOW,
					)
				);
			}
			return $query;
		};
		global $wpdb;
		add_filter( 'query', $racing );
		$quiet  = $wpdb->suppress_errors( true ); // The losing insert's duplicate key is the point.
		$stored = Capture::record( $issuer, $this->input( 'Maria da Silva' ), 0, self::NOW );
		$wpdb->suppress_errors( $quiet );
		remove_filter( 'query', $racing );

		self::assertTrue( $raced );
		self::assertIsArray( $stored );
		self::assertSame( 1, $this->rowCount( Schema::VISITORS ), 'the race ends in one record' );
		self::assertSame( 'Maria da Silva', Encryption::decrypt( $this->visitor()['name_encrypted'] ), 'updated, not inserted' );

		self::assertIsArray( Capture::record( $issuer, $this->input( 'Maria Souza' ), 0, self::NOW + 10 ) );
		self::assertSame( 1, $this->rowCount( Schema::VISITORS ) );
	}

	public function test_a_photo_a_year_old_is_asked_for_again(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );
		self::assertIsArray( Capture::record( $issuer, $this->input( 'Maria Silva', self::jpeg() ), 0, self::NOW ) );

		self::assertIsArray( Capture::record( $issuer, $this->input( '' ), 0, self::NOW + DAY_IN_SECONDS ), 'an optional photo stays optional while it is recent' );

		$later = self::NOW + PhotoVersions::RENEW_AFTER;
		self::assertTrue( Lookup::find( $issuer, self::CPF, $later )['photo_due'] );
		$refused = Capture::record( $issuer, $this->input( '' ), 0, $later );
		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'photo', $refused->get_error_data()['field'] );

		self::assertIsArray( Capture::record( $issuer, $this->input( '', self::jpeg( 3 ) ), 0, $later ) );
		$visitor = $this->visitor();
		self::assertSame( $later, $visitor['photo_at'] );
		self::assertSame( PhotoVersions::RENEWED, $visitor['previous_photo_reason'] );
		self::assertSame( self::NOW, $visitor['previous_photo_at'] );
	}

	public function test_a_photo_that_does_not_match_is_kept_seven_days_beside_the_new_one(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );
		self::assertIsArray( Capture::record( $issuer, $this->input( 'Maria Silva', self::jpeg() ), 0, self::NOW ) );
		$first = $this->visitor()['photo_file'];

		$without = Capture::record( $issuer, $this->input( '', '', true ), 0, self::NOW + 60 );
		self::assertInstanceOf( WP_Error::class, $without, 'a mismatch needs the new photo' );

		$taken = self::NOW + 120;
		self::assertIsArray( Capture::record( $issuer, $this->input( '', self::jpeg( 3 ), true ), 0, $taken ) );
		$visitor = $this->visitor();
		self::assertSame( $first, $visitor['previous_photo_file'] );
		self::assertSame( PhotoVersions::MISMATCH, $visitor['previous_photo_reason'] );
		self::assertSame( $taken + PhotoVersions::KEEP_PREVIOUS, $visitor['previous_photo_until'] );
		self::assertNotNull( PhotoStore::file( $first ) );
		self::assertSame( 1, $this->rowCount( Schema::VISITORS ), 'the same record, never a new one' );
	}

	public function test_a_retake_inside_the_window_keeps_the_deletion_date(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );
		Capture::record( $issuer, $this->input( 'Maria Silva', self::jpeg() ), 0, self::NOW );
		$taken = self::NOW + 60;
		Capture::record( $issuer, $this->input( '', self::jpeg( 3 ), true ), 0, $taken );
		$before = $this->visitor();

		$retake = $taken + 3 * DAY_IN_SECONDS;
		self::assertIsArray( Capture::record( $issuer, $this->input( '', self::jpeg( 4 ), true ), 0, $retake ) );
		$after = $this->visitor();
		self::assertSame( $before['previous_photo_file'], $after['previous_photo_file'], 'the previous photo stays' );
		self::assertSame( $taken + PhotoVersions::KEEP_PREVIOUS, $after['previous_photo_until'], 'the clock does not restart' );
		self::assertSame( $retake, $after['photo_at'] );
		self::assertNull( PhotoStore::file( $before['photo_file'] ), 'the replaced current photo is deleted' );

		// After the window, a new photo starts the cycle again.
		$later = $taken + PhotoVersions::KEEP_PREVIOUS + 60;
		self::assertIsArray( Capture::record( $issuer, $this->input( '', self::jpeg( 5 ), true ), 0, $later ) );
		$cycle = $this->visitor();
		self::assertSame( $after['photo_file'], $cycle['previous_photo_file'] );
		self::assertSame( $later + PhotoVersions::KEEP_PREVIOUS, $cycle['previous_photo_until'] );
		self::assertNull( PhotoStore::file( $before['previous_photo_file'] ), 'the expired one is deleted on the way' );
	}

	public function test_the_previous_photo_is_gone_after_seven_days_by_the_job_and_by_the_read(): void {
		$issuer = $this->device( $this->issuer( CaptureSettings::OPTIONAL ) );
		Capture::record( $issuer, $this->input( 'Maria Silva', self::jpeg() ), 0, self::NOW );
		$taken = self::NOW + 60;
		Capture::record( $issuer, $this->input( '', self::jpeg( 3 ), true ), 0, $taken );
		$visitor = $this->visitor();
		$file    = $visitor['previous_photo_file'];
		$until   = $taken + PhotoVersions::KEEP_PREVIOUS;

		self::assertSame( $file, PhotoVersions::previous( $visitor, $until - 1 ) );
		self::assertSame( '', PhotoVersions::previous( $visitor, $until ), 'a read past the date never sees it, run or not' );

		self::assertSame( 0, Retention::purge( $until - 1 )['photos'] );
		self::assertNotNull( PhotoStore::file( $file ) );

		self::assertSame( 1, Retention::purge( $until )['photos'] );
		self::assertNull( PhotoStore::file( $file ) );
		$gone = $this->visitor();
		self::assertSame( '', $gone['previous_photo_file'] );
		self::assertSame( PhotoVersions::MISMATCH, $gone['previous_photo_reason'], 'its log outlives the image' );
		self::assertSame( self::NOW, $gone['previous_photo_at'] );
		self::assertSame( $until, $gone['previous_photo_until'] );
		self::assertNotSame( '', $gone['photo_file'], 'the current photo stays' );
		self::assertSame( 0, Retention::purge( $until + DAY_IN_SECONDS )['photos'] );
	}

	/**
	 * A paired issuer's token, recording access with each field at a state.
	 *
	 * @param string $state   The state of every field.
	 * @param string $purpose The purpose.
	 */
	private function issuer( string $state, string $purpose = Purpose::ACCESS ): string {
		$pairing = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$id = (int) $this->device( $claim['token'] )['id'];
		self::assertTrue( Purpose::save( $id, $purpose ) );
		CaptureSettings::save(
			$id,
			array(
				CaptureSettings::EMAIL    => $state,
				CaptureSettings::DOCUMENT => $state,
				CaptureSettings::PHOTO    => $state,
			),
			''
		);
		return $claim['token'];
	}

	/**
	 * The device row a token belongs to.
	 *
	 * @param string $token The token.
	 * @return array<string, mixed>
	 */
	private function device( string $token ): array {
		$auth = DeviceAuth::authenticate( $token, time() );
		self::assertIsArray( $auth );
		$device = Devices::find( (int) $auth['device']['id'] );
		self::assertIsArray( $device );
		return $device;
	}

	/**
	 * A capture of the test's CPF.
	 *
	 * @param string $name     The name, '' for none.
	 * @param string $photo    The photo's bytes, '' for none.
	 * @param bool   $mismatch Whether the current photo did not match.
	 * @return array{name: string, email: string, document: string, photo: string, mismatch: bool}
	 */
	private function input( string $name, string $photo = '', bool $mismatch = false ): array {
		return array(
			'name'     => $name,
			'email'    => '',
			'document' => self::CPF,
			'photo'    => '' === $photo ? '' : base64_encode( $photo ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a photo's transport form.
			'mismatch' => $mismatch,
		);
	}

	/**
	 * The test's visitor.
	 *
	 * @return array<string, mixed>
	 */
	private function visitor(): array {
		$visitor = Records::visitorByDocument( Encryption::hash( self::CPF, Capture::HASH_CONTEXT ) );
		self::assertIsArray( $visitor );
		return $visitor;
	}

	/**
	 * A small JPEG, a different one per side.
	 *
	 * @param int $side The side, in pixels.
	 */
	private static function jpeg( int $side = 2 ): string {
		$image = imagecreatetruecolor( $side, $side );
		ob_start();
		imagejpeg( $image );
		return (string) ob_get_clean();
	}

	/**
	 * Dispatch a POST as a device.
	 *
	 * @param string               $route  Route under the namespace.
	 * @param string               $token  The device's token.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function call( string $route, string $token, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . DevicesController::NAMESPACE . $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_header( DeviceAuth::HEADER, $token );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A table's row count.
	 *
	 * @param string $table The table's short name.
	 */
	private function rowCount( string $table ): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- a test reading the plugin's own table.
	}
}
