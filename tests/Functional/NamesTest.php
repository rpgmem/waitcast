<?php

declare(strict_types=1);

namespace WaitCast\Tests\Functional;

use WaitCast\Privacy\Names;
use WP_UnitTestCase;

/**
 * The abbreviated name the console shows.
 *
 * @covers \WaitCast\Privacy\Names
 */
final class NamesTest extends WP_UnitTestCase {

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function names(): array {
		return array(
			'two surnames'          => array( 'Maria Silva Oliveira', 'Maria S. O.' ),
			'particles left out'    => array( 'João da Silva dos Santos', 'João S. S.' ),
			'accented initial'      => array( 'Ana Éboli', 'Ana É.' ),
			'lowercase surname'     => array( 'ana souza', 'ana S.' ),
			'apostrophe particle'   => array( "Pedro D'Ávila", 'Pedro Á.' ),
			'hyphenated surname'    => array( 'Rita Lopes-Neto', 'Rita L.' ),
			'one word'              => array( 'Maria', 'Maria' ),
			'extra spaces'          => array( '  Maria   Silva ', 'Maria S.' ),
			'empty'                 => array( '', '' ),
		);
	}

	/**
	 * @dataProvider names
	 */
	public function test_a_name_keeps_the_first_name_and_the_initials( string $name, string $expected ): void {
		self::assertSame( $expected, Names::abbreviate( $name ) );
	}
}
