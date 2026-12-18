<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\AccountLink;
use WaitCast\Access\Capture;
use WaitCast\Access\CaptureSettings;
use WaitCast\Access\Identity;
use WaitCast\Access\Records;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\PhotoVersions;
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
 * @covers \WaitCast\Access\AccountCreator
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

	public function test_the_auditor_the_waitcast_administrator_and_the_site_s_administrators_read_access_records(): void {
		$role = get_role( Roles::AUDITOR );
		self::assertNotNull( $role );
		self::assertTrue( $role->has_cap( Roles::VIEW_ACCESS ) );
		self::assertTrue( $role->has_cap( 'read' ) );
		self::assertTrue( $role->has_cap( Roles::CREATE_ACCESS_USERS ) );
		self::assertFalse( $role->has_cap( 'create_users' ), 'an auditor makes accounts only through the record' );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::assertTrue( user_can( $admin, Roles::VIEW_ACCESS ), 'the site\'s administrators are never locked out of the audit (#571)' );
		self::assertTrue( user_can( $admin, Roles::CREATE_ACCESS_USERS ) );
		self::assertTrue( user_can( $admin, Roles::CALL ) );
		foreach ( array( 'waitcast_operator', 'waitcast_manager' ) as $slug ) {
			$other = get_role( $slug );
			self::assertNotNull( $other );
			self::assertFalse( $other->has_cap( Roles::VIEW_ACCESS ), $slug );
		}
		self::assertTrue( user_can( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ), Roles::VIEW_ACCESS ) );
		$waitcast_admin = self::factory()->user->create( array( 'role' => Roles::ADMINISTRATOR ) );
		self::assertTrue( user_can( $waitcast_admin, Roles::VIEW_ACCESS ) );
		self::assertTrue( user_can( $waitcast_admin, Roles::CREATE_ACCESS_USERS ) );
		self::assertFalse( user_can( $waitcast_admin, 'create_users' ), 'it makes accounts only through the record, like the auditor' );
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
		// The whole number, bare and formatted: a fragment such as its first
		// three digits also turns up by chance in a nonce or an id.
		self::assertStringNotContainsString( self::CPF, $html );
		self::assertStringNotContainsString( '529.982.247-25', $html );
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

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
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
				'history'  => array(),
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

	public function test_the_photo_history_names_each_photo_and_shows_the_previous_one_only_while_kept(): void {
		$operator = self::factory()->user->create( array( 'display_name' => 'Rita at the desk' ) );
		$file     = PhotoStore::write( "\xFF\xD8\xFF\xE0previous" );
		self::assertIsString( $file );
		$now     = time();
		$visitor = array(
			'id'                    => 1,
			'document_hash'         => null,
			'document_kind'         => '',
			'document_encrypted'    => '',
			'name_encrypted'        => '',
			'email_encrypted'       => '',
			'photo_file'            => 'current.jpg',
			'photo_at'              => $now - 60,
			'photo_by'              => 0,
			'previous_photo_file'   => $file,
			'previous_photo_at'     => $now - YEAR_IN_SECONDS,
			'previous_photo_by'     => $operator,
			'previous_photo_reason' => PhotoVersions::MISMATCH,
			'previous_photo_until'  => $now + DAY_IN_SECONDS,
			'user_id'               => null,
			'created_at'            => $now,
			'updated_at'            => $now,
		);

		$history = AccessAuditController::history( $visitor, $now );
		self::assertCount( 2, $history );
		self::assertSame( array( 'Current photo', 'At an issuer', '', '', null ), array( $history[0]['label'], $history[0]['by'], $history[0]['reason'], $history[0]['until'], $history[0]['photo'] ) );
		self::assertSame( 'Previous photo', $history[1]['label'] );
		self::assertSame( 'Rita at the desk', $history[1]['by'] );
		self::assertSame( 'Replaced because it was not of this person', $history[1]['reason'] );
		self::assertStringStartsWith( 'To be deleted on ', $history[1]['until'] );
		self::assertStringStartsWith( 'data:image/jpeg;base64,', (string) $history[1]['photo'] );

		// Past its seven days the file is never shown, even before the purge ran.
		$visitor['previous_photo_until']  = $now - 1;
		$visitor['previous_photo_reason'] = PhotoVersions::RENEWED;
		$visitor['previous_photo_by']     = $operator + 1000;
		$history                          = AccessAuditController::history( $visitor, $now );
		self::assertNull( $history[1]['photo'] );
		self::assertStringStartsWith( 'Deleted on ', $history[1]['until'] );
		self::assertSame( 'Replaced because it was more than a year old', $history[1]['reason'] );
		self::assertSame( 'A deleted account', $history[1]['by'] );
		PhotoStore::delete( $file );
	}

	public function test_reveal_refuses_whoever_is_not_an_auditor(): void {
		$this->record( 'Maria Silva', self::CPF, '' );
		$visitor = (int) $this->visitorRow()['id'];
		$this->logged = array();

		wp_set_current_user( 0 );
		self::assertSame( 401, $this->reveal( $visitor )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( 403, $this->reveal( $visitor )->get_status() );
		self::assertSame( array(), $this->logged );
	}

	public function test_an_account_is_made_from_a_record_and_the_person_is_mailed(): void {
		$this->record( 'Maria da Silva', self::CPF, 'Maria@Example.org' );
		$visitor = (int) $this->visitorRow()['id'];
		$auditor = self::factory()->user->create( array( 'role' => Roles::AUDITOR ) );
		wp_set_current_user( $auditor );
		$this->logged = array();
		reset_phpmailer_instance();

		$response = $this->account( $visitor );
		self::assertSame( 201, $response->get_status() );
		self::assertSame( array( 'account' => 'Maria da Silva', 'created' => true ), $response->get_data() );
		$user = get_user_by( 'email', 'maria@example.org' );
		self::assertInstanceOf( \WP_User::class, $user );
		self::assertSame( array( 'subscriber' ), $user->roles );
		self::assertSame( 'Maria', $user->first_name );
		self::assertSame( 'da Silva', $user->last_name );
		self::assertSame( 'maria', $user->user_login );
		self::assertSame( $user->ID, $this->visitorRow()['user_id'] );
		self::assertSame( array( array( Capture::LOG_SOURCE, AccessAuditController::LOG_CREATED, array( 'visitor' => $visitor, 'user' => $user->ID ), $auditor ) ), $this->logged );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		self::assertNotFalse( $mail );
		self::assertSame( 'maria@example.org', $mail->to[0][0], 'WordPress asks the person to set a password' );
		self::assertSame( '', (string) get_user_meta( $user->ID, 'waitcast_photo', true ), 'nothing of the record but the name and e-mail' );

		self::assertSame( 'waitcast_access_linked', $this->account( $visitor )->get_data()['code'], 'a linked record makes no second account' );
	}

	public function test_a_taken_email_offers_the_link_instead(): void {
		$owner = self::factory()->user->create( array( 'user_email' => 'maria@example.org', 'display_name' => 'Maria on the site' ) );
		$this->record( 'Maria Silva', self::CPF, 'maria@example.org' );
		$visitor = (int) $this->visitorRow()['id'];
		self::assertNull( $this->visitorRow()['user_id'], 'no identity filter answered, so the record is unlinked' );
		$auditor = self::factory()->user->create( array( 'role' => Roles::AUDITOR ) );
		wp_set_current_user( $auditor );
		$users = count_users()['total_users'];

		$taken = $this->account( $visitor );
		self::assertSame( 409, $taken->get_status() );
		self::assertSame( 'waitcast_access_email_taken', $taken->get_data()['code'] );
		self::assertSame( $users, count_users()['total_users'] );
		self::assertNull( $this->visitorRow()['user_id'] );

		$this->logged = array();
		$linked       = $this->account( $visitor, true );
		self::assertSame( 200, $linked->get_status() );
		self::assertSame( array( 'account' => 'Maria on the site', 'created' => false ), $linked->get_data() );
		self::assertSame( $owner, $this->visitorRow()['user_id'] );
		self::assertSame( AccessAuditController::LOG_LINKED, $this->logged[0][1] );
		self::assertSame( $users, count_users()['total_users'] );
	}

	public function test_an_account_needs_an_email_an_auditor_and_free_form_certificate(): void {
		$this->record( 'João Souza', self::CPF, '' );
		$visitor = (int) $this->visitorRow()['id'];
		$users   = count_users()['total_users'];

		wp_set_current_user( 0 );
		self::assertSame( 401, $this->account( $visitor )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MANAGER ) ) );
		self::assertSame( 403, $this->account( $visitor )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		self::assertSame( 422, $this->account( $visitor )->get_status() );
		self::assertSame( 404, $this->account( $visitor + 1000 )->get_status() );
		self::assertSame( 422, $this->account( $visitor, true )->get_status(), 'a link too goes only by the record\'s own e-mail' );
		remove_all_filters( Identity::FILTER );
		self::assertSame( 503, $this->account( $visitor )->get_status() );
		self::assertSame( 2 + $users, count_users()['total_users'], 'only the two test accounts were added' );
	}

	public function test_the_list_offers_create_user_only_where_it_can_work(): void {
		$this->record( 'Maria Silva', self::CPF, 'maria@example.org' );
		$this->record( 'João Souza', '1234567', '' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
		self::assertSame( 1, substr_count( $this->render(), 'data-wc-account=' ) );
		self::assertArrayHasKey( 'external_waitcast_' . AccessAuditController::LOG_CREATED, Capture::labels( array() ) );
		self::assertArrayHasKey( 'external_waitcast_' . AccessAuditController::LOG_REVEAL, Capture::labels( array() ) );
	}

	/**
	 * Ask to create or link a visitor's account.
	 *
	 * @param int  $visitor The visitor's id.
	 * @param bool $link    Link to the account of the record's e-mail instead.
	 */
	private function account( int $visitor, bool $link = false ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . AccessAuditController::NAMESPACE . '/access/visitors/' . $visitor . '/account' );
		$request->set_param( 'link', $link );
		return rest_get_server()->dispatch( $request );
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
			'mismatch' => false,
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
