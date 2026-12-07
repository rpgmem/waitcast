<?php
/**
 * Layout A: a ticket strip beside the content (landscape), or below it
 * (portrait).
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-layout wc-panel-a">
	<div class="wc-panel-stage"><?php require __DIR__ . '/part-stage.php'; ?></div>
	<aside class="wc-panel-queue">
		<header class="wc-panel-head"><?php require __DIR__ . '/part-head.php'; ?></header>
		<?php
		require __DIR__ . '/part-call.php';
		require __DIR__ . '/part-previous.php';
		require __DIR__ . '/part-next.php';
		require __DIR__ . '/part-offline.php';
		?>
	</aside>
</div>
