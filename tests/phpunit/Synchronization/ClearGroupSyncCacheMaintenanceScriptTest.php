<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Synchronization;

use MediaWiki\Extension\Translate\ConfigNames;
use MediaWiki\Extension\Translate\Services;
use MediaWiki\Maintenance\MaintenanceFatalError;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;

/**
 * @license GPL-2.0-or-later
 * @group Database
 * @covers \MediaWiki\Extension\Translate\Synchronization\ClearGroupSyncCacheMaintenanceScript
 */
class ClearGroupSyncCacheMaintenanceScriptTest extends MaintenanceBaseTestCase {
	private GroupSynchronizationCache $groupSyncCache;

	protected function getMaintenanceClass() {
		return ClearGroupSyncCacheMaintenanceScript::class;
	}

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValue( ConfigNames::GroupSynchronizationCache, true );
		$this->groupSyncCache = Services::getInstance()->getGroupSynchronizationCache();
	}

	public function testClearGroupInSync(): void {
		$this->groupSyncCache->markGroupForSync( 'group-in-sync' );

		$this->maintenance->setOption( 'group', 'group-in-sync' );
		$this->maintenance->execute();

		$this->assertFalse( $this->groupSyncCache->isGroupBeingProcessed( 'group-in-sync' ) );
		$this->expectOutputString( "Ended synchronization for group: group-in-sync\n" );
	}

	public function testClearGroupInReview(): void {
		$this->groupSyncCache->markGroupAsInReview( 'group-in-review' );
		$this->groupSyncCache->markGroupAsInReview( 'other-group' );

		$this->maintenance->setOption( 'group', 'group-in-review' );
		$this->maintenance->execute();

		$this->assertFalse( $this->groupSyncCache->isGroupInReview( 'group-in-review' ) );
		$this->assertTrue(
			$this->groupSyncCache->isGroupInReview( 'other-group' ),
			'Other groups are left in review'
		);
		$this->expectOutputString( "Removed group from review: group-in-review\n" );
	}

	public function testClearGroupInSyncAndReview(): void {
		$this->groupSyncCache->markGroupForSync( 'test-group' );
		$this->groupSyncCache->markGroupAsInReview( 'test-group' );

		$this->maintenance->setOption( 'group', 'test-group' );
		$this->maintenance->execute();

		$this->assertFalse( $this->groupSyncCache->isGroupBeingProcessed( 'test-group' ) );
		$this->assertFalse( $this->groupSyncCache->isGroupInReview( 'test-group' ) );
	}

	public function testClearUnknownGroup(): void {
		$this->maintenance->setOption( 'group', 'unknown-group' );

		$this->expectException( MaintenanceFatalError::class );
		$this->expectOutputString( "unknown-group is currently not being processed or in review\n" );
		$this->maintenance->execute();
	}

	public function testClearAll(): void {
		$this->groupSyncCache->markGroupForSync( 'group-in-sync' );
		$this->groupSyncCache->markGroupAsInReview( 'group-in-review' );
		$this->groupSyncCache->markGroupAsInReview( 'other-group-in-review' );

		$this->maintenance->setOption( 'all', true );
		$this->maintenance->execute();

		$this->assertSame( [], $this->groupSyncCache->getGroupsInSync() );
		$this->assertSame( [], $this->groupSyncCache->getGroupsInReview() );
	}
}
