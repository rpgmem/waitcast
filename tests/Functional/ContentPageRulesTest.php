<?php
/**
 * The content screen at its edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Access\Roles;
use WaitCast\Admin\ContentPage;
use WaitCast\Devices\Pairing;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WP_UnitTestCase;

/**
 * What the content screen (#931) answers at its edges: a location lists
 * only its own sync groups, every one with two members or more, past one
 * with fewer; a revoked panel is left out without ending the list; a
 * refusal is a 403; the screen finds its template by the plugin's path;
 * a posts item narrows to categories only; and the week starts on Sunday
 * when the site sets nothing.
 *
 * @covers \WaitCast\Admin\ContentPage
 */
final class ContentPageRulesTest extends WP_UnitTestCase {

	private int $reception;
	private int $annex;

	public function set_up(): void {
		parent::set_up();
		Roles::sync();
		$this->reception = (int) Locations::insert( array( 'name' => 'Reception' ) );
		$this->annex     = (int) Locations::insert( array( 'name' => 'Annex' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A paired panel.
	 *
	 * @param int    $location Location id.
	 * @param string $label    The panel's label.
	 */
	private function panel( int $location, string $label ): int {
		$pairing = Pairing::create( Devices::KIND_PANEL, $location, $label, get_current_user_id(), time() );
		self::assertIsArray( $pairing );
		$claim = Pairing::claim( $pairing['code'], '203.0.113.7', time() );
		self::assertIsArray( $claim );
		return (int) $claim['device']['id'];
	}

	/**
	 * A sync group holding panels.
	 *
	 * @param int       $location Location id.
	 * @param string    $label    The group's label.
	 * @param list<int> $panels   The panels.
	 */
	private function group( int $location, string $label, array $panels ): void {
		$id = (int) SyncGroups::insert(
			array(
				'label'       => $label,
				'location_id' => $location,
				'mode'        => SyncGroups::MODE_SYNC,
			)
		);
		foreach ( $panels as $panel ) {
			Devices::update( $panel, array( 'sync_group_id' => $id ) );
		}
	}

	public function test_a_location_lists_its_own_groups_of_two_or_more(): void {
		$this->group( $this->reception, 'A alone', array( $this->panel( $this->reception, 'Solo' ) ) );
		$hall = array( $this->panel( $this->reception, 'Hall 1' ), $this->panel( $this->reception, 'Hall 2' ) );
		$this->group( $this->reception, 'B hall', $hall );
		$side = array( $this->panel( $this->reception, 'Side 1' ), $this->panel( $this->reception, 'Side 2' ) );
		$this->group( $this->reception, 'C side', $side );
		$this->group( $this->annex, 'D annex', array( $this->panel( $this->annex, 'Door 1' ), $this->panel( $this->annex, 'Door 2' ) ) );
		self::assertSame(
			array(
				array(
					'label'   => 'B hall',
					'members' => $hall,
				),
				array(
					'label'   => 'C side',
					'members' => $side,
				),
			),
			ContentPage::groups( $this->reception )
		);
	}

	public function test_a_revoked_panel_is_left_out_and_the_next_one_kept(): void {
		Pairing::revoke( $this->panel( $this->reception, 'Gone' ), get_current_user_id(), time() );
		$kept = $this->panel( $this->reception, 'Kept' );
		$data = ContentPage::data();
		$row  = array_values( array_filter( $data['locations'], fn( array $location ): bool => $this->reception === (int) $location['id'] ) )[0];
		self::assertSame( array( $kept ), array_map( 'intval', array_column( $row['panels'], 'id' ) ) );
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
			ContentPage::render();
		} catch ( \RuntimeException ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- the refusal stops here.
		}
		remove_filter( 'wp_die_handler', $handler );
		self::assertSame( 403, $code );
	}

	public function test_the_screen_finds_its_template_by_the_plugins_path(): void {
		$cwd = (string) getcwd();
		chdir( sys_get_temp_dir() );
		ob_start();
		try {
			ContentPage::render();
		} finally {
			$html = (string) ob_get_clean();
			chdir( $cwd );
		}
		self::assertStringContainsString( 'data-wc-content', $html );
	}

	public function test_a_posts_item_narrows_to_categories_only(): void {
		self::factory()->term->create(
			array(
				'taxonomy' => 'post_tag',
				'name'     => 'fake-tag',
			)
		);
		self::assertNotContains( 'fake-tag', array_column( ContentPage::categories(), 'name' ) );
	}

	public function test_the_week_starts_on_sunday_when_the_site_sets_nothing(): void {
		delete_option( 'start_of_week' );
		self::assertSame( array( 0, 1, 2, 3, 4, 5, 6 ), array_keys( ContentPage::weekdays() ) );
	}
}
