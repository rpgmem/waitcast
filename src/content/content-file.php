<?php
/**
 * A location's content in its file.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WP_Error;
use WP_Term;

/**
 * The content part of a location's file (#742): the items that work on any
 * site, and a note of those left out.
 *
 * A file goes to another site; on this site, **Copy to other locations** (#500,
 * {@see LocationCopy}) already copies every item with its files. So an item
 * travels only when nothing in it is this site's own:
 *
 * - **Left out**, and named in the file: an item made of a Media Library
 *   file (image, video, PDF, music), a Posts item showing one chosen post,
 *   and an agenda, whose schedules are this site's appointment calendars.
 * - **Travels without a part**, which the file names: a card image and
 *   subtitles are files; the panels an item was kept to are devices of the
 *   location it came from, so it plays on every panel of the new one.
 * - **Travels whole**: web pages, link cards, online videos, text, the
 *   figures, countdowns, the ticker and posts by category. A category
 *   travels by its slug and is found again by it; one this site does not
 *   have is dropped, which the preview says.
 *
 * A ticker kept to items names them by local key (`content:2`), pointed at
 * the new items once they all exist.
 *
 * @phpstan-type FileItem array<string, mixed>
 * @phpstan-type LeftOut array{kind: string, title: string, reason: string}
 * @phpstan-type Part array{items: list<FileItem>, left_out: list<LeftOut>}
 */
final class ContentFile {

	/**
	 * Left out: made of a Media Library file.
	 */
	public const LEFT_FILE = 'file';

	/**
	 * Left out: one chosen post.
	 */
	public const LEFT_POST = 'post';

	/**
	 * Left out: an agenda of this site's calendars.
	 */
	public const LEFT_AGENDA = 'agenda';

	/**
	 * Travels without: its card image.
	 */
	public const DROPPED_CARD = 'card_image';

	/**
	 * Travels without: its subtitles.
	 */
	public const DROPPED_SUBTITLES = 'subtitles';

	/**
	 * Travels without: the panels it was kept to.
	 */
	public const DROPPED_PANELS = 'panels';

	/**
	 * The columns that are this site's own: never written to a file, and
	 * set to their empty value on import.
	 */
	private const SITE_COLUMNS = array(
		'id'               => null,
		'location_id'      => null,
		'attachment_id'    => null,
		'post_id'          => null,
		'card_image'       => null,
		'subtitle_id'      => null,
		'panels'           => '',
		'agenda_schedules' => '',
		'agenda_spaces'    => '',
		'agenda_audiences' => '',
	);

	/**
	 * A location's items, the portable ones whole and the others named.
	 *
	 * @param int $location The location.
	 * @return Part
	 */
	public static function export( int $location ): array {
		$items    = array();
		$left_out = array();
		$keys     = array();
		$titles   = Kinds::titles();
		$portable = array();
		foreach ( ContentItems::forLocation( $location ) as $item ) {
			$reason = self::leftOut( $item );
			if ( null !== $reason ) {
				$left_out[] = array(
					'kind'   => (string) $item['kind'],
					'title'  => self::title( $item, $titles ),
					'reason' => $reason,
				);
				continue;
			}
			$keys[ (int) $item['id'] ] = 'content:' . ( count( $portable ) + 1 );
			$portable[]                = $item;
		}
		foreach ( $portable as $item ) {
			$dropped = array();
			if ( null !== $item['card_image'] ) {
				$dropped[] = self::DROPPED_CARD;
			}
			if ( null !== $item['subtitle_id'] ) {
				$dropped[] = self::DROPPED_SUBTITLES;
			}
			if ( '' !== $item['panels'] ) {
				$dropped[] = self::DROPPED_PANELS;
			}
			$row = array_diff_key( $item, self::SITE_COLUMNS );
			// A ticker kept to items left out keeps the ones that travel.
			$row['ticker_items']    = array_values( array_filter( array_map( static fn( int $id ): ?string => $keys[ $id ] ?? null, ContentItems::tickerItems( $item ) ) ) );
			$row['post_categories'] = self::slugs( ContentItems::categoryIds( $item ) );
			$items[]                = array( 'key' => $keys[ (int) $item['id'] ] ) + $row + array( 'dropped' => $dropped );
		}
		return array(
			'items'    => $items,
			'left_out' => $left_out,
		);
	}

	/**
	 * The content part of a file checked for its shape; the values are left
	 * to the checks every item meets when it is written.
	 *
	 * @param mixed $items    The file's `content`.
	 * @param mixed $left_out The file's `content_left_out`.
	 * @param int   $max      The most items of each list.
	 * @return Part|WP_Error
	 */
	public static function read( mixed $items, mixed $left_out, int $max ): array|WP_Error {
		$items    = $items ?? array();
		$left_out = $left_out ?? array();
		if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > $max || ! is_array( $left_out ) || ! array_is_list( $left_out ) || count( $left_out ) > $max ) {
			return self::bad();
		}
		$columns = array_diff( ContentItems::columnNames(), array_keys( self::SITE_COLUMNS ), array( 'ticker_items', 'post_categories' ) );
		$keys    = array();
		foreach ( $items as $item ) {
			$key = is_array( $item ) ? ( $item['key'] ?? null ) : null;
			if ( ! is_string( $key ) || 1 !== preg_match( '/^content:[1-9][0-9]{0,3}$/', $key ) || isset( $keys[ $key ] ) ) {
				return self::bad();
			}
			$keys[ $key ] = true;
		}
		$checked = array();
		foreach ( $items as $item ) {
			$row = array( 'key' => $item['key'] );
			if ( ! is_string( $item['kind'] ?? null ) || ! in_array( $item['kind'], ContentItems::KINDS, true ) ) {
				return self::bad();
			}
			foreach ( $columns as $column ) {
				if ( array_key_exists( $column, $item ) ) {
					if ( null !== $item[ $column ] && ! is_scalar( $item[ $column ] ) ) {
						return self::bad();
					}
					$row[ $column ] = $item[ $column ];
				}
			}
			foreach ( array( 'ticker_items', 'post_categories', 'dropped' ) as $list ) {
				$values = $item[ $list ] ?? array();
				if ( ! is_array( $values ) || ! array_is_list( $values ) ) {
					return self::bad();
				}
				foreach ( $values as $value ) {
					if ( ! is_string( $value ) || ( 'ticker_items' === $list && ! isset( $keys[ $value ] ) ) ) {
						return self::bad();
					}
				}
				$row[ $list ] = $values;
			}
			$checked[] = $row;
		}
		$named = array();
		foreach ( $left_out as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['kind'] ?? null ) || ! is_string( $entry['title'] ?? null ) || ! is_string( $entry['reason'] ?? null ) ) {
				return self::bad();
			}
			$named[] = array(
				'kind'   => $entry['kind'],
				'title'  => $entry['title'],
				'reason' => $entry['reason'],
			);
		}
		return array(
			'items'    => $checked,
			'left_out' => $named,
		);
	}

	/**
	 * What an import of the content will not bring, one line each, for the
	 * preview: the items left out, the parts dropped and the categories this
	 * site does not have.
	 *
	 * @param array $part The content part, as read() returned it.
	 * @phpstan-param Part $part
	 * @return list<string>
	 */
	public static function notes( array $part ): array {
		$titles = Kinds::titles();
		$notes  = array();
		foreach ( $part['left_out'] as $entry ) {
			$notes[] = sprintf(
				/* translators: 1: an item's title, 2: why it was left out. */
				__( '%1$s: not imported, %2$s', 'waitcast' ),
				$entry['title'],
				match ( $entry['reason'] ) {
					self::LEFT_POST   => __( 'it shows one post of the site it came from.', 'waitcast' ),
					self::LEFT_AGENDA => __( 'it shows that site\'s calendars.', 'waitcast' ),
					default           => __( 'its file is in that site\'s Media Library; add it again.', 'waitcast' ),
				}
			);
		}
		foreach ( $part['items'] as $item ) {
			$title   = self::title( $item, $titles );
			$missing = array_values( array_filter( $item['post_categories'], static fn( string $slug ): bool => ! get_term_by( 'slug', $slug, 'category' ) instanceof WP_Term ) );
			foreach ( $item['dropped'] as $part_name ) {
				$notes[] = match ( $part_name ) {
					/* translators: %s: an item's title. */
					self::DROPPED_CARD      => sprintf( __( '%s: imported without its card image.', 'waitcast' ), $title ),
					/* translators: %s: an item's title. */
					self::DROPPED_SUBTITLES => sprintf( __( '%s: imported without its subtitles.', 'waitcast' ), $title ),
					/* translators: %s: an item's title. */
					default                 => sprintf( __( '%s: imported for every panel; keep it to some panels again once they are paired.', 'waitcast' ), $title ),
				};
			}
			if ( array() !== $missing ) {
				/* translators: 1: an item's title, 2: category slugs. */
				$notes[] = sprintf( __( '%1$s: this site has no category %2$s, so it is left out of the item.', 'waitcast' ), $title, implode( ', ', $missing ) );
			}
		}
		return $notes;
	}

	/**
	 * Write a file's items into a new location.
	 *
	 * @param int   $location The new location.
	 * @param array $items    The items, as read() returned them.
	 * @phpstan-param list<FileItem> $items
	 * @return true|WP_Error What the first refused item said; the caller undoes the location.
	 */
	public static function import( int $location, array $items ): true|WP_Error {
		$ids     = array();
		$tickers = array();
		$titles  = Kinds::titles();
		foreach ( $items as $item ) {
			$row                    = array_diff_key( $item, array_flip( array( 'key', 'dropped', 'ticker_items', 'post_categories' ) ) );
			$row                    = array_merge( $row, array_diff_key( self::SITE_COLUMNS, array_flip( array( 'id' ) ) ) );
			$row['location_id']     = $location;
			$row['ticker_items']    = '';
			$row['post_categories'] = implode( ',', self::categoryIds( $item['post_categories'] ) );
			$id                     = ContentItems::insert( $row );
			if ( $id instanceof WP_Error ) {
				return new WP_Error( $id->get_error_code(), self::title( $item, $titles ) . ': ' . $id->get_error_message(), array( 'status' => 400 ) + (array) $id->get_error_data() );
			}
			$ids[ $item['key'] ] = $id;
			if ( array() !== $item['ticker_items'] ) {
				$tickers[ $id ] = $item['ticker_items'];
			}
		}
		foreach ( $tickers as $id => $keys ) {
			$done = ContentItems::update( $id, array( 'ticker_items' => implode( ',', array_map( static fn( string $key ): int => $ids[ $key ], $keys ) ) ) );
			if ( $done instanceof WP_Error ) {
				return $done;
			}
		}
		// A page's card and frame refusal belong to the item, asked as for a
		// new item, as copying to other locations does.
		foreach ( $ids as $id ) {
			$item = ContentItems::find( $id );
			if ( null !== $item && Kinds::can( $item['kind'], 'preview' ) && '' !== $item['url'] ) {
				PagePreview::refresh( $id, (string) $item['url'] );
			}
		}
		return true;
	}

	/**
	 * Why an item cannot travel, or null when it can.
	 *
	 * @param array<string, mixed> $item The item.
	 */
	private static function leftOut( array $item ): ?string {
		$kind = (string) $item['kind'];
		if ( Kinds::from( $kind, Kinds::SOURCE_FILE ) ) {
			return self::LEFT_FILE;
		}
		if ( null !== $item['post_id'] ) {
			return self::LEFT_POST;
		}
		if ( Kinds::owns( $kind, Kinds::COLUMNS_AGENDA ) ) {
			return self::LEFT_AGENDA;
		}
		return null;
	}

	/**
	 * How an item is named to a person: its title, else its address, else
	 * its kind.
	 *
	 * @param array<string, mixed>  $item   The item.
	 * @param array<string, string> $titles The kinds' titles.
	 */
	private static function title( array $item, array $titles ): string {
		$title = trim( (string) ( $item['caption_title'] ?? '' ) );
		if ( '' !== $title ) {
			return $title;
		}
		$url = (string) ( $item['url'] ?? '' );
		return '' !== $url ? $url : ( $titles[ (string) ( $item['kind'] ?? '' ) ] ?? (string) ( $item['kind'] ?? '' ) );
	}

	/**
	 * Category ids as slugs, those that still exist.
	 *
	 * @param array $ids Term ids.
	 * @phpstan-param list<int> $ids
	 * @return list<string>
	 */
	private static function slugs( array $ids ): array {
		$slugs = array();
		foreach ( $ids as $id ) {
			$term = get_term( $id, 'category' );
			if ( $term instanceof WP_Term ) {
				$slugs[] = $term->slug;
			}
		}
		return $slugs;
	}

	/**
	 * Slugs as this site's category ids, those it has.
	 *
	 * @param array $slugs Category slugs.
	 * @phpstan-param list<string> $slugs
	 * @return list<int>
	 */
	private static function categoryIds( array $slugs ): array {
		$ids = array();
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, 'category' );
			if ( $term instanceof WP_Term ) {
				$ids[] = $term->term_id;
			}
		}
		return $ids;
	}

	/**
	 * A refusal of the content part.
	 */
	private static function bad(): WP_Error {
		/* translators: %s: a part of the file, such as "queues". */
		return new WP_Error( 'waitcast_import_file', sprintf( __( 'The file is damaged: its "%s" part is not in the shape a location export has.', 'waitcast' ), 'content' ), array( 'status' => 400 ) );
	}
}
