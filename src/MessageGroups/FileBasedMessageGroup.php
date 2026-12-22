<?php
/**
 * This file a contains a message group implementation.
 *
 * @file
 * @author Niklas Laxström
 * @copyright Copyright © 2010-2013, Niklas Laxström
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\Translate\MessageGroups;

use DomainException;
use InvalidArgumentException;
use MediaWiki\Extension\Translate\FileFormatSupport\AndroidCodeMapper;
use MediaWiki\Extension\Translate\FileFormatSupport\SimpleFormat;
use MediaWiki\Extension\Translate\MessageGroupConfiguration\MetaYamlSchemaExtender;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroupCache;
use MediaWiki\Extension\Translate\MessageLoading\MessageCollection;
use MediaWiki\Extension\Translate\MessageLoading\MessageDefinitions;
use MediaWiki\Extension\Translate\Services;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use RuntimeException;

/**
 * This class implements default behavior for file based message groups.
 *
 * File based message groups are primary type of groups at translatewiki.net,
 * while other projects may use mainly page translation message groups, or
 * custom type of message groups.
 * @since 2026.09
 * @author Niklas Laxström
 * @author Siebrand Mazeland
 * @ingroup MessageGroup
 */
class FileBasedMessageGroup extends MessageGroupBase implements MetaYamlSchemaExtender {
	public const NO_FILE_FORMAT = 1;

	/** @var array|null */
	protected $reverseCodeMap;

	/**
	 * Constructs a FileBasedMessageGroup from any normal message group.
	 * Useful for doing special Gettext exports from any group.
	 * @param MessageGroup $group
	 * @param string $targetPattern Value for FILES.targetPattern
	 * @return self
	 */
	public static function newFromMessageGroup(
		MessageGroup $group,
		string $targetPattern = ''
	) {
		$conf = [
			'BASIC' => [
				'class' => self::class,
				'id' => $group->getId(),
				'label' => $group->getLabel(),
				'namespace' => $group->getNamespace(),
			],
			'FILES' => [
				'sourcePattern' => '',
				'targetPattern' => $targetPattern,
			],
		];

		$group = Services::getInstance()->getMessageGroupFactory()->createGroup( $conf );
		if ( !$group instanceof self ) {
			$actual = get_class( $group );
			throw new DomainException( "Expected FileBasedMessageGroup, got $actual" );
		}

		return $group;
	}

	public function getFFS(): SimpleFormat {
		$format = $this->conf['FILES']['format'] ?? null;
		$class = $this->conf['FILES']['class'] ?? null;

		if ( $format !== null ) {
			return Services::getInstance()->getFileFormatFactory()->create( $format, $this );
		} elseif ( $class !== null ) {
			return Services::getInstance()->getFileFormatFactory()->loadInstance( $class, $this );
		} else {
			throw new RuntimeException(
				'FileFormatSupport class/format is not set for "' . $this->getId() . '".',
				self::NO_FILE_FORMAT
			);
		}
	}

	/** @inheritDoc */
	public function exists(): bool {
		return $this->getMessageGroupCache( $this->getSourceLanguage() )->exists();
	}

	/** @inheritDoc */
	public function load( $code ) {
		$ffs = $this->getFFS();
		$data = $ffs->read( $code );

		return $data ? $data['MESSAGES'] : [];
	}

	/**
	 * @param string $code Language tag.
	 * @return array Array with keys MESSAGES, AUTHORS and EXTRA, containing only primitive values.
	 * @since 2020.04
	 */
	public function parseExternal( string $code ): array {
		$supportedKeys = [ 'MESSAGES', 'AUTHORS', 'EXTRA' ];

		$parsedData = $this->getFFS()->read( $code );

		// Ensure we return correct keys
		$data = [];
		foreach ( $supportedKeys as $key ) {
			$data[$key] = $parsedData[$key] ?? [];
		}

		return $data;
	}

	/**
	 * @param string $code Language code.
	 * @return string
	 */
	public function getSourceFilePath( $code ) {
		if ( $this->isSourceLanguage( $code ) ) {
			$pattern = $this->conf['FILES']['definitionFile'] ?? null;
			if ( $pattern !== null ) {
				return $this->replaceVariables( $pattern, $code );
			}
		}

		$pattern = $this->conf['FILES']['sourcePattern'] ?? null;
		if ( $pattern === null ) {
			throw new RuntimeException( 'No source file pattern defined.' );
		}

		return $this->replaceVariables( $pattern, $code );
	}

	public function getTargetFilename( string $code ): string {
		// Check if targetPattern explicitly defined
		$pattern = $this->conf['FILES']['targetPattern'] ?? null;
		if ( $pattern !== null ) {
			return $this->replaceVariables( $pattern, $code );
		}

		// Check if definitionFile is explicitly defined
		if ( $this->isSourceLanguage( $code ) ) {
			$pattern = $this->conf['FILES']['definitionFile'] ?? null;
		}

		// Fallback to sourcePattern which must be defined
		$pattern ??= $this->conf['FILES']['sourcePattern'] ?? null;

		if ( $pattern === null ) {
			throw new RuntimeException( 'No source file pattern defined.' );
		}

		// For exports, the scripts take output directory. We want to
		// return a path where the prefix is current directory instead
		// of full path of the source location.
		$pattern = str_replace( '%GROUPROOT%', '.', $pattern );
		return $this->replaceVariables( $pattern, $code );
	}

	/**
	 * @param string $pattern
	 * @param string $code Language code.
	 * @return string
	 * @since 2014.02 Made public
	 */
	public function replaceVariables( $pattern, $code ) {
		global $IP, $wgTranslateGroupRoot;

		$variables = [
			'%CODE%' => $this->mapCode( $code ),
			'%MWROOT%' => $IP,
			'%GROUPROOT%' => $wgTranslateGroupRoot,
			'%GROUPID%' => $this->getId(),
		];

		return str_replace( array_keys( $variables ), array_values( $variables ), $pattern );
	}

	/**
	 * Map an internal MediaWiki language code to the code used in the exported file.
	 *
	 * Resolution order:
	 *  1. An explicit FILES.codeMap entry always wins (manual override).
	 *  2. If FILES.codeMapAlgorithm is set, the corresponding deterministic
	 *     transformer computes the value for codes not present in codeMap.
	 *  3. Otherwise the code is returned unchanged, unless it collides with a
	 *     target of the reverse map (guarding against ambiguous exports).
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public function mapCode( $code ) {
		$codeMap = $this->conf['FILES']['codeMap'] ?? [];
		$algorithm = $this->conf['FILES']['codeMapAlgorithm'] ?? null;

		if ( !$codeMap && $algorithm === null ) {
			return $code;
		}

		// 1. Explicit overrides always take precedence.
		if ( isset( $codeMap[$code] ) ) {
			return $codeMap[$code];
		}

		// 2. Deterministic algorithm, when opted in for this group.
		if ( $algorithm !== null ) {
			$mapped = $this->mapCodeWithAlgorithm( $algorithm, $code );
			if ( $mapped !== null ) {
				return $mapped;
			}
		}

		// 3. Guard against a raw code that is really the target of a manual
		// mapping (e.g. someone requesting "iw" directly when he->iw is mapped).
		if ( $codeMap ) {
			if ( $this->reverseCodeMap === null ) {
				$this->reverseCodeMap = array_flip( $codeMap );
			}

			if ( isset( $this->reverseCodeMap[$code] ) ) {
				return 'x-invalidLanguageCode';
			}
		}

		return $code;
	}

	/**
	 * Apply a named, deterministic code-mapping algorithm.
	 *
	 * @param string $algorithm Algorithm identifier from FILES.codeMapAlgorithm.
	 * @param string $code Internal MediaWiki language code.
	 * @return string|null Mapped code, or null if the algorithm leaves the code unchanged.
	 */
	private function mapCodeWithAlgorithm( string $algorithm, string $code ): ?string {
		switch ( $algorithm ) {
			case 'android':
				return ( new AndroidCodeMapper() )->map( $code );
			default:
				throw new InvalidArgumentException(
					"Unknown FILES.codeMapAlgorithm '$algorithm' in group '{$this->getId()}'."
				);
		}
	}

	public static function getExtraSchema(): array {
		$schema = [
			'root' => [
				'_type' => 'array',
				'_children' => [
					'FILES' => [
						'_type' => 'array',
						'_children' => [
							'class' => [
								'_description' => 'Deprecated since 2026.12. Use FILES.format for built-in formats.',
								'_type' => 'text'
							],
							'format' => [
								'_type' => 'text'
							],
							'codeMap' => [
								'_type' => 'array',
								'_ignore_extra_keys' => true,
								'_children' => [],
							],
							'codeMapAlgorithm' => [
								'_type' => 'enum',
								'_values' => [ 'none', 'android' ],
							],
							'definitionFile' => [
								'_type' => 'text',
							],
							'sourcePattern' => [
								'_type' => 'text',
								'_not_empty' => true,
							],
							'targetPattern' => [
								'_type' => 'text',
							],
						]
					]
				]
			]
		];

		return $schema;
	}

	/** @inheritDoc */
	public function getKeys() {
		$cache = $this->getMessageGroupCache( $this->getSourceLanguage() );
		if ( !$cache->exists() ) {
			return array_keys( $this->getDefinitions() );
		} else {
			return $cache->getKeys();
		}
	}

	/** @inheritDoc */
	public function initCollection( $code ) {
		$namespace = $this->getNamespace();
		$messages = [];

		$cache = $this->getMessageGroupCache( $this->getSourceLanguage() );
		if ( $cache->exists() ) {
			foreach ( $cache->getKeys() as $key ) {
				$messages[$key] = $cache->get( $key );
			}
		}

		$definitions = new MessageDefinitions( $messages, $namespace );
		$collection = MessageCollection::newFromDefinitions( $definitions, $code );
		$this->setTags( $collection );

		return $collection;
	}

	/** @inheritDoc */
	public function getMessage( $key, $code ) {
		$cache = $this->getMessageGroupCache( $code );
		if ( $cache->exists() ) {
			$msg = $cache->get( $key );

			if ( $msg !== false ) {
				return $msg;
			}

			// The key often comes from a page title, which has the first letter in upper
			// case. Try the key with a lower case first letter before the slow loop below.
			$lcKey = lcfirst( $key );
			$msg = $lcKey !== $key ? $cache->get( $lcKey ) : false;

			if ( $msg !== false ) {
				return $msg;
			}

			// Try harder. Only the first letter of a title is case-insensitive, so normalise
			// the key the same way as MessageIndex does. Keys that differ in other letters
			// are different messages.
			$nkey = str_replace( ' ', '_', $lcKey );
			$keys = $cache->getKeys();

			foreach ( $keys as $k ) {
				if ( $nkey === str_replace( ' ', '_', lcfirst( $k ) ) ) {
					return $cache->get( $k );
				}
			}

			return null;
		} else {
			return null;
		}
	}

	public function getMessageGroupCache( string $code ): MessageGroupCache {
		$cacheFilePath = Utilities::cacheFile(
			"translate_groupcache-{$this->getId()}/{$code}.cdb"
		);

		return new MessageGroupCache( $this, $code, $cacheFilePath );
	}

	public function getSourceLanguage(): string {
		// This is set in FileBasedMessageGroupFactory, so the fallback is only used if
		// something is creating these groups manually.
		return $this->conf['BASIC']['sourcelanguage'] ?? 'en';
	}
}

/** @deprecated class alias since 2026.09 */
class_alias( FileBasedMessageGroup::class, 'FileBasedMessageGroup' );
