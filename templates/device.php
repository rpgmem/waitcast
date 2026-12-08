<?php
/**
 * The device page: the pairing screen, and the frame the app of the device's
 * kind opens in.
 *
 * Printed by Devices\Page::document(); the script decides which part shows.
 *
 * @package WaitCast
 */

declare(strict_types=1);

use WaitCast\Devices\Page;
use WaitCast\Icons;
use WaitCast\Panel\Layouts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?><!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_bloginfo( 'charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="<?php echo esc_attr( Page::APP_COLOR ); ?>">
<link rel="manifest" href="<?php echo esc_url( Page::manifestUrl() ); ?>">
<title><?php esc_html_e( 'WaitCast device', 'waitcast' ); ?></title>
<?php
// The queue alone, not wp_print_styles(), whose action other code hooks
// to print into every head; at template_redirect it holds only this page's
// sheets and Site PWA's.
wp_styles()->do_items();
?>
<?php wp_print_head_scripts(); ?>
</head>
<body class="waitcast-device">
<main class="wc-boot" data-wc-part="boot" aria-busy="true">
	<p class="wc-muted"><?php esc_html_e( 'Starting…', 'waitcast' ); ?></p>
</main>

<main class="wc-pair" data-wc-part="pair" hidden>
	<header class="wc-pair-head">
		<?php echo Icons::svg( 'link', 'wc-pair-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<h1><?php esc_html_e( 'Pair this device', 'waitcast' ); ?></h1>
		<p class="wc-muted"><?php esc_html_e( 'Type the pairing code a manager created for this device.', 'waitcast' ); ?></p>
	</header>
	<form class="wc-pair-form" data-wc-part="pair-form" novalidate>
		<label class="screen-reader-text" for="wc-pair-code"><?php esc_html_e( 'Pairing code', 'waitcast' ); ?></label>
		<input id="wc-pair-code" class="wc-pair-code" data-wc-part="code" type="text" inputmode="none" autocomplete="off" autocapitalize="characters" spellcheck="false">
		<p class="wc-pair-error" data-wc-part="error" role="alert"></p>
		<div class="wc-keyboard" data-wc-part="keys"></div>
		<div class="wc-pair-actions">
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-key="backspace">
				<?php echo Icons::svg( 'backspace' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Delete', 'waitcast' ); ?></span>
			</button>
			<button type="button" class="wc-btn wc-btn-neutral" data-wc-key="clear">
				<?php echo Icons::svg( 'eraser' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
				<span><?php esc_html_e( 'Clear', 'waitcast' ); ?></span>
			</button>
			<button type="submit" class="wc-btn wc-btn-primary" data-wc-part="submit">
				<span><?php esc_html_e( 'Pair', 'waitcast' ); ?></span>
				<?php echo Icons::svg( 'arrow-right' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
			</button>
		</div>
	</form>
</main>

<main class="wc-app" data-wc-part="app" hidden>
	<div class="wc-paired" data-wc-part="paired">
		<?php echo Icons::svg( 'check', 'wc-paired-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<h1 data-wc-part="label"></h1>
		<p class="wc-muted" data-wc-part="kind"></p>
	</div>
	<?php require __DIR__ . '/issuer.php'; ?>
	<section class="wc-panel" data-wc-panel="root" hidden></section>
	<section class="wc-panel-dark" data-wc-panel="dark" aria-hidden="true" hidden>
		<time class="wc-panel-dark-clock" data-wc-dark="clock"></time>
	</section>
	<section class="wc-panel-emergency" data-wc-panel="emergency" role="alert" hidden>
		<?php echo Icons::svg( 'warning', 'wc-panel-emergency-icon' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<p class="wc-panel-emergency-level" data-wc-emergency="label"></p>
		<p class="wc-panel-emergency-title" data-wc-emergency="title"></p>
		<p class="wc-panel-emergency-body" data-wc-emergency="body" hidden></p>
	</section>
	<button type="button" class="wc-btn wc-btn-primary wc-panel-sound" data-wc-panel="sound" hidden>
		<?php echo Icons::svg( 'megaphone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup from the icon registry. ?>
		<span><?php esc_html_e( 'Tap to turn on the sound', 'waitcast' ); ?></span>
	</button>
	<?php echo Layouts::templates(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the layout templates escape every value they print. ?>
</main>
<?php wp_print_footer_scripts(); ?>
</body>
</html>
