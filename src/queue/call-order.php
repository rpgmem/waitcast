<?php
/**
 * The call order: which tickets a desk calls first.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Model\Locations;

/**
 * The call order is one priority rule and an ordered list of blocks (#364,
 * #365). The rule decides the type of each call, priority or general: always
 * priority first, or one priority ticket after `ratio` general calls of the
 * queue that day. The desk then walks the blocks in order and calls the
 * first ticket of that type one of them offers; within a block, the oldest
 * wins. Only when no ticket of that type waits for the desk does it take the
 * other type the same way ({@see CallSequence}).
 *
 * One general order lives in the `waitcast_call_order` option. A location
 * inherits it while its `call_order` column is NULL, or keeps an order of
 * its own there, as JSON in the same shape. A removed block stays in the
 * list with `enabled` false, so adding it back restores its settings. The
 * Normal queue block is always present, always enabled and always last.
 *
 * Every read and every write goes through {@see self::sanitize()}, so a
 * stored value the code no longer knows falls back to its default rather
 * than reaching the engine.
 *
 * @phpstan-type Block array{id: string, enabled: bool, position?: string, nth?: int, max_returns?: int, window?: int, caller?: string, leftover?: string}
 * @phpstan-type Rule array{priority: string, ratio: int}
 * @phpstan-type Order array{priority: string, ratio: int, blocks: list<Block>}
 */
final class CallOrder {

	/**
	 * The general order, autoloaded: every call reads it.
	 */
	public const OPTION = 'waitcast_call_order';

	/**
	 * The locations whose queues disagreed when the order moved off the
	 * queues (#365): each took its first queue's settings. Not autoloaded;
	 * the general order screen reads it.
	 */
	public const MIXED_OPTION = 'waitcast_call_order_mixed';

	public const FORWARDED    = 'forwarded';
	public const RETURNED     = 'returned';
	public const DESK_SERVICE = 'desk_service';
	public const NORMAL       = 'normal';

	/**
	 * Every block, in the default order, every one enabled by default.
	 */
	public const BLOCKS = array( self::FORWARDED, self::RETURNED, self::DESK_SERVICE, self::NORMAL );

	/**
	 * The order's priority rule: priority tickets always first, or one
	 * priority ticket after `ratio` general calls of the queue that day,
	 * whatever block they came from.
	 */
	public const PRIORITY_ALWAYS = 'always';
	public const PRIORITY_RATIO  = 'ratio';
	public const RATIO_MIN       = 1;
	public const RATIO_MAX       = 20;
	public const RATIO_DEFAULT   = 2;

	/**
	 * Where a returned ticket goes back, by position: first, second, Nth, or
	 * behind every ticket waiting at the moment of the return.
	 */
	public const RETURN_FIRST  = 'first';
	public const RETURN_SECOND = 'second';
	public const RETURN_NTH    = 'nth';
	public const RETURN_END    = 'end';
	public const RETURNS       = array( self::RETURN_FIRST, self::RETURN_SECOND, self::RETURN_NTH, self::RETURN_END );
	public const NTH_MIN       = 2;
	public const NTH_MAX       = 30;
	public const NTH_DEFAULT   = 3;

	/**
	 * The most returns a ticket may be allowed, and the longest window after
	 * the absence, in minutes (0 is until the end of the day).
	 */
	public const RETURNS_MAX = 5;
	public const WINDOW_MAX  = 480;

	/**
	 * Who may call a returned ticket: any desk that serves it, or only the
	 * desk that marked it absent while that desk is open.
	 */
	public const CALLER_ANY  = 'any';
	public const CALLER_DESK = 'desk';

	/**
	 * The default order: priority always first, every block with its
	 * default settings.
	 *
	 * @return Order
	 */
	public static function defaults(): array {
		return self::sanitize( array() );
	}

	/**
	 * An order as it may be stored: the priority rule within its range, and
	 * each known block once, in the order given, the missing ones added
	 * after them with their defaults (enabled only in a list that names
	 * none), the Normal queue block enabled and last, every setting within
	 * its range.
	 *
	 * @param mixed $raw The order as stored or posted.
	 * @return Order
	 */
	public static function sanitize( mixed $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		return array(
			'priority' => self::PRIORITY_RATIO === ( $raw['priority'] ?? '' ) ? self::PRIORITY_RATIO : self::PRIORITY_ALWAYS,
			'ratio'    => self::int( $raw['ratio'] ?? null, self::RATIO_MIN, self::RATIO_MAX, self::RATIO_DEFAULT ),
			'blocks'   => self::blocks( $raw['blocks'] ?? null ),
		);
	}

	/**
	 * The block list of an order, sanitized.
	 *
	 * @param mixed $raw The blocks as stored or posted.
	 * @return list<Block>
	 */
	private static function blocks( mixed $raw ): array {
		$given = array();
		foreach ( is_array( $raw ) ? $raw : array() as $block ) {
			$id = is_array( $block ) && is_string( $block['id'] ?? null ) ? $block['id'] : '';
			if ( in_array( $id, self::BLOCKS, true ) && ! isset( $given[ $id ] ) ) {
				$given[ $id ] = $block;
			}
		}
		$empty = array() === $given;
		foreach ( self::BLOCKS as $id ) {
			if ( ! isset( $given[ $id ] ) ) {
				$given[ $id ] = array(
					'id'      => $id,
					'enabled' => $empty,
				);
			}
		}
		$normal = $given[ self::NORMAL ];
		unset( $given[ self::NORMAL ] );
		$given[ self::NORMAL ] = array( 'enabled' => true ) + $normal;

		$order = array();
		foreach ( $given as $id => $block ) {
			$order[] = self::block( $id, $block );
		}
		return $order;
	}

	/**
	 * One block's settings, each within its range.
	 *
	 * @param string               $id    The block.
	 * @param array<string, mixed> $block What was stored or posted.
	 * @return Block
	 */
	private static function block( string $id, array $block ): array {
		$clean = array(
			'id'      => $id,
			'enabled' => self::NORMAL === $id || ! empty( $block['enabled'] ),
		);
		if ( self::RETURNED === $id ) {
			$clean['position']    = in_array( $block['position'] ?? '', self::RETURNS, true ) ? (string) $block['position'] : self::RETURN_SECOND;
			$clean['nth']         = self::int( $block['nth'] ?? null, self::NTH_MIN, self::NTH_MAX, self::NTH_DEFAULT );
			$clean['max_returns'] = self::int( $block['max_returns'] ?? null, 1, self::RETURNS_MAX, 1 );
			$clean['window']      = self::int( $block['window'] ?? null, 0, self::WINDOW_MAX, 0 );
			$clean['caller']      = self::CALLER_DESK === ( $block['caller'] ?? '' ) ? self::CALLER_DESK : self::CALLER_ANY;
		}
		if ( self::NORMAL === $id ) {
			$clean['leftover'] = Locations::LEFTOVER_CARRY === ( $block['leftover'] ?? '' ) ? Locations::LEFTOVER_CARRY : Locations::LEFTOVER_DISCARD;
		}
		return $clean;
	}

	/**
	 * A whole number within a range; anything else is the default.
	 *
	 * @param mixed $value    The value.
	 * @param int   $min      The least.
	 * @param int   $max      The most.
	 * @param int   $fallback The default.
	 */
	private static function int( mixed $value, int $min, int $max, int $fallback ): int {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= $min && $value <= $max ? $value : $fallback;
	}

	/**
	 * The general order.
	 *
	 * @return Order
	 */
	public static function general(): array {
		$stored = get_option( self::OPTION, null );
		return is_array( $stored ) ? self::sanitize( $stored ) : self::defaults();
	}

	/**
	 * Store the general order. Every location that inherits it follows at
	 * once.
	 *
	 * @param array<mixed> $order The order.
	 */
	public static function saveGeneral( array $order ): void {
		update_option( self::OPTION, self::sanitize( $order ), true );
	}

	/**
	 * A location's own order, or null when it inherits the general one.
	 *
	 * @param int $location Location id.
	 * @return Order|null
	 */
	public static function own( int $location ): ?array {
		$row = Locations::find( $location );
		$raw = null === $row ? null : ( $row['call_order'] ?? null );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? self::sanitize( $decoded ) : null;
	}

	/**
	 * Give a location its own order, or null to inherit the general one.
	 *
	 * @param int               $location Location id.
	 * @param array<mixed>|null $order    The order.
	 * @return bool Whether it was stored.
	 */
	public static function saveOwn( int $location, ?array $order ): bool {
		return Locations::setCallOrder( $location, null === $order ? null : (string) wp_json_encode( self::sanitize( $order ) ) );
	}

	/**
	 * The blocks a location's desks walk, in order, by id: its own order or
	 * the general one, the removed blocks left out, and Returned left out
	 * where the location does not let operators mark absent.
	 *
	 * @param int $location Location id.
	 * @return array<string, Block>
	 */
	public static function forLocation( int $location ): array {
		$order    = self::own( $location ) ?? self::general();
		$row      = Locations::find( $location );
		$absences = null !== $row && ! empty( $row['absent_marking'] );
		$blocks   = array();
		foreach ( $order['blocks'] as $block ) {
			if ( $block['enabled'] && ( self::RETURNED !== $block['id'] || $absences ) ) {
				$blocks[ $block['id'] ] = $block;
			}
		}
		return $blocks;
	}

	/**
	 * A location's priority rule: its own order's, or the general one's.
	 *
	 * @param int $location Location id.
	 * @return Rule
	 */
	public static function rule( int $location ): array {
		$order = self::own( $location ) ?? self::general();
		return array(
			'priority' => $order['priority'],
			'ratio'    => $order['ratio'],
		);
	}

	/**
	 * Whether a rule calls a general ticket now rather than a priority one,
	 * when both wait: under `ratio`, while fewer than N general calls were
	 * made since the queue's last priority call.
	 *
	 * @param array $rule    The rule.
	 * @param int   $general General calls since the last priority call.
	 * @phpstan-param Rule $rule
	 */
	public static function prefersGeneral( array $rule, int $general ): bool {
		return self::PRIORITY_RATIO === $rule['priority'] && $general < $rule['ratio'];
	}

	/**
	 * A location's Returned block, or null where tickets do not return.
	 *
	 * @param int $location Location id.
	 * @return Block|null
	 */
	public static function returned( int $location ): ?array {
		return self::forLocation( $location )[ self::RETURNED ] ?? null;
	}

	/**
	 * What closing a location's day does with the tickets still waiting, by
	 * default: the Normal queue block's setting.
	 *
	 * @param int $location Location id.
	 */
	public static function leftover( int $location ): string {
		return (string) ( self::forLocation( $location )[ self::NORMAL ]['leftover'] ?? Locations::LEFTOVER_DISCARD );
	}

	/**
	 * The locations whose queues disagreed when the order moved off them.
	 *
	 * @return list<int>
	 */
	public static function mixed(): array {
		$stored = get_option( self::MIXED_OPTION, array() );
		return array_values( array_filter( array_map( 'intval', is_array( $stored ) ? $stored : array() ) ) );
	}

	/**
	 * Record the locations whose queues disagreed.
	 *
	 * @param array $locations Location ids.
	 * @phpstan-param list<int> $locations
	 */
	public static function recordMixed( array $locations ): void {
		update_option( self::MIXED_OPTION, array_values( array_unique( array_map( 'intval', $locations ) ) ), false );
	}
}
