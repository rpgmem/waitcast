<?php
/**
 * The follow page at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Follow\FollowPage;
use WaitCast\Panel\Signal;
use WaitCast\Tests\Support\AssetQueues;
use WP_UnitTestCase;

/**
 * What the follow page (#961) answers at its edges: its query variable
 * declared; its rule anchored to its whole path; a request for it however
 * the variable was set; the change signal among its script's dependencies;
 * the routes its script reads; and the template found from any working
 * directory.
 *
 * @covers \WaitCast\Follow\FollowPage
 */
final class FollowPageRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		AssetQueues::reset();
		// A script localized by an earlier test would sit ahead of this one's data.
		$GLOBALS['wp_scripts'] = null;
	}

	public function test_the_query_variable_is_declared(): void {
		remove_all_filters( 'query_vars' );
		FollowPage::register();
		self::assertSame( 10, has_filter( 'query_vars', array( FollowPage::class, 'queryVars' ) ) );
	}

	public function test_the_rule_is_anchored_to_the_whole_path(): void {
		global $wp_rewrite;
		FollowPage::rule();
		self::assertArrayHasKey( '^' . FollowPage::PATH . '/?$', $wp_rewrite->extra_rules_top );
	}

	public function test_the_page_is_requested_however_the_variable_was_set(): void {
		set_query_var( FollowPage::QUERY_VAR, 1 );
		self::assertTrue( FollowPage::requested() );
	}

	public function test_the_script_reads_its_routes_after_the_change_signal(): void {
		$html = FollowPage::document();
		self::assertContains( Signal::SCRIPT, wp_scripts()->registered['waitcast-follow']->deps );
		$data = (string) wp_scripts()->get_data( 'waitcast-follow', 'data' );
		self::assertSame( 1, preg_match( '/var waitcastFollow = (\{.*\});/s', $data, $match ) );
		$config = json_decode( $match[1], true );
		self::assertIsArray( $config );
		self::assertStringEndsWith( '/waitcast/v1/follow', (string) ( $config['rest'] ?? '' ) );
		self::assertStringEndsWith( '/waitcast/v1/follow/rating', (string) $config['rating'] );
		self::assertStringContainsString( 'data-wc-follow', $html );
	}

	public function test_the_page_is_drawn_from_any_working_directory(): void {
		$was = (string) getcwd();
		chdir( sys_get_temp_dir() );
		try {
			$html = FollowPage::document();
		} finally {
			chdir( $was );
		}
		self::assertStringContainsString( 'data-wc-follow', $html );
	}
}
