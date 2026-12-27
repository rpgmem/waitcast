<?php
/**
 * The frame signature and header rules at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Content\Frame;
use WP_UnitTestCase;

/**
 * What a panel framing a page of its own site (#94) relies on at the edges
 * (#834): the signature's anchors and its turn of the year, which requests
 * are never rewritten, the header names and directives as servers really
 * write them, the sources that name this site, and the loopback's request.
 *
 * @covers \WaitCast\Content\Frame
 */
final class FrameRulesTest extends WP_UnitTestCase {

	private string $uri    = '';
	private string $script = '';

	public function set_up(): void {
		parent::set_up();
		$this->uri    = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$this->script = (string) ( $_SERVER['SCRIPT_NAME'] ?? '' );
	}

	public function tear_down(): void {
		unset( $_GET[ Frame::PARAM ] );
		$_SERVER['REQUEST_URI'] = $this->uri;
		$_SERVER['SCRIPT_NAME'] = $this->script;
		remove_all_actions( 'template_redirect' );
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'wp_doing_ajax' );
		parent::tear_down();
	}

	/**
	 * The signature's value in a signed address.
	 */
	private static function signature( string $url ): string {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		return (string) ( $query[ Frame::PARAM ] ?? '' );
	}

	/**
	 * Whether a request for the path with a good signature is rewritten.
	 */
	private static function rewritten(): bool {
		remove_all_actions( 'template_redirect' );
		$_SERVER['REQUEST_URI'] = '/news/';
		$_GET[ Frame::PARAM ]   = self::signature( Frame::sign( home_url( '/news/' ), (string) wp_date( 'Y-m-d' ) ) );
		Frame::start();
		return false !== has_action( 'template_redirect', array( Frame::class, 'watch' ) );
	}

	public function test_a_signature_is_the_whole_value_and_crosses_the_year(): void {
		$value = self::signature( Frame::sign( home_url( '/news/' ), '2026-12-31' ) );
		self::assertTrue( Frame::valid( $value, '/news/', '2027-01-01' ), 'Signed on the last day of the year, read on the first.' );
		self::assertFalse( Frame::valid( 'x' . $value, '/news/', '2026-12-31' ), 'Something before it.' );
		self::assertFalse( Frame::valid( $value . 'x', '/news/', '2026-12-31' ), 'Something after it.' );

		$march = self::signature( Frame::sign( home_url( '/news/' ), '2027-03-01' ) );
		self::assertTrue( Frame::valid( $march, '/news/', '2027-03-02' ) );
		self::assertFalse( Frame::valid( $march, '/news/', '2027-03-11' ), 'The day is read whole.' );
		self::assertFalse( Frame::valid( $march, '/news/', '2027-01-03' ), 'The month is read whole.' );
	}

	public function test_a_request_without_a_signature_or_on_the_login_or_ajax_is_left_alone(): void {
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		self::assertTrue( self::rewritten(), 'The ordinary front end.' );

		remove_all_actions( 'template_redirect' );
		unset( $_GET[ Frame::PARAM ] );
		Frame::start();
		self::assertFalse( has_action( 'template_redirect', array( Frame::class, 'watch' ) ), 'No signature.' );

		$_SERVER['SCRIPT_NAME'] = '/sub/wp-login.php';
		self::assertFalse( self::rewritten(), 'A login script in a subfolder.' );

		$_SERVER['SCRIPT_NAME'] = '/wp-login';
		self::assertTrue( is_login() );
		self::assertFalse( self::rewritten(), 'What WordPress calls the login.' );

		$_SERVER['SCRIPT_NAME'] = '/index.php';
		add_filter( 'wp_doing_ajax', '__return_true' );
		self::assertFalse( self::rewritten(), 'An AJAX request.' );
	}

	public function test_the_headers_are_read_as_servers_write_them(): void {
		self::assertSame(
			array( 'X-Powered-By: PHP', "Content-Security-Policy: frame-ancestors 'self'" ),
			Frame::rewrite( array( 'X-Frame-Options : DENY', 'X-Powered-By: PHP' ) ),
			'A space before the colon, and a line after it.'
		);
		self::assertSame(
			array( "Content-Security-Policy: frame-ancestors 'self'" ),
			Frame::rewrite( array( "Content-Security-Policy:frame-ancestors 'none'" ) ),
			'No space after the colon.'
		);
		self::assertSame(
			array( "Content-Security-Policy: default-src 'self'; frame-ancestors 'self'" ),
			Frame::rewrite( array( "Content-Security-Policy: default-src 'self'; Frame-Ancestors 'none'" ) ),
			'A directive in capitals.'
		);
		self::assertSame(
			array( 'Content-Security-Policy: report-uri /csp/frame-ancestors', "Content-Security-Policy: frame-ancestors 'self'" ),
			Frame::rewrite( array( 'Content-Security-Policy: report-uri /csp/frame-ancestors' ) ),
			'A directive that only ends in the name is another.'
		);
	}

	public function test_what_refuses_reads_values_as_servers_write_them(): void {
		self::assertFalse( Frame::refuses( array( 'x-frame-options' => ' SAMEORIGIN ' ) ) );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => 'FRAME-ANCESTORS NONE' ) ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => "report-uri /csp/frame-ancestors; default-src 'self'" ) ) );
	}

	public function test_the_sources_that_name_this_site(): void {
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors http:' ), false ), 'The site\'s own scheme.' );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors *.example.org' ), false ), 'Subdomains of the site, not the site.' );
		self::assertTrue( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors ple.org' ), false ), 'Another domain ending the same.' );

		update_option( 'home', 'HTTP://Panel.Example.Org' );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors *.example.org' ), false ), 'A subdomain wildcard, with the address in capitals.' );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors panel.example.org' ), false ) );
		self::assertFalse( Frame::refuses( array( 'content-security-policy' => 'frame-ancestors http:' ), false ) );
	}

	public function test_the_loopback_asks_once_without_following_and_reads_any_header_case(): void {
		$args = array();
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $request ) use ( &$args ): array {
				unset( $pre );
				$args = $request;
				return array(
					'headers'  => array( 'X-Frame-Options' => 'DENY' ),
					'body'     => '',
					'response' => array(
						'code'    => 200,
						'message' => 'OK',
					),
					'cookies'  => array(),
				);
			},
			10,
			2
		);
		self::assertTrue( Frame::refused( home_url( '/news/' ) ), 'A header named in capitals.' );
		self::assertSame( 5, $args['timeout'] );
		self::assertSame( 0, $args['redirection'] );
		self::assertFalse( $args['sslverify'], 'A request to this site trusts its own certificate.' );
	}
}
