<?php

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Everything the plugin stores is deleted on uninstall. The scan reads the
 * option names the code passes to update_option()/add_option(), and fails on
 * one this test does not know or uninstall.php does not delete.
 *
 * @coversNothing
 */
final class UninstallTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * The option each write expression names, as the code spells the
	 * expression. A new option joins this list and uninstall.php together.
	 *
	 * @var array<string, string|list<string>>
	 */
	private const KNOWN = array(
		'self::REVISION_OPTION' => \WaitCast\Database\Migrator::REVISION_OPTION,
		'self::OPTION'          => array( \WaitCast\Settings::OPTION, \WaitCast\Panel\Messages::OPTION, \WaitCast\Panel\Emergency::OPTION, \WaitCast\Panel\Diagnostics::OPTION, \WaitCast\Content\PagePreview::OPTION, \WaitCast\Push\DeviceAlert::OPTION, \WaitCast\Model\Holidays::OPTION, \WaitCast\Queue\CallOrder::OPTION, \WaitCast\Content\TickerFeeds::OPTION ),
		'self::REWRITE_OPTION'  => \WaitCast\Devices\Page::REWRITE_OPTION,
		'self::ROLES_OPTION'    => \WaitCast\Access\Roles::ROLES_OPTION,
		'self::CHECK_OPTION'    => array( \WaitCast\Content\PrivateMedia::CHECK_OPTION, \WaitCast\Content\PdfPages::CHECK_OPTION ),
		'self::RECENT_OPTION'   => \WaitCast\Admin\AlertsPage::RECENT_OPTION,
		'self::MIXED_OPTION'    => \WaitCast\Queue\CallOrder::MIXED_OPTION,
		'self::CHANGED'         => \WaitCast\Content\Agenda::CHANGED,
	);

	public function test_every_known_option_is_deleted(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		self::assertStringContainsString( "defined( 'WP_UNINSTALL_PLUGIN' )", $uninstall, 'uninstall.php runs only when WordPress uninstalls the plugin.' );
		foreach ( self::KNOWN as $options ) {
			foreach ( (array) $options as $option ) {
				self::assertStringContainsString( "delete_option( '{$option}' )", $uninstall, "uninstall.php does not delete {$option}." );
			}
		}
	}

	public function test_the_update_cache_is_deleted(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		self::assertStringContainsString( "delete_site_transient( '" . \WaitCast\Update\GithubUpdater::CACHE_KEY . "' )", $uninstall );
	}

	public function test_the_scheduled_events_are_cleared(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		foreach ( array( \WaitCast\Queue\DailyJob::HOOK, \WaitCast\Queue\Turnover::HOOK, \WaitCast\Push\DeviceAlert::HOOK, \WaitCast\Content\TickerFeeds::HOOK ) as $hook ) {
			self::assertStringContainsString( "wp_clear_scheduled_hook( '{$hook}' )", $uninstall );
		}
		// An event with arguments goes only through wp_unschedule_hook().
		self::assertStringContainsString( "wp_unschedule_hook( '" . \WaitCast\Queue\DayClose::HOOK . "' )", $uninstall );
		self::assertStringContainsString( "wp_unschedule_hook( '" . \WaitCast\Content\PdfPages::EVENT . "' )", $uninstall );
	}

	public function test_the_transients_named_by_a_key_are_deleted(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		foreach ( array( \WaitCast\Devices\Pairing::LOCKOUT_PREFIX, \WaitCast\Issuer\Issuer::RATE_PREFIX, \WaitCast\Access\Lookup::RATE_PREFIX, \WaitCast\Content\Agenda::CACHE ) as $prefix ) {
			self::assertStringContainsString( "esc_like( '_transient_{$prefix}' )", $uninstall );
			self::assertStringContainsString( "esc_like( '_transient_timeout_{$prefix}' )", $uninstall );
		}
		self::assertStringStartsWith( \WaitCast\Content\Agenda::CACHE, \WaitCast\Content\Agenda::SEEN, 'The agenda\'s seen marks are deleted with its cache only while they share its prefix.' );
	}

	public function test_the_roles_and_the_desk_choice_are_removed(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		foreach ( array_keys( \WaitCast\Access\Roles::definitions() ) as $role ) {
			self::assertStringContainsString( "remove_role( '{$role}' )", $uninstall );
		}
		// The members lose their membership row too, or remove_role() leaves
		// the role's name in each one's capabilities meta (#625).
		self::assertSame( 1, preg_match( '/\$waitcast_roles\s*=\s*array\(([^)]*)\)/', $uninstall, $list ), 'uninstall.php lists no roles whose members it strips.' );
		preg_match_all( "/'([a-z_]+)'/", $list[1], $names );
		self::assertSame( array_keys( \WaitCast\Access\Roles::definitions() ), $names[1], 'uninstall.php must strip the members of exactly the roles Roles defines.' );
		self::assertStringContainsString( '$waitcast_user->remove_role( $waitcast_role )', $uninstall );
		self::assertStringContainsString( "delete_metadata( 'user', 0, '" . \WaitCast\Console\Shift::META . "', '', true )", $uninstall );
		self::assertStringContainsString( "delete_metadata( 'user', 0, '" . \WaitCast\Console\OperatorLocations::META . "', '', true )", $uninstall );
		self::assertStringContainsString( "delete_metadata( 'user', 0, '" . \WaitCast\Console\OperatorQueues::META . "', '', true )", $uninstall );
		self::assertStringContainsString( "delete_metadata( 'post', 0, '" . \WaitCast\Content\Media::CODEC_META . "', '', true )", $uninstall );
	}

	public function test_every_table_is_dropped(): void {
		$uninstall = (string) file_get_contents( self::ROOT . '/uninstall.php' );
		self::assertSame( 1, preg_match( '/\$waitcast_tables\s*=\s*array\(([^)]*)\)/', $uninstall, $list ), 'uninstall.php lists no tables.' );
		preg_match_all( "/'([a-z_]+)'/", $list[1], $names );
		self::assertSame( \WaitCast\Database\Schema::ALL, $names[1], 'uninstall.php must drop exactly the tables Schema declares.' );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS %i', $uninstall );
	}

	public function test_no_option_is_written_outside_the_known_list(): void {
		$found = 0;
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			++$found;
			$code = (string) file_get_contents( $file->getPathname() );
			preg_match_all( '/\b(?:update_option|add_option)\s*\(\s*([^,)]+)/', $code, $writes );
			foreach ( $writes[1] as $option ) {
				self::assertArrayHasKey( trim( $option ), self::KNOWN, $file->getPathname() . " writes {$option}; list it here and in uninstall.php." );
			}
		}

		// An empty scan must not read as clean: recounted by glob, a
		// different traversal.
		$recount = 0;
		foreach ( array( '/src/*.php', '/src/*/*.php', '/src/*/*/*.php' ) as $level ) {
			$recount += count( glob( self::ROOT . $level ) ?: array() );
		}
		self::assertGreaterThan( 0, $found, 'No file was found under src/.' );
		self::assertSame( $recount, $found, 'The scan and the recount of src/ disagree.' );
	}
}
