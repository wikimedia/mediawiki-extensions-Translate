<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Synchronization;

use MediaWiki\Extension\Translate\ConfigNames;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\Services;
use MediaWiki\Extension\Translate\Statistics\MessageGroupStats;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MessageGroupTestTrait;
use MockWikiMessageGroup;

/**
 * @license GPL-2.0-or-later
 * @group Database
 * @covers \MediaWiki\Extension\Translate\Synchronization\CompleteExternalTranslationMaintenanceScript
 */
class CompleteExternalTranslationMaintenanceScriptTest extends MaintenanceBaseTestCase {
	use MessageGroupTestTrait;

	protected function getMaintenanceClass() {
		return CompleteExternalTranslationMaintenanceScript::class;
	}

	protected function setUp(): void {
		parent::setUp();
		$this->setupGroupTestEnvironmentWithGroups( $this, [
			'test-group' => new MockWikiMessageGroup( 'test-group', [ 'ugakey' => '$1 of $2' ] ),
			'other-group' => new MockWikiMessageGroup( 'other-group', [ 'otherkey' => 'Other' ] ),
		] );
		$this->overrideConfigValue( ConfigNames::GroupSynchronizationCache, true );
	}

	public function testRefreshesStatsWhenSyncEnds(): void {
		$this->createFuzzyTranslation( 'Ugakey', '$1 of $2', '$1 van $2', 'test-group' );
		$this->createFuzzyTranslation( 'Otherkey', 'Other', 'Ander', 'other-group' );

		$groupSyncCache = Services::getInstance()->getGroupSynchronizationCache();
		$groupSyncCache->markGroupForSync( 'test-group' );
		$groupSyncCache->markGroupForSync( 'other-group' );

		$this->expectOutputRegex( '/^Refreshed the stats of groups: [\w-]+, [\w-]+\. Time: /' );
		$this->maintenance->execute();

		foreach ( [ 'test-group', 'other-group' ] as $groupId ) {
			$this->assertFalse( $groupSyncCache->isGroupBeingProcessed( $groupId ), "Sync of $groupId has ended" );
			$stats = MessageGroupStats::forItem( $groupId, 'nl', MessageGroupStats::FLAG_CACHE_ONLY );
			$this->assertSame( 0, $stats[MessageGroupStats::TRANSLATED], "Stored translated count of $groupId" );
			$this->assertSame( 1, $stats[MessageGroupStats::FUZZY], "Stored fuzzy count of $groupId" );
		}
	}

	/** Store the stats, then add a fuzzy tag without an edit, as UpdateMessageJob does. */
	private function createFuzzyTranslation(
		string $key, string $definition, string $translation, string $groupId
	): void {
		$this->insertPage( "MediaWiki:$key/en", $definition );
		$translationTitle = $this->insertPage( "MediaWiki:$key/nl", $translation )['title'];

		$stats = MessageGroupStats::forItem( $groupId, 'nl', MessageGroupStats::FLAG_IMMEDIATE_WRITES );
		$this->assertSame( 1, $stats[MessageGroupStats::TRANSLATED], "Stats of $groupId before the sync" );

		$this->getDB()->newInsertQueryBuilder()
			->insertInto( 'revtag' )
			->row( [
				'rt_type' => RevTagStore::FUZZY_TAG,
				'rt_page' => $translationTitle->getId(),
				'rt_revision' => $translationTitle->getLatestRevID(),
			] )
			->caller( __METHOD__ )
			->execute();
	}
}
