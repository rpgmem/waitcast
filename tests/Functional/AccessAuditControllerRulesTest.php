<?php
/**
 * The access audit routes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Access\PhotoStore;
use WaitCast\Access\PhotoVersions;
use WaitCast\Access\Roles;
use WaitCast\Database\Schema;
use WaitCast\Privacy\Encryption;
use WaitCast\Rest\AccessAuditController;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What the access audit routes (#854) do at their edges: the record's id
 * the routes take, the link flag, an account answer kept out of caches, a
 * revealed photo, a history's date and picture, and a document formatted
 * only for its own kind.
 *
 * @covers \WaitCast\Rest\AccessAuditController
 */
final class AccessAuditControllerRulesTest extends WP_UnitTestCase {

	/**
	 * The photos written, deleted at the end.
	 *
	 * @var list<string>
	 */
	private array $files = array();

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( Identity::FILTER );
		add_filter( Identity::FILTER, static fn(): int => Identity::API );
		do_action( 'rest_api_init', rest_get_server() );
		Roles::sync();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::AUDITOR ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( Identity::FILTER );
		foreach ( $this->files as $file ) {
			PhotoStore::delete( $file );
		}
		parent::tear_down();
	}

	/**
	 * A visitor's row, written directly.
	 *
	 * @param array<string, mixed> $fields Fields to set.
	 */
	private static function visitor( array $fields = array() ): int {
		global $wpdb;
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, written by a test.
			Schema::table( Schema::VISITORS ),
			$fields + array(
				'document_kind'      => '',
				'document_encrypted' => '',
				'name_encrypted'     => Encryption::encrypt( 'Maria Silva' ),
				'email_encrypted'    => '',
				'created_at'         => time(),
				'updated_at'         => time(),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * A route of the controller, called.
	 *
	 * @param array<string, mixed> $params Its parameters.
	 */
	private static function call( string $path, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/' . AccessAuditController::NAMESPACE . $path );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_routes_take_a_record_s_id_from_one(): void {
		foreach ( array( 'reveal', 'account' ) as $route ) {
			self::assertSame( 'rest_invalid_param', self::call( '/access/visitors/0/' . $route )->get_data()['code'], $route . ' refuses 0.' );
			self::assertSame( 'waitcast_access_not_found', self::call( '/access/visitors/1/' . $route )->get_data()['code'] ?? null, $route . ' takes 1.' );
		}
	}

	public function test_the_link_flag_is_a_boolean_and_off_unless_asked(): void {
		$visitor = self::visitor();
		self::assertSame( 'rest_invalid_param', self::call( '/access/visitors/' . $visitor . '/account', array( 'link' => 'nope' ) )->get_data()['code'] );
		self::assertSame( 'waitcast_access_no_email', self::call( '/access/visitors/' . $visitor . '/account' )->get_data()['code'], 'Without the flag an account is made, which needs an e-mail.' );
	}

	public function test_an_account_s_answer_is_kept_out_of_caches(): void {
		$visitor  = self::visitor( array( 'email_encrypted' => Encryption::encrypt( 'maria@example.org' ) ) );
		$response = self::call( '/access/visitors/' . $visitor . '/account' );
		self::assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		self::assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? null );
	}

	public function test_a_revealed_photo_is_the_whole_picture(): void {
		$file          = (string) PhotoStore::write( "\xFF\xD8\xFF\xE0current" );
		$this->files[] = $file;
		$visitor       = self::visitor( array( 'photo_file' => $file ) );
		self::assertSame( 'data:image/jpeg;base64,' . base64_encode( "\xFF\xD8\xFF\xE0current" ), self::call( '/access/visitors/' . $visitor . '/reveal' )->get_data()['photo'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the photo's transport form.
	}

	public function test_a_history_s_date_and_picture_are_whole(): void {
		$file          = (string) PhotoStore::write( "\xFF\xD8\xFF\xE0previous" );
		$this->files[] = $file;
		$now           = time();
		$history       = AccessAuditController::history(
			array(
				'photo_at'              => null,
				'previous_photo_file'   => $file,
				'previous_photo_at'     => $now - DAY_IN_SECONDS,
				'previous_photo_by'     => 0,
				'previous_photo_reason' => PhotoVersions::MISMATCH,
				'previous_photo_until'  => $now + DAY_IN_SECONDS,
			),
			$now
		);
		self::assertSame( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $now - DAY_IN_SECONDS ), $history[0]['when'] );
		self::assertSame( 'data:image/jpeg;base64,' . base64_encode( "\xFF\xD8\xFF\xE0previous" ), $history[0]['photo'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the photo's transport form.
	}

	public function test_a_document_is_formatted_only_for_its_own_kind(): void {
		self::assertSame( '529.982.247-25', AccessAuditController::document( 'cpf', '52998224725' ) );
		self::assertSame( '123.456-1', AccessAuditController::document( 'rf', '1234561' ) );
		self::assertSame( '52998224725', AccessAuditController::document( 'rf', '52998224725' ) );
	}
}
