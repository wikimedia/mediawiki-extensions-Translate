<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\MessageGroupProcessing;

use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\Language\Language;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroupSubscriptionPresentationModel
 * @group Database
 */
class MessageGroupSubscriptionPresentationModelTest extends MediaWikiIntegrationTestCase {
	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'Echo' );
	}

	private function makeEvent( int $id ): Event {
		return Event::newFromRow( (object)[
			'event_id' => $id,
			'event_type' => 'translate-mgs-message-added',
			'event_page_id' => 0,
			'event_deleted' => 0,
			'event_agent_id' => $this->getTestSysop()->getUser()->getId(),
			'event_extra' => $this->getServiceContainer()->getJsonCodec()->serialize( [
				'groupId' => 'page-Example',
				'groupLabel' => 'Example',
				'changes' => [ MessageGroupSubscription::STATE_ADDED => [ "Example/$id" => [] ] ],
			] ),
			'event_timestamp' => wfTimestampNow(),
		] );
	}

	private function makeModel( Event $event ): MessageGroupSubscriptionPresentationModel {
		$language = $this->getServiceContainer()->getLanguageFactory()->getLanguage( 'qqx' );
		$user = $this->getTestUser()->getUser();
		// The constructor is protected; the factory needs the notification type registered.
		return new class( $event, $language, $user ) extends MessageGroupSubscriptionPresentationModel {
			public function __construct( Event $event, Language $language, User $user ) {
				parent::__construct( $event, $language, $user, 'web' );
			}
		};
	}

	public function testPrimaryLink(): void {
		$link = $this->makeModel( $this->makeEvent( 1 ) )->getPrimaryLink();
		$this->assertStringContainsString( 'Special:Translate/page-Example', urldecode( $link['url'] ) );
	}

	public function testPrimaryLinkOfBundle(): void {
		$event = $this->makeEvent( 1 );
		$event->setBundledEvents( [ $this->makeEvent( 2 ) ] );

		$link = $this->makeModel( $event )->getPrimaryLink();
		$this->assertIsArray( $link, 'a bundle has a link too (T400310)' );
		$this->assertStringContainsString( 'Special:Translate/page-Example', urldecode( $link['url'] ) );
	}
}
