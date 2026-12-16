<?php
/**
 * Documentation topic: integrations.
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

DocMarkup::lead( __( 'Another system can manage what the panels show: list the locations, add and remove content, set its schedule and panels, read and change each panel\'s configuration, watch the devices, pair and revoke them, test a panel\'s sound, and send messages, or emergency notices with the role made for them.', 'waitcast' ) );
DocMarkup::para( __( 'Everything still happens in WaitCast and is kept here: the other system only reads and sends commands, and every rule of these screens applies to it too.', 'waitcast' ) );

DocMarkup::heading( 'integrations', 'access', 'key', __( 'Giving a service access', 'waitcast' ) );
DocMarkup::steps(
	array(
		__( 'Create a WordPress account for that service alone, never a person\'s account and never an administrator.', 'waitcast' ),
		__( 'Give it the role **WaitCast - Integration**. Choose **WaitCast - Integration - Emergencies** only for a service that must send emergency notices.', 'waitcast' ),
		__( 'On that account\'s profile, under **Application Passwords**, add one named after the service and copy it into the service. WordPress shows it once.', 'waitcast' ),
	)
);
DocMarkup::note( __( 'An emergency takes over every panel it reaches, so the emergencies role goes only to the one service that needs it.', 'waitcast' ) );
DocMarkup::items(
	array(
		__( 'When the service is retired, or the password may have leaked, revoke that password on the same profile. The service loses access at once and nothing else changes.', 'waitcast' ),
		__( 'What a service sends shows under **On the air now** in Alerts, like any other message or notice, and can be ended there too.', 'waitcast' ),
		__( 'Application Passwords work only on a site served over HTTPS. The profile shows when each password was last used.', 'waitcast' ),
	)
);

DocMarkup::heading( 'integrations', 'routes', 'api', __( 'The routes', 'waitcast' ) );
DocMarkup::para( __( 'The routes a service may rely on, with what each takes and answers, are documented in `docs/api.md`, in the plugin\'s repository. Any other route serves WaitCast\'s own screens and devices and may change.', 'waitcast' ) );
