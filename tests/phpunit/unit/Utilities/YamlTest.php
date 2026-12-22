<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Utilities;

use MediaWikiUnitTestCase;

/**
 * Tests for yaml wrapper.
 *
 * @author Niklas Laxström
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\Utilities\Yaml
 */
class YamlTest extends MediaWikiUnitTestCase {
	public function testGetLibraryReturnsConfiguredLibrary(): void {
		$this->assertSame( 'spyc', ( new Yaml( 'spyc' ) )->getLibrary() );
	}

	public function testSpycRoundTrip(): void {
		$yaml = new Yaml( 'spyc' );
		$data = [ 'a' => 'b' ];
		$this->assertSame( $data, $yaml->loadString( $yaml->dump( $data ) ) );
	}

	public function testGetLibraryDetectsDefault(): void {
		$expectedLibrary = function_exists( 'yaml_parse' ) ? 'phpyaml' : 'spyc';
		$this->assertSame( $expectedLibrary, ( new Yaml( null ) )->getLibrary() );
	}

	/**
	 * @requires function yaml_parse
	 * @dataProvider provideTestLoadString
	 */
	public function testLoadStringPhpyaml( string $input, array $expected, string $comment ): void {
		$output = ( new Yaml( 'phpyaml' ) )->loadString( $input );
		$this->assertEquals( $expected, $output, $comment );
	}

	public static function provideTestLoadString() {
		$tests = [];
		$tests[] = [
			'a: b',
			[ 'a' => 'b' ],
			'Simple key-value'
		];

		$tests[] = [
			'a: !php/object "O:8:\"stdClass\":1:{s:1:\"a\";s:1:\"b\";}"',
			[ 'a' => 'O:8:"stdClass":1:{s:1:"a";s:1:"b";}' ],
			'PHP objects must not be unserialized'
		];

		return $tests;
	}
}
