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
	<div class="wc-panel-stage"><?php require WaitCast\Panel\Layouts::partial( 'stage', __DIR__ ); ?></div>
	<aside class="wc-panel-queue">
		<header class="wc-panel-head"><?php require WaitCast\Panel\Layouts::partial( 'head', __DIR__ ); ?></header>
		<?php
		require WaitCast\Panel\Layouts::partial( 'call', __DIR__ );
		?>
		<div class="wc-panel-lists">
			<?php
			require WaitCast\Panel\Layouts::partial( 'previous', __DIR__ );
			require WaitCast\Panel\Layouts::partial( 'next', __DIR__ );
			?>
		</div>
		<?php require WaitCast\Panel\Layouts::partial( 'offline', __DIR__ ); ?>
	</aside>
</div>
