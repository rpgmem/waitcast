<?php
/**
 * The panel layouts at their edges.
 *
 * @package WaitCast
 */

declare( strict_types=1 );

namespace WaitCast\Tests\Functional;

use WaitCast\Panel\Layouts;
use WaitCast\Plugin;
use WP_UnitTestCase;

/**
 * A partial's name (#912) that is not lower-case letters and hyphens draws
 * the built-in partial, even when the layout carries a file of that name.
 *
 * @covers \WaitCast\Panel\Layouts
 */
final class LayoutsRulesTest extends WP_UnitTestCase {

	public function test_a_name_out_of_shape_draws_the_built_in_partial(): void {
		$dir = get_temp_dir() . 'waitcast-layout-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir . '/partials' );
		$own = $dir . '/partials/Call.php';
		file_put_contents( $own, '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a fixture.

		$partial = Layouts::partial( 'Call', $dir );
		unlink( $own ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- the fixture.
		rmdir( $dir . '/partials' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the fixture.
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- the fixture.
		self::assertSame( Plugin::dir() . 'templates/panel/partials/Call.php', $partial );
	}
}
