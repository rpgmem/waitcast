<?php
/**
 * WaitCast → Devices → Sync groups.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WaitCast\Plugin;
use WP_Error;

/**
 * The sync groups (#651): panels of one location that play their screen list
 * together, the same item at once or an equal share of the round apart.
 *
 * A tab of Devices that posts back to itself like {@see DevicesPage}: a
 * refused form renders again with its errors and what was posted, and a
 * saved one redirects. Nothing is written until the whole form is valid, so
 * a refused membership leaves the group as it was.
 *
 * @phpstan-type GroupView array{id: int, label: string, location: string, location_id: int, mode: string, members: list<string>}
 * @phpstan-type PanelView array{id: int, label: string, location_id: int, group: int, group_label: string}
 */
final class SyncGroupsPage {

	public const CAPABILITY = Roles::MANAGE_DEVICES;

	/**
	 * The nonce action every form of the tab carries.
	 */
	public const NONCE = 'waitcast_sync_groups';

	/**
	 * What a refused form said, field => reason, for this request only.
	 *
	 * @var array<string, string>
	 */
	private static array $errors = array();

	/**
	 * What a refused form posted, so the tab shows it again.
	 *
	 * @var array<string, mixed>
	 */
	private static array $old = array();

	/**
	 * The script that keeps the panel list to the chosen location;
	 * {@see Menu::enqueue()} calls it on this section only.
	 */
	public static function enqueue(): void {
		wp_enqueue_script( 'waitcast-admin-sync-groups', Plugin::asset( 'js/admin-sync-groups.js' ), array(), Plugin::assetVersion( 'js/admin-sync-groups.js' ), true );
	}

	/**
	 * Handle a posted form: redirect after a save or a delete, or keep the
	 * errors for {@see render()}.
	 */
	public static function handle(): void {
		if ( 'POST' !== sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
			return;
		}
		$redirect = self::process( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- process() checks the capability and the nonce before anything else.
		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * Run a posted form. The capability and the nonce are checked first; a
	 * failure of either ends the request.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return string|null Where to go after a save or a delete, or null to render the errors.
	 */
	public static function process( array $post ): ?string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage devices.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );
		self::$errors = array();
		self::$old    = $post;

		$action   = is_string( $post['waitcast_action'] ?? null ) ? $post['waitcast_action'] : '';
		$redirect = match ( $action ) {
			'save'   => self::save( $post ),
			'delete' => self::delete( $post ),
			default  => null,
		};
		if ( null !== $redirect ) {
			self::$old = array();
		}
		return $redirect;
	}

	/**
	 * Print the tab.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage devices.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- reading the group to edit and the message of a redirect; nothing is written.
		$editing = LocationsPage::int( sanitize_key( (string) wp_unslash( $_GET['group'] ?? '' ) ) );
		$done    = sanitize_key( (string) ( $_GET['done'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$errors    = self::$errors;
		$locations = DevicesPage::locationNames();
		$groups    = self::groups( $locations );
		$panels    = self::panels();
		$group     = $editing > 0 ? SyncGroups::find( $editing ) : null;
		if ( $editing > 0 && null === $group && ! isset( $errors['form'] ) ) {
			$errors['form'] = __( 'This group no longer exists.', 'waitcast' );
		}
		$values = self::values( $group, self::$old, $locations );
		$notice = match ( $done ) {
			'saved'   => __( 'The group was saved. Its panels follow it at their next request.', 'waitcast' ),
			'deleted' => __( 'The group was deleted. Its panels play alone from their next request.', 'waitcast' ),
			default   => '',
		};
		$modes = self::modes();
		require Plugin::dir() . 'templates/admin/sync-groups.php';
	}

	/**
	 * The tab's address.
	 *
	 * @param array<string, string|int> $args More query arguments.
	 */
	public static function url( array $args = array() ): string {
		return Menu::url( Menu::SYNC_GROUPS, $args );
	}

	/**
	 * The modes in words, by value.
	 *
	 * @return array<string, string>
	 */
	public static function modes(): array {
		return array(
			SyncGroups::MODE_SYNC   => __( 'Same item', 'waitcast' ),
			SyncGroups::MODE_SPREAD => __( 'Spread', 'waitcast' ),
		);
	}

	/**
	 * The groups as the table shows them, by name, each with its members'
	 * names in the order they count their place.
	 *
	 * @param array<int, string> $locations The locations' names.
	 * @return list<GroupView>
	 */
	public static function groups( array $locations ): array {
		$rows = array();
		foreach ( SyncGroups::where( array(), 'label' ) as $group ) {
			$rows[] = array(
				'id'          => (int) $group['id'],
				'label'       => (string) $group['label'],
				'location'    => $locations[ (int) $group['location_id'] ] ?? '',
				'location_id' => (int) $group['location_id'],
				'mode'        => (string) $group['mode'],
				'members'     => array_map( static fn( array $row ): string => (string) $row['label'], SyncGroups::members( $group ) ),
			);
		}
		return $rows;
	}

	/**
	 * Every active panel, by name, with the group it is in (0 for none).
	 *
	 * @return list<PanelView>
	 */
	public static function panels(): array {
		$labels = array();
		foreach ( SyncGroups::where() as $group ) {
			$labels[ (int) $group['id'] ] = (string) $group['label'];
		}
		// The column refers to a group (Devices::COLUMNS), and deleting a
		// group empties it first, so every id names a group.
		$rows = array();
		foreach ( Devices::where( array( 'kind' => Devices::KIND_PANEL ), 'label' ) as $device ) {
			if ( null !== $device['revoked_at'] ) {
				continue;
			}
			$group  = (int) ( $device['sync_group_id'] ?? 0 );
			$rows[] = array(
				'id'          => (int) $device['id'],
				'label'       => (string) $device['label'],
				'location_id' => (int) $device['location_id'],
				'group'       => $group,
				'group_label' => $labels[ $group ] ?? '',
			);
		}
		return $rows;
	}

	/**
	 * Where a device sits in its group, for the Devices list: "Group Hall ·
	 * panel 1 of 2", or an empty string for a device in no group or not
	 * one of its members.
	 *
	 * @param array<string, mixed> $device The device's row.
	 */
	public static function place( array $device ): string {
		$id    = (int) ( $device['sync_group_id'] ?? 0 );
		$group = $id > 0 ? SyncGroups::find( $id ) : null;
		if ( null === $group ) {
			return '';
		}
		$members = array_map( static fn( array $row ): int => (int) $row['id'], SyncGroups::members( $group ) );
		$index   = array_search( (int) $device['id'], $members, true );
		if ( false === $index ) {
			return '';
		}
		/* translators: 1: a sync group's name, 2: the panel's place in the group, 3: how many panels the group has. */
		return sprintf( __( 'Group %1$s · panel %2$d of %3$d', 'waitcast' ), (string) $group['label'], $index + 1, count( $members ) );
	}

	/**
	 * What the side card's form shows: what was posted, else the group being
	 * edited, else a new group at the first location.
	 *
	 * @param array<string, mixed>|null $group     The group being edited.
	 * @param array<string, mixed>      $old       What a refused form posted.
	 * @param array<int, string>        $locations The locations' names.
	 * @return array{id: int, label: string, location: int, mode: string, panels: list<int>}
	 */
	public static function values( ?array $group, array $old, array $locations ): array {
		if ( array() !== $old && 'save' === ( $old['waitcast_action'] ?? '' ) ) {
			return array(
				'id'       => LocationsPage::int( $old['group'] ?? 0 ),
				'label'    => LocationsPage::text( $old['label'] ?? '' ),
				'location' => LocationsPage::int( $old['location'] ?? 0 ),
				'mode'     => LocationsPage::text( $old['mode'] ?? SyncGroups::MODE_SYNC ),
				'panels'   => self::ids( $old['panels'] ?? array() ),
			);
		}
		if ( null !== $group ) {
			return array(
				'id'       => (int) $group['id'],
				'label'    => (string) $group['label'],
				'location' => (int) $group['location_id'],
				'mode'     => (string) $group['mode'],
				'panels'   => array_map( static fn( array $row ): int => (int) $row['id'], Devices::where( array( 'sync_group_id' => (int) $group['id'] ) ) ),
			);
		}
		return array(
			'id'       => 0,
			'label'    => '',
			'location' => (int) ( array_key_first( $locations ) ?? 0 ),
			'mode'     => SyncGroups::MODE_SYNC,
			'panels'   => array(),
		);
	}

	/**
	 * Create or update a group and its panels. Every field is checked before
	 * anything is written.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function save( array $post ): ?string {
		$id       = LocationsPage::int( $post['group'] ?? 0 );
		$location = LocationsPage::int( $post['location'] ?? 0 );
		$panels   = self::ids( $post['panels'] ?? array() );
		$data     = array(
			'label'       => LocationsPage::text( $post['label'] ?? '' ),
			'location_id' => $location,
			'mode'        => LocationsPage::text( $post['mode'] ?? '' ),
		);
		if ( $id > 0 && null === SyncGroups::find( $id ) ) {
			self::$errors['form'] = __( 'This group no longer exists.', 'waitcast' );
			return null;
		}
		if ( '' === $data['label'] || mb_strlen( $data['label'] ) > 50 ) {
			self::$errors['label'] = __( 'Give it a name, up to 50 characters.', 'waitcast' );
		}
		if ( null === Locations::find( $location ) ) {
			self::$errors['location'] = __( 'Choose one of the locations.', 'waitcast' );
		}
		if ( ! in_array( $data['mode'], SyncGroups::MODES, true ) ) {
			self::$errors['mode'] = __( 'Choose how the panels play.', 'waitcast' );
		}
		foreach ( $panels as $panel ) {
			$device = Devices::find( $panel );
			if ( null === $device || Devices::KIND_PANEL !== $device['kind'] || null !== $device['revoked_at'] || (int) $device['location_id'] !== $location ) {
				self::$errors['panels'] = __( 'Choose only active panels of the group\'s location.', 'waitcast' );
				break;
			}
			$current = (int) ( $device['sync_group_id'] ?? 0 );
			if ( $current > 0 && $current !== $id ) {
				/* translators: %s: a panel's name. */
				self::$errors['panels'] = sprintf( __( '%s is already in another group: a panel is in one group only.', 'waitcast' ), (string) $device['label'] );
				break;
			}
		}
		if ( array() !== self::$errors ) {
			return null;
		}
		$saved = $id > 0 ? SyncGroups::update( $id, $data ) : SyncGroups::insert( $data );
		if ( $saved instanceof WP_Error ) {
			self::$errors['form'] = $saved->get_error_message();
			return null;
		}
		$id = $id > 0 ? $id : (int) $saved;
		foreach ( Devices::where( array( 'sync_group_id' => $id ) ) as $device ) {
			if ( ! in_array( (int) $device['id'], $panels, true ) ) {
				Devices::update( (int) $device['id'], array( 'sync_group_id' => null ) );
			}
		}
		foreach ( $panels as $panel ) {
			Devices::update( $panel, array( 'sync_group_id' => $id ) );
		}
		return self::url( array( 'done' => 'saved' ) );
	}

	/**
	 * Delete a group; its panels play alone.
	 *
	 * @param array<string, mixed> $post The post.
	 */
	private static function delete( array $post ): ?string {
		$id = LocationsPage::int( $post['group'] ?? 0 );
		if ( null === SyncGroups::find( $id ) ) {
			self::$errors['form'] = __( 'This group no longer exists.', 'waitcast' );
			return null;
		}
		$done = SyncGroups::delete( $id );
		if ( $done instanceof WP_Error ) {
			self::$errors['form'] = $done->get_error_message();
			return null;
		}
		return self::url( array( 'done' => 'deleted' ) );
	}

	/**
	 * The panel ids a form posted, each once.
	 *
	 * @param mixed $value The posted value.
	 * @return list<int>
	 */
	private static function ids( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array_map( static fn( mixed $id ): int => LocationsPage::int( $id ), $value );
		return array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
	}
}
