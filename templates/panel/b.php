<?php
/**
 * Layout B: the content with the call and a bar of tickets below it; a new
 * call takes the content's area for a few seconds, the bar with the head,
 * the previous and the next tickets staying in view (#80).
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-layout wc-panel-b">
	<div class="wc-panel-stage"><?php require WaitCast\Panel\Layouts::partial( 'stage', __DIR__ ); ?></div>
	<?php require WaitCast\Panel\Layouts::partial( 'call', __DIR__ ); ?>
	<footer class="wc-panel-bar wc-panel-queue">
		<?php
		require WaitCast\Panel\Layouts::partial( 'head', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'previous', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'next', __DIR__ );
		require WaitCast\Panel\Layouts::partial( 'offline', __DIR__ );
		?>
	</footer>
</div>
