<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Content\Frame;
use WaitCast\Content\Schedule;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A panel framing a page of its own site when the site refuses framing (#94):
 * the signature the manifest adds, the headers a signed request sends, and
 * the warning a manager sees when the refusal is out of PHP's reach.
 *
 * @covers \WaitCast\Content\Frame
 * @covers \WaitCast\Content\Schedule
 * @covers \WaitCast\Rest\ContentController
 */
final class FrameTest extends WP_UnitTestCase {

	private const TODAY = '2026-12-07';

	private string $uri = '';

	public function set_up(): void {
		parent::set_up();
		$this->uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
	}

	public function tear_down(): void {
		unset( $_GET[ Frame::PARAM ] );
		$_SERVER['REQUEST_URI'] = $this->uri;
		remove_all_actions( 'template_redirect' );
		remove_all_filters( 'pre_http_request' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The signature's value in a signed address.
	 */
	private static function signature( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (string) ( $query[ Frame::PARAM ] ?? '' );
	}

	public function test_only_an_address_on_this_site_is_signed(): void {
		$home = home_url( '/news/' );
		self::assertTrue( Frame::sameSite( $home ) );
		self::assertTrue( Frame::sameSite( strtoupper( home_url() ) . '/x' ) );
		self::assertFalse( Frame::sameSite( 'https://news.test/' ) );
		self::assertFalse( Frame::sameSite( 'ftp://' . wp_parse_url( home_url(), PHP_URL_HOST ) . '/x' ) );
		self::assertFalse( Frame::sameSite( 'not an address' ) );

		self::assertSame( 'https://news.test/?a=1', Frame::sign( 'https://news.test/?a=1', self::TODAY ) );
		$signed = Frame::sign( home_url( '/news/?a=1' ), self::TODAY );
		self::assertStringStartsWith( home_url( '/news/?a=1&' . Frame::PARAM . '=20261207.' ), $signed );
	}

	public function test_a_signature_holds_for_its_path_today_and_yesterday_only(): void {
		$value = self::signature( Frame::sign( home_url( '/news/' ), self::TODAY ) );

		self::assertTrue( Frame::valid( $value, '/news/', self::TODAY ) );
		self::assertTrue( Frame::valid( $value, '/news', self::TODAY ), 'A trailing slash signs the same.' );
		self::assertTrue( Frame::valid( $value, '/news/', '2026-12-08' ), 'The panel keeps it past midnight until its next poll.' );
		self::assertFalse( Frame::valid( $value, '/news/', '2026-12-09' ), 'expired' );
		self::assertFalse( Frame::valid( $value, '/news/', '2026-12-06' ), 'not yet' );
		self::assertFalse( Frame::valid( $value, '/other/', self::TODAY ), 'another path' );
		self::assertFalse( Frame::valid( '20261207.' . str_repeat( 'a', 32 ), '/news/', self::TODAY ), 'forged' );
		self::assertFalse( Frame::valid( 'garbage', '/news/', self::TODAY ) );
		self::assertFalse( Frame::valid( '', '/news/', self::TODAY ) );
	}

	public function test_the_headers_allow_this_site_only(): void {
		self::assertSame(
			array( 'X-Powered-By: PHP', "Content-Security-Policy: frame-ancestors 'self'" ),
			Frame::rewrite( array( 'X-Powered-By: PHP', 'X-Frame-Options: DENY' ) ),
			'X-Frame-Options goes, and the policy says self.'
		);
		self::assertSame(
			array( "Content-Security-Policy: default-src 'self'; frame-ancestors 'self'; img-src *" ),
			Frame::rewrite( array( "content-security-policy: default-src 'self'; frame-ancestors 'none'; img-src *;" ) ),
			'Only the frame directive changes.'
		);
		self::assertSame(
			array( "Content-Security-Policy: default-src 'self'", "Content-Security-Policy: frame-ancestors 'self'" ),
			Frame::rewrite( array( "Content-Security-Policy: default-src 'self'" ) ),
			'A policy without frame-ancestors keeps its own, and one is added.'
		);
	}

	public function test_what_still_refuses_the_frame(): void {
		self::assertTrue( Frame::refuses( array( 'x-frame-options' => 'DENY' ) ) );
		self::assertFalse( Frame::refuses( array( 'x-frame-options' => 'SAMEORIGIN' ) ) );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => "default-src 'self'; frame-ancestors 'none'" ) ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => array( "frame-ancestors 'self' https://x.test" ) ) ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => "default-src 'none'" ) ) );
		self::assertFalse( Frame::refuses( array() ) );
	}

	public function test_what_refuses_the_frame_of_another_site_s_page(): void {
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		self::assertTrue( Frame::refuses( array( 'x-frame-options' => 'SAMEORIGIN' ), false ), 'SAMEORIGIN names the other site.' );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => "frame-ancestors 'self'" ), false ), "'self' is the other site too." );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors https://elsewhere.test' ), false ) );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors *.elsewhere.test' ), false ), 'A wildcard for another domain is not ours.' );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors *' ), false ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors https:' ), false ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => "frame-ancestors 'self' https://{$home}" ), false ), 'This site named as a source.' );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => "frame-ancestors http://{$home}:8080/path" ), false ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => "default-src 'self'" ), false ) );
		self::assertFalse( Frame::refuses( array(), false ) );
	}

	public function test_a_signed_request_rewrites_its_headers_and_another_does_not(): void {
		$path                    = '/news/';
		$_SERVER['REQUEST_URI']  = $path;
		$_GET[ Frame::PARAM ]    = self::signature( Frame::sign( home_url( $path ), (string) wp_date( 'Y-m-d' ) ) );
		Frame::start();
		self::assertSame( PHP_INT_MAX, has_action( 'template_redirect', array( Frame::class, 'watch' ) ) );

		remove_all_actions( 'template_redirect' );
		$_GET[ Frame::PARAM ] = '20261207.' . str_repeat( 'a', 32 );
		Frame::start();
		self::assertFalse( has_action( 'template_redirect', array( Frame::class, 'watch' ) ), 'A forged signature changes nothing.' );

		$_GET[ Frame::PARAM ] = array( 'x' );
		Frame::start();
		self::assertFalse( has_action( 'template_redirect', array( Frame::class, 'watch' ) ) );

		$_GET[ Frame::PARAM ] = self::signature( Frame::sign( home_url( $path ), (string) wp_date( 'Y-m-d' ) ) );
		set_current_screen( 'dashboard' );
		Frame::start();
		self::assertFalse( has_action( 'template_redirect', array( Frame::class, 'watch' ) ), 'wp-admin is never touched.' );
	}

	public function test_the_loopback_says_when_the_refusal_is_out_of_reach(): void {
		$asked = '';
		$sent  = array( 'x-frame-options' => 'DENY' );
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( &$asked, &$sent ): array {
				$asked = $url;
				return array(
					'headers'  => $sent,
					'body'     => '',
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'cookies'  => array(),
				);
			},
			10,
			3
		);
		self::assertTrue( Frame::refused( home_url( '/news/' ) ) );
		self::assertStringContainsString( Frame::PARAM . '=', $asked, 'It asks the signed address, as the panel would.' );

		$sent = array( 'x-frame-options' => 'SAMEORIGIN' );
		self::assertFalse( Frame::refused( home_url( '/news/' ) ) );
		self::assertNull( Frame::refused( 'https://news.test/' ), 'Another site is not asked.' );

		remove_all_filters( 'pre_http_request' );
		add_filter( 'pre_http_request', static fn(): \WP_Error => new \WP_Error( 'down', 'down' ) );
		self::assertNull( Frame::refused( home_url( '/news/' ) ), 'A failed request knows nothing.' );
	}

	public function test_the_manifest_signs_a_page_of_this_site_and_the_screen_warns(): void {
		Roles::sync();
		do_action( 'rest_api_init', rest_get_server() );
		$location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$device   = array(
			'id'          => 99,
			'location_id' => $location,
		);

		ContentItems::insert( array( 'location_id' => $location, 'kind' => ContentItems::KIND_PAGE, 'url' => home_url( '/news/' ), 'position' => 0 ) );
		ContentItems::insert( array( 'location_id' => $location, 'kind' => ContentItems::KIND_PAGE, 'url' => 'https://news.test/', 'position' => 1 ) );
		$items = Schedule::manifest( $device, self::TODAY )['items'];

		self::assertTrue( $items[0]['same'] );
		self::assertSame( Frame::sign( home_url( '/news/' ), self::TODAY ), $items[0]['url'] );
		self::assertSame( substr( md5( home_url( '/news/' ) ), 0, 12 ), $items[0]['version'], 'The version follows the address, not the day.' );
		self::assertFalse( $items[1]['same'] );
		self::assertSame( 'https://news.test/', $items[1]['url'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter(
			'pre_http_request',
			static fn(): array => array(
				'headers'  => array( 'content-security-policy' => "frame-ancestors 'none'" ),
				'body'     => '',
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
			)
		);
		$request = new WP_REST_Request( 'POST', '/waitcast/v1/content' );
		$request->set_param( 'location_id', $location );
		$request->set_param( 'kind', ContentItems::KIND_PAGE );
		$request->set_param( 'url', home_url( '/about/' ) );
		$saved = rest_do_request( $request );
		self::assertSame( 201, $saved->get_status() );
		self::assertSame( 'refused_here', $saved->get_data()['framing'], 'This site still refuses: the refusal is out of reach.' );
		self::assertTrue( $saved->get_data()['card'] );

		$request->set_param( 'url', 'https://news.test/other/' );
		self::assertSame( 'refused', rest_do_request( $request )->get_data()['framing'], 'Another site refusing is said apart (#52).' );
	}
}
