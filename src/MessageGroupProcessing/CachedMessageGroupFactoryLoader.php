<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\MessageGroupProcessing;

use CachedMessageGroupLoader;
use DependencyWrapper;
use Exception;
use MediaWiki\Extension\Translate\LogNames;
use MediaWiki\Logger\LoggerFactory;
use MessageGroup;
use MessageGroupLoader;
use Wikimedia\LightweightObjectStore\ExpirationAwareness;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\Database;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Loads and manages message group factory loaders
 * @since 2024.05
 * @license GPL-2.0-or-later
 * @author Niklas Laxström
 */
class CachedMessageGroupFactoryLoader implements CachedMessageGroupLoader, MessageGroupLoader {
	private WANObjectCache $cache;
	private IConnectionProvider $dbProvider;
	private string $cacheKey;
	private string $checkKey;
	private CachedMessageGroupFactory $factory;
	private string $secretKey;
	private const CACHE_TTL = ExpirationAwareness::TTL_DAY;

	// $secretKey signs the cached data. If it is empty, the cache is not used.
	public function __construct(
		WANObjectCache $cache,
		IConnectionProvider $dbProvider,
		CachedMessageGroupFactory $factory,
		string $secretKey
	) {
		$this->cache = $cache;
		// Signed data has a key of its own, so that code from before the signature never
		// reads it. The check key is the old key: both see each other's purges.
		$this->cacheKey = $cache->makeKey( 'translate-mg-signed', $factory->getCacheKey() );
		$this->checkKey = $cache->makeKey( 'translate-mg', $factory->getCacheKey() );
		$this->factory = $factory;
		$this->dbProvider = $dbProvider;
		$this->secretKey = $secretKey;
	}

	/** @return MessageGroup[] */
	public function getGroups(): array {
		return $this->factory->createGroups( $this->getCachedValue()->getValue() );
	}

	/** @return MessageGroup[] */
	public function recache(): array {
		$this->cache->touchCheckKey( $this->checkKey );
		return $this->factory->createGroups(
			$this->factory->getData( $this->dbProvider->getPrimaryDatabase() )
		);
	}

	public function clearCache(): void {
		$this->cache->delete( $this->cacheKey );
	}

	private function getCachedValue(): DependencyWrapper {
		if ( $this->secretKey === '' ) {
			return $this->getCacheData();
		}

		$generated = $checked = null;
		$signedValue = $this->cache->getWithSetCallback(
			$this->cacheKey,
			self::CACHE_TTL,
			function ( $oldValue, &$ttl, array &$setOpts ) use ( &$generated ) {
				$generated = $this->getCacheData( $setOpts );
				try {
					return $this->sign( $generated );
				} catch ( Exception ) {
					// Data that cannot be serialized, such as a Closure from a hook, cannot
					// be stored in a cache backend either.
					$ttl = WANObjectCache::TTL_UNCACHEABLE;
					return false;
				}
			},
			[
				// avoid stampedes (mutex)
				'lockTSE' => 30,
				'checkKeys' => [ $this->checkKey ],
				'touchedCallback' => function ( $signedValue ) use ( &$checked ) {
					$wrapper = $this->verify( $signedValue );
					$checked = [ $signedValue, $wrapper ];
					if ( $wrapper === null ) {
						return time();
					}
					return $wrapper->isExpired() ? time() : null;
				},
				'version' => $this->factory->getCacheVersion(),
			]
		);

		if ( $generated !== null ) {
			return $generated;
		}

		// The cache can return a value that touchedCallback rejected, while another request
		// regenerates it. Use the result of that check, or check what was returned.
		$isChecked = $checked !== null && $checked[0] === $signedValue;
		// @phan-suppress-next-line PhanTypeArraySuspiciousNull Set by reference in touchedCallback
		$wrapper = $isChecked ? $checked[1] : $this->verify( $signedValue );
		if ( $wrapper === null ) {
			LoggerFactory::getInstance( LogNames::MAIN )->warning(
				'Ignored a cached message group value without a valid signature',
				[ 'cacheKey' => $this->cacheKey ]
			);
			$this->cache->delete( $this->cacheKey, WANObjectCache::HOLDOFF_TTL_NONE );
			return $this->getCacheData();
		}

		return $wrapper;
	}

	/**
	 * The factories turn the cached data into function calls, class names and file
	 * includes. The signature shows that this wiki generated the data, and not another
	 * writer to the cache backend.
	 * @return array{blob:string,hmac:string}
	 */
	private function sign( DependencyWrapper $wrapper ): array {
		$blob = serialize( $wrapper );
		return [ 'blob' => $blob, 'hmac' => $this->getHmac( $blob ) ];
	}

	/**
	 * @param mixed $signedValue Value from the cache
	 * @return DependencyWrapper|null Null if the value was not signed by sign()
	 */
	private function verify( $signedValue ): ?DependencyWrapper {
		if ( !is_array( $signedValue ) ) {
			return null;
		}
		$blob = $signedValue['blob'] ?? null;
		$hmac = $signedValue['hmac'] ?? null;
		if ( !is_string( $blob ) || !is_string( $hmac ) ) {
			return null;
		}
		if ( !hash_equals( $this->getHmac( $blob ), $hmac ) ) {
			return null;
		}

		$wrapper = unserialize( $blob );
		return $wrapper instanceof DependencyWrapper ? $wrapper : null;
	}

	private function getHmac( string $blob ): string {
		// The cache key and the version are part of the signed text, so that a signed
		// value of one factory, wiki or data format is not valid for another.
		$signedText = $this->cacheKey . "\n" . $this->factory->getCacheVersion() . "\n" . $blob;
		return hash_hmac( 'sha256', $signedText, $this->secretKey );
	}

	private function getCacheData( array &$setOpts = [] ): DependencyWrapper {
		$dbr = $this->dbProvider->getReplicaDatabase();

		// Some factories may not use the database, in which case this is superflous.
		// Having it here for simplicity.
		$setOpts += Database::getCacheSetOptions( $dbr );

		$wrapper = new DependencyWrapper(
			$this->factory->getData( $dbr ),
			$this->factory->getDependencies()
		);
		$wrapper->initialiseDeps();
		return $wrapper;
	}
}
