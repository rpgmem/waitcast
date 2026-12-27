<?php
/**
 * The console screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\ConsolePage;
use WaitCast\Follow\Qr;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What the console screen (#933) answers at its edges: a refusal is a 403;
 * the screen finds its template by the plugin's path and registers its QR
 * encoder itself; the pages are searched by the shortcode's opening, among
 * public types only, through the query's filters; and a lookalike before a
 * real page does not end the list.
 *
 * @covers \WaitCast\Admin\ConsolePage
 */
final class ConsolePageRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A published page.
	 *
	 * @param string $content Its content.
	 * @param int    $age     How many minutes ago it was published.
	 * @param string $type    Its post type.
	 */
	private function page( string $content, int $age, string $type = 'page' ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $type,
				'post_status'  => 'publish',
				'post_title'   => 'fake-page-' . $age,
				'post_content' => $content,
				'post_date'    => gmdate( 'Y-m-d H:i:s', time() - $age * MINUTE_IN_SECONDS ),
			)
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
			ConsolePage::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_the_screen_finds_its_template_and_registers_its_encoder(): void {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			ConsolePage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertStringContainsString( '[waitcast_console]', $html );

		self::assertFalse( wp_script_is( Qr::HANDLE, 'registered' ) );
		ConsolePage::enqueue();
		self::assertTrue( wp_script_is( Qr::HANDLE, 'registered' ) );
	}

	public function test_the_search_reads_the_shortcodes_opening_among_public_types(): void {
		$real = $this->page( '[waitcast_console]', 60 );
		for ( $i = 1; $i <= ConsolePage::MAX_PAGES; $i++ ) {
			$this->page( '[gallery] waitcast_console', $i );
		}
		register_post_type( 'fake_hidden', array( 'public' => false ) );
		$this->page( '[waitcast_console]', 0, 'fake_hidden' );
		self::assertSame( array( get_permalink( $real ) ), array_column( ConsolePage::pages(), 'url' ) );
		unregister_post_type( 'fake_hidden' );
	}

	public function test_the_search_goes_through_the_querys_filters(): void {
		$this->page( '[waitcast_console]', 5 );
		$none = static fn(): array => array();
		add_filter( 'the_posts', $none );
		$pages = ConsolePage::pages();
		remove_filter( 'the_posts', $none );
		self::assertSame( array(), $pages );
	}

	public function test_a_lookalike_before_a_real_page_does_not_end_the_list(): void {
		$older = $this->page( '[waitcast_console]', 30 );
		$this->page( '[waitcast_console_other]', 20 );
		$newer = $this->page( '[waitcast_console]', 10 );
		self::assertSame( array( get_permalink( $newer ), get_permalink( $older ) ), array_column( ConsolePage::pages(), 'url' ) );
	}
}
