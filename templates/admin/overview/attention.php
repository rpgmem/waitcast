<?php
/**
 * WaitCast → Overview → the Needs a look card's content (#84, #213).
 *
 * Printed by Admin\OverviewPage::attentionHtml(), when the screen opens and
 * on each refresh, with the `$attention` lines, how many setup `$steps` are
 * left and the `$docs` address.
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
 * @var int $steps
 * @var string $docs
 */
?>
<?php if ( array() === $attention && 0 === $steps ) : ?>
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
		<?php if ( $steps > 0 ) : ?>
			<li data-waitcast-setup>
				<?php
				/* translators: %d: how many setup steps are still to do. */
				$waitcast_text = sprintf( _n( 'Setup: %d step to go.', 'Setup: %d steps to go.', $steps, 'waitcast' ), $steps );
				if ( '' === $docs ) {
					echo esc_html( $waitcast_text );
				} else {
					echo '<a href="' . esc_url( $docs . '#waitcast-doc-start' ) . '">' . esc_html( $waitcast_text ) . '</a>';
				}
				?>
			</li>
		<?php endif; ?>
	</ul>
<?php endif; ?>
