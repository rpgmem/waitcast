<?php
/**
 * The panel themes at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Panel\Themes;
use WP_UnitTestCase;

/**
 * What an extension's themes (#912) keep at their edges: one bad entry
 * leaves the rest, the standard theme takes the label an extension gives
 * it, and a token keeps a value of the longest length while a value naming
 * an address, in any case, is left out.
 *
 * @covers \WaitCast\Panel\Themes
 */
final class ThemesRulesTest extends WP_UnitTestCase {

	public function test_one_bad_entry_leaves_the_rest(): void {
		add_filter(
			'waitcast_panel_themes',
			static fn( array $themes ): array => array(
				Themes::DEFAULT => array( 'label' => 'Ours' ),
				'Fake Bad'      => array( 'label' => 'Bad' ),
				'ocean'         => array(
					'label'  => 'Ocean',
					'tokens' => array(
						'fake-name'      => 'red',
						'--wc-p-a'       => array( 'red' ),
						'--wc-p-b'       => 'url(x)',
						'--wc-p-c'       => 'URL(x)',
						'--wc-p-d'       => str_repeat( 'a', 200 ),
						'--wc-p-e'       => str_repeat( 'a', 201 ),
						'--wc-p-shadow'  => 'blue',
					),
				),
			) + $themes
		);
		$all = Themes::all();
		self::assertSame( array( Themes::DEFAULT, 'ocean' ), array_keys( $all ) );
		self::assertSame( 'Ours', $all[ Themes::DEFAULT ]['label'] );
		self::assertSame(
			array(
				'--wc-p-d'      => str_repeat( 'a', 200 ),
				'--wc-p-shadow' => 'blue',
			),
			$all['ocean']['tokens']
		);
	}
}
