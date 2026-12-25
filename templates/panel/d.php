<?php
/**
 * Layout D: content only, with a footer bar for the logo, the clock and
 * the playlist. No tickets.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<div class="wc-panel-layout wc-panel-d">
	<div class="wc-panel-stage"><?php require __DIR__ . '/partials/stage.php'; ?></div>
	<footer class="wc-panel-bar"><?php require __DIR__ . '/partials/head.php'; ?></footer>
</div>
