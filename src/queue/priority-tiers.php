<?php
/**
 * The priority levels.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Queue;

use WaitCast\Model\Desks;
use WP_Error;

/**
 * Priority service split into ordered levels (#502): when the call order
 * makes a priority call, the highest level with someone waiting is called,
 * and a lower level only once every level above it is empty. The rule that
 * decides priority or general (always first, or one every N) is unchanged and
 * counts every level together ({@see CallOrder}).
 *
 * The levels are one list for the whole install, in the autoloaded
 * `waitcast_priority_tiers` option, in calling order. Each has a stable `id`
 * (`t1`, `t2`…, stored on its tickets' `tier` column), the `name` the issuer
 * shows, one `letter` (A–Z) that opens its tickets' codes (`SA001`), an issuer
 * colour from {@see self::COLORS}, the `groups` it serves from
 * {@see self::groups()} (each group in one level only) and the `text` the
 * issuer explains it with. While the option was never saved,
 * {@see self::defaults()} answers: aged 80 or over first, then every other
 * priority group, the order of Lei 13.466/2017.
 *
 * A ticket's letters and its place depend on its level, so the letter, the
 * order and the removal of a level are locked while any desk is open or any
 * ticket is pending, today's or one carried to a later day
 * ({@see self::lock()}). The rest is a label and may change any time.
 *
 * Every read and every write goes through {@see self::sanitize()}.
 *
 * @phpstan-type Tier array{id: string, name: string, letter: string, color: string, groups: list<string>, text: string}
 * @phpstan-type Lock array{desks: int, tickets: int}
 */
final class PriorityTiers {

	/**
	 * The levels, autoloaded: every issue and every call reads them.
	 */
	public const OPTION = 'waitcast_priority_tiers';

	/**
	 * The most levels, and the longest name and text kept.
	 */
	public const MAX      = 5;
	public const NAME_MAX = 60;
	public const TEXT_MAX = 300;

	/**
	 * The issuer colours a level may take, slug => colour. The slug names
	 * the class the issuer paints the level's card with, so it never renames.
	 */
	public const COLORS = array(
		'gold'   => '#b7791f',
		'red'    => '#b42318',
		'orange' => '#c2410c',
		'purple' => '#7e22ce',
		'blue'   => '#1d4ed8',
		'teal'   => '#0f766e',
		'green'  => '#15803d',
		'pink'   => '#be185d',
	);

	public const DEFAULT_COLOR = 'gold';

	/**
	 * The priority groups a level may serve, id => icon of the registry. The
	 * id is stored, so it never renames; the order is the issuer's.
	 */
	public const GROUPS = array(
		'elderly-80'    => 'elderly',
		'elderly'       => 'elderly',
		'disability'    => 'priority',
		'autism'        => 'autism',
		'pregnant'      => 'pregnant',
		'lap-child'     => 'lap-child',
		'breastfeeding' => 'breastfeeding',
		'obese'         => 'obese',
		'blood-donor'   => 'blood-donor',
	);

	/**
	 * Each group's name, as a person reads it, in the order of {@see GROUPS}.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'elderly-80'    => __( 'Aged 80 or over', 'waitcast' ),
			'elderly'       => __( 'Aged 60 or over', 'waitcast' ),
			'disability'    => __( 'Disability or reduced mobility', 'waitcast' ),
			'autism'        => __( 'Autism spectrum disorder', 'waitcast' ),
			'pregnant'      => __( 'Pregnant people', 'waitcast' ),
			'lap-child'     => __( 'With a child in their arms', 'waitcast' ),
			'breastfeeding' => __( 'Breastfeeding', 'waitcast' ),
			'obese'         => __( 'Obesity', 'waitcast' ),
			'blood-donor'   => __( 'Blood donors', 'waitcast' ),
		);
	}

	/**
	 * Each colour's name, as a person reads it.
	 *
	 * @return array<string, string>
	 */
	public static function colorNames(): array {
		return array(
			'gold'   => __( 'Gold', 'waitcast' ),
			'red'    => __( 'Red', 'waitcast' ),
			'orange' => __( 'Orange', 'waitcast' ),
			'purple' => __( 'Purple', 'waitcast' ),
			'blue'   => __( 'Blue', 'waitcast' ),
			'teal'   => __( 'Teal', 'waitcast' ),
			'green'  => __( 'Green', 'waitcast' ),
			'pink'   => __( 'Pink', 'waitcast' ),
		);
	}

	/**
	 * The levels of an install that never saved them.
	 *
	 * @return list<Tier>
	 */
	public static function defaults(): array {
		return array(
			array(
				'id'     => 't1',
				'name'   => __( 'Priority 80+', 'waitcast' ),
				'letter' => 'S',
				'color'  => 'red',
				'groups' => array( 'elderly-80' ),
				'text'   => __( 'People aged 80 or over, served before the other priority groups.', 'waitcast' ),
			),
			array(
				'id'     => 't2',
				'name'   => __( 'Priority service', 'waitcast' ),
				'letter' => 'P',
				'color'  => self::DEFAULT_COLOR,
				'groups' => array( 'elderly', 'disability', 'autism', 'pregnant', 'lap-child', 'breastfeeding', 'obese', 'blood-donor' ),
				'text'   => __( 'People aged 60 or over, with a disability and/or reduced mobility, with autism spectrum disorder, pregnant people, with a child in their arms or breastfeeding, with obesity, and blood donors.', 'waitcast' ),
			),
		);
	}

	/**
	 * The levels, in calling order.
	 *
	 * @return list<Tier>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, null );
		return is_array( $stored ) ? self::sanitize( $stored ) : self::defaults();
	}

	/**
	 * Store the levels.
	 *
	 * @param array<mixed> $tiers The levels.
	 */
	public static function save( array $tiers ): void {
		update_option( self::OPTION, self::sanitize( $tiers ), true );
	}

	/**
	 * The level ids, in calling order.
	 *
	 * @return list<string>
	 */
	public static function ids(): array {
		return array_column( self::all(), 'id' );
	}

	/**
	 * One level by id, or null.
	 *
	 * @param string $id Level id.
	 * @return Tier|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all() as $tier ) {
			if ( $tier['id'] === $id ) {
				return $tier;
			}
		}
		return null;
	}

	/**
	 * The last level: where a priority ticket that names none goes, a
	 * booking's among them, because it is the most general one.
	 *
	 * @return Tier
	 */
	public static function last(): array {
		$all = self::all();
		return $all[ count( $all ) - 1 ];
	}

	/**
	 * The level a priority ticket takes: the one named, when it exists, or
	 * the last.
	 *
	 * @param string $id The level asked for, or ''.
	 * @return Tier
	 */
	public static function resolve( string $id ): array {
		return ( '' === $id ? null : self::find( $id ) ) ?? self::last();
	}

	/**
	 * The one mark a level wears on the console and the panel: "80+" for a
	 * level that holds the people aged 80 or over alone, '' for every other
	 * level, which then wears the priority icon. Never both: a ticket shows
	 * one mark, in its level's colour, and the level's name is what a screen
	 * reader says.
	 *
	 * @param array $tier The level.
	 * @phpstan-param Tier $tier
	 * @return string The mark's text, or ''.
	 */
	public static function mark( array $tier ): string {
		return array( 'elderly-80' ) === $tier['groups'] ? '80+' : '';
	}

	/**
	 * Levels as they may be stored: at most {@see MAX}, each id `t<n>` once,
	 * a name (a missing one becomes the default name), a letter A–Z not used
	 * by an earlier level (a clash or a missing one takes the first free
	 * letter), a colour of {@see COLORS}, groups of {@see GROUPS} that no
	 * earlier level took, and the text. An empty list is the defaults.
	 *
	 * @param mixed $raw The levels as stored or posted.
	 * @return list<Tier>
	 */
	public static function sanitize( mixed $raw ): array {
		$out     = array();
		$ids     = array();
		$letters = array();
		$taken   = array();
		foreach ( is_array( $raw ) ? $raw : array() as $tier ) {
			if ( ! is_array( $tier ) || count( $out ) >= self::MAX ) {
				continue;
			}
			$id = is_string( $tier['id'] ?? null ) ? $tier['id'] : '';
			if ( 1 !== preg_match( '/^t[1-9]\d{0,3}$/', $id ) || isset( $ids[ $id ] ) ) {
				continue;
			}
			$letter = is_string( $tier['letter'] ?? null ) ? strtoupper( $tier['letter'] ) : '';
			if ( 1 !== preg_match( '/^[A-Z]$/', $letter ) || isset( $letters[ $letter ] ) ) {
				$letter = self::freeLetter( $letters );
			}
			$groups = array();
			foreach ( is_array( $tier['groups'] ?? null ) ? $tier['groups'] : array() as $group ) {
				if ( is_string( $group ) && isset( self::GROUPS[ $group ] ) && ! isset( $taken[ $group ] ) ) {
					$groups[]        = $group;
					$taken[ $group ] = true;
				}
			}
			$name               = self::clip( sanitize_text_field( is_string( $tier['name'] ?? null ) ? $tier['name'] : '' ), self::NAME_MAX );
			$out[]              = array(
				'id'     => $id,
				'name'   => '' === $name ? __( 'Priority service', 'waitcast' ) : $name,
				'letter' => $letter,
				'color'  => is_string( $tier['color'] ?? null ) && isset( self::COLORS[ $tier['color'] ] ) ? $tier['color'] : self::DEFAULT_COLOR,
				'groups' => self::ordered( $groups ),
				'text'   => self::clip( sanitize_textarea_field( is_string( $tier['text'] ?? null ) ? $tier['text'] : '' ), self::TEXT_MAX ),
			);
			$ids[ $id ]         = true;
			$letters[ $letter ] = true;
		}
		return array() === $out ? self::defaults() : $out;
	}

	/**
	 * Groups in the order of {@see GROUPS}.
	 *
	 * @param string[] $groups Group ids.
	 * @phpstan-param list<string> $groups
	 * @return list<string>
	 */
	private static function ordered( array $groups ): array {
		return array_values( array_intersect( array_keys( self::GROUPS ), $groups ) );
	}

	/**
	 * A text cut to a length, in characters.
	 *
	 * @param string $text The text.
	 * @param int    $max  The most characters.
	 */
	private static function clip( string $text, int $max ): string {
		return mb_substr( trim( $text ), 0, $max );
	}

	/**
	 * The first letter not taken, from the end of the alphabet, so it rarely
	 * meets a service's letter.
	 *
	 * @param array<string, true> $taken Letters taken.
	 */
	private static function freeLetter( array $taken ): string {
		foreach ( array_reverse( range( 'A', 'Z' ) ) as $letter ) {
			if ( ! isset( $taken[ $letter ] ) ) {
				return $letter;
			}
		}
		return 'Z';
	}

	/**
	 * What keeps the letters, the order and the removal of levels locked:
	 * the desks open and the tickets pending (waiting or being served, on
	 * any day, so a ticket carried to a later day counts), in one location or
	 * in all. Nothing locks when both are 0.
	 *
	 * @param int|null $location One location, or null for every one.
	 * @return Lock
	 */
	public static function lock( ?int $location = null ): array {
		$desks = 0;
		foreach ( Desks::where( null === $location ? array() : array( 'location_id' => $location ) ) as $desk ) {
			if ( ! empty( $desk['is_open'] ) ) {
				++$desks;
			}
		}
		return array(
			'desks'   => $desks,
			'tickets' => Tickets::pending( $location ),
		);
	}

	/**
	 * Why a lock holds, in words, for the card it locks.
	 *
	 * @param array{desks: int, tickets: int} $lock From {@see lock()}.
	 */
	public static function lockReason( array $lock ): string {
		return sprintf(
			/* translators: 1: open desks, 2: pending tickets. */
			__( 'Locked: %1$d desks open and %2$d tickets pending (waiting, called or carried to the next day). It unlocks once every desk is closed and no ticket is pending.', 'waitcast' ),
			$lock['desks'],
			$lock['tickets']
		);
	}

	/**
	 * Whether a lock holds.
	 *
	 * @param array $lock What {@see self::lock()} answered.
	 * @phpstan-param Lock $lock
	 */
	public static function locked( array $lock ): bool {
		return $lock['desks'] > 0 || $lock['tickets'] > 0;
	}

	/**
	 * The levels a post makes of the stored ones: each level's name, colour,
	 * groups and text as posted; its letter as posted unless the lock holds
	 * or the letter is not free; the levels in the posted order unless the
	 * lock holds; then the operation (`tier-up:<id>`, `tier-down:<id>`,
	 * `tier-remove:<id>`, `tier-add`), a move or a removal refused under the
	 * lock, a removal refused for the last level left, an addition refused at
	 * {@see MAX}.
	 *
	 * @param array                $stored The stored levels.
	 * @param array<string, mixed> $post   The post.
	 * @param bool                 $locked Whether the lock holds.
	 * @phpstan-param list<Tier> $stored
	 * @return array{tiers: list<Tier>, done: string, tier: string, kept: bool, refused: bool}
	 */
	public static function compose( array $stored, array $post, bool $locked ): array {
		$posted  = is_array( $post['tiers'] ?? null ) ? $post['tiers'] : array();
		$kept    = false;
		$refused = false;
		$tiers   = array();
		foreach ( $stored as $tier ) {
			$input = is_array( $posted[ $tier['id'] ] ?? null ) ? $posted[ $tier['id'] ] : null;
			if ( null !== $input ) {
				foreach ( array( 'name', 'color', 'text' ) as $field ) {
					if ( is_string( $input[ $field ] ?? null ) ) {
						$tier[ $field ] = $input[ $field ];
					}
				}
				$tier['groups'] = array_values( array_filter( is_array( $input['groups'] ?? null ) ? $input['groups'] : array(), 'is_string' ) );
				$letter         = is_string( $input['letter'] ?? null ) ? strtoupper( trim( $input['letter'] ) ) : $tier['letter'];
				if ( $letter !== $tier['letter'] ) {
					if ( $locked ) {
						$refused = true;
					} elseif ( 1 === preg_match( '/^[A-Z]$/', $letter ) ) {
						$tier['letter'] = $letter;
					} else {
						$kept = true;
					}
				}
			}
			$tiers[ $tier['id'] ] = $tier;
		}

		$list = array_keys( $tiers );
		if ( is_array( $post['tier_order'] ?? null ) ) {
			$posted_order = array();
			foreach ( $post['tier_order'] as $id ) {
				if ( is_string( $id ) && isset( $tiers[ $id ] ) && ! in_array( $id, $posted_order, true ) ) {
					$posted_order[] = $id;
				}
			}
			if ( count( $posted_order ) === count( $list ) && $posted_order !== $list ) {
				if ( $locked ) {
					$refused = true;
				} else {
					$list = $posted_order;
				}
			}
		}

		$operation         = is_string( $post['op'] ?? null ) ? $post['op'] : '';
		[ $verb, $target ] = array_pad( explode( ':', $operation, 2 ), 2, '' );
		$at                = array_search( $target, $list, true );
		$done              = '';
		$moves             = in_array( $verb, array( 'tier-up', 'tier-down', 'tier-remove' ), true ) && is_int( $at );
		if ( $moves && $locked ) {
			$refused = true;
		} elseif ( 'tier-up' === $verb && is_int( $at ) && $at > 0 ) {
			[ $list[ $at - 1 ], $list[ $at ] ] = array( $list[ $at ], $list[ $at - 1 ] );
			$done                              = 'tier-moved';
		} elseif ( 'tier-down' === $verb && is_int( $at ) && $at < count( $list ) - 1 ) {
			[ $list[ $at + 1 ], $list[ $at ] ] = array( $list[ $at ], $list[ $at + 1 ] );
			$done                              = 'tier-moved';
		} elseif ( 'tier-remove' === $verb && is_int( $at ) && count( $list ) > 1 ) {
			array_splice( $list, $at, 1 );
			$done = 'tier-removed';
		} elseif ( 'tier-add' === $verb && count( $list ) < self::MAX ) {
			$tier                 = self::fresh( array_values( $tiers ) );
			$tiers[ $tier['id'] ] = $tier;
			$list[]               = $tier['id'];
			$target               = $tier['id'];
			$done                 = 'tier-added';
		}

		$ordered = array();
		foreach ( $list as $id ) {
			$ordered[] = $tiers[ $id ];
		}
		$clean = self::sanitize( $ordered );
		foreach ( $clean as $index => $tier ) {
			$before = $ordered[ $index ] ?? null;
			if ( null !== $before && ( $before['letter'] !== $tier['letter'] || $before['groups'] !== $tier['groups'] ) ) {
				$kept = true;
			}
		}
		return array(
			'tiers'   => $clean,
			'done'    => $done,
			'tier'    => '' === $done ? '' : $target,
			'kept'    => $kept,
			'refused' => $refused,
		);
	}

	/**
	 * A new level after the others: the next id, the first free letter, no
	 * group, the default colour.
	 *
	 * @param array $tiers The levels already there.
	 * @phpstan-param list<Tier> $tiers
	 * @return Tier
	 */
	private static function fresh( array $tiers ): array {
		$next    = 1;
		$letters = array();
		foreach ( $tiers as $tier ) {
			$next                       = max( $next, (int) substr( $tier['id'], 1 ) + 1 );
			$letters[ $tier['letter'] ] = true;
		}
		return array(
			'id'     => 't' . $next,
			'name'   => __( 'New priority level', 'waitcast' ),
			'letter' => self::freeLetter( $letters ),
			'color'  => self::DEFAULT_COLOR,
			'groups' => array(),
			'text'   => '',
		);
	}

	/**
	 * The refusal of a level a request names that does not exist (#503), or
	 * null. '' names none, so the ticket takes the last level; an id that
	 * was never a level, or no longer is, is refused rather than quietly
	 * filed under another level.
	 *
	 * @param string $id The level the request names, or ''.
	 */
	public static function refuses( string $id ): ?WP_Error {
		if ( '' === $id || null !== self::find( $id ) ) {
			return null;
		}
		return new WP_Error( 'waitcast_tier_unknown', __( 'This priority level is not available.', 'waitcast' ), array( 'status' => 400 ) );
	}

	/**
	 * What a device shows of the levels, in calling order: no letter, which
	 * only the code carries.
	 *
	 * @return list<array{id: string, name: string, color: string, groups: list<string>, text: string}>
	 */
	public static function shown(): array {
		$out = array();
		foreach ( self::all() as $tier ) {
			$out[] = array(
				'id'     => $tier['id'],
				'name'   => $tier['name'],
				'color'  => $tier['color'],
				'groups' => $tier['groups'],
				'text'   => $tier['text'],
			);
		}
		return $out;
	}

	/**
	 * Where a level ranks in a list of level ids: its index, the last place
	 * for '' or an id no longer listed, so a ticket whose level is gone
	 * waits with the most general one.
	 *
	 * @param array  $ids  Level ids, in calling order.
	 * @param string $tier The ticket's level.
	 * @phpstan-param list<string> $ids
	 */
	public static function rank( array $ids, string $tier ): int {
		$at = array_search( $tier, $ids, true );
		return is_int( $at ) ? $at : max( 0, count( $ids ) - 1 );
	}
}
