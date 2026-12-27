<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The mutation workflow's Stryker shards (#979): a shard's `--mutate`
 * replaces the config's own list, `!assets/js/**\/*.min.js` included, so
 * each shard must leave the build outputs out itself. A shard that mutates
 * a `.min.js` spends its hours on code no test loads and floods the report
 * with survivors nobody can kill.
 *
 * Every script is mutated by exactly one shard, so none is left out and
 * none is mutated twice.
 *
 * @coversNothing
 */
final class MutationShardsTest extends TestCase {

	/**
	 * Each shard's patterns, in order.
	 *
	 * @return array<string, list<string>>
	 */
	private static function shards(): array {
		$yaml = (string) file_get_contents( __DIR__ . '/../../.github/workflows/mutation.yml' );
		preg_match_all( '/- shard: (\S+)\s+mutate: (\S+)/', $yaml, $found, PREG_SET_ORDER );
		$shards = array();
		foreach ( $found as $match ) {
			$shards[ $match[1] ] = explode( ',', $match[2] );
		}
		return $shards;
	}

	/**
	 * The scripts a shard mutates: a pattern adds what it matches, a `!`
	 * pattern takes it away, in order, as Stryker reads them.
	 *
	 * @param list<string> $patterns The shard's patterns.
	 * @param list<string> $scripts  Every script, relative to the plugin.
	 * @return list<string>
	 */
	private static function mutated( array $patterns, array $scripts ): array {
		$chosen = array();
		foreach ( $patterns as $pattern ) {
			$negated = str_starts_with( $pattern, '!' );
			$glob    = ltrim( $pattern, '!' );
			foreach ( $scripts as $script ) {
				if ( fnmatch( $glob, $script, FNM_PATHNAME ) ) {
					$chosen[ $script ] = ! $negated;
				}
			}
		}
		return array_keys( array_filter( $chosen ) );
	}

	/**
	 * Every script under assets/js, relative to the plugin.
	 *
	 * @return list<string>
	 */
	private static function scripts(): array {
		$root    = (string) realpath( __DIR__ . '/../..' );
		$scripts = array();
		foreach ( (array) glob( $root . '/assets/js/*.js' ) as $path ) {
			$scripts[] = substr( (string) $path, strlen( $root ) + 1 );
		}
		sort( $scripts );
		return $scripts;
	}

	public function test_no_shard_mutates_a_build_output(): void {
		$scripts = self::scripts();
		self::assertNotEmpty( array_filter( $scripts, static fn( string $s ): bool => str_ends_with( $s, '.min.js' ) ), 'The scan found no build output to leave out.' );
		$shards = self::shards();
		self::assertCount( 6, $shards, 'The scan did not read every shard.' );
		foreach ( $shards as $shard => $patterns ) {
			$minified = array_filter( self::mutated( $patterns, $scripts ), static fn( string $s ): bool => str_ends_with( $s, '.min.js' ) );
			self::assertSame( array(), array_values( $minified ), "The {$shard} shard mutates build outputs." );
		}
	}

	public function test_every_script_is_mutated_by_exactly_one_shard(): void {
		$scripts = self::scripts();
		$sources = array_values( array_filter( $scripts, static fn( string $s ): bool => ! str_ends_with( $s, '.min.js' ) ) );
		$counts  = array_fill_keys( $sources, 0 );
		foreach ( self::shards() as $patterns ) {
			foreach ( self::mutated( $patterns, $scripts ) as $script ) {
				if ( isset( $counts[ $script ] ) ) {
					++$counts[ $script ];
				}
			}
		}
		self::assertSame( array(), array_keys( array_filter( $counts, static fn( int $n ): bool => 1 !== $n ) ) );
	}
}
