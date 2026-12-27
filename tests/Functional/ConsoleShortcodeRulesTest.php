<?php
/**
 * The console's shortcode at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Identity;
use WaitCast\Access\Roles;
use WaitCast\Console\Shortcode;
use WaitCast\Document;
use WaitCast\Follow\Qr;
use WaitCast\Format;
use WaitCast\Panel\Signal;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What the console's shortcode (#951) answers at its edges: the message in
 * place of the console, whole; the template found from any working
 * directory; the scripts it registers and depends on, the entry form's
 * included; the locale as a language tag, the poll interval and the words;
 * and Site PWA asked for its device library.
 *
 * @covers \WaitCast\Console\Shortcode
 */
final class ConsoleShortcodeRulesTest extends WP_UnitTestCase {

	private const HERE = 'https://example.org/console/';

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		AssetQueues::reset( false );
		remove_all_filters( 'ffc_identity_api' );
	}

	public function tear_down(): void {
		remove_all_filters( 'ffc_identity_api' );
		remove_all_filters( 'locale' );
		parent::tear_down();
	}

	/**
	 * The script's configuration.
	 *
	 * @return array<string, mixed>
	 */
	private static function config(): array {
		$data = (string) wp_scripts()->get_data( Shortcode::HANDLE, 'data' );
		self::assertSame( 1, preg_match( '/var waitcastConsole = (\{.*\});/s', $data, $match ) );
		$config = json_decode( $match[1], true );
		self::assertIsArray( $config );
		return $config;
	}

	public function test_a_visitor_gets_the_whole_message_with_its_link(): void {
		wp_set_current_user( 0 );
		self::assertSame(
			'<div class="waitcast-console-message"><p>Sign in to open the console.</p><p><a href="' . esc_url( wp_login_url( self::HERE ) ) . '">Sign in</a></p></div>',
			Shortcode::markup( self::HERE )
		);
	}

	public function test_a_user_without_the_role_gets_the_message_alone(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame(
			'<div class="waitcast-console-message"><p>Your account cannot use the console. Ask a manager for the operator role.</p></div>',
			Shortcode::markup( self::HERE )
		);
	}

	public function test_the_console_is_drawn_from_any_working_directory(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$was = (string) getcwd();
		chdir( sys_get_temp_dir() );
		try {
			$html = Shortcode::markup( self::HERE );
		} finally {
			chdir( $was );
		}
		self::assertStringContainsString( 'data-wc-console="root"', $html );
	}

	public function test_the_scripts_it_needs_are_registered_and_depended_on(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$fired = did_action( 'site_pwa_device' );
		Shortcode::enqueue( self::HERE );
		foreach ( array( Qr::HANDLE, Signal::SCRIPT, Format::SCRIPT ) as $handle ) {
			self::assertTrue( wp_script_is( $handle, 'registered' ), $handle );
			self::assertContains( $handle, wp_scripts()->registered[ Shortcode::HANDLE ]->deps, $handle );
		}
		self::assertSame( $fired + 1, did_action( 'site_pwa_device' ), 'Site PWA is asked for its device library.' );
	}

	public function test_the_entry_form_registers_the_document_script_and_follows_the_console(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		add_filter( 'ffc_identity_api', static fn(): int => Identity::API );
		Shortcode::enqueue( self::HERE );
		self::assertTrue( wp_script_is( Document::SCRIPT, 'registered' ) );
		self::assertSame( array( Shortcode::HANDLE, Document::SCRIPT ), wp_scripts()->registered[ Shortcode::ACCESS_HANDLE ]->deps );
	}

	public function test_the_script_gets_a_language_tag_a_ten_second_poll_and_its_words(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		add_filter( 'locale', static fn(): string => 'pt_BR' );
		Shortcode::enqueue( self::HERE );
		$config = self::config();
		self::assertSame( 'pt-BR', $config['locale'] );
		self::assertSame( '10', (string) $config['poll'] );
		self::assertArrayHasKey( 'calledAt', Shortcode::strings() );
	}
}
