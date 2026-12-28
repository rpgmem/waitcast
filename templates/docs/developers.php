<?php
/**
 * Documentation topic: for developers.
 *
 * Included by templates/admin/documentation.php.
 *
 * @package WaitCast
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WaitCast\Admin\DocMarkup;

DocMarkup::lead( __( 'The hooks another plugin can use, and how each kind of client reaches the REST routes.', 'waitcast' ) );

DocMarkup::heading( 'developers', 'filters', 'code', __( 'Filters', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Filter', 'waitcast' ), __( 'What it does', 'waitcast' ) ),
	array(
		array( '`waitcast_panel_layouts`', __( 'Adds a panel layout: its id (lower-case letters, digits and hyphens) => a template file, or an array with `file`, an optional `style` (the address of a stylesheet, loaded after the panel\'s) and `version`. A file that cannot be read is dropped, and layout D always stays as the fallback. A layout draws its parts with `Layouts::partial( $name, __DIR__ )`, which takes `partials/<name>.php` beside the layout before the plugin\'s; the cards (`post`, `figures`, `countdown`, `text`, `agenda`) are looked up the same way.', 'waitcast' ) ),
		array( '`waitcast_panel_themes`', __( 'Adds a panel theme: its id => `label` and `tokens`, a map of `--wc-p-*` custom properties to plain CSS values. The panel takes the class `wc-panel-theme-<id>` and the tokens. A theme cannot set the accent, the background or what the panel sets while it runs, and a value with `url()`, braces, semicolons or angle brackets is dropped.', 'waitcast' ) ),
		array( '`waitcast_call_phrases`', __( 'Changes the phrases a panel speaks.', 'waitcast' ) ),
		array( '`waitcast_panel_chime`', __( 'Changes the chime\'s address, which must be on this site.', 'waitcast' ) ),
		array( '`waitcast_panel_message_panels`, `waitcast_send_panel_message`', __( 'Let another plugin list the panels and send them a message, for a user who may manage content. The contract is in `docs/panel-messages.md`, in the plugin\'s repository.', 'waitcast' ) ),
		array( '`waitcast_devices_require_https`', __( 'Turns off the HTTPS requirement for devices; it is on unless the environment type is local.', 'waitcast' ) ),
		array( '`waitcast_ffc_active`', __( 'Decides whether Free Form Certificate counts as active, which hands it the admin\'s dark mode and the location\'s holidays. It follows whether that plugin is loaded.', 'waitcast' ) ),
		array( '`waitcast_github_updater_enabled`, `waitcast_github_updater_repo`', __( 'Switch off or redirect the updates from GitHub.', 'waitcast' ) ),
	)
);
DocMarkup::note( __( 'Without HTTPS, anyone on the network can read a device\'s key and change what a panel shows.', 'waitcast' ) );

DocMarkup::heading( 'developers', 'actions', 'zap', __( 'Actions', 'waitcast' ) );
DocMarkup::table(
	array( __( 'Action', 'waitcast' ), __( 'What it does', 'waitcast' ) ),
	array(
		array( '`waitcast_ticket_changed`', __( 'Runs after a ticket moves: issued, called, called again, absent, returned, forwarded, reclassified, finished, carried or left unattended. It receives the ticket without the name or the follow token, what happened and the status it left. The contract is in `docs/hooks.md`, in the plugin\'s repository.', 'waitcast' ) ),
		array( '`waitcast_register_booking_sources`', __( 'Registers a plugin\'s bookings as a source of tickets: its calendars, how a scanned code names a booking, and what to do when that person is served. A booking that names the person\'s account gives the ticket its notices on the app. The contract is in `docs/bookings.md`, in the plugin\'s repository.', 'waitcast' ) ),
	)
);

DocMarkup::heading( 'developers', 'rest', 'api', __( 'REST routes', 'waitcast' ) );
DocMarkup::para( __( 'The routes are under `waitcast/v1`. Each kind of client signs in its own way:', 'waitcast' ) );
DocMarkup::options(
	array(
		__( 'A device', 'waitcast' )            => __( 'Its token, in the `X-WaitCast-Device` header, over HTTPS only.', 'waitcast' ),
		__( 'The console and the admin screens', 'waitcast' ) => __( 'The WordPress sign-in and the REST nonce.', 'waitcast' ),
		__( 'The follow page', 'waitcast' )     => __( 'The ticket\'s token, in the `X-WaitCast-Ticket` header, never in an address.', 'waitcast' ),
		__( 'An external service', 'waitcast' ) => __( 'An Application Password, as Integrations explains.', 'waitcast' ),
	)
);
