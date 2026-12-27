<?php
/**
 * The documentation screen, the transfer list, the admin theme and the
 * media modal at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\Documentation;
use WaitCast\Admin\MediaModal;
use WaitCast\Admin\Theme;
use WaitCast\Admin\TransferList;
use WaitCast\Plugin;
use WaitCast\Settings;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What four small admin pieces (#937) answer at their edges: the
 * documentation finds its partials and its template by the plugin's path
 * and refuses with a 403; the transfer list labels each button with words,
 * keeps every badge, searches by a lower-cased name and locks only a fixed
 * item; the theme marks only the first script tag of its handle; and the
 * media modal's script waits for the media views and starts from its data.
 *
 * @covers \WaitCast\Admin\Documentation
 * @covers \WaitCast\Admin\TransferList
 * @covers \WaitCast\Admin\Theme
 * @covers \WaitCast\Admin\MediaModal
 */
final class AdminSmallRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset( false );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_the_documentation_finds_its_files_and_refuses_with_a_403(): void {
		self::assertSame( Plugin::dir() . 'templates/docs/fake-topic.php', Documentation::file( 'fake-topic' ) );

		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			Documentation::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertNotSame( '', $html );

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
			Documentation::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_the_transfer_list_labels_buttons_keeps_badges_lowers_names_and_locks_the_fixed(): void {
		$html = TransferList::html(
			array(
				'name'      => 'fake_items[]',
				'label'     => 'Items',
				'available' => 'Available',
				'selected'  => 'Selected',
				'items'     => array(
					array(
						'id'     => 1,
						'name'   => 'Ébano',
						'badges' => array(
							array( 'text' => 'fake-first' ),
							array( 'text' => 'fake-second' ),
						),
					),
					array(
						'id'    => 2,
						'name'  => 'Fixed',
						'fixed' => true,
					),
				),
				'chosen'    => array(),
			)
		);
		self::assertStringContainsString( 'title="Add all"', $html );
		self::assertStringContainsString( '<span class="screen-reader-text">Add all</span>', $html );
		self::assertStringContainsString( 'fake-first', $html );
		self::assertStringContainsString( 'fake-second', $html );
		self::assertStringContainsString( 'data-wc-transfer-search="ébano"', $html );
		preg_match( '#<li[^>]*data-wc-transfer-item="1".*?</li>#s', $html, $free );
		preg_match( '#<li[^>]*data-wc-transfer-item="2".*?</li>#s', $html, $fixed );
		self::assertStringNotContainsString( '<svg', $free[0] ?? '' );
		self::assertStringContainsString( '<svg', $fixed[0] ?? '' );
	}

	public function test_the_theme_marks_only_the_first_tag_of_its_handle(): void {
		Settings::update( array( 'dark_mode' => 'on' ) );
		Theme::enqueue();
		$tag = apply_filters( 'script_loader_tag', '<script id="a"></script><script id="b"></script>', Theme::HANDLE, 'fake-src' );
		remove_filter( 'script_loader_tag', array( Theme::class, 'tag' ), 10 );
		self::assertSame( '<script data-mode="on" id="a"></script><script id="b"></script>', $tag );
	}

	public function test_the_media_modal_waits_for_the_media_views_and_starts_from_its_data(): void {
		MediaModal::enqueue();
		$script = wp_scripts()->registered['waitcast-admin-media-private'] ?? null;
		self::assertNotNull( $script );
		self::assertSame( array( 'media-views' ), $script->deps );
		self::assertStringContainsString( 'waitcastPrivateMedia', (string) wp_scripts()->get_data( 'waitcast-admin-media-private', 'data' ) );
	}
}
