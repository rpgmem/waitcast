<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\AccountLink;
use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Records;
use WaitCast\Access\Roles;
use WaitCast\Admin\AccessPage;
use WaitCast\Database\Schema;
use WaitCast\Devices\Pairing;
use WaitCast\Issuer\Purpose;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Rest\AccessAuditController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Reading access records (#378): the Auditor role alone may, the list is
 * masked, Reveal is logged in Free Form Certificate before it answers, and
 * an entry is tied to an account by the document first, then the e-mail.
 *
 * @covers \WaitCast\Access\AccountLink
 * @covers \WaitCast\Access\Capture
 * @covers \WaitCast\Access\Records
 * @covers \WaitCast\Access\Roles
 * @covers \WaitCast\Admin\AccessPage
 * @covers \WaitCast\Rest\AccessAuditController
 */
final class AccessAuditTest extends WP_UnitTestCase {

	private const CPF = '52998224725';

	private int $location;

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

	/**
	 * What the account filter was asked, in order.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $asked = array();

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		remove_all_filters( AccountLink::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		$this->logged = array();
		$this->asked  = array();
		add_action(
			'ffc_log_external_activity',
			function ( ...$args ): void {
				$this->logged[] = $args;
			},
			10,
			4
		);
		do_action( 'rest_api_init', rest_get_server() );
		Roles::sync();
		$this->location = (int) Locations::insert( array( 'name' => 'Front desk' ) );
		$pairing        = Pairing::create( Devices::KIND_ISSUER, $this->location, 'Door', 1, time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.9', time() );
		self::assertIsArray( $claim );
		$id = (int) Devices::where( array( 'kind' => Devices::KIND_ISSUER ), 'id' )[0]['id'];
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
		remove_all_filters( AccountLink::FILTER );
		remove_all_actions( 'ffc_log_external_activity' );
		unset( $_POST['_wpnonce'], $_POST['document'], $_POST['location'], $_POST['page'] );
		parent::tear_down();
	}

	public function test_only_the_auditor_role_reads_access_records(): void {
		$role = get_role( Roles::AUDITOR );
		self::assertNotNull( $role );
		self::assertTrue( $role->has_cap( Roles::VIEW_ACCESS ) );
		self::assertTrue( $role->has_cap( 'read' ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::assertFalse( user_can( $admin, Roles::VIEW_ACCESS ), 'managing the site is not auditing visitors' );
		self::assertTrue( user_can( $admin, Roles::CALL ), 'the rest still reaches an administrator' );
		foreach ( array( 'waitcast_operator', 'waitcast_manager' ) as $slug ) {
			$other = get_role( $slug );
			self::assertNotNull( $other );
			self::assertFalse( $other->has_cap( Roles::VIEW_ACCESS ), $slug );
		}
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ), Roles::VIEW_ACCESS ) );
	}

	public function test_an_entry_is_linked_by_the_document_before_the_email(): void {
		$by_document = self::factory()->user->create();
		$by_email    = self::factory()->user->create();
		add_filter(
			AccountLink::FILTER,
			function ( int $user, string $kind, string $value ) use ( $by_document, $by_email ): int {
				$this->asked[] = array( $kind, $value );
				return 'email' === $kind ? $by_email : ( self::CPF === $value ? $by_document : $user );
			},
			10,
			3
		);

		$this->record( 'Maria Silva', self::CPF, 'maria@example.org' );
		self::assertSame( $by_document, $this->visitorRow()['user_id'] );
		self::assertSame( array( array( 'cpf', self::CPF ) ), $this->asked, 'the document answered, so the e-mail is not asked' );

		$this->asked = array();
		$this->record( 'João Souza', '', 'joao@example.org' );
		self::assertSame( $by_email, $this->visitorRow( 'joao@example.org' )['user_id'] );
		self::assertSame( array( array( 'email', 'joao@example.org' ) ), $this->asked );
	}

	public function test_an_unknown_or_vanished_account_stays_unlinked_until_the_person_returns(): void {
		add_filter( AccountLink::FILTER, static fn(): int => 999999 );
		$this->record( 'Maria Silva', self::CPF, '' );
		self::assertNull( $this->visitorRow()['user_id'], 'an id with no account is not kept' );

		$account = self::factory()->user->create();
		remove_all_filters( AccountLink::FILTER );
		add_filter( AccountLink::FILTER, static fn(): int => $account );
		$this->record( 'Maria Silva', self::CPF, '' );
		self::assertSame( $account, $this->visitorRow()['user_id'], 'a returning visitor is linked then' );

		remove_all_filters( Identity::FILTER );
		self::assertSame( 0, AccountLink::resolve( 'cpf', self::CPF, '' ), 'without Free Form Certificate nothing is asked' );
	}

	public function test_the_list_is_masked_and_finds_a_whole_document(): void {
		$this->record( 'Maria Silva', self::CPF, 'maria@example.org' );
		$this->record( 'João Souza', '1234567', '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );

		$html = $this->render();
		self::assertStringContainsString( 'Maria S.', $html );
		self::assertStringContainsString( '***.***.***-**', $html );
		self::assertStringContainsString( '***.***-*', $html );
		self::assertStringContainsString( '***@***', $html );
		self::assertStringNotContainsString( 'Maria Silva', $html );
		self::assertStringNotContainsString( '529', $html );
		self::assertStringNotContainsString( 'maria@example.org', $html );
		self::assertStringContainsString( '2 entries', $html );

		$_POST['_wpnonce'] = wp_create_nonce( AccessPage::NONCE );
		$_POST['document'] = '529.982.247-25';
		$html              = $this->render();
		self::assertStringContainsString( '1 entry', $html );
		self::assertStringContainsString( 'Maria S.', $html );
		self::assertStringNotContainsString( 'João S.', $html );

		$_POST['document'] = '52998';
		self::assertStringContainsString( '0 entries', $this->render(), 'a part of a number finds nothing' );

		$_POST['_wpnonce'] = 'forged';
		self::assertStringContainsString( '2 entries', $this->render(), 'a post without the nonce is not a search' );
	}

	public function test_the_list_needs_the_capability_and_free_form_certificate(): void {
		$this->record( 'Maria Silva', self::CPF, '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		remove_all_filters( Identity::FILTER );
		$html = $this->render();
		self::assertStringContainsString( 'Free Form Certificate', $html );
		self::assertStringNotContainsString( 'Maria S.', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->expectException( \WPDieException::class );
		$this->render();
	}

	public function test_reveal_logs_first_and_answers_the_whole_record(): void {
		$account = self::factory()->user->create( array( 'display_name' => 'Maria on the site' ) );
		add_filter( AccountLink::FILTER, static fn(): int => $account );
		$this->record( 'Maria Silva', self::CPF, 'maria@example.org' );
		$visitor = (int) $this->visitorRow()['id'];
		$auditor = self::factory()->user->create( array( 'role' => Roles::AUDITOR ) );
		wp_set_current_user( $auditor );
		$this->logged = array();

		$response = $this->reveal( $visitor );
		self::assertSame( 200, $response->get_status() );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		self::assertSame(
			array(
				'name'     => 'Maria Silva',
				'document' => '529.982.247-25',
				'email'    => 'maria@example.org',
				'photo'    => null,
				'account'  => 'Maria on the site',
			),
			$response->get_data()
		);
		self::assertSame( array( array( Capture::LOG_SOURCE, AccessAuditController::LOG_REVEAL, array( 'visitor' => $visitor ), $auditor ) ), $this->logged, 'the log names the visitor by id and the auditor' );

		self::assertSame( 404, $this->reveal( $visitor + 1000 )->get_status() );

		remove_all_filters( Identity::FILTER );
		$this->logged = array();
		self::assertSame( 503, $this->reveal( $visitor )->get_status(), 'nothing is shown while it cannot be logged' );
		self::assertSame( array(), $this->logged );
	}

	public function test_reveal_refuses_whoever_is_not_an_auditor(): void {
		$this->record( 'Maria Silva', self::CPF, '' );
		$visitor = (int) $this->visitorRow()['id'];
		$this->logged = array();

		wp_set_current_user( 0 );
		self::assertSame( 401, $this->reveal( $visitor )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertSame( 403, $this->reveal( $visitor )->get_status() );
		self::assertSame( array(), $this->logged );
	}

	/**
	 * Record an entry at the issuer.
	 *
	 * @param string $name     The name.
	 * @param string $document The CPF or RF, or ''.
	 * @param string $email    The e-mail, or ''.
	 */
	private function record( string $name, string $document, string $email ): void {
		$input = array(
			'name'     => $name,
			'document' => $document,
			'email'    => $email,
			'photo'    => '',
		);
		$prepared = Capture::prepare( $this->issuer, $input, false );
		self::assertIsArray( $prepared );
		self::assertIsArray( Capture::store( $this->issuer, $prepared, 0, time() ) );
	}

	/**
	 * The visitor with a CPF, or the one with an e-mail.
	 *
	 * @param string $email The e-mail of a visitor with no document, or ''.
	 * @return array{id: int, user_id: int|null}
	 */
	private function visitorRow( string $email = '' ): array {
		global $wpdb;
		foreach ( (array) $wpdb->get_results( 'SELECT id, user_id, email_encrypted, document_kind FROM ' . $wpdb->prefix . Schema::VISITORS, ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table, read by a test.
			$match = '' === $email ? 'cpf' === $row['document_kind'] : '' === $row['document_kind'] && \WaitCast\Privacy\Encryption::decrypt( (string) $row['email_encrypted'] ) === $email;
			if ( $match ) {
				return array(
					'id'      => (int) $row['id'],
					'user_id' => null === $row['user_id'] ? null : (int) $row['user_id'],
				);
			}
		}
		self::fail( 'no such visitor' );
	}

	/**
	 * The screen's markup.
	 */
	private function render(): string {
		ob_start();
		try {
			AccessPage::render();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * Ask to reveal a visitor.
	 *
	 * @param int $visitor The visitor's id.
	 */
	private function reveal( int $visitor ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . AccessAuditController::NAMESPACE . '/access/visitors/' . $visitor . '/reveal' );
		return rest_get_server()->dispatch( $request );
	}
}
