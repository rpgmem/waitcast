<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\AccountLink;
use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\AccessPersonalData;
use WaitCast\Access\PhotoStore;
use WaitCast\Database\Schema;
use WaitCast\Devices\DeviceAuth;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Policy;
use WP_UnitTestCase;

/**
 * Access records in WordPress's privacy tools (#380): found by the e-mail's
 * keyed hash for a person with no account, and by the account a record is
 * linked to; the erasure deletes the record, its entries and both photo
 * files, and is logged in Free Form Certificate.
 *
 * @covers \WaitCast\Access\AccessPersonalData
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Access\Capture
 * @covers \WaitCast\Privacy\Policy
 */
final class AccessPrivacyTest extends WP_UnitTestCase {

	private const CPF   = '52998224725';
	private const OTHER = '11144477735';

	/**
	 * The issuer's row.
	 *
	 * @var array<string, mixed>
	 */
	private array $issuer;

	/**
	 * What Free Form Certificate's log received.
	 *
	 * @var list<array<int, mixed>>
	 */
	private array $logged = array();

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_filters( AccountLink::FILTER );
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
		$location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$pairing  = Pairing::create( Devices::KIND_ISSUER, $location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$auth = DeviceAuth::authenticate( $claim['token'], time() );
		self::assertIsArray( $auth );
		$id = (int) $auth['device']['id'];
		self::assertTrue( Purpose::save( $id, Purpose::ACCESS ) );
		CaptureSettings::save(
			$id,
			array(
				CaptureSettings::EMAIL    => CaptureSettings::OPTIONAL,
				CaptureSettings::DOCUMENT => CaptureSettings::OPTIONAL,
				CaptureSettings::PHOTO    => CaptureSettings::OPTIONAL,
			),
			'Recorded for the building\'s security.'
		);
		$issuer = Devices::find( $id );
		self::assertIsArray( $issuer );
		$this->issuer = $issuer;
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		remove_all_filters( AccountLink::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		parent::tear_down();
	}

	public function test_both_tools_are_listed(): void {
		self::assertArrayHasKey( AccessPersonalData::KEY, apply_filters( 'wp_privacy_personal_data_exporters', array() ) );
		self::assertArrayHasKey( AccessPersonalData::KEY, apply_filters( 'wp_privacy_personal_data_erasers', array() ) );
	}

	public function test_a_person_with_no_account_is_found_by_the_email_and_exported(): void {
		$this->record( 'Maria Silva', self::CPF, 'Maria@Example.org', true );
		$this->record( 'Maria Silva', self::CPF, '', false );
		$this->record( 'Joao Souza', self::OTHER, 'joao@example.org', false );

		$export = AccessPersonalData::export( ' MARIA@example.org ' );
		self::assertTrue( $export['done'] );
		$groups = array_count_values( array_column( $export['data'], 'group_id' ) );
		self::assertSame(
			array(
				AccessPersonalData::KEY              => 1,
				AccessPersonalData::KEY . '-entries' => 2,
			),
			$groups
		);
		$record = array_column( $export['data'][0]['data'], 'value', 'name' );
		self::assertSame( 'Maria Silva', $record['Name'] );
		self::assertSame( '529.982.247-25', $record['CPF or RF'] );
		self::assertSame( 'maria@example.org', $record['E-mail'] );
		self::assertArrayHasKey( 'Current photo', $record );
		$entry = array_column( $export['data'][1]['data'], 'value', 'name' );
		self::assertSame( 'Front desk', $entry['Location'] );
		self::assertSame( 'Door', $entry['Station'] );
		self::assertSame( 'Recorded for the building\'s security.', $entry['Notice read'] );
		self::assertSame( 'The visitor', $entry['Age declared by'] );

		self::assertSame( array(), AccessPersonalData::export( 'nobody@example.org' )['data'] );
		self::assertSame( array(), AccessPersonalData::export( '' )['data'], 'an empty address never matches the records with no e-mail' );
	}

	public function test_a_record_linked_to_the_account_is_found_by_the_account_email(): void {
		$account = self::factory()->user->create( array( 'user_email' => 'ana@example.org' ) );
		add_filter( AccountLink::FILTER, static fn(): int => $account );
		$this->record( 'Ana Lima', self::CPF, '', false );
		remove_all_filters( AccountLink::FILTER );

		$export = AccessPersonalData::export( 'ana@example.org' );
		self::assertCount( 2, $export['data'] );
		self::assertSame( 'Ana Lima', array_column( $export['data'][0]['data'], 'value', 'name' )['Name'] );
	}

	public function test_a_changed_email_moves_the_hash(): void {
		$this->record( 'Maria Silva', self::CPF, 'old@example.org', false );
		$this->record( 'Maria Silva', self::CPF, 'new@example.org', false );
		self::assertSame( array(), AccessPersonalData::export( 'old@example.org' )['data'] );
		self::assertNotSame( array(), AccessPersonalData::export( 'new@example.org' )['data'] );
	}

	public function test_the_erasure_deletes_the_record_its_entries_and_photos_and_logs_it(): void {
		$this->record( 'Maria Silva', self::CPF, 'maria@example.org', true );
		$this->record( 'Joao Souza', self::OTHER, 'joao@example.org', false );
		$visitor = $this->row( self::CPF );
		$file    = (string) $visitor['photo_file'];
		self::assertNotSame( '', $file );
		self::assertFileExists( PhotoStore::path() . '/' . $file );
		$this->logged = array();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$erased = AccessPersonalData::erase( 'maria@example.org' );
		self::assertTrue( $erased['items_removed'] );
		self::assertFalse( $erased['items_retained'] );
		self::assertTrue( $erased['done'] );
		self::assertNull( $this->row( self::CPF ) );
		self::assertFileDoesNotExist( PhotoStore::path() . '/' . $file );
		self::assertSame( 1, $this->entries(), 'only the other visitor\'s entry is left' );
		self::assertSame( array( array( Capture::LOG_SOURCE, AccessPersonalData::LOG_ERASED, array( 'visitor' => (int) $visitor['id'] ), get_current_user_id() ) ), $this->logged );

		self::assertFalse( AccessPersonalData::erase( 'maria@example.org' )['items_removed'] );
		self::assertNotNull( $this->row( self::OTHER ) );
	}

	public function test_the_policy_describes_access_only_while_it_is_offered(): void {
		self::assertStringContainsString( 'When you enter the building', Policy::text() );
		remove_all_filters( Identity::FILTER );
		self::assertStringNotContainsString( 'When you enter the building', Policy::text() );
	}

	/**
	 * Record an entry.
	 *
	 * @param string $name     The name.
	 * @param string $document The CPF or RF.
	 * @param string $email    The e-mail, or ''.
	 * @param bool   $photo    Whether a photo is taken.
	 */
	private function record( string $name, string $document, string $email, bool $photo ): void {
		$bytes = '';
		if ( $photo ) {
			$image = imagecreatetruecolor( 2, 2 );
			ob_start();
			imagejpeg( $image );
			$bytes = (string) ob_get_clean();
		}
		$input = array(
			'name'     => $name,
			'email'    => $email,
			'document' => $document,
			'photo'    => '' === $bytes ? '' : base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- a photo's transport form.
			'mismatch' => false,
		);
		self::assertIsArray( Capture::record( $this->issuer, $input, 0, time() ) );
	}

	/**
	 * A visitor's row by document, or null.
	 *
	 * @param string $document The CPF or RF.
	 * @return array<string, mixed>|null
	 */
	private function row( string $document ): ?array {
		global $wpdb;
		$hash = \WaitCast\Privacy\Encryption::hash( $document, Capture::HASH_CONTEXT );
		$row  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE document_hash = %s', $wpdb->prefix . Schema::VISITORS, $hash ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read by a test.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * How many entries are stored.
	 */
	private function entries(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . Schema::ENTRIES ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, read by a test.
	}
}
