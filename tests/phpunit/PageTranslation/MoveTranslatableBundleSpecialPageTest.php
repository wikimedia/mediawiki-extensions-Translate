<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\PageTranslation;

use MediaWikiIntegrationTestCase;

/**
 * @license GPL-2.0-or-later
 * @group Database
 * @covers \MediaWiki\Extension\Translate\PageTranslation\MoveTranslatableBundleSpecialPage
 */
class MoveTranslatableBundleSpecialPageTest extends MediaWikiIntegrationTestCase {
	public function testPrefixSearchSubpages(): void {
		$this->insertPage( 'MoveTranslatableBundleSpecialPageTest target' );

		$page = $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'Movepage' );
		$this->assertInstanceOf( MoveTranslatableBundleSpecialPage::class, $page );
		$this->assertSame(
			[ 'MoveTranslatableBundleSpecialPageTest target' ],
			$page->prefixSearchSubpages( 'MoveTranslatableBundleSpecialPageTest', 10, 0 )
		);
	}
}
