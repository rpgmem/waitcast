<?php
/**
 * The plugin's roles and capabilities.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Access;

/**
 * Three roles for people in Free Form Certificate's pattern, each holding the
 * one below it: "WaitCast - Operator" calls tickets and nothing else,
 * "WaitCast - Manager" also pairs devices and configures, and "WaitCast -
 * Administrator" also audits (#571). "WaitCast - Auditor" audits without
 * managing. Two more are for an external service signing in with an
 * Application Password (#326): "WaitCast - Integration" reads and changes
 * the content and the panels, and "WaitCast - Integration - Emergencies"
 * may also send an emergency notice, so a leaked password of an ordinary
 * integration can never take over every panel. A
 * `manage_options` holder has every WaitCast capability through
 * `user_has_cap`, so no capability is ever written onto WordPress's own
 * roles and uninstall has nothing to take back from them.
 *
 * A role only gains capabilities here: {@see sync()} adds what a definition
 * grants and never removes, so taking one away from a shipped role needs a
 * one-shot step of its own. The labels are stored in `wp_user_roles`, which
 * WordPress keeps in English; they are not translated.
 */
final class Roles {

	/**
	 * Call, finish, mark absent, forward and issue tickets from the console.
	 */
	public const CALL = 'waitcast_call_tickets';

	/**
	 * Pair, list and revoke issuers and panels.
	 */
	public const MANAGE_DEVICES = 'waitcast_manage_devices';

	/**
	 * Add, order and schedule what a location's panels play (#32).
	 */
	public const MANAGE_CONTENT = 'waitcast_manage_content';

	/**
	 * Read the consolidated figures and download them as CSV (#42).
	 */
	public const VIEW_REPORTS = 'waitcast_view_reports';

	/**
	 * Create and edit locations, their hours and closed days (#44).
	 */
	public const MANAGE_LOCATIONS = 'waitcast_manage_locations';

	/**
	 * List the tickets still kept, with the full name (#109).
	 */
	public const VIEW_TICKETS = 'waitcast_view_tickets';

	/**
	 * Send and end an emergency notice on panels (#215).
	 */
	public const SEND_EMERGENCY = 'waitcast_send_emergency';

	/**
	 * Register a visitor's entry on the console, under the operator's own
	 * account (#377). Only offered while Free Form Certificate's identity
	 * contract answers.
	 */
	public const REGISTER_ACCESS = 'waitcast_register_access';

	/**
	 * Read the access records (#378): the masked list and its Reveal. Held
	 * by the Auditor and the Administrator roles, and given to
	 * `manage_options` by {@see grant()} (#571), so the site's own
	 * administrators are never locked out of the audit.
	 */
	public const VIEW_ACCESS = 'waitcast_view_access';

	/**
	 * Create a `subscriber` account from one access record (#378), or link the
	 * record to the account that already holds its e-mail. Held like
	 * {@see VIEW_ACCESS}. WordPress's own `create_users` is not part of it, by decision: an auditor
	 * creates accounts only through the record's button, never on the Users
	 * screen.
	 */
	public const CREATE_ACCESS_USERS = 'waitcast_create_access_users';

	/**
	 * Who audits the access records.
	 */
	public const AUDITOR = 'waitcast_auditor';

	public const OPERATOR = 'waitcast_operator';
	public const MANAGER  = 'waitcast_manager';

	/**
	 * Who manages and audits: the Manager's capabilities and the Auditor's
	 * (#571).
	 */
	public const ADMINISTRATOR = 'waitcast_administrator';

	/**
	 * An external service's account: content and panels, never tickets,
	 * locations or reports (#326).
	 */
	public const INTEGRATION = 'waitcast_integration';

	/**
	 * An external service that may also send an emergency notice (#326).
	 */
	public const INTEGRATION_EMERGENCY = 'waitcast_integration_emergency';

	/**
	 * Revision of the definitions below. Bump it when a role gains a
	 * capability: an update from GitHub runs no activation hook, so the roles
	 * are synced when the stored revision is behind this one.
	 */
	public const REVISION = 11;

	/**
	 * The option holding the last {@see REVISION} applied.
	 */
	public const ROLES_OPTION = 'waitcast_roles_revision';

	/**
	 * Sync the roles on `plugins_loaded`, beside the schema, so they exist
	 * before anything checks a capability; and grant every capability to a
	 * `manage_options` holder on `user_has_cap`. Both at the default
	 * priority: no other plugin's order matters to either.
	 */
	public static function register(): void {
		add_action( 'plugins_loaded', array( self::class, 'maybeSync' ) );
		add_filter( 'user_has_cap', array( self::class, 'grant' ) );
	}

	/**
	 * Every WaitCast capability.
	 *
	 * @return list<string>
	 */
	public static function capabilities(): array {
		return array( self::CALL, self::MANAGE_DEVICES, self::MANAGE_CONTENT, self::VIEW_REPORTS, self::MANAGE_LOCATIONS, self::VIEW_TICKETS, self::SEND_EMERGENCY, self::REGISTER_ACCESS, self::VIEW_ACCESS, self::CREATE_ACCESS_USERS );
	}

	/**
	 * What a Manager holds: every WaitCast capability but the audit's.
	 *
	 * @return list<string>
	 */
	private static function managerCaps(): array {
		return array( 'read', self::CALL, self::MANAGE_DEVICES, self::MANAGE_CONTENT, self::VIEW_REPORTS, self::MANAGE_LOCATIONS, self::VIEW_TICKETS, self::SEND_EMERGENCY, self::REGISTER_ACCESS );
	}

	/**
	 * Each role: its label and its capabilities.
	 *
	 * @return array<string, array{label: string, caps: list<string>}>
	 */
	public static function definitions(): array {
		return array(
			self::OPERATOR              => array(
				'label' => 'WaitCast - Operator',
				'caps'  => array( 'read', self::CALL, self::REGISTER_ACCESS ),
			),
			self::MANAGER               => array(
				'label' => 'WaitCast - Manager',
				'caps'  => self::managerCaps(),
			),
			self::ADMINISTRATOR         => array(
				'label' => 'WaitCast - Administrator',
				'caps'  => array_merge( self::managerCaps(), array( self::VIEW_ACCESS, self::CREATE_ACCESS_USERS ) ),
			),
			self::AUDITOR               => array(
				'label' => 'WaitCast - Auditor',
				'caps'  => array( 'read', self::VIEW_ACCESS, self::CREATE_ACCESS_USERS ),
			),
			self::INTEGRATION           => array(
				'label' => 'WaitCast - Integration',
				'caps'  => self::integrationCaps(),
			),
			self::INTEGRATION_EMERGENCY => array(
				'label' => 'WaitCast - Integration - Emergencies',
				'caps'  => array_merge( self::integrationCaps(), array( self::SEND_EMERGENCY ) ),
			),
		);
	}

	/**
	 * What an integration needs for the stable routes of docs/api.md: the
	 * content and the panels, and `upload_files` to add a file through
	 * `wp/v2/media`. Nothing else of WordPress's: making a file panels-only
	 * also checks `edit_post` on it, which an uploader holds on its own file.
	 *
	 * @return list<string>
	 */
	private static function integrationCaps(): array {
		return array( 'read', 'upload_files', self::MANAGE_CONTENT, self::MANAGE_DEVICES );
	}

	/**
	 * Sync the roles when the stored revision is behind. One autoloaded
	 * option read on every request, and nothing else when it is current.
	 */
	public static function maybeSync(): void {
		if ( (int) get_option( self::ROLES_OPTION, 0 ) < self::REVISION ) {
			self::sync();
		}
	}

	/**
	 * Add each role, or the capabilities a role lacks, and record the
	 * revision. Runs on the first request after an activation or an update.
	 */
	public static function sync(): void {
		foreach ( self::definitions() as $slug => $definition ) {
			$role = get_role( $slug );
			if ( null === $role ) {
				add_role( $slug, $definition['label'], array_fill_keys( $definition['caps'], true ) );
				continue;
			}
			foreach ( $definition['caps'] as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
		update_option( self::ROLES_OPTION, self::REVISION, true );
	}

	/**
	 * Every WaitCast capability for a user who may manage the site, the
	 * access records' included (#571). A filter, so nothing is written onto
	 * WordPress's roles or accounts and uninstall has nothing to take back.
	 *
	 * @param array<string, bool> $allcaps The user's capabilities.
	 * @return array<string, bool>
	 */
	public static function grant( array $allcaps ): array {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			foreach ( self::capabilities() as $cap ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}
}
