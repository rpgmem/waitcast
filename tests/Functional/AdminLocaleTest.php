<?php
/**
 * The admin's REST answers in the administrator's language (#654).
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WP_UnitTestCase;

/**
 * The admin scripts send `_locale=user` with a JSON request, as core's
 * `apiFetch` does; WordPress then loads the plugin's translations in the
 * user's locale, so a title a route composes reads like the screen around it.
 *
 * @covers \WaitCast\Plugin
 * @covers \WaitCast\Rest\ContentController
 */
final class AdminLocaleTest extends WP_UnitTestCase {

	/**
	 * A location with a figures item whose title the route composes.
	 *
	 * @var int
	 */
	private int $location;

	/**
	 * Start each test in the site's language, with no request parameter.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->reset();
		$this->location = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$item           = ContentItems::insert(
			array(
				'location_id' => $this->location,
				'kind'        => ContentItems::KIND_FIGURES,
			)
		);
		self::assertIsInt( $item );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_meta( $user, 'locale', 'pt_BR' );
		wp_set_current_user( $user );
	}

	/**
	 * Leave the site's language behind for the tests that follow.
	 */
	public function tear_down(): void {
		$this->reset();
		parent::tear_down();
	}

	/**
	 * With `_locale=user` the title is the user's; without it, the site's.
	 */
	public function test_a_route_composes_its_titles_in_the_users_language_when_asked(): void {
		self::assertSame( "Today's figures", $this->title(), 'Without the parameter the route answers in the site\'s language.' );

		$_GET['_locale']        = 'user';
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$this->reload();
		self::assertSame( 'Números do dia', $this->title(), 'With _locale=user the route answers in the user\'s language.' );
	}

	/**
	 * The title of the location's one item, as the admin list receives it.
	 *
	 * @return string The title.
	 */
	private function title(): string {
		$list = new \WP_REST_Request( 'GET', '/waitcast/v1/content' );
		$list->set_param( 'location_id', $this->location );
		$items = rest_do_request( $list )->get_data()['items'];
		self::assertCount( 1, $items );
		return (string) $items[0]['title'];
	}

	/**
	 * Load the plugin's translations again, as `init` does on a request.
	 */
	private function reload(): void {
		unload_textdomain( 'waitcast', true ); // Reloadable: loaded again on demand, as on a new request.
		// A test that unloaded it for good leaves it barred from loading on demand.
		unset( $GLOBALS['l10n_unloaded']['waitcast'] );
		Plugin::loadTextdomain();
		// The checkout is not under WP_PLUGIN_DIR here, so point the path the
		// call above registers at its languages/, as an installed copy finds it.
		$GLOBALS['wp_textdomain_registry']->set_custom_path( 'waitcast', dirname( Plugin::file() ) . '/languages' );
	}

	/**
	 * Take the request parameter away and reload in the site's language.
	 */
	private function reset(): void {
		unset( $_GET['_locale'], $_SERVER['HTTP_ACCEPT'] );
		$this->reload();
	}
}
