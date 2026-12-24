<?php
/**
 * Every credential literal in tests, scripts and workflows is fake.
 *
 * @package WaitCast
 */

declare(strict_types=1);

namespace WaitCast\Tests\Unit;

use WaitCast\Tests\Support\FakeCredentialLiterals;
use PHPUnit\Framework\TestCase;

/**
 * A literal given to a credential-like key must start with `fake-`, so "is
 * this a real secret?" has a mechanical answer and a pasted one fails CI
 * instead of waiting for a sweep. A value of three characters or fewer is the
 * test's subject; a value read from a variable or a secret is not a literal.
 * It sees presence, never truth: a real password starting with `fake-` passes.
 * Ported from Free Form Certificate (#2637).
 *
 * @covers \WaitCast\Tests\Support\FakeCredentialLiterals
 */
class FakeCredentialStandardTest extends TestCase {

	public function test_every_credential_literal_is_fake(): void {
		self::assertSame(
			array(),
			FakeCredentialLiterals::findings(),
			"These credential literals are not marked fake: prefix them with 'fake-'."
		);
	}

	/**
	 * The shapes the scan must see.
	 *
	 * @dataProvider caught_shapes
	 *
	 * @param string $source    The source.
	 * @param string $extension Its language.
	 * @param string $value     The literal the scan must report.
	 */
	public function test_the_scan_catches_each_shape( string $source, string $extension, string $value ): void {
		self::assertContains( $value, array_column( FakeCredentialLiterals::literals( $source, $extension ), 'value' ) );
		self::assertFalse( FakeCredentialLiterals::is_acceptable( $value ) );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function caught_shapes(): array {
		return array(
			'php array key'     => array( "<?php \$a = array( 'smtp_pass' => 'hunter22' );", 'php', 'hunter22' ),
			'php define'        => array( "<?php define( 'AUTH_KEY', 'realish-key' );", 'php', 'realish-key' ),
			'post assignment'   => array( "<?php \$_POST['password'] = 'secret123';", 'php', 'secret123' ),
			'class constant'    => array( "<?php class A { private const API_KEY = 'hunter22'; }", 'php', 'hunter22' ),
			'salt stub'         => array( "<?php Functions\\when( 'wp_salt' )->justReturn( 'test-salt' );", 'php', 'test-salt' ),
			'js object key'     => array( "const a = { password: 'hunter22' };", 'js', 'hunter22' ),
			'yaml key'          => array( "        env:\n          MYSQL_ROOT_PASSWORD: rootpw1\n", 'yml', 'rootpw1' ),
			'command-line flag' => array( "wp config create --dbpass=rootpw1 --dbhost=x\n", 'yml', 'rootpw1' ),
		);
	}

	/**
	 * The shapes the scan must leave alone.
	 *
	 * @dataProvider ignored_shapes
	 *
	 * @param string $source    The source.
	 * @param string $extension Its language.
	 */
	public function test_the_scan_leaves_non_credentials_alone( string $source, string $extension ): void {
		$flagged = array_filter(
			FakeCredentialLiterals::literals( $source, $extension ),
			static fn( array $hit ): bool => ! FakeCredentialLiterals::is_acceptable( $hit['value'] )
		);
		self::assertSame( array(), array_values( $flagged ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function ignored_shapes(): array {
		return array(
			'ui label'         => array( "const s = { changePassword: 'Change Password' };", 'js' ),
			'boolean flag'     => array( 'const r = { password: true };', 'js' ),
			'subject flag'     => array( "<?php \$a = array( 'password' => '0' );", 'php' ),
			'secret reference' => array( "        env:\n          DB_PASSWORD: \${{ secrets.DB_PASSWORD }}\n", 'yml' ),
			'comment'          => array( "<?php // 'smtp_pass' => 'hunter22'\n", 'php' ),
			'fake value'       => array( "<?php \$a = array( 'smtp_pass' => 'fake-anything' );", 'php' ),
		);
	}

	/**
	 * The scan reads the files it claims to: a second traversal, by scandir(),
	 * finds the same list, so an empty scan never reads as clean.
	 */
	public function test_the_scan_reads_every_file_in_scope(): void {
		$root    = FakeCredentialLiterals::root();
		$recount = array();
		$walk    = static function ( string $dir, array $extensions ) use ( &$walk, &$recount, $root ): void {
			foreach ( is_dir( $dir ) ? (array) scandir( $dir ) : array() as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				$path = $dir . '/' . $name;
				if ( is_dir( $path ) ) {
					$walk( $path, $extensions );
				} elseif ( in_array( strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ), $extensions, true ) && ! str_contains( $path, '/fixtures/' ) ) {
					$recount[] = substr( $path, strlen( $root ) + 1 );
				}
			}
		};
		foreach ( FakeCredentialLiterals::SCOPE as $dir => $extensions ) {
			$walk( $root . '/' . $dir, $extensions );
		}
		sort( $recount );

		$files = FakeCredentialLiterals::files();
		self::assertSame( $recount, $files );
		self::assertContains( 'tests/Unit/FakeCredentialStandardTest.php', $files );
		self::assertContains( '.github/workflows/tests.yml', $files );
	}
}
