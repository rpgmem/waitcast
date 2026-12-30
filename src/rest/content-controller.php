<?php
/**
 * REST routes for a location's content.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Rest;

use WaitCast\Access\Roles;
use WaitCast\Content\PageCapture;
use WaitCast\Content\Frame;
use WaitCast\Content\Kinds;
use WaitCast\Content\LocationCopy;
use WaitCast\Content\Media;
use WaitCast\Content\PagePreview;
use WaitCast\Content\PdfPages;
use WaitCast\Content\PrivateMedia;
use WaitCast\Content\Schedule;
use WaitCast\Content\Streams;
use WaitCast\Content\Subtitles;
use WaitCast\Content\TickerFeeds;
use WaitCast\Model\ContentItems;
use WaitCast\Model\Devices;
use WaitCast\Model\Locations;
use WaitCast\Panel\Signal;
use DateTimeZone;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * A manager adds, changes, orders and removes what a location's panels play
 * (`waitcast/v1/content`, behind {@see Roles::MANAGE_CONTENT} and the REST
 * nonce of a signed-in session), and a paired panel asks what to download and
 * play today (`waitcast/v1/panel/content`, behind its token), answered with an
 * `ETag` of the manifest itself and a 304 while it stays the same (#32).
 *
 * @phpstan-import-type Item from ContentItems
 */
final class ContentController {

	public const CAP = Roles::MANAGE_CONTENT;

	/**
	 * The fields a manager may write; the location is fixed on create.
	 */
	private const FIELDS = array( 'kind', 'attachment_id', 'url', 'duration', 'reload', 'starts_on', 'ends_on', 'weekdays', 'time_from', 'time_to', 'panels', 'post_id', 'post_count', 'post_offset', 'post_days', 'post_categories', 'post_show', 'card_image', 'image_fit', 'caption_title', 'caption_text', 'caption_place', 'caption_ground', 'caption_show', 'subtitle_id', 'subtitle_color', 'subtitle_size', 'subtitle_when', 'card_style', 'card_fallback', 'play_when', 'waiting_min', 'video_sound', 'countdown_at', 'countdown_show', 'stream_end', 'stream_turn', 'frequency', 'frequency_every', 'agenda_schedules', 'agenda_spaces', 'agenda_audiences', 'agenda_days', 'agenda_count', 'agenda_show', 'ticker_source', 'ticker_feeds', 'ticker_every', 'ticker_site', 'ticker_show', 'ticker_order', 'ticker_under', 'ticker_kinds', 'ticker_items', 'ticker_on', 'ticker_off', 'paused' );

	/**
	 * Hook the routes on `rest_api_init`, where WordPress expects them;
	 * default priority.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Register the routes.
	 */
	public static function routes(): void {
		$location = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'index' ),
					'permission_callback' => array( self::class, 'canManage' ),
					'args'                => array( 'location_id' => $location ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create' ),
					'permission_callback' => array( self::class, 'canManage' ),
					'args'                => array( 'location_id' => $location ),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/order',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'order' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'location_id' => $location,
					'ids'         => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/copy',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'copy' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'location_id' => $location,
					'to'          => array(
						'type'     => 'array',
						'items'    => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'required' => true,
					),
					'mode'        => array(
						'type'    => 'string',
						'enum'    => LocationCopy::MODES,
						'default' => LocationCopy::MODE_ADD,
					),
					'orders'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/play-order',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'playOrder' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'location_id' => $location,
					'play_order'  => array(
						'type' => 'string',
						'enum' => Locations::ORDERS,
					),
					'music_order' => array(
						'type' => 'string',
						'enum' => Locations::ORDERS,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/stream-check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'streamCheck' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'url' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/capture',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'capture' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'page'     => array(
						'type'    => 'string',
						'default' => '',
					),
					'replaces' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'change' ),
					'permission_callback' => array( self::class, 'canManage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'remove' ),
					'permission_callback' => array( self::class, 'canManage' ),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/media/(?P<id>\\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'preview' ),
				'permission_callback' => array( self::class, 'canManage' ),
				'args'                => array(
					'file' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_file_name',
					),
				),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/media/(?P<id>\\d+)/protect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'protect' ),
				'permission_callback' => array( self::class, 'canManage' ),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/content/media/(?P<id>\\d+)/release',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'release' ),
				'permission_callback' => array( self::class, 'canManage' ),
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/panel/content',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'manifest' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			DevicesController::NAMESPACE,
			'/panel/media/(?P<item>\\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'media' ),
				// The device's token is checked in the callback.
				'permission_callback' => '__return_true',
				'args'                => array(
					'file' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_file_name',
					),
				),
			)
		);
	}

	/**
	 * Whether the current user may manage content.
	 */
	public static function canManage(): bool {
		return current_user_can( self::CAP );
	}

	/**
	 * A location's items in play order, with what each file is, and the
	 * bytes a panel that plays them all would keep: every item but an ended
	 * one, which no panel keeps (#1049).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function index( WP_REST_Request $request ): WP_REST_Response {
		$items = array_map( array( self::class, 'describe' ), ContentItems::forLocation( (int) $request['location_id'] ) );
		$bytes = array_sum(
			array_column(
				array_filter( $items, static fn( array $item ): bool => ContentItems::DAY_ENDED !== $item['today']['state'] ),
				'bytes'
			)
		);
		return DevicesController::private(
			array(
				'items'      => $items,
				'bytes'      => $bytes,
				'limit'      => Schedule::LIMIT_BYTES,
				'over_limit' => $bytes > Schedule::LIMIT_BYTES,
			)
		);
	}

	/**
	 * Add an item at the end of a location's list.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = (int) $request['location_id'];
		$data     = self::fields( $request );
		$last     = ContentItems::forLocation( $location );
		// A new video takes the subtitle file named as it is (#474), unless
		// the request names one, or none, itself.
		if ( Kinds::can( is_string( $data['kind'] ?? null ) ? $data['kind'] : '', 'subtitles' ) && ! array_key_exists( 'subtitle_id', $data ) && is_numeric( $data['attachment_id'] ?? null ) ) {
			$data['subtitle_id'] = Subtitles::match( (int) $data['attachment_id'] );
		}
		$data = array_merge(
			$data,
			array(
				'location_id' => $location,
				'position'    => array() === $last ? 0 : min( 65535, $last[ count( $last ) - 1 ]['position'] + 1 ),
			)
		);
		$id   = ContentItems::insert( $data );
		if ( $id instanceof WP_Error ) {
			return DevicesController::badRequest( $id );
		}
		return DevicesController::private( self::framing( self::describe( (array) ContentItems::find( $id ) ) ), 201 );
	}

	/**
	 * Change an item.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function change( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id   = (int) $request['id'];
		$item = ContentItems::find( $id );
		if ( null === $item ) {
			return self::missing();
		}
		$track = self::trackFields( $request, $item );
		if ( $track instanceof WP_Error ) {
			return $track;
		}
		$done = ContentItems::update( $id, self::fields( $request ) );
		if ( $done instanceof WP_Error ) {
			return DevicesController::badRequest( $done );
		}
		if ( null !== $track ) {
			$saved = Media::saveTrack( (int) $item['attachment_id'], $track );
			if ( $saved instanceof WP_Error ) {
				return DevicesController::badRequest( $saved );
			}
		}
		return DevicesController::private( self::framing( self::describe( (array) ContentItems::find( $id ) ) ) );
	}

	/**
	 * A music item's corrected name, artist and album, when the request
	 * carries `track_title` (#121): null when it does not; an error when
	 * the item is not music, or the manager may not edit the file, since
	 * the change is the Media Library's and shows wherever the file is used.
	 * Checked before anything is saved, so a refused name saves nothing.
	 *
	 * @param WP_REST_Request      $request The request.
	 * @param array<string, mixed> $item    The item.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{title: string, artist: string, album: string}|WP_Error|null
	 */
	private static function trackFields( WP_REST_Request $request, array $item ): array|WP_Error|null {
		if ( ! $request->has_param( 'track_title' ) ) {
			return null;
		}
		if ( ! Kinds::can( $item['kind'], 'track' ) ) {
			return DevicesController::badRequest(
				new WP_Error(
					'waitcast_invalid',
					__( 'Only a piece of music has a track name, artist and album.', 'waitcast' ),
					array(
						'status' => 400,
						'column' => 'track_title',
					)
				)
			);
		}
		if ( ! current_user_can( 'edit_post', (int) $item['attachment_id'] ) ) {
			return new WP_Error( 'waitcast_forbidden', __( 'You may not edit this file in the Media Library.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$text  = static fn( string $key ): string => is_scalar( $request[ $key ] ) ? (string) $request[ $key ] : '';
		$clean = Media::cleanTrack( $text( 'track_title' ), $text( 'track_artist' ), $text( 'track_album' ) );
		return $clean instanceof WP_Error ? DevicesController::badRequest( $clean ) : $clean;
	}

	/**
	 * A saved item with `framing`: `refused` when a page of another site
	 * refuses a panel's frame, `refused_here` when this site still does, which
	 * only a header from the web server or a CDN can cause (#94), `embedded`
	 * when a refusing page has an embeddable version panels frame instead
	 * (#150); empty otherwise. A refusal without one makes panels play the
	 * page's card (#52). The
	 * page is asked again on every save, never for the list, because it costs
	 * a request; an item that is not a page loses its preview.
	 *
	 * @param array<string, mixed> $item The item as described.
	 * @return array<string, mixed>
	 */
	private static function framing( array $item ): array {
		if ( ! Kinds::can( is_string( $item['kind'] ?? null ) ? $item['kind'] : '', 'preview' ) ) {
			PagePreview::forget( (int) $item['id'] );
			return $item + array( 'framing' => '' );
		}
		$preview = PagePreview::refresh( (int) $item['id'], (string) $item['url'] );
		$framing = '';
		if ( true === $preview['refused'] ) {
			$framing = '' !== $preview['embed'] ? 'embedded' : ( Frame::sameSite( (string) $item['url'] ) ? 'refused_here' : 'refused' );
		}
		return array_merge(
			$item,
			array(
				'framing' => $framing,
				'card'    => true === $preview['refused'] && '' === $preview['embed'],
				'embed'   => true === $preview['refused'] && '' !== $preview['embed'],
			)
		);
	}

	/**
	 * Keep a picture the manager's browser captured of a page (#154): the
	 * request's body is the image, its `Content-Type` the image's type, and
	 * `page` the page's address, which names it. Answers the attachment and
	 * its preview address, for the item's card picture.
	 *
	 * `replaces` names the capture the form showed before this one, not yet
	 * saved: once the new one is kept, the old one is let go if this manager
	 * made it and nothing shows it ({@see PageCapture::release()}), so capturing
	 * again does not leave the earlier tries in the Media Library.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function capture( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = PageCapture::save( (string) $request->get_body(), (string) $request->get_header( 'content_type' ), (string) $request['page'] );
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		$replaces = (int) $request['replaces'];
		if ( $replaces > 0 && get_current_user_id() === (int) get_post_field( 'post_author', $replaces ) ) {
			PageCapture::release( $replaces );
		}
		return DevicesController::private(
			array(
				'id'  => $id,
				'url' => (string) wp_get_attachment_image_url( $id, 'medium' ),
			),
			201
		);
	}

	/**
	 * Remove an item. Its file stays in the Media Library; a capture its card
	 * showed is let go ({@see ContentItems::delete()}).
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function remove( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request['id'];
		if ( null === ContentItems::find( $id ) ) {
			return self::missing();
		}
		ContentItems::delete( $id );
		PagePreview::forget( $id );
		return DevicesController::private( null, 204 );
	}

	/**
	 * Put a location's items in the order given.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function order( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = (int) $request['location_id'];
		$ids      = array_values( array_map( 'intval', (array) $request['ids'] ) );
		$done     = ContentItems::reorder( $location, $ids );
		if ( $done instanceof WP_Error ) {
			return DevicesController::badRequest( $done );
		}
		return DevicesController::private( array_column( ContentItems::forLocation( $location ), 'id' ) );
	}

	/**
	 * Copy a location's items to other locations (#500), adding to or
	 * replacing what they have; answers how many items each one received.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function copy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$done = LocationCopy::copy(
			(int) $request['location_id'],
			array_values( array_map( 'intval', (array) $request['to'] ) ),
			(string) $request['mode'],
			true === $request['orders']
		);
		if ( $done instanceof WP_Error ) {
			return $done;
		}
		$copied = array();
		foreach ( $done as $location => $count ) {
			$copied[] = array(
				'location_id' => $location,
				'items'       => $count,
			);
		}
		return DevicesController::private( array( 'copied' => $copied ) );
	}

	/**
	 * Set how a location's screen list (#192) and music list (#194) play;
	 * the request names one or both.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function playOrder( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$location = (int) $request['location_id'];
		$found    = Locations::find( $location );
		if ( null === $found ) {
			return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$changes = array();
		foreach ( array( 'play_order', 'music_order' ) as $key ) {
			if ( null !== $request[ $key ] ) {
				$changes[ $key ] = (string) $request[ $key ];
			}
		}
		if ( array() === $changes ) {
			return new WP_Error( 'waitcast_invalid', __( 'Choose a play order.', 'waitcast' ), array( 'status' => 400 ) );
		}
		$done = Locations::update( $location, $changes );
		if ( $done instanceof WP_Error ) {
			return DevicesController::badRequest( $done );
		}
		return DevicesController::private( array_merge( array_intersect_key( $found, array_flip( array( 'play_order', 'music_order' ) ) ), $changes ) );
	}

	/**
	 * A panel's manifest for today, or 304 when it did not change.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function manifest( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = DevicesController::device( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		if ( Devices::KIND_PANEL !== $auth['device']['kind'] ) {
			return new WP_Error( 'waitcast_not_panel', __( 'This device is not a panel.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$manifest = Schedule::manifest( $auth['device'], (string) wp_date( 'Y-m-d' ) );
		$etag     = '"' . substr( md5( (string) wp_json_encode( $manifest ) ), 0, 16 ) . '"';
		$sent     = trim( (string) $request->get_header( 'if_none_match' ) );

		// With where the player reads whether to ask again (#452).
		$response = Signal::respond(
			$etag,
			$sent,
			static fn() => $manifest,
			(int) $auth['device']['location_id'],
			Signal::CONTENT_HEARTBEAT,
			Signal::CONTENT
		);
		return DevicesController::withNext( $response, $auth['next'] );
	}

	/**
	 * A panels-only file of an item the panel plays today, or keeps without
	 * playing it: paused, or due on a later day (#255, #1040, #1049). Anything else, an item it does not
	 * play included, is the same 404, so the route never says which files
	 * exist.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function media( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$auth = DevicesController::device( $request );
		if ( $auth instanceof WP_Error ) {
			return $auth;
		}
		if ( Devices::KIND_PANEL !== $auth['device']['kind'] ) {
			return new WP_Error( 'waitcast_not_panel', __( 'This device is not a panel.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$id       = (int) $request['item'];
		$manifest = Schedule::manifest( $auth['device'], (string) wp_date( 'Y-m-d' ) );
		$plays    = in_array( $id, array_column( array_merge( $manifest['items'], $manifest['music'], $manifest['kept'] ), 'id' ), true );
		$item     = $plays ? ContentItems::find( $id ) : null;
		$path     = null;
		if ( null !== $item ) {
			$attachment = (int) $item[ Kinds::value( $item['kind'], 'panel_file', 'attachment_id' ) ];
			$path       = PrivateMedia::file( $attachment, (string) $request['file'] );
		}
		if ( null === $path ) {
			return new WP_Error( 'waitcast_no_media', __( 'This file is not available to this panel.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$type = wp_check_filetype( $path );
		// The next token, when one is due, is offered by the manifest the player reads first.
		return new FileResponse( $path, (string) $type['type'] );
	}

	/**
	 * A panels-only file for a manager's screen (#255): the media modal's
	 * thumbnails and the content list's pictures. Anything else is a 404.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$path = PrivateMedia::file( (int) $request['id'], (string) $request['file'] );
		if ( null === $path ) {
			return new WP_Error( 'waitcast_no_media', __( 'This file is not available.', 'waitcast' ), array( 'status' => 404 ) );
		}
		$type = wp_check_filetype( $path );
		return new FileResponse( $path, (string) $type['type'] );
	}

	/**
	 * What a pasted online video's address is (#728): the save's answer, and
	 * for YouTube the player the editor asks whether it plays.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function streamCheck( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( Streams::probe( trim( (string) $request->get_param( 'url' ) ) ) );
	}

	/**
	 * Make a public file panels only (#255), for a manager who may also edit
	 * the attachment, since its old address stops working wherever it is used;
	 * or who uploaded it (#326): an integration holds `upload_files` and no
	 * `edit_posts`, and WordPress maps editing even its own file to the latter.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function protect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::relocate( (int) $request['id'], array( PrivateMedia::class, 'move' ) );
	}

	/**
	 * Make a panels-only file public again (#1041), under the same right as
	 * {@see self::protect()}.
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function release( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::relocate( (int) $request['id'], array( PrivateMedia::class, 'release' ) );
	}

	/**
	 * Move an attachment's file one way or the other, for its uploader or
	 * anyone who may edit it in the Media Library.
	 *
	 * @param int                            $id   Attachment id.
	 * @param callable(int): (true|WP_Error) $move The move.
	 */
	private static function relocate( int $id, callable $move ): WP_REST_Response|WP_Error {
		if ( 'attachment' !== get_post_type( $id ) ) {
			return self::missing();
		}
		$uploader = current_user_can( 'upload_files' ) && get_current_user_id() === (int) get_post_field( 'post_author', $id );
		if ( ! $uploader && ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'waitcast_forbidden', __( 'You cannot change this file.', 'waitcast' ), array( 'status' => 403 ) );
		}
		$done = $move( $id );
		if ( $done instanceof WP_Error ) {
			return $done;
		}
		return DevicesController::private( array( 'id' => $id ) );
	}

	/**
	 * What holds an item on a day, as its row says it (#1046): the state
	 * its dates and weekdays make of the day, or `hours` when it plays
	 * within a time window, with the badge's words; an empty state when it
	 * plays all day.
	 *
	 * @param array<string, mixed> $item The item.
	 * @param string               $day  The day, `Y-m-d`.
	 * @return array{state: string, label: string}
	 */
	public static function today( array $item, string $day ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$date  = static fn( string $value ): string => (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $value . ' 00:00:00 UTC' ), $utc );
		$time  = static fn( string $value ): string => (string) wp_date( (string) get_option( 'time_format' ), (int) strtotime( '1970-01-01 ' . $value . ' UTC' ), $utc );
		$state = ContentItems::dayState( $item, $day );
		$label = '';
		if ( ContentItems::DAY_SOON === $state ) {
			/* translators: %s: the date the item starts on. */
			$label = sprintf( __( 'Scheduled: starts on %s', 'waitcast' ), $date( (string) $item['starts_on'] ) );
		} elseif ( ContentItems::DAY_ENDED === $state ) {
			/* translators: %s: the date the item ended on. */
			$label = sprintf( __( 'Ended on %s', 'waitcast' ), $date( (string) $item['ends_on'] ) );
		} elseif ( ContentItems::DAY_OFF === $state ) {
			global $wp_locale;
			$names = array();
			for ( $weekday = 0; $weekday < 7; $weekday++ ) {
				if ( 0 !== ( (int) $item['weekdays'] & ( 1 << $weekday ) ) ) {
					$names[] = $wp_locale->get_weekday_abbrev( $wp_locale->get_weekday( $weekday ) );
				}
			}
			/* translators: %s: the weekdays the item plays on, such as "Mon, Wed and Fri". */
			$label = sprintf( __( 'Not today: only %s', 'waitcast' ), wp_sprintf( '%l', $names ) );
		} else {
			$from = null === $item['time_from'] ? '' : $time( (string) $item['time_from'] );
			$to   = null === $item['time_to'] ? '' : $time( (string) $item['time_to'] );
			if ( '' !== $from && '' !== $to ) {
				/* translators: 1: the time the item starts playing, 2: the time it stops. */
				$label = sprintf( __( 'Today from %1$s to %2$s', 'waitcast' ), $from, $to );
			} elseif ( '' !== $from ) {
				/* translators: %s: the time the item starts playing. */
				$label = sprintf( __( 'Today from %s', 'waitcast' ), $from );
			} elseif ( '' !== $to ) {
				/* translators: %s: the time the item stops playing. */
				$label = sprintf( __( 'Today until %s', 'waitcast' ), $to );
			}
			$state = '' === $label ? ContentItems::DAY_PLAYS : 'hours';
		}
		return array(
			'state' => $state,
			'label' => $label,
		);
	}

	/**
	 * An item as the manager's list shows it: its row, the file's title,
	 * type and size, and how long it plays.
	 *
	 * @param array<string, mixed> $item The item.
	 * @return array<string, mixed>
	 */
	private static function describe( array $item ): array {
		$preview    = Kinds::can( $item['kind'], 'preview' ) ? PagePreview::get( (int) $item['id'], (string) $item['url'] ) : null;
		$shown      = null === $preview || true !== $preview['refused'] ? '' : ( '' === $preview['embed'] ? 'card' : 'embed' );
		$attachment = null === $item['attachment_id'] ? 0 : (int) $item['attachment_id'];
		if ( Kinds::can( $item['kind'], 'track' ) && $attachment > 0 ) {
			$track = Media::track( $attachment );
			$item += array(
				'track_title'  => $track['title'],
				'track_artist' => $track['artist'],
				'track_album'  => $track['album'],
			);
		}
		// A PDF's pages (#650), which play one after another, each for the
		// item's seconds.
		$pages = 'pages' === Kinds::value( $item['kind'], 'entry' ) && $attachment > 0 ? PdfPages::ids( $attachment ) : array();
		return $item + array(
			'title'          => self::title( $item, $attachment ),
			'mime'           => $attachment > 0 ? (string) get_post_mime_type( $attachment ) : '',
			'bytes'          => $attachment > 0 ? Media::bytes( $attachment ) : 0,
			'seconds'        => Media::seconds( $item ) * max( 1, count( $pages ) ),
			// Each page's picture, for the rules form's strip.
			'pages'          => array_map(
				static function ( int $page ): string {
					return PrivateMedia::image( $page, 'medium' );
				},
				$pages
			),
			// Whether panels play the page's card (#52) or its embeddable
			// version (#150) in its place.
			'card'           => 'card' === $shown,
			'embed'          => 'embed' === $shown,
			// The card's own picture, previewed on the rules form (#154).
			'card_image_url' => null === $item['card_image'] ? '' : PrivateMedia::image( (int) $item['card_image'], 'medium' ),
			// A video's subtitle file by its name, and whether it is named as
			// the video is, which is how it was found (#474).
			'subtitle_name'  => null === $item['subtitle_id'] ? '' : basename( (string) get_post_meta( (int) $item['subtitle_id'], '_wp_attached_file', true ) ),
			'subtitle_match' => null !== $item['subtitle_id'] && $attachment > 0 && Subtitles::matches( $attachment, (int) $item['subtitle_id'] ),
			// Whether the item's file is panels only (#255); null for an item
			// without a file of its own.
			'panels_only'    => $attachment > 0 ? PrivateMedia::is( $attachment ) : null,
			// What holds the item today, for its row's badge (#1046).
			'today'          => self::today( $item, (string) wp_date( 'Y-m-d' ) ),
			// Whether a web page holds a video's address (#652), saved before
			// an online video was its own kind: the form says to move it.
			'stream_address' => Kinds::can( $item['kind'], 'preview' ) && null !== Streams::parse( (string) $item['url'] ),
			// What each of a ticker's feeds last did (#648).
			'feeds_status'   => Kinds::owns( $item['kind'], Kinds::COLUMNS_TICKER ) ? TickerFeeds::status( $item ) : array(),
			// Whether an earlier ticker that does not take turns keeps the
			// strip from this one (#1038).
			'ticker_behind'  => Kinds::LIST_TICKERS === Kinds::value( $item['kind'], 'list' ) && ContentItems::tickerBehind( $item ),
		);
	}

	/**
	 * What the manager's list calls an item: a posts item by its posts, a
	 * file by its title, with an image's caption title after it so one
	 * background reused with different text tells its rows apart (#176),
	 * a link card, a countdown, a text or an agenda by its title (#180, #196, #475, #477), today's figures by theirs or by
	 * the kind (#186), and a page by its address.
	 *
	 * @param array<string, mixed> $item       The item.
	 * @param int                  $attachment Its attachment, 0 for none.
	 */
	private static function title( array $item, int $attachment ): string {
		$label = Kinds::value( $item['kind'], 'label' );
		if ( 'ticker' === $label && ContentItems::TICKER_POSTS !== $item['ticker_source'] ) {
			$feeds = count( ContentItems::feeds( $item ) ?? array() );
			/* translators: %d: how many outside feeds a ticker reads. */
			$read = sprintf( _n( '%d feed', '%d feeds', $feeds, 'waitcast' ), $feeds );
			/* translators: 1: the latest posts a ticker reads, 2: how many feeds it reads too. */
			return ContentItems::TICKER_BOTH === $item['ticker_source'] ? sprintf( __( '%1$s and %2$s', 'waitcast' ), self::postsTitle( $item ), $read ) : $read;
		}
		if ( 'posts' === $label || 'ticker' === $label ) {
			return self::postsTitle( $item );
		}
		if ( 'caption' === $label ) {
			return (string) $item['caption_title'];
		}
		if ( 'figures' === $label ) {
			return '' === $item['caption_title'] ? __( 'Today\'s figures', 'waitcast' ) : (string) $item['caption_title'];
		}
		if ( $attachment < 1 ) {
			return (string) $item['url'];
		}
		$title   = get_the_title( $attachment );
		$caption = (string) ( $item['caption_title'] ?? '' );
		return '' === $caption ? $title : $title . ' — ' . $caption;
	}

	/**
	 * What the manager's list calls a posts item: its post's title, or the
	 * latest posts it plays (#100).
	 *
	 * @param array<string, mixed> $item The item.
	 */
	private static function postsTitle( array $item ): string {
		if ( null !== $item['post_id'] ) {
			return html_entity_decode( get_the_title( (int) $item['post_id'] ), ENT_QUOTES, 'UTF-8' );
		}
		$count  = (int) $item['post_count'];
		$offset = (int) ( $item['post_offset'] ?? 0 );
		$days   = (int) ( $item['post_days'] ?? 0 );
		if ( $offset > 0 ) {
			/* translators: 1: how many posts play, 2: how many of the newest are skipped. */
			$title = sprintf( _n( 'The latest %1$d post, after the %2$d newest', 'The latest %1$d posts, after the %2$d newest', $count, 'waitcast' ), $count, $offset );
		} else {
			/* translators: %d: how many of the latest posts play. */
			$title = sprintf( _n( 'The latest %d post', 'The latest %d posts', $count, 'waitcast' ), $count );
		}
		if ( $days < 1 ) {
			return $title;
		}
		/* translators: 1: the latest posts the item plays, 2: how many days back they may be published. */
		return sprintf( _n( '%1$s, of the last %2$d day', '%1$s, of the last %2$d days', $days, 'waitcast' ), $title, $days );
	}

	/**
	 * The writable fields a request carries, empty strings for the optional
	 * rules read as "no rule".
	 *
	 * @param WP_REST_Request $request The request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array<string, mixed>
	 */
	private static function fields( WP_REST_Request $request ): array {
		$params = $request->get_params();
		$data   = array();
		foreach ( self::FIELDS as $field ) {
			if ( ! array_key_exists( $field, $params ) ) {
				continue;
			}
			$value = $params[ $field ];
			if ( ( '' === $value || 0 === $value || '0' === $value ) && in_array( $field, array( 'card_image', 'subtitle_id' ), true ) ) {
				$value = null;
			}
			if ( '' === $value && in_array( $field, array( 'attachment_id', 'duration', 'starts_on', 'ends_on', 'time_from', 'time_to', 'post_id' ), true ) ) {
				$value = null;
			}
			if ( in_array( $field, array( 'panels', 'post_categories', 'agenda_schedules', 'agenda_spaces', 'agenda_audiences', 'ticker_kinds', 'ticker_items' ), true ) && is_array( $value ) ) {
				$value = implode( ',', array_map( 'strval', $value ) );
			}
			// A ticker's feeds (#648) arrive as a list of address and name;
			// the model checks every part of what is stored.
			if ( 'ticker_feeds' === $field && is_array( $value ) ) {
				$value = self::feedsJson( $value );
			}
			$data[ $field ] = $value;
		}
		return $data;
	}

	/**
	 * A ticker's feeds as stored (#648): each row's address and name
	 * trimmed, the rows with no address left out, JSON; empty for none.
	 *
	 * @param array<mixed> $rows The rows the request sent.
	 */
	private static function feedsJson( array $rows ): string {
		$feeds = array();
		foreach ( $rows as $row ) {
			$url = is_array( $row ) && is_string( $row['url'] ?? null ) ? trim( $row['url'] ) : '';
			if ( '' === $url ) {
				continue;
			}
			$feeds[] = array(
				'url'  => $url,
				'name' => is_string( $row['name'] ?? null ) ? trim( $row['name'] ) : '',
			);
		}
		return array() === $feeds ? '' : (string) wp_json_encode( $feeds, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The error for an item that does not exist.
	 */
	private static function missing(): WP_Error {
		return new WP_Error( 'waitcast_not_found', __( 'The record no longer exists.', 'waitcast' ), array( 'status' => 404 ) );
	}
}
