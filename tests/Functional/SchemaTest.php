<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Database\Migrator;
use WaitCast\Database\Schema;
use WP_UnitTestCase;

/**
 * The tables exist after the plugin loads, a second `dbDelta()` changes
 * nothing, and an install whose stored revision is behind catches up.
 *
 * @covers \WaitCast\Database\Schema
 * @covers \WaitCast\Database\Migrator
 */
final class SchemaTest extends WP_UnitTestCase {

	public function test_every_table_exists_and_is_innodb(): void {
		global $wpdb;
		foreach ( Schema::ALL as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', Schema::table( $table ) ) );
			self::assertSame( 'InnoDB', $engine, $table . ' is missing or not InnoDB: a call locks its row, which MyISAM cannot.' );
		}
	}

	public function test_replaying_the_schema_changes_nothing(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		self::assertSame( array(), dbDelta( Schema::sql( $wpdb->get_charset_collate() ), false ) );
	}

	public function test_a_revision_behind_the_code_is_applied(): void {
		update_option( Migrator::REVISION_OPTION, 0 );
		Migrator::maybeMigrate();
		self::assertSame( Schema::REVISION, (int) get_option( Migrator::REVISION_OPTION ) );
	}

	public function test_a_current_revision_does_nothing(): void {
		update_option( Migrator::REVISION_OPTION, Schema::REVISION );
		$queries = 0;
		$count   = static function ( string $sql ) use ( &$queries ): string {
			++$queries;
			return $sql;
		};
		add_filter( 'query', $count );
		Migrator::maybeMigrate();
		remove_filter( 'query', $count );
		self::assertSame( 0, $queries );
	}

	public function test_the_check_runs_on_plugins_loaded(): void {
		remove_all_actions( 'plugins_loaded' );
		Migrator::register();
		self::assertSame( 10, has_action( 'plugins_loaded', array( Migrator::class, 'maybeMigrate' ) ) );
	}
}
