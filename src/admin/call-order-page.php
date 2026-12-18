<?php
/**
 * WaitCast → Settings → Priorities and order.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Admin;

use WaitCast\Access\Roles;
use WaitCast\Model\Desks;
use WaitCast\Model\LocationDay;
use WaitCast\Model\Locations;
use WaitCast\Plugin;
use WaitCast\Queue\CallOrder;
use WaitCast\Queue\Codes;
use WaitCast\Queue\PriorityTiers;
use WaitCast\Queue\CallSequence;
use WaitCast\Queue\Tickets;

/**
 * The general call order (#366, phase 2 of #364): the priority rule, the
 * blocks in order with their settings, the blocks taken out, a simulation of
 * what a desk would call next, and the locations that keep an order of their
 * own. The stored shape and every rule about it are {@see CallOrder}'s.
 *
 * Printed on the server with no script, in the post-back pattern of
 * {@see LocationsPage}: one form holds the rule and every block, and each
 * ↑ / ↓, Remove and Add to order is a submit button of that form, so a move
 * saves at once together with whatever was typed, and nothing typed is lost.
 * {@see self::process()} checks {@see Roles::MANAGE_LOCATIONS} and the
 * screen's nonce first. The capability is the one that used to edit these
 * settings on a location's queues and General tab before #365 moved them
 * here, so a Manager keeps the work although the section sits under Settings.
 *
 * The simulation reads only: it walks {@see CallSequence} in memory, takes
 * each pick out of that copy, and reads the picked tickets' codes.
 *
 * @phpstan-import-type Order from CallOrder
 * @phpstan-import-type Block from CallOrder
 */
final class CallOrderPage {

	public const CAPABILITY = Roles::MANAGE_LOCATIONS;

	/**
	 * The nonce action of the screen's form.
	 */
	public const NONCE = 'waitcast_call_order';

	/**
	 * How many calls the simulation plays forward.
	 */
	public const SIMULATE = 5;

	/**
	 * Each block's own fields, as the form posts them.
	 */
	public const FIELDS = array(
		CallOrder::RETURNED => array( 'position', 'nth', 'max_returns', 'window', 'caller' ),
		CallOrder::NORMAL   => array( 'leftover' ),
	);

	/**
	 * The posted operations: a move, a removal or an addition names its block.
	 */
	public const OPERATIONS = array( 'save', 'up', 'down', 'remove', 'add' );

	/**
	 * The `waitcast_action` of a location's call order form on its General
	 * tab (#367), handled by {@see self::saveLocation()}.
	 */
	public const LOCATION_ACTION = 'save_call_order';

	/**
	 * Handle a posted form: redirect on success.
	 */
	public static function handle(): void {
		if ( 'POST' !== sanitize_text_field( wp_unslash( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) ) {
			return;
		}
		$redirect = self::process( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- process() checks the capability and the nonce before anything else.
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Save the posted order. The capability and the nonce are checked first;
	 * a failure of either ends the request.
	 *
	 * @param array<string, mixed> $post The unslashed post.
	 * @return string Where to go.
	 */
	public static function process( array $post ): string {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change the call order.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE );

		$composed = self::compose( CallOrder::general(), $post );
		CallOrder::saveGeneral( $composed['order'] );
		// The levels share the form: their own operations win the notice.
		$tiers = PriorityTiers::compose( PriorityTiers::all(), $post, PriorityTiers::locked( PriorityTiers::lock() ) );
		PriorityTiers::save( $tiers['tiers'] );

		$args = array( 'done' => '' === $tiers['done'] ? $composed['done'] : $tiers['done'] );
		if ( $composed['kept'] || $tiers['kept'] ) {
			$args['kept'] = 1;
		}
		if ( $tiers['refused'] ) {
			$args['refused'] = 1;
		}
		$url = Menu::url( Menu::CALL_ORDER, $args );
		if ( '' !== $tiers['tier'] ) {
			return $url . '#waitcast-tier-' . $tiers['tier'];
		}
		return '' === $composed['block'] ? $url : $url . '#waitcast-block-' . $composed['block'];
	}

	/**
	 * The order a post makes of the stored one: the rule and each block's
	 * settings as posted, a value out of range keeping the stored one; the
	 * blocks in the posted order, with the operation applied. A block not
	 * posted keeps its settings, which is how a removed block keeps them for
	 * Add to order. The Normal queue block never moves or leaves: it is
	 * never part of the posted list, and {@see CallOrder::sanitize()} keeps it
	 * enabled and last whatever is posted.
	 *
	 * @param array                $stored The stored order.
	 * @param array<string, mixed> $post   The post.
	 * @phpstan-param Order $stored
	 * @return array{order: Order, done: string, block: string, kept: bool}
	 */
	public static function compose( array $stored, array $post ): array {
		$kept  = false;
		$order = $stored;

		$priority = self::text( $post['priority'] ?? null );
		if ( null !== $priority ) {
			if ( in_array( $priority, array( CallOrder::PRIORITY_ALWAYS, CallOrder::PRIORITY_RATIO ), true ) ) {
				$order['priority'] = $priority;
			} else {
				$kept = true;
			}
		}
		$ratio = self::text( $post['ratio'] ?? null );
		if ( null !== $ratio ) {
			$clean = CallOrder::sanitize( array( 'ratio' => $ratio ) )['ratio'];
			if ( (string) $clean === $ratio ) {
				$order['ratio'] = $clean;
			} else {
				$kept = true;
			}
		}

		$posted = is_array( $post['blocks'] ?? null ) ? $post['blocks'] : array();
		$blocks = array();
		foreach ( $stored['blocks'] as $block ) {
			$input = is_array( $posted[ $block['id'] ] ?? null ) ? $posted[ $block['id'] ] : array();
			foreach ( self::FIELDS[ $block['id'] ] ?? array() as $field ) {
				$value = self::text( $input[ $field ] ?? null );
				if ( null === $value ) {
					continue;
				}
				$candidate           = $block;
				$candidate[ $field ] = $value;
				$clean               = self::cleanBlock( $candidate );
				if ( (string) ( $clean[ $field ] ?? '' ) === $value ) {
					$block = $clean;
				} else {
					$kept = true;
				}
			}
			$blocks[ $block['id'] ] = $block;
		}

		$list = array();
		if ( is_array( $post['order'] ?? null ) ) {
			foreach ( $post['order'] as $id ) {
				if ( is_string( $id ) && isset( $blocks[ $id ] ) && CallOrder::NORMAL !== $id && ! in_array( $id, $list, true ) ) {
					$list[] = $id;
				}
			}
		} else {
			foreach ( $stored['blocks'] as $block ) {
				if ( $block['enabled'] && CallOrder::NORMAL !== $block['id'] ) {
					$list[] = $block['id'];
				}
			}
		}

		$operation         = self::text( $post['op'] ?? null ) ?? 'save';
		[ $verb, $target ] = array_pad( explode( ':', $operation, 2 ), 2, '' );
		$verb              = in_array( $verb, self::OPERATIONS, true ) ? $verb : 'save';
		$movable           = isset( $blocks[ $target ] ) && CallOrder::NORMAL !== $target;
		$at                = array_search( $target, $list, true );
		$done              = 'saved';
		if ( 'up' === $verb && is_int( $at ) && $at > 0 ) {
			[ $list[ $at - 1 ], $list[ $at ] ] = array( $list[ $at ], $list[ $at - 1 ] );
			$done                              = 'moved';
		} elseif ( 'down' === $verb && is_int( $at ) && $at < count( $list ) - 1 ) {
			[ $list[ $at + 1 ], $list[ $at ] ] = array( $list[ $at ], $list[ $at + 1 ] );
			$done                              = 'moved';
		} elseif ( 'remove' === $verb && is_int( $at ) && $movable ) {
			array_splice( $list, $at, 1 );
			$done = 'removed';
		} elseif ( 'add' === $verb && false === $at && $movable ) {
			$list[] = $target;
			$done   = 'added';
		}

		$ordered = array();
		foreach ( $list as $id ) {
			$ordered[] = array( 'enabled' => true ) + $blocks[ $id ];
		}
		foreach ( $blocks as $id => $block ) {
			if ( CallOrder::NORMAL !== $id && ! in_array( $id, $list, true ) ) {
				$ordered[] = array( 'enabled' => false ) + $block;
			}
		}
		$ordered[]       = $blocks[ CallOrder::NORMAL ];
		$order['blocks'] = $ordered;

		return array(
			'order' => CallOrder::sanitize( $order ),
			'done'  => $done,
			'block' => 'saved' === $done ? '' : $target,
			'kept'  => $kept,
		);
	}

	/**
	 * One block with its settings as {@see CallOrder::sanitize()} keeps them.
	 *
	 * @param array<string, mixed> $block The block, with its `id`.
	 * @return array<string, mixed>
	 */
	private static function cleanBlock( array $block ): array {
		foreach ( CallOrder::sanitize( array( 'blocks' => array( $block ) ) )['blocks'] as $clean ) {
			if ( $clean['id'] === $block['id'] ) {
				return $clean;
			}
		}
		return $block;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to change the call order.', 'waitcast' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the message of a redirect and the desk to simulate; nothing is written.
		$done    = sanitize_key( (string) wp_unslash( $_GET['done'] ?? '' ) );
		$kept    = ! empty( $_GET['kept'] );
		$refused = ! empty( $_GET['refused'] );
		$desk    = LocationsPage::int( sanitize_key( (string) wp_unslash( $_GET['desk'] ?? '' ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$notice       = self::notice( $done );
		$errors       = $kept ? array( 'form' => __( 'A value out of its range kept its saved setting. Check the order below.', 'waitcast' ) ) : array();
		$tier_refused = ! $refused ? '' : __( 'A level\'s letter, order or removal kept its saved setting: they are locked while a desk is open or a ticket is pending.', 'waitcast' );
		$tiers        = PriorityTiers::all();
		$tier_lock    = PriorityTiers::lock();
		$order        = CallOrder::general();
		$labels       = self::labels();
		$warnings     = self::warnings( $order, null );
		$summary      = self::summary( $order );
		$strip        = self::strip( $order );
		$desks        = self::desks();
		$simulated    = $desk > 0 ? self::simulate( $desk, time() ) : null;
		$own          = self::ownOrders();
		$mixed        = self::mixedLocations();
		require Plugin::dir() . 'templates/admin/call-order.php';
	}

	/**
	 * Each block's name, by id.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			CallOrder::FORWARDED    => _x( 'Forwarded', 'call order block', 'waitcast' ),
			CallOrder::RETURNED     => _x( 'Returned', 'call order block', 'waitcast' ),
			CallOrder::DESK_SERVICE => _x( 'Desk\'s service', 'call order block', 'waitcast' ),
			CallOrder::NORMAL       => _x( 'Normal queue', 'call order block', 'waitcast' ),
		);
	}

	/**
	 * What each block offers, by id.
	 *
	 * @return array<string, string>
	 */
	public static function descriptions(): array {
		return array(
			CallOrder::FORWARDED    => __( 'Tickets forwarded to the queue from another service.', 'waitcast' ),
			CallOrder::RETURNED     => __( 'Absent tickets returned to the queue, once their place has come.', 'waitcast' ),
			CallOrder::DESK_SERVICE => __( 'Tickets of the service the desk prefers.', 'waitcast' ),
			CallOrder::NORMAL       => __( 'Every ticket waiting, by its issue. Always last, so no ticket is stranded.', 'waitcast' ),
		);
	}

	/**
	 * Each block's icon, by id.
	 *
	 * @return array<string, string>
	 */
	public static function icons(): array {
		return array(
			CallOrder::FORWARDED    => 'send',
			CallOrder::RETURNED     => 'restore',
			CallOrder::DESK_SERVICE => 'user-call',
			CallOrder::NORMAL       => 'users',
		);
	}

	/**
	 * Names as one list in a sentence ("A, B and C"), joined by WaitCast's
	 * own translated words (#566): `wp_sprintf( '%l' )` takes them from
	 * WordPress's core catalogue, which a site without its language pack
	 * lacks, so the list stayed in English inside a translated sentence.
	 *
	 * @param array $names The names, in order.
	 * @phpstan-param list<string> $names
	 */
	public static function listOf( array $names ): string {
		$last = array_pop( $names );
		if ( null === $last ) {
			return '';
		}
		if ( array() === $names ) {
			return $last;
		}
		return sprintf(
			/* translators: 1: the names before the last, separated by commas, 2: the last name. */
			__( '%1$s and %2$s', 'waitcast' ),
			implode( ', ', $names ),
			$last
		);
	}

	/**
	 * The order in one sentence.
	 *
	 * @param array $order The order.
	 * @phpstan-param Order $order
	 */
	public static function summary( array $order ): string {
		$labels = self::labels();
		$names  = array();
		foreach ( $order['blocks'] as $block ) {
			if ( $block['enabled'] ) {
				$names[] = $labels[ $block['id'] ];
			}
		}
		$list = self::listOf( $names );
		if ( CallOrder::PRIORITY_RATIO === $order['priority'] ) {
			return sprintf(
				/* translators: 1: how many general calls come between two priority ones, 2: the blocks in order, as a list. */
				_n(
					'One priority ticket after every %1$d general call, and each desk takes them from %2$s, in this order.',
					'One priority ticket after every %1$d general calls, and each desk takes them from %2$s, in this order.',
					$order['ratio'],
					'waitcast'
				),
				$order['ratio'],
				$list
			);
		}
		return sprintf(
			/* translators: %s: the blocks in order, as a list. */
			__( 'Priority tickets first, and each desk takes them from %s, in this order.', 'waitcast' ),
			$list
		);
	}

	/**
	 * What the priority rule looks like when both kinds wait: P for a
	 * priority call, G for a general one, `…` for calls left out. Under a
	 * ratio a queue starts its day with general calls, because its count of
	 * general calls since the last priority one starts at 0
	 * ({@see CallOrder::prefersGeneral()}).
	 *
	 * @param array $order The order.
	 * @phpstan-param Order $order
	 * @return list<string>
	 */
	public static function strip( array $order ): array {
		if ( CallOrder::PRIORITY_RATIO !== $order['priority'] ) {
			return array( 'P', 'P', 'P', '…', 'G', 'G' );
		}
		$ratio = $order['ratio'];
		$cycle = $ratio <= 4 ? array_fill( 0, $ratio, 'G' ) : array( 'G', 'G', '…', 'G' );
		return array_merge( $cycle, array( 'P' ), $cycle, array( 'P' ) );
	}

	/**
	 * A block's settings in short, for its collapsed card.
	 *
	 * @param array $block The block.
	 * @phpstan-param Block $block
	 * @return list<string>
	 */
	public static function chips( array $block ): array {
		if ( CallOrder::RETURNED === $block['id'] ) {
			$window = (int) ( $block['window'] ?? 0 );
			$max    = (int) ( $block['max_returns'] ?? 1 );
			return array(
				self::position( $block ),
				/* translators: %d: how many times a ticket may return. */
				sprintf( _n( 'Up to %d return', 'Up to %d returns', $max, 'waitcast' ), $max ),
				0 === $window
					? __( 'Until the end of the day', 'waitcast' )
					/* translators: %d: minutes after the absence. */
					: sprintf( _n( 'Within %d minute', 'Within %d minutes', $window, 'waitcast' ), $window ),
				CallOrder::CALLER_DESK === ( $block['caller'] ?? '' ) ? __( 'Only the desk that marked it absent', 'waitcast' ) : __( 'Any desk', 'waitcast' ),
			);
		}
		if ( CallOrder::NORMAL === $block['id'] ) {
			return array(
				__( 'Always last', 'waitcast' ),
				Locations::LEFTOVER_CARRY === ( $block['leftover'] ?? '' ) ? __( 'Left at the end of the day: carried to the next day', 'waitcast' ) : __( 'Left at the end of the day: marked unattended', 'waitcast' ),
			);
		}
		return array();
	}

	/**
	 * Where a returned ticket goes back, in words.
	 *
	 * @param array $block The Returned block.
	 * @phpstan-param Block $block
	 */
	public static function position( array $block ): string {
		return match ( $block['position'] ?? CallOrder::RETURN_SECOND ) {
			CallOrder::RETURN_FIRST => __( 'Goes back 1st', 'waitcast' ),
			CallOrder::RETURN_NTH   => sprintf(
				/* translators: %d: the position in the queue. */
				__( 'Goes back in position %d', 'waitcast' ),
				(int) ( $block['nth'] ?? CallOrder::NTH_DEFAULT )
			),
			CallOrder::RETURN_END   => __( 'Goes back to the end of the queue', 'waitcast' ),
			default                 => __( 'Goes back 2nd', 'waitcast' ),
		};
	}

	/**
	 * The blocks in an order that can never offer a ticket, block id => why:
	 * Returned while operators may not mark absent, and Desk's service while
	 * no desk takes a service first (#367). For the general order, at the
	 * locations that follow it; for a location's own order, at that location.
	 *
	 * @param array    $order    The order.
	 * @param int|null $location The location whose own order it is, or null for the general order.
	 * @phpstan-param Order $order
	 * @return array<string, string>
	 */
	public static function warnings( array $order, ?int $location = null ): array {
		$enabled = array();
		foreach ( $order['blocks'] as $block ) {
			$enabled[ $block['id'] ] = $block['enabled'];
		}
		$warnings = array();
		if ( ! empty( $enabled[ CallOrder::RETURNED ] ) && ! self::absences( $location ) ) {
			$warnings[ CallOrder::RETURNED ] = null === $location
				? __( 'No location that follows this order lets operators mark absent, so this block never offers a ticket. Turn on Operator may mark absent on a location\'s Call order tab, or remove the block.', 'waitcast' )
				: __( 'This location does not let operators mark absent, so this block never offers a ticket. Turn on Operator may mark absent in Absent and returned below, or remove the block.', 'waitcast' );
		}
		if ( ! empty( $enabled[ CallOrder::DESK_SERVICE ] ) && ! self::preferences( $location ) ) {
			$warnings[ CallOrder::DESK_SERVICE ] = null === $location
				? __( 'No desk of a location that follows this order takes a service first, so this block never offers a ticket. Choose Every service, one first for a desk on a location\'s Desks and operators tab, or remove the block.', 'waitcast' )
				: __( 'No desk of this location takes a service first, so this block never offers a ticket. Choose Every service, one first for a desk on the Desks and operators tab, or remove the block.', 'waitcast' );
		}
		return $warnings;
	}

	/**
	 * Whether operators may mark absent where an order applies, which is
	 * where its Returned block offers anything: at a location that follows
	 * the general order, or at the location named.
	 *
	 * @param int|null $location The location whose own order it is, or null for the general order.
	 */
	private static function absences( ?int $location ): bool {
		if ( null !== $location ) {
			$row = Locations::find( $location );
			return null !== $row && ! empty( $row['absent_marking'] );
		}
		foreach ( Locations::where( array() ) as $row ) {
			if ( ! self::hasOwn( $row ) && ! empty( $row['absent_marking'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a desk takes a service first (#367) where an order applies: a
	 * desk of a location that follows the general order, or of the location
	 * named.
	 *
	 * @param int|null $location The location whose own order it is, or null for the general order.
	 */
	private static function preferences( ?int $location ): bool {
		$where = null === $location ? array( 'serves' => Desks::SERVES_PREFER ) : array(
			'location_id' => $location,
			'serves'      => Desks::SERVES_PREFER,
		);
		foreach ( Desks::where( $where ) as $desk ) {
			if ( null === Desks::preferred( $desk ) ) {
				continue;
			}
			if ( null !== $location ) {
				return true;
			}
			$row = Locations::find( (int) $desk['location_id'] );
			if ( null !== $row && ! self::hasOwn( $row ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a location keeps an order of its own.
	 *
	 * @param array<string, mixed> $location The location's row.
	 */
	private static function hasOwn( array $location ): bool {
		return is_string( $location['call_order'] ?? null ) && '' !== $location['call_order'];
	}

	/**
	 * The desks a simulation may pick, by location, in the locations' and
	 * the desks' order.
	 *
	 * @return list<array{location: string, desks: list<array{id: int, label: string}>}>
	 */
	public static function desks(): array {
		$out = array();
		foreach ( Locations::where( array(), 'name' ) as $location ) {
			$desks = array();
			foreach ( Desks::where( array( 'location_id' => (int) $location['id'] ), 'position' ) as $desk ) {
				$desks[] = array(
					'id'    => (int) $desk['id'],
					'label' => (string) $desk['label'],
				);
			}
			if ( array() !== $desks ) {
				$out[] = array(
					'location' => (string) $location['name'],
					'desks'    => $desks,
				);
			}
		}
		return $out;
	}

	/**
	 * The next tickets a desk would call now, by its location's order, if
	 * nobody else called and nothing new arrived: each ticket's code and the
	 * block it comes from, never a name. Reads only: the calls are played on
	 * a copy in memory, and nothing is claimed, counted or stored. Null for a
	 * desk that does not exist.
	 *
	 * @param int $desk Desk id.
	 * @param int $now  The moment, Unix UTC seconds.
	 * @return list<array{code: string, block: string}>|null
	 */
	public static function simulate( int $desk, int $now ): ?array {
		$row = Desks::find( $desk );
		if ( null === $row ) {
			return null;
		}
		$sequence = CallSequence::forDesk( $row, LocationDay::day( (int) $row['location_id'], $now ) );
		$out      = array();
		for ( $i = 0; $i < self::SIMULATE; $i++ ) {
			$pick = $sequence->pick();
			if ( null === $pick ) {
				break;
			}
			$ticket = Tickets::find( $pick['ticket']['id'] );
			$out[]  = array(
				'code'  => null === $ticket ? '' : Codes::full( $ticket ),
				'block' => $pick['block'],
			);
			$sequence->take( $pick );
		}
		return $out;
	}

	/**
	 * A location's call order as its Call order tab shows it (#367, #564): whether it
	 * follows the general order, the order it calls by (the general one while
	 * it inherits), the general order, and for an order of its own the
	 * warnings and how each block differs from the general order. After a
	 * refused post, the toggle shows what was posted.
	 *
	 * @param int                  $location Location id.
	 * @param array<string, mixed> $old      What a refused form posted.
	 * @return array{inherit: bool, own: bool, order: Order, general: Order, warnings: array<string, string>, notes: array<string, list<string>>, rule_note: string, summary: string, strip: list<string>}
	 */
	public static function locationView( int $location, array $old = array() ): array {
		$general = CallOrder::general();
		$own     = CallOrder::own( $location );
		$inherit = null === $own;
		if ( self::LOCATION_ACTION === ( $old['waitcast_action'] ?? '' ) && array_key_exists( 'inherit', $old ) ) {
			$inherit = '1' === self::text( $old['inherit'] ) || 'inherit' === self::text( $old['op'] ?? null );
		}
		$order = $own ?? $general;
		return array(
			'inherit'   => $inherit,
			'own'       => null !== $own,
			'order'     => $order,
			'general'   => $general,
			'warnings'  => null === $own ? array() : self::warnings( $own, $location ),
			'notes'     => null === $own ? array() : self::differences( $own, $general ),
			'rule_note' => null === $own ? '' : self::ruleNote( $own, $general ),
			'summary'   => self::summary( $order ),
			'strip'     => self::strip( $order ),
		);
	}

	/**
	 * What the order a location calls by does with the day's leftovers and
	 * with an absent ticket, in words, for the location's Hours and day and
	 * Call order tabs (#564), which show them where a manager looks for them
	 * while the settings stay in the order's Normal queue and Returned
	 * blocks. `own` says whether that order is the location's own or the
	 * general one; `returned` is empty when the order leaves Returned out,
	 * so an absent ticket never goes back.
	 *
	 * @param int $location Location id.
	 * @return array{own: bool, leftover: string, returned: list<string>}
	 */
	public static function locationNotes( int $location ): array {
		$own      = CallOrder::own( $location );
		$returned = array();
		$normal   = array( 'id' => CallOrder::NORMAL );
		foreach ( ( $own ?? CallOrder::general() )['blocks'] as $block ) {
			if ( CallOrder::RETURNED === $block['id'] && $block['enabled'] ) {
				$returned = self::chips( $block );
			} elseif ( CallOrder::NORMAL === $block['id'] ) {
				$normal = $block;
			}
		}
		return array(
			'own'      => null !== $own,
			'leftover' => Locations::LEFTOVER_CARRY === ( $normal['leftover'] ?? '' )
				? __( 'Carried to the next day', 'waitcast' )
				: __( 'Marked unattended', 'waitcast' ),
			'returned' => $returned,
		);
	}

	/**
	 * How each block of an order of its own differs from the general order,
	 * block id => notes: its place there when it differs ("General: 3rd"), or
	 * that the general order leaves it out, and settings that differ. Normal
	 * queue is last in both, so its place is never a difference.
	 *
	 * @param array $own     A location's own order.
	 * @param array $general The general order.
	 * @phpstan-param Order $own
	 * @phpstan-param Order $general
	 * @return array<string, list<string>>
	 */
	public static function differences( array $own, array $general ): array {
		$there = array();
		foreach ( $general['blocks'] as $block ) {
			if ( $block['enabled'] ) {
				$there[ $block['id'] ] = array(
					'place' => count( $there ) + 1,
					'block' => $block,
				);
			}
		}
		$notes = array();
		$place = 0;
		foreach ( $own['blocks'] as $block ) {
			if ( ! $block['enabled'] ) {
				continue;
			}
			++$place;
			$id   = $block['id'];
			$note = array();
			if ( ! isset( $there[ $id ] ) ) {
				$note[] = __( 'General: not in the order', 'waitcast' );
			} else {
				// Normal queue is always last, wherever that is.
				if ( $there[ $id ]['place'] !== $place && CallOrder::NORMAL !== $id ) {
					$note[] = self::generalPlace( $there[ $id ]['place'] );
				}
				if ( $there[ $id ]['block'] != $block ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- two arrays of the same keys, compared by value whatever their order.
					$note[] = __( 'Settings differ from the general order', 'waitcast' );
				}
			}
			if ( array() !== $note ) {
				$notes[ $id ] = $note;
			}
		}
		return $notes;
	}

	/**
	 * A block's place in the general order, in words.
	 *
	 * @param int $place 1 to the number of blocks.
	 */
	private static function generalPlace( int $place ): string {
		return match ( $place ) {
			1       => __( 'General: 1st', 'waitcast' ),
			2       => __( 'General: 2nd', 'waitcast' ),
			3       => __( 'General: 3rd', 'waitcast' ),
			/* translators: %d: a block's place in the general call order. */
			default => sprintf( __( 'General: %dth', 'waitcast' ), $place ),
		};
	}

	/**
	 * Whether an order of its own sets priority tickets apart differently
	 * from the general order, in words, or an empty string.
	 *
	 * @param array $own     A location's own order.
	 * @param array $general The general order.
	 * @phpstan-param Order $own
	 * @phpstan-param Order $general
	 */
	public static function ruleNote( array $own, array $general ): string {
		$same = $own['priority'] === $general['priority']
			&& ( CallOrder::PRIORITY_RATIO !== $own['priority'] || $own['ratio'] === $general['ratio'] );
		if ( $same ) {
			return '';
		}
		return CallOrder::PRIORITY_RATIO === $general['priority']
			/* translators: %d: how many general calls come between two priority ones in the general order. */
			? sprintf( __( 'General: 1 every %d general', 'waitcast' ), $general['ratio'] )
			: __( 'General: always first', 'waitcast' );
	}

	/**
	 * Save a location's call order from its Call order tab (#367, #564), after
	 * {@see LocationsPage::process()} checked the capability and the nonce.
	 * Turning Use the general order off copies the general order as the
	 * location's own; while it has one, the post edits it as
	 * {@see self::compose()} does the general one, never touching the
	 * general option; and Back to the general order deletes it, only with
	 * the confirmation ticked.
	 *
	 * @param int                   $location Location id.
	 * @param array<string, mixed>  $post     The post.
	 * @param array<string, string> $errors   The errors.
	 * @return string|null Where to go, or null to show the errors.
	 */
	public static function saveLocation( int $location, array $post, array &$errors ): ?string {
		$own     = CallOrder::own( $location );
		$inherit = '1' === self::text( $post['inherit'] ?? null ) || 'inherit' === self::text( $post['op'] ?? null );
		$anchor  = '#waitcast-location-call-order';
		$url     = static fn( array $args ): string => LocationsPage::url( $location, LocationsPage::TAB_CALL, $args );

		if ( null === $own ) {
			if ( $inherit ) {
				return $url( array( 'done' => 'order-general' ) ) . $anchor;
			}
			CallOrder::saveOwn( $location, CallOrder::general() );
			return $url( array( 'done' => 'order-own' ) ) . $anchor;
		}
		if ( $inherit ) {
			if ( '1' !== self::text( $post['confirm_inherit'] ?? null ) ) {
				$errors['call_order'] = __( 'Tick the confirmation to go back to the general order: this location\'s own order is deleted.', 'waitcast' );
				return null;
			}
			CallOrder::saveOwn( $location, null );
			return $url( array( 'done' => 'order-general' ) ) . $anchor;
		}

		$composed = self::compose( $own, $post );
		CallOrder::saveOwn( $location, $composed['order'] );
		$args = array( 'done' => 'order-' . $composed['done'] );
		if ( $composed['kept'] ) {
			$args['kept'] = '1';
		}
		return $url( $args ) . ( '' === $composed['block'] ? $anchor : '#waitcast-block-' . $composed['block'] );
	}

	/**
	 * The message of a location's call order redirect, or an empty string.
	 *
	 * @param string $done The `done` argument.
	 */
	public static function locationNotice( string $done ): string {
		return match ( $done ) {
			'order-own'     => __( 'This location now has a call order of its own, a copy of the general one. Changes to the general order no longer reach it.', 'waitcast' ),
			'order-general' => __( 'This location follows the general call order.', 'waitcast' ),
			'order-saved'   => __( 'This location\'s call order saved. The general order is unchanged.', 'waitcast' ),
			'order-moved'   => __( 'Block moved and this location\'s call order saved.', 'waitcast' ),
			'order-removed' => __( 'Block removed and this location\'s call order saved. Its settings are kept for when you add it back.', 'waitcast' ),
			'order-added'   => __( 'Block added before Normal queue, with its earlier settings, and this location\'s call order saved.', 'waitcast' ),
			default         => '',
		};
	}

	/**
	 * The locations that keep an order of their own, by name.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public static function ownOrders(): array {
		$out = array();
		foreach ( Locations::where( array(), 'name' ) as $location ) {
			if ( self::hasOwn( $location ) ) {
				$out[] = array(
					'id'   => (int) $location['id'],
					'name' => (string) $location['name'],
				);
			}
		}
		return $out;
	}

	/**
	 * The locations whose queues disagreed when the order moved off them
	 * (#365), that still exist, by name.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public static function mixedLocations(): array {
		$out = array();
		foreach ( CallOrder::mixed() as $id ) {
			$location = Locations::find( $id );
			if ( null !== $location ) {
				$out[] = array(
					'id'   => $id,
					'name' => (string) $location['name'],
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/**
	 * The message of a redirect, or an empty string.
	 *
	 * @param string $done The `done` argument.
	 */
	private static function notice( string $done ): string {
		return match ( $done ) {
			'saved'   => __( 'Call order saved. Every location that follows it calls by it at once.', 'waitcast' ),
			'moved'   => __( 'Block moved and the call order saved.', 'waitcast' ),
			'removed' => __( 'Block removed and the call order saved. Its settings are kept for when you add it back.', 'waitcast' ),
			'added'   => __( 'Block added before Normal queue, with its earlier settings, and the call order saved.', 'waitcast' ),
			'tier-moved'   => __( 'Priority level moved and the call order saved.', 'waitcast' ),
			'tier-removed' => __( 'Priority level removed and the call order saved.', 'waitcast' ),
			'tier-added'   => __( 'Priority level added at the end. Name it, give it its letter and groups, and save.', 'waitcast' ),
			default   => '',
		};
	}

	/**
	 * A posted scalar, trimmed, or null when absent.
	 *
	 * @param mixed $value The input.
	 */
	private static function text( mixed $value ): ?string {
		return is_scalar( $value ) ? LocationsPage::text( $value ) : null;
	}
}
