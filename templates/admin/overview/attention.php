<?php
/**
 * WaitCast → Overview → the Needs a look card's content (#84, #213).
 *
 * Printed by Admin\OverviewPage::attentionHtml(), when the screen opens and
 * on each refresh, with the `$attention` lines. What is left to set up is the
 * Getting started card's (#288), not a line here.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template variables.
 *
 * @var list<array{text: string, url: string}> $attention
 */
?>
<?php if ( array() === $attention ) : ?>
	<p><?php esc_html_e( 'Nothing right now.', 'waitcast' ); ?></p>
<?php else : ?>
	<ul class="wc-overview-attention">
		<?php foreach ( $attention as $waitcast_line ) : ?>
			<li>
				<?php if ( '' === $waitcast_line['url'] ) : ?>
					<?php echo esc_html( $waitcast_line['text'] ); ?>
				<?php else : ?>
					<a href="<?php echo esc_url( $waitcast_line['url'] ); ?>"><?php echo esc_html( $waitcast_line['text'] ); ?></a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>
