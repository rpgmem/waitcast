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
	<div class="wc-panel-stage"><?php require __DIR__ . '/partials/stage.php'; ?></div>
	<?php require __DIR__ . '/partials/call.php'; ?>
	<footer class="wc-panel-bar wc-panel-queue">
		<?php
		require __DIR__ . '/partials/head.php';
		require __DIR__ . '/partials/previous.php';
		require __DIR__ . '/partials/next.php';
		require __DIR__ . '/partials/offline.php';
		?>
	</footer>
</div>
