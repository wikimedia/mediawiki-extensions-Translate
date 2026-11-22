<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\TranslatorInterface;

use MediaWiki\Tests\Specials\SpecialPageTestBase;

/**
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\TranslatorInterface\TranslationsSpecialPage
 * @group Database
 */
class TranslationsSpecialPageTest extends SpecialPageTestBase {
	protected function newSpecialPage( ?EntitySearch $entitySearch = null ): TranslationsSpecialPage {
		$services = $this->getServiceContainer();
		return new TranslationsSpecialPage(
			$services->getContentLanguage(),
			$services->getLanguageNameUtils(),
			$entitySearch ?? $services->get( 'Translate:EntitySearch' )
		);
	}

	public function testPrefixSearchSubpagesDelegatesToEntitySearch(): void {
		$entitySearch = $this->createMock( EntitySearch::class );
		$entitySearch->expects( $this->once() )
			->method( 'prefixMatch' )
			->with( 'MediaWiki:Hel', 10, 0 )
			->willReturn( [ 'MediaWiki:Hello' ] );

		$this->assertSame(
			[ 'MediaWiki:Hello' ],
			$this->newSpecialPage( $entitySearch )->prefixSearchSubpages( 'MediaWiki:Hel', 10, 0 )
		);
	}

	public function testExecuteShowsTranslations(): void {
		[ $html ] = $this->executeSpecialPage( 'MediaWiki:Allmessages', null, 'en' );
		$this->assertIsString( $html );
	}
}
