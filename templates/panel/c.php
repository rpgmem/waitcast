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
	<div class="wc-panel-stage"><?php require __DIR__ . '/part-stage.php'; ?></div>
	<header class="wc-panel-head"><?php require __DIR__ . '/part-head.php'; ?></header>
	<div class="wc-panel-band wc-panel-queue">
		<?php
		require __DIR__ . '/part-call.php';
		require __DIR__ . '/part-previous.php';
		require __DIR__ . '/part-next.php';
		require __DIR__ . '/part-offline.php';
		?>
	</div>
</div>
