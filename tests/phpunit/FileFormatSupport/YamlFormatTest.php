<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\FileFormatSupport;

use MediaWiki\Extension\Translate\MessageGroups\FileBasedMessageGroup;
use MediaWiki\Extension\Translate\Services;
use MediaWikiIntegrationTestCase;

/** @covers \MediaWiki\Extension\Translate\FileFormatSupport\YamlFormat */
class YamlFormatTest extends MediaWikiIntegrationTestCase {
	public function testCreateWithConfiguredLibrary(): void {
		$this->overrideConfigValue( 'TranslateYamlLibrary', 'spyc' );
		$factory = Services::getInstance()->getFileFormatFactory();
		$this->assertSame( YamlFormat::class, $factory->getClassname( 'Yaml' ) );

		$group = $this->createMock( FileBasedMessageGroup::class );
		$group->method( 'getConfiguration' )->willReturn( [ 'FILES' => [] ] );
		$format = $factory->create( 'Yaml', $group );
		$this->assertSame( $group, $format->getGroup() );
		$this->assertSame( 'spyc', Services::getInstance()->getYaml()->getLibrary() );
	}
}
