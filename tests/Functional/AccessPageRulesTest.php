<?php
/**
 * The access records screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Admin\AccessPage;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Privacy\Encryption;
use WP_UnitTestCase;

/**
 * What the access records screen (#921) answers at its edges: a refusal is a
 * 403, a page holds at most {@see AccessPage::PER_PAGE} entries and the next
 * page starts after them, a filter's document that is no CPF or RF matches
 * nothing and a page below 1 is the first, and a row names its station, its
 * operator and its location, or a dash, and masks what it holds.
 *
 * @covers \WaitCast\Admin\AccessPage
 */
final class AccessPageRulesTest extends WP_UnitTestCase {

	private int $location;

	/**
	 * The issuer's row.
	 *
	 * @var array<string, mixed>
	 */
	private array $issuer;

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$pairing        = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$id = (int) $claim['device']['id'];
		self::assertTrue( Purpose::save( $id, Purpose::ACCESS ) );
		self::assertTrue(
			CaptureSettings::save(
				$id,
				array(
					CaptureSettings::DOCUMENT => CaptureSettings::OPTIONAL,
					CaptureSettings::EMAIL    => CaptureSettings::OPTIONAL,
					CaptureSettings::PHOTO    => CaptureSettings::OFF,
				),
				''
			)
		);
		$this->issuer = (array) Devices::find( $id );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		unset( $_POST['_wpnonce'], $_POST['page'] );
		parent::tear_down();
	}

	/**
	 * Record one entry with a name alone.
	 *
	 * @param string $name The name.
	 */
	private function record( string $name ): void {
		$prepared = Capture::prepare(
			$this->issuer,
			array(
				'name'     => $name,
				'document' => '',
				'email'    => '',
				'photo'    => '',
				'mismatch' => false,
			),
			false
		);
		self::assertIsArray( $prepared );
		self::assertIsArray( Capture::store( $this->issuer, $prepared, 0, time() ) );
	}

	/**
	 * The screen, printed from another directory, so the template is found
	 * by the plugin's path and not the working one.
	 */
	private function render(): string {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			AccessPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		return $html;
	}

	/**
	 * An entry as Records::search() gives it.
	 *
	 * @param array<string, mixed> $over What differs.
	 * @return array<string, mixed>
	 */
	private function entry( array $over = array() ): array {
		return $over + array(
			'entry'          => 1,
			'entered_at'     => 1767225600,
			'location_id'    => $this->location,
			'issuer_id'      => (int) $this->issuer['id'],
			'operator'       => null,
			'declared_by'    => Records::BY_VISITOR,
			'visitor'        => 9,
			'document_kind'  => '',
			'name_encrypted' => Encryption::encrypt( 'Maria Silva' ),
			'has_email'      => false,
			'has_photo'      => false,
			'account'        => null,
		);
	}

	public function test_a_refusal_is_a_403(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$code    = null;
		$handler = static function () use ( &$code ): callable {
			return static function ( $message, $title, $args ) use ( &$code ): void {
				$code = is_array( $args ) ? ( $args['response'] ?? null ) : null;
				throw new \RuntimeException( 'fake-die' );
			};
		};
		add_filter( 'wp_die_handler', $handler );
		try {
			AccessPage::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_a_page_holds_its_share_and_the_next_starts_after_it(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		$this->record( 'Ana Lima' );
		self::assertStringNotContainsString( 'wc-admin-pages', $this->render(), 'One entry is one page.' );
		for ( $i = 1; $i <= AccessPage::PER_PAGE; $i++ ) {
			$this->record( 'Bruno Costa' );
		}
		$first = $this->render();
		self::assertStringContainsString( 'Page 1 of 2', $first );
		self::assertSame( AccessPage::PER_PAGE, substr_count( $first, 'data-wc-reveal=' ) );
		$_POST['_wpnonce'] = wp_create_nonce( AccessPage::NONCE );
		$_POST['page']     = '2';
		self::assertSame( 1, substr_count( $this->render(), 'data-wc-reveal=' ) );
	}

	public function test_a_document_that_is_no_cpf_or_rf_matches_nothing_and_a_page_below_one_is_the_first(): void {
		self::assertSame( str_repeat( '0', 64 ), AccessPage::filter( array( 'document' => '12-3' ) )['document_hash'] );
		self::assertSame( '123', AccessPage::filter( array( 'document' => '12-3' ) )['document'] );
		self::assertSame( 1, AccessPage::filter( array( 'page' => '0' ) )['page'] );
		self::assertSame( 1, AccessPage::requested()['page'] );
	}

	public function test_a_row_names_its_station_its_location_and_masks_what_it_holds(): void {
		$row = AccessPage::row( $this->entry() );
		self::assertSame( array( 'Door', 'Front desk', 'Maria S.', '—', '—', '—', false ), array( $row['station'], $row['location'], $row['name'], $row['document'], $row['email'], $row['account'], $row['creatable'] ) );
		self::assertSame( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), 1767225600 ), $row['when'] );

		$operator = self::factory()->user->create( array( 'display_name' => 'Ana Lima' ) );
		$row      = AccessPage::row(
			$this->entry(
				array(
					'operator'    => $operator,
					'declared_by' => Records::BY_OPERATOR,
					'has_email'   => true,
				)
			)
		);
		self::assertSame( 'Door, on the console by Ana Lima', $row['station'] );
		self::assertSame( array( AccessPage::MASKS['email'], true ), array( $row['email'], $row['creatable'] ) );

		$row = AccessPage::row(
			$this->entry(
				array(
					'location_id' => 999999,
					'issuer_id'   => 999999,
					'has_email'   => true,
					'account'     => 5,
				)
			)
		);
		self::assertSame( array( '—', '—', 'Linked', false ), array( $row['station'], $row['location'], $row['account'], $row['creatable'] ) );
	}
}
