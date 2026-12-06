<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Console\Shortcode;
use WaitCast\Devices\Page as DevicePage;
use WaitCast\Follow\Qr;
use WaitCast\Plugin;
use WP_UnitTestCase;

/**
 * The follow QR (#40): the encoder and its helper reach the two screens that
 * draw it, the issuer and the console, and the markup they fill.
 *
 * @covers \WaitCast\Follow\Qr
 */
final class FollowQrTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		wp_scripts()->registered = array();
		wp_scripts()->queue      = array();
		wp_scripts()->done       = array();
		wp_styles()->queue       = array();
		wp_styles()->done        = array();
	}

	public function test_the_helper_depends_on_the_encoder_whose_path_follows_the_constant(): void {
		Qr::register();
		$helper  = wp_scripts()->registered[ Qr::HANDLE ];
		$encoder = wp_scripts()->registered['waitcast-qrcodegen'];
		self::assertSame( array( 'waitcast-qrcodegen' ), $helper->deps );
		self::assertSame( Plugin::url() . 'libs/js/qrcodegen-' . Qr::QRCODEGEN_VERSION . '.js', $encoder->src );
		self::assertSame( Qr::QRCODEGEN_VERSION, $encoder->ver );
		self::assertStringContainsString( 'assets/js/qr.min.js', $helper->src );
		self::assertFileExists( Plugin::dir() . 'assets/js/qr.min.js' );
	}

	public function test_the_issuer_draws_it_on_the_ticket_screen(): void {
		$html = DevicePage::document();
		self::assertStringContainsString( 'libs/js/qrcodegen-' . Qr::QRCODEGEN_VERSION . '.js', $html );
		self::assertStringContainsString( 'assets/js/qr.min.js', $html );
		self::assertLessThan( strpos( $html, 'assets/js/issuer.min.js' ), strpos( $html, 'assets/js/qr.min.js' ), 'The helper loads before the issuer.' );
		self::assertStringContainsString( 'data-wc-issuer="follow" hidden', $html );
		self::assertStringContainsString( 'data-wc-issuer="follow-code"', $html );
		self::assertStringContainsString( 'Scan to follow your ticket on your phone', $html );
	}

	public function test_the_console_draws_it_beside_the_issue_notice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::OPERATOR ) ) );
		$html = do_shortcode( '[' . Shortcode::TAG . ']' );
		self::assertStringContainsString( 'data-wc-console="follow" hidden', $html );
		self::assertStringContainsString( 'data-wc-console="follow-code"', $html );
		self::assertTrue( wp_script_is( Qr::HANDLE, 'enqueued' ), 'The console script brings the helper.' );
		self::assertTrue( wp_script_is( 'waitcast-qrcodegen', 'enqueued' ) );
	}
}
