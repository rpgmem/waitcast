<?php
/**
 * WaitCast → Content.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Content\Agenda;
use WaitCast\Content\Kinds;
use WaitCast\Content\Media;
use WaitCast\Content\Schedule;
use WaitCast\Format;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Model\SyncGroups;
use WaitCast\Plugin;
use WaitCast\Settings;
use WaitCast\Rest\DevicesController;

/**
 * The screen where a manager says what a location's panels play (#36): the
 * screen list (images, videos, pages) and the music, each in order, added
 * from the Media Library or by address, with the advanced rules folded away
 * under each item, and the cache a panel would fill against its 1 GB.
 *
 * The page holds no item: `assets/js/admin-content.js` reads and writes them
 * through `waitcast/v1/content`, which checks {@see Roles::MANAGE_CONTENT}
 * and the REST nonce on every call. The strings live in the template, so the
 * script holds none. It opens the top-level WaitCast menu, which the other
 * management screens join.
 */
final class ContentPage {

	/**
	 * The menu's slug, and this screen's.
	 */

	public const CAPABILITY = Roles::MANAGE_CONTENT;

	/**
	 * The kinds' own editors (#762), which the screen's script depends on.
	 */
	public const KINDS_SCRIPT = 'waitcast-admin-content-kinds';

	/**
	 * The section's script with the Media Library's picker;
	 * {@see Menu::enqueue()} calls it on this section only.
	 */
	public static function enqueue(): void {
		wp_enqueue_media();
		SettingsPage::enqueueImageField();
		Format::registerScript();
		AdminRest::registerScript();
		// The kinds' own editors (#762) load ahead of the screen that uses them.
		wp_register_script( self::KINDS_SCRIPT, Plugin::asset( 'js/admin-content-kinds.js' ), array( Format::SCRIPT ), Plugin::assetVersion( 'js/admin-content-kinds.js' ), true );
		wp_enqueue_script( 'waitcast-admin-content', Plugin::asset( 'js/admin-content.js' ), array( 'media-editor', AdminRest::SCRIPT, self::KINDS_SCRIPT ), Plugin::assetVersion( 'js/admin-content.js' ), true );
		wp_localize_script( 'waitcast-admin-content', 'waitcastContent', self::data() );
		// An online video's address is checked as it is pasted (#728).
		wp_enqueue_script( 'waitcast-admin-stream-check', Plugin::asset( 'js/admin-stream-check.js' ), array( Format::SCRIPT, AdminRest::SCRIPT ), Plugin::assetVersion( 'js/admin-stream-check.js' ), true );
		wp_localize_script( 'waitcast-admin-stream-check', 'waitcastStreamCheck', self::streamCheck() );
	}

	/**
	 * A location's sync groups that play together (#651), each with its
	 * members' ids, so the list can warn about an item marked on only part
	 * of one: a group under two members plays as each panel alone.
	 *
	 * @param int $location The location's id.
	 * @return list<array{label: string, members: list<int>}>
	 */
	public static function groups( int $location ): array {
		$groups = array();
		foreach ( SyncGroups::where( array( 'location_id' => $location ), 'label' ) as $group ) {
			$members = array_map( static fn( array $row ): int => (int) $row['id'], SyncGroups::members( $group ) );
			if ( count( $members ) < 2 ) {
				continue;
			}
			$groups[] = array(
				'label'   => (string) $group['label'],
				'members' => $members,
			);
		}
		return $groups;
	}

	/**
	 * What the script starts from: the routes, the REST nonce, the locations
	 * with their panels still paired, and the limits it explains.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		$locations = array();
		foreach ( Locations::where() as $location ) {
			$panels = array();
			foreach ( Devices::where(
				array(
					'location_id' => $location['id'],
					'kind'        => Devices::KIND_PANEL,
				)
			) as $panel ) {
				// A revoked panel never plays again: pairing anew makes a new device.
				if ( null !== $panel['revoked_at'] ) {
					continue;
				}
				$panels[] = array(
					'id'    => $panel['id'],
					'label' => (string) $panel['label'],
				);
			}
			$locations[] = array(
				'id'     => $location['id'],
				'name'   => (string) $location['name'],
				'order'  => (string) $location['play_order'],
				'music'  => (string) $location['music_order'],
				'panels' => $panels,
				'groups' => self::groups( (int) $location['id'] ),
			);
		}
		return array(
			'rest'      => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/' ) ),
			'search'    => esc_url_raw( rest_url( 'wp/v2/search' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'locations' => $locations,
			'limit'     => Schedule::LIMIT_BYTES,
			'types'     => array(
				'screen' => array_merge( Media::TYPES[ ContentItems::KIND_IMAGE ], Media::TYPES[ ContentItems::KIND_VIDEO ], Media::TYPES[ ContentItems::KIND_PDF ] ),
				'music'  => Media::TYPES[ ContentItems::KIND_MUSIC ],
			),
			'kinds'     => self::kinds(),
		);
	}

	/**
	 * What the check of a pasted online video's address starts from (#728):
	 * the route, the REST nonce and what it says.
	 *
	 * @return array{rest: string, nonce: string, strings: array<string, string>}
	 */
	public static function streamCheck(): array {
		return array(
			'rest'    => esc_url_raw( rest_url( DevicesController::NAMESPACE . '/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'strings' => array(
				'checking'        => __( 'Checking the address…', 'waitcast' ),
				'asking'          => __( 'Asking YouTube\'s player, as a panel does…', 'waitcast' ),
				'plays'           => __( 'It plays: YouTube\'s player started this video here, as it would on a panel.', 'waitcast' ),
				'live'            => __( 'It plays: YouTube\'s player started this live stream here, as it would on a panel.', 'waitcast' ),
				/* translators: %d: how many videos the playlist has. */
				'playlist'        => __( 'It plays: a playlist of %d videos. The item ends with its last video.', 'waitcast' ),
				'playlistUnknown' => __( 'It plays, but YouTube\'s player did not say how many videos the playlist has.', 'waitcast' ),
				'missing'         => __( 'YouTube cannot find this video: it was deleted, or it is private. It will not play on the panels.', 'waitcast' ),
				'refused'         => __( 'The owner of this video does not let it play outside YouTube. It will not play on the panels.', 'waitcast' ),
				/* translators: %d: the error code YouTube's player gave, such as 2. */
				'error'           => __( 'YouTube\'s player gave the error %d for this address.', 'waitcast' ),
				'silent'          => __( 'YouTube\'s player did not start the video within 15 seconds in this browser. Check the address; a panel on another network may still play it.', 'waitcast' ),
			),
		);
	}

	/**
	 * What each kind can do, as the screen's script asks it (#655), read
	 * off {@see Kinds} so the script and the site never disagree: the list
	 * it sits in, which shared fields it takes and the files it is made of.
	 * The script compares no kind's name; a kind's own fields are its own.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function kinds(): array {
		$lists = array(
			Kinds::LIST_SCREEN  => 'screen',
			Kinds::LIST_MUSIC   => 'music',
			Kinds::LIST_TICKERS => 'ticker',
		);
		$kinds = array();
		foreach ( Kinds::names() as $name ) {
			$kind = Kinds::get( $name );
			if ( null === $kind ) {
				continue;
			}
			$kinds[ $name ] = array(
				'list'       => $lists[ $kind['list'] ],
				'frequency'  => $kind['frequency'],
				'duration'   => $kind['duration'],
				// The duration a person sets: a measured file says its own.
				'timed'      => $kind['duration'] && ! $kind['measured'],
				'card'       => $kind['card'],
				'card_image' => $kind['card_image'],
				'preview'    => $kind['preview'],
				'latest'     => Kinds::SOURCE_POSTS === $kind['source'],
				'track'      => $kind['track'],
				'fits'       => $kind['fits'],
				'caption'    => $kind['caption'],
				'types'      => Media::TYPES[ $name ] ?? array(),
			);
		}
		return $kinds;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage content.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		$weekdays   = self::weekdays();
		$categories = self::categories();
		// An agenda (#477) is offered only while Free Form Certificate answers.
		$agenda = Agenda::available() ? Agenda::catalogue() : null;
		// The default post image (#106) is a setting, here since #566: only
		// `manage_options` saves it, through the Settings API.
		$post_image = Settings::all()['post_image'];
		$can_save   = current_user_can( SettingsPage::CAPABILITY );
		require Plugin::dir() . 'templates/admin/content.php';
	}

	/**
	 * The post categories a posts item may narrow to, by name.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public static function categories(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[] = array(
					'id'   => $term->term_id,
					'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
				);
			}
		}
		return $out;
	}

	/**
	 * The weekdays as the site names them, bit => abbreviation, starting on
	 * the site's first day of the week; bit N is `date( 'w' )` N.
	 *
	 * @return array<int, string>
	 */
	public static function weekdays(): array {
		global $wp_locale;
		$start = (int) get_option( 'start_of_week', 0 );
		$days  = array();
		for ( $i = 0; $i < 7; $i++ ) {
			$day          = ( $start + $i ) % 7;
			$days[ $day ] = (string) $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $day ) );
		}
		return $days;
	}
}
