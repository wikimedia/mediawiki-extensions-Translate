<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\MessageGroupProcessing;

use DependencyWrapper;
use MediaWikiUnitTestCase;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\Translate\MessageGroupProcessing\CachedMessageGroupFactoryLoader
 * @license GPL-2.0-or-later
 */
class CachedMessageGroupFactoryLoaderTest extends MediaWikiUnitTestCase {
	private const GENUINE_DATA = [ 'groups' => [ 'genuine' => 'data' ] ];
	private const FORGED_DATA = [ 'groups' => [ 'echo forged' => 'system' ] ];

	private HashBagOStuff $bag;
	private WANObjectCache $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->bag = new HashBagOStuff();
		$this->cache = new WANObjectCache( [ 'cache' => $this->bag ] );
	}

	/** A factory that returns its data as the groups, and counts how often it generates the data. */
	private function newFactory(
		string $cacheKey,
		array $data = self::GENUINE_DATA
	): CachedMessageGroupFactory {
		return new class( $cacheKey, $data ) implements CachedMessageGroupFactory {
			public int $generated = 0;

			public function __construct(
				private readonly string $cacheKey,
				private readonly array $data
			) {
			}

			public function getCacheKey(): string {
				return $this->cacheKey;
			}

			public function getCacheVersion(): int {
				return 1;
			}

			public function getDependencies(): array {
				return [];
			}

			/** @inheritDoc */
			public function getData( IReadableDatabase $db ) {
				$this->generated++;
				return $this->data;
			}

			/** @inheritDoc */
			public function createGroups( $data ): array {
				return $data;
			}
		};
	}

	private function newLoader(
		CachedMessageGroupFactory $factory,
		string $secretKey = 'secret'
	): CachedMessageGroupFactoryLoader {
		$dbProvider = $this->createMock( IConnectionProvider::class );
		$db = $this->createMock( IReadableDatabase::class );
		// Database::getCacheSetOptions() reads the lag status of the connection
		$db->method( 'getSessionLagStatus' )->willReturn( [ 'lag' => 0, 'since' => microtime( true ) ] );
		$dbProvider->method( 'getReplicaDatabase' )->willReturn( $db );
		return new CachedMessageGroupFactoryLoader( $this->cache, $dbProvider, $factory, $secretKey );
	}

	/**
	 * The key under which the cache backend holds the value of a factory. A loader stores
	 * an entry first, so that the test does not depend on how the loader names its key.
	 */
	private function getBackendKey( string $factoryCacheKey ): string {
		$this->newLoader( $this->newFactory( $factoryCacheKey ) )->getGroups();
		$storedKeys = array_keys( TestingAccessWrapper::newFromObject( $this->bag )->bag );
		foreach ( $storedKeys as $key ) {
			if ( str_ends_with( $key, ":$factoryCacheKey|#|v" ) ) {
				return $key;
			}
		}
		$this->fail( "The loader stored no entry for $factoryCacheKey" );
	}

	/**
	 * Write a value to the backend as a client with access to it would, without the loader.
	 * @param string $factoryCacheKey
	 * @param mixed $value
	 */
	private function writeToBackend( string $factoryCacheKey, $value ): void {
		$this->bag->set(
			$this->getBackendKey( $factoryCacheKey ),
			// A time in the future: the cache treats the value as current in every run
			[ 0 => 1, 1 => $value, 2 => 86400, 3 => (float)( time() + 60 ), 5 => 1 ]
		);
	}

	public function testSignedEntryIsUsed() {
		$factory = $this->newFactory( 'test-groups' );

		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 1, $factory->generated, 'The second loader uses the cached data' );
	}

	public static function provideForgedEntries() {
		$forgedBlob = serialize( new DependencyWrapper( self::FORGED_DATA, [] ) );
		yield 'unsigned data' => [ new DependencyWrapper( self::FORGED_DATA, [] ) ];
		yield 'wrong signature' => [ [ 'blob' => $forgedBlob, 'hmac' => str_repeat( '0', 64 ) ] ];
		yield 'no signature' => [ [ 'blob' => $forgedBlob ] ];
		yield 'not a string' => [ [ 'blob' => [ $forgedBlob ], 'hmac' => [ 'x' ] ] ];
	}

	/** @dataProvider provideForgedEntries */
	public function testForgedEntryIsNotUsed( $forgedValue ) {
		$factory = $this->newFactory( 'test-groups' );
		$this->writeToBackend( 'test-groups', $forgedValue );

		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 1, $factory->generated );

		// The forged entry is removed: the next request stores a signed entry, and the
		// request after that uses it.
		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 2, $factory->generated );
	}

	public function testEntryOfAnotherFactoryIsNotUsed() {
		$otherFactory = $this->newFactory( 'other-groups' );
		$this->newLoader( $otherFactory )->getGroups();
		$entryOfOtherFactory = $this->bag->get( $this->getBackendKey( 'other-groups' ) );
		$this->assertIsArray( $entryOfOtherFactory, 'The other factory stored its data' );

		$factory = $this->newFactory( 'test-groups' );
		$this->bag->set( $this->getBackendKey( 'test-groups' ), $entryOfOtherFactory );

		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 1, $factory->generated, 'The entry signed for the other factory is not used' );
	}

	public function testDataThatCannotBeSerializedIsNotCached() {
		$data = [ 'groups' => [ 'closure' => static fn () => null ] ];
		$factory = $this->newFactory( 'test-groups', $data );

		$this->assertSame( $data, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( $data, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 2, $factory->generated );
	}

	public function testEntrySignedWithAnotherSecretIsNotUsed() {
		$factory = $this->newFactory( 'test-groups' );
		$this->newLoader( $factory, 'other secret' )->getGroups();
		$this->assertSame( 1, $factory->generated );

		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory )->getGroups() );
		$this->assertSame( 2, $factory->generated, 'The entry signed with the other secret is not used' );
	}

	public function testCacheIsNotUsedWithoutSecret() {
		$factory = $this->newFactory( 'test-groups' );

		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory, '' )->getGroups() );
		$this->assertSame( self::GENUINE_DATA, $this->newLoader( $factory, '' )->getGroups() );
		$this->assertSame( 2, $factory->generated );
		$storedKeys = array_keys( TestingAccessWrapper::newFromObject( $this->bag )->bag );
		$this->assertSame( [], $storedKeys, 'Nothing is stored without a secret' );
	}
}
