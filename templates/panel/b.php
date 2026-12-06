<?php
/**
 * Layout B: the content with a bar of tickets; a new call takes the whole
 * screen for a few seconds, the bar staying below it in portrait.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-layout wc-panel-b">
	<div class="wc-panel-stage"><?php require __DIR__ . '/part-stage.php'; ?></div>
	<footer class="wc-panel-bar wc-panel-queue">
		<?php
		require __DIR__ . '/part-head.php';
		require __DIR__ . '/part-call.php';
		require __DIR__ . '/part-previous.php';
		require __DIR__ . '/part-next.php';
		require __DIR__ . '/part-offline.php';
		?>
	</footer>
</div>
