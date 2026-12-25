<?php
/**
 * Copy a location's content to other locations.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Content;

use WaitCast\Model\ContentItems;
use WaitCast\Model\Locations;
use WP_Error;

/**
 * Copies what a location's panels play to other locations (#500), so a
 * manager sets up one reception and repeats it.
 *
 * Every item travels with its rules, schedule and order, and points at the
 * same Media Library files, which are never duplicated. The narrowing to some
 * panels does not travel: those panels belong to the source location, so a
 * copy plays on every panel of its target.
 *
 * @phpstan-import-type Item from ContentItems
 */
final class LocationCopy {

	public const MODE_ADD     = 'add';
	public const MODE_REPLACE = 'replace';
	public const MODES        = array( self::MODE_ADD, self::MODE_REPLACE );

	/**
	 * The columns a copy never takes from its source: its own id, its
	 * location and its place in the list are the target's, and the panels it
	 * was narrowed to are the source's.
	 */
	private const OWN = array( 'id', 'location_id', 'position', 'panels' );

	/**
	 * Copy a location's items to each target.
	 *
	 * Replace inserts the copies before it removes what the target had, so a
	 * refused copy leaves the target as it was: the copies made so far for
	 * that target are taken out again. Removing an item lets go of a capture
	 * its card showed only when no other item shows it ({@see PageCapture}), and
	 * the copies show the source's.
	 *
	 * @param int    $from   The source location.
	 * @param int[]  $to     The target locations.
	 * @param string $mode   {@see self::MODE_ADD} or {@see self::MODE_REPLACE}.
	 * @param bool   $orders Whether the play orders travel too.
	 * @phpstan-param list<int> $to
	 * @return array<int, int>|WP_Error Target => items copied, or what was wrong.
	 */
	public static function copy( int $from, array $to, string $mode, bool $orders ): array|WP_Error {
		$source = Locations::find( $from );
		if ( null === $source ) {
			return self::refuse( __( 'The location to copy from no longer exists.', 'waitcast' ), 404 );
		}
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return self::refuse( __( 'Choose whether to add to or replace what the other locations have.', 'waitcast' ) );
		}
		$targets = array_values( array_unique( array_map( 'intval', $to ) ) );
		if ( array() === $targets ) {
			return self::refuse( __( 'Choose at least one location to copy to.', 'waitcast' ) );
		}
		foreach ( $targets as $target ) {
			if ( $target === $from ) {
				return self::refuse( __( 'A location cannot be copied onto itself.', 'waitcast' ) );
			}
			if ( null === Locations::find( $target ) ) {
				return self::refuse( __( 'One of the locations to copy to no longer exists.', 'waitcast' ), 404 );
			}
		}
		$items = ContentItems::forLocation( $from );
		if ( array() === $items ) {
			return self::refuse( __( 'This location has no content to copy.', 'waitcast' ) );
		}

		$copied = array();
		foreach ( $targets as $target ) {
			$done = self::into( $items, $target, self::MODE_REPLACE === $mode );
			if ( $done instanceof WP_Error ) {
				return $done;
			}
			if ( $orders ) {
				Locations::update(
					$target,
					array(
						'play_order'  => $source['play_order'],
						'music_order' => $source['music_order'],
					)
				);
			}
			$copied[ $target ] = $done;
		}
		return $copied;
	}

	/**
	 * Copy the items into one target.
	 *
	 * @param array[] $items   The source's items, in play order.
	 * @param int     $target  The target location.
	 * @param bool    $replace Whether the target's own items go.
	 * @phpstan-param list<Item> $items
	 * @return int|WP_Error How many were copied.
	 */
	private static function into( array $items, int $target, bool $replace ): int|WP_Error {
		$before = ContentItems::forLocation( $target );
		$start  = $replace || array() === $before ? 0 : $before[ count( $before ) - 1 ]['position'] + 1;
		$made   = array();
		$copies = array();
		$kept   = array();
		foreach ( $items as $index => $item ) {
			$row = array_diff_key( $item, array_flip( self::OWN ) );
			// A ticker kept to items (#675) names the source's items, so it is
			// pointed at their copies once they all exist.
			if ( array() !== ContentItems::tickerItems( $item ) ) {
				$row['ticker_items'] = '';
			}
			$id = ContentItems::insert(
				array_merge(
					$row,
					array(
						'location_id' => $target,
						'position'    => min( 65535, $start + $index ),
					)
				)
			);
			if ( $id instanceof WP_Error ) {
				foreach ( $made as $undo ) {
					ContentItems::delete( $undo );
				}
				return $id;
			}
			$made[]                      = $id;
			$copies[ (int) $item['id'] ] = $id;
			if ( array() !== ContentItems::tickerItems( $item ) ) {
				$kept[ $id ] = ContentItems::tickerItems( $item );
			}
		}
		foreach ( $kept as $id => $sources ) {
			$targets = array();
			foreach ( $sources as $source ) {
				if ( isset( $copies[ $source ] ) ) {
					$targets[] = $copies[ $source ];
				}
			}
			ContentItems::update( $id, array( 'ticker_items' => implode( ',', $targets ) ) );
		}
		if ( $replace ) {
			foreach ( $before as $old ) {
				ContentItems::delete( (int) $old['id'] );
				PagePreview::forget( (int) $old['id'] );
			}
		}
		// A page's card and frame refusal belong to the item, so the copy
		// asks the page as a new item does.
		foreach ( $made as $id ) {
			$item = ContentItems::find( $id );
			if ( null !== $item && Kinds::can( $item['kind'], 'preview' ) && is_string( $item['url'] ) && '' !== $item['url'] ) {
				PagePreview::refresh( $id, $item['url'] );
			}
		}
		return count( $made );
	}

	/**
	 * A refusal.
	 *
	 * @param string $message What was wrong.
	 * @param int    $status  The HTTP status.
	 */
	private static function refuse( string $message, int $status = 400 ): WP_Error {
		return new WP_Error( 'waitcast_invalid', $message, array( 'status' => $status ) );
	}
}
