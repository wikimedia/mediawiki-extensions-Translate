<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Utilities;

use MediaWikiIntegrationTestCase;

/**
 * Tests for yaml wrapper.
 *
 * @author Niklas Laxström
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\Utilities\Yaml
 */
class YamlTest extends MediaWikiIntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( 'TranslateYamlLibrary', 'phpyaml' );
	}

	public function testGetLibraryReturnsConfiguredLibrary(): void {
		$this->overrideConfigValue( 'TranslateYamlLibrary', 'spyc' );
		$this->assertSame( 'spyc', Yaml::getLibrary() );
	}

	public function testGetLibraryDetectsDefault(): void {
		$this->overrideConfigValue( 'TranslateYamlLibrary', null );
		$expectedLibrary = function_exists( 'yaml_parse' ) ? 'phpyaml' : 'spyc';
		$this->assertSame( $expectedLibrary, Yaml::getLibrary() );
	}

	/**
	 * TODO: test other drivers too.
	 * @requires function yaml_parse
	 * @dataProvider provideTestLoadString
	 */
	public function testLoadStringPhpyaml( string $input, array $expected, string $comment ): void {
		$output = Yaml::loadString( $input );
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
