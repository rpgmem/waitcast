<?php
/**
 * Layout C: the call in a band over the bottom of the content, in both
 * orientations, with the logo and the clock over its top.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-layout wc-panel-c">
	<div class="wc-panel-stage"><?php require WaitCast\Panel\Layouts::partial( 'stage', __DIR__ ); ?></div>
	<header class="wc-panel-head"><?php require WaitCast\Panel\Layouts::partial( 'head', __DIR__ ); ?></header>
	<div class="wc-panel-band wc-panel-queue">
		<?php
		require WaitCast\Panel\Layouts::partial( 'call', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'previous', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'next', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'offline', __DIR__ );
		?>
	</div>
</div>
