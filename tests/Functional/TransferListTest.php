<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Admin\LocationsPage;
use WaitCast\Admin\TransferList;
use WaitCast\Access\Roles;
use WP_UnitTestCase;

/**
 * The two-column picker (#621): each item starts in its column, posts only
 * from the right, a fixed item posts nothing, a badge may belong to one
 * side, and every value is escaped.
 *
 * @covers \WaitCast\Admin\TransferList
 * @covers \WaitCast\Admin\LocationsPage
 */
final class TransferListTest extends WP_UnitTestCase {

	/**
	 * A list of three, the second chosen and the third fixed.
	 *
	 * @param array<string, mixed> $over What to change.
	 * @return string The markup.
	 */
	private function render( array $over = array() ): string {
		return TransferList::html(
			array_merge(
				array(
					'name'      => 'people[]',
					'label'     => 'People',
					'available' => 'Left',
					'selected'  => 'Right',
					'items'     => array(
						array(
							'id'     => 3,
							'name'   => 'Ana',
							'badges' => array(
								array(
									'text' => 'Elsewhere',
									'only' => 'available',
								),
							),
						),
						array(
							'id'   => 5,
							'name' => 'Bia',
						),
						array(
							'id'     => 7,
							'name'   => 'Boss',
							'fixed'  => true,
							'badges' => array( array( 'text' => 'Manager' ) ),
						),
					),
					'chosen'    => array( 5 ),
				),
				$over
			)
		);
	}

	public function test_each_item_starts_in_its_column_and_posts_only_from_the_right(): void {
		$html  = $this->render();
		$left  = substr( $html, 0, (int) strpos( $html, 'data-wc-transfer-side="selected"' ) );
		$right = substr( $html, (int) strpos( $html, 'data-wc-transfer-side="selected"' ) );

		self::assertStringContainsString( '<input type="hidden" name="people[]" value="3" disabled>', $left, 'Ana is not chosen: on the left, not posted.' );
		self::assertStringContainsString( '<input type="hidden" name="people[]" value="5">', $right, 'Bia is chosen: on the right, posted.' );
		self::assertStringContainsString( 'data-wc-transfer-item="7"', $right, 'A fixed item sits on the right.' );
		self::assertStringNotContainsString( 'value="7"', $html, 'A fixed item posts nothing.' );
		self::assertMatchesRegularExpression( '/class="wc-transfer-item is-fixed" role="option" aria-selected="false" aria-disabled="true" data-wc-transfer-item="7"/', $html, 'A fixed item takes no focus and says it is disabled.' );
		self::assertStringContainsString( 'data-wc-transfer-item="5" data-wc-transfer-order="1"', $html, 'Each item keeps its place in the list.' );
		self::assertMatchesRegularExpression( '/data-wc-transfer-count>1<.*data-wc-transfer-count>2</s', $html, 'Each column counts its items.' );
	}

	public function test_a_badge_may_belong_to_one_side(): void {
		$html = $this->render();
		self::assertStringContainsString( '<span class="wc-transfer-badge" data-wc-transfer-only="available">Elsewhere</span>', $html );
		self::assertStringContainsString( '<span class="wc-transfer-badge">Manager</span>', $html );

		$odd = $this->render(
			array(
				'items' => array(
					array(
						'id'     => 1,
						'name'   => 'X',
						'badges' => array(
							array(
								'text' => 'B',
								'only' => 'elsewhere',
							),
						),
					),
				),
			)
		);
		self::assertStringContainsString( '<span class="wc-transfer-badge">B</span>', $odd, 'An unknown side shows on both.' );
	}

	public function test_every_value_is_escaped(): void {
		$html = $this->render(
			array(
				'name'  => 'a"b[]',
				'label' => '<L>',
				'items' => array(
					array(
						'id'     => 1,
						'name'   => '<b>Ana</b>',
						'badges' => array( array( 'text' => '<i>x</i>' ) ),
					),
				),
			)
		);
		self::assertStringNotContainsString( '<b>', $html );
		self::assertStringNotContainsString( '<i>', $html );
		self::assertStringNotContainsString( 'name="a"b', $html );
		self::assertStringContainsString( 'aria-label="&lt;L&gt;"', $html );
		self::assertStringContainsString( 'data-wc-transfer-search="&lt;b&gt;ana&lt;/b&gt;"', $html, 'The filter reads the name in lower case.' );
	}

	public function test_the_buttons_are_labelled_icons(): void {
		$html = $this->render();
		foreach ( array( 'add', 'add-all', 'remove', 'remove-all' ) as $action ) {
			self::assertMatchesRegularExpression( '/data-wc-transfer-action="' . $action . '" title="[^"]+"><svg class="waitcast-icon"[^>]*>.*?<\/svg><span class="screen-reader-text">[^<]+<\/span><\/button>/', $html );
		}
	}

	public function test_the_role_badge_names_who_serves_every_queue(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$manager  = self::factory()->user->create( array( 'role' => Roles::MANAGER ) );
		$operator = self::factory()->user->create( array( 'role' => Roles::OPERATOR ) );
		self::assertSame( 'Administrator', LocationsPage::roleBadge( $admin ) );
		self::assertSame( 'Manager', LocationsPage::roleBadge( $manager ) );
		self::assertSame( '', LocationsPage::roleBadge( $operator ) );
	}
}
