<?php
/**
 * @author Abijeet Patro
 * @license GPL-2.0-or-later
 * @file
 */

use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroups;
use MediaWiki\Extension\Translate\MessageGroups\WikiPageMessageGroup;
use MediaWiki\Extension\Translate\MessageLoading\FatMessage;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\PageTranslation\TranslationUnit;
use MediaWiki\Extension\Translate\Services;
use MediaWiki\Extension\Translate\Validation\ValidationRunner;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;

/**
 * @group medium
 * @group Database
 * @covers \MediaWiki\Extension\Translate\MessageGroups\WikiPageMessageGroup
 */
class WikiPageMessageGroupTest extends MediaWikiIntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		MessageGroups::singleton()->overrideGroupsForTesting( $this->getTestGroups() );
	}

	public function getTestGroups(): array {
		$anotherPageMessageGroup = new WikiPageMessageGroup( 'anotherpageid', 'mypage' );
		$anotherPageMessageGroup->setLabel( 'thelabel' ); // Example
		$anotherPageMessageGroup->setNamespace( 5 ); // Example

		$list['anotherpageid'] = $anotherPageMessageGroup;
		return $list;
	}

	public function testMessageValidator() {
		$group = MessageGroups::getGroup( 'anotherpageid' );
		$msgValidator = $group->getValidator();

		$this->assertInstanceOf( ValidationRunner::class, $msgValidator,
			'returns a valid object of ValidationRunner class.' );
	}

	public function testGetDefinitionsPreservesOrderVariablesAndCaching(): void {
		$title = $this->insertPage( 'Definition test' )['title'];
		$store = Services::getInstance()->getTranslationUnitStoreFactory()->getWriter( $title );
		$store->store( [
			new TranslationUnit( 'Second <tvar name="link">[[Example]]</tvar>', '2' ),
			new TranslationUnit( 'Display title', 'Page display title' ),
			new TranslationUnit( 'First', '1' ),
		] );
		$group = new WikiPageMessageGroup( 'definition-test', $title->getPrefixedText() );
		$expected = [
			'Definition_test/2' => 'Second $link',
			'Definition_test/Page_display_title' => 'Display title',
			'Definition_test/1' => 'First',
		];
		$this->assertSame( $expected, $group->getDefinitions() );

		$store->store( [ new TranslationUnit( 'Changed', '1' ) ] );
		$this->assertSame( $expected, $group->getDefinitions() );
	}

	public function testGetDefinitionsForMissingPage(): void {
		$group = new WikiPageMessageGroup( 'missing-page', 'Missing definition page' );
		$this->assertSame( [], $group->getDefinitions() );
	}

	public function testGetDefinitionsResolvesTitleWithCachedMissingPageId(): void {
		$title = Title::newFromText( 'New definition page' );
		$this->assertSame( 0, $title->getArticleID() );
		$page = $this->insertPage( 'New definition page' );
		$store = Services::getInstance()->getTranslationUnitStoreFactory()->getWriter( $page['title'] );
		$store->store( [ new TranslationUnit( 'New text', '1' ) ] );

		$group = new WikiPageMessageGroup( 'new-page', $title );
		$this->assertSame( [ 'New_definition_page/1' => 'New text' ], $group->getDefinitions() );
	}

	public function testVariableValidator() {
		$this->overrideConfigValue( 'TranslateValidationExclusionFile', false );
		ValidationRunner::reloadIgnorePatterns();

		$title = $this->getExistingTestPage( 'Translatable variables' )->getTitle();
		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'translate_sections' )
			->row( [
				'trs_page' => $title->getArticleID(),
				'trs_key' => '1',
				'trs_text' => 'There are <tvar name=count>12</tvar> programs costing $5 each.',
				'trs_order' => 0,
			] )
			->row( [
				'trs_page' => $title->getArticleID(),
				'trs_key' => '2',
				'trs_text' => 'See <tvar name=1>A</tvar> and <tvar name=10>B</tvar>.',
				'trs_order' => 1,
			] )
			->caller( __METHOD__ )
			->execute();

		$group = new WikiPageMessageGroup( 'page-Translatable variables', $title );
		$key = 'Translatable_variables/1';
		$this->assertSame( [ '$count' ], $group->getUnitVariableNames( $key ) );

		$definition = $group->getMessage( $key, 'en' );
		$this->assertSame( 'There are $count programs costing $5 each.', $definition );

		$validator = $group->getValidator();
		$message = new FatMessage( $key, $definition );

		// Amounts of money that only look like variables are not checked
		$message->setTranslation( 'Il y a $count programmes à 5 $ chacun.' );
		$this->assertFalse( $validator->validateMessage( $message, 'fr' )->hasIssues() );

		$message->setTranslation( 'Il y a 12 programmes à $5 chacun.' );
		$result = $validator->validateMessage( $message, 'fr' );
		$this->assertFalse( $result->hasErrors() );
		$this->assertCount( 1, $result->getWarnings() );
		$this->assertSame(
			'translate-checks-page-variables',
			iterator_to_array( $result->getWarnings() )[0]->messageKey()
		);

		// Some languages have to drop the variable, so this must not make the translation outdated
		$this->assertFalse( $validator->quickValidate( $message, 'fr' )->hasIssues() );

		// $1 must not be found inside $10
		$message = new FatMessage( 'Translatable_variables/2', 'See $1 and $10.' );
		$message->setTranslation( 'Voir $10.' );
		$warnings = iterator_to_array( $validator->validateMessage( $message, 'fr' )->getWarnings() );
		$this->assertCount( 1, $warnings );
		$this->assertSame( [ '$1' ], $warnings[0]->messageParams()[0][1] );
	}

	public function testVariableValidatorForLocalizedNamespaceAndNestedVariable(): void {
		$this->overrideConfigValue( MainConfigNames::LanguageCode, 'tok' );
		$this->overrideConfigValue( 'TranslateValidationExclusionFile', false );
		ValidationRunner::reloadIgnorePatterns();

		$title = $this->getExistingTestPage( Title::makeTitle( NS_HELP, 'Translatable variables' ) )->getTitle();
		$store = Services::getInstance()->getTranslationUnitStoreFactory()->getWriter( $title );
		$store->store( [
			new TranslationUnit( '<tvar name=outer>Text with <tvar|inner>example</></tvar>', '1' ),
		] );
		$group = new WikiPageMessageGroup( 'page-Translatable variables', $title, 'tok' );
		$handle = new MessageHandle( Title::newFromText( 'Translations:nasin_ilo:Translatable variables/1/fr' ) );
		$key = $handle->getKey();
		$this->assertSame( 'Nasin_ilo:Translatable_variables/1', $key );
		$definition = $group->getMessage( $key, 'tok' );
		$this->assertSame( '$outer', $definition );

		$validator = $group->getValidator();
		$message = new FatMessage( $key, $definition );
		$message->setTranslation( '$outer' );
		$this->assertFalse( $validator->validateMessage( $message, 'fr' )->hasIssues() );

		$message->setTranslation( 'Texte' );
		$warnings = iterator_to_array( $validator->validateMessage( $message, 'fr' )->getWarnings() );
		$this->assertCount( 1, $warnings );
		$this->assertSame( [ '$outer' ], $warnings[0]->messageParams()[0][1] );
	}
}
