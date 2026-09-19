<?php
/**
 * This file contains an unmanaged message group implementation.
 *
 * @file
 * @author Niklas Laxström
 * @author Siebrand Mazeland
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\Translate\MessageGroups;

use MediaWiki\Content\TextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Translate\PageTranslation\Hooks;
use MediaWiki\Extension\Translate\PageTranslation\TranslatablePageInsertablesSuggester;
use MediaWiki\Extension\Translate\PageTranslation\TranslatablePageVariableValidator;
use MediaWiki\Extension\Translate\Services;
use MediaWiki\Extension\Translate\TranslatorInterface\Insertable\InsertablesSuggester;
use MediaWiki\Extension\Translate\Validation\ValidationRunner;
use MediaWiki\Linker\LinkTarget;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Wraps the translatable page sections into a message group.
 * @since 2026.09
 * @author Niklas Laxström
 * @author Siebrand Mazeland
 * @ingroup PageTranslation MessageGroup
 */
class WikiPageMessageGroup extends MessageGroupOld {
	/** @var int */
	protected $namespace = NS_TRANSLATIONS;

	/**
	 * @param string $id
	 * @param Title|string $title
	 * @param ?string $sourceLanguage
	 */
	public function __construct(
		protected $id,
		protected $title,
		private readonly ?string $sourceLanguage = null
	) {
	}

	/** @inheritDoc */
	public function getSourceLanguage(): string {
		return $this->sourceLanguage ?? $this->getTitle()->getPageLanguage()->getCode();
	}

	public function getTitle(): Title {
		if ( is_string( $this->title ) ) {
			$this->title = Title::newFromText( $this->title );
		}

		return $this->title;
	}

	/**
	 * Only used for caching to avoid repeating database queries
	 * for example during message index rebuild.
	 * @var array|null
	 */
	protected $definitions = null;
	/** @var string[][]|null Names of the variables defined in each unit, keyed like the definitions */
	private ?array $variableNames = null;

	/** @return string[] */
	public function getDefinitions() {
		if ( is_array( $this->definitions ) ) {
			return $this->definitions;
		}

		$title = $this->getTitle();

		$store = Services::getInstance()->getTranslationUnitStoreFactory()->getReaderForTitle( $title );

		$defs = [];
		$variableNames = [];

		foreach ( $store->getUnits() as $key => $section ) {
			[ $defs[$key], $names ] = $section->getDefinitionAndVariableNames();
			if ( $names ) {
				$variableNames[$key] = $names;
			}
		}

		$this->definitions = array_combine( $this->makeGroupKeys( array_keys( $defs ) ), array_values( $defs ) );
		$this->variableNames = array_combine(
			$this->makeGroupKeys( array_keys( $variableNames ) ),
			array_values( $variableNames )
		);

		return $this->definitions;
	}

	/**
	 * Returns the names of the variables declared with <tvar> in the given unit,
	 * including the "$" prefix.
	 * @param string $key Message key
	 * @return string[]
	 */
	public function getUnitVariableNames( string $key ): array {
		$this->getDefinitions();
		return $this->variableNames[$this->normalizeDefinitionKey( $key )] ?? [];
	}

	private function normalizeDefinitionKey( string $key ): string {
		return Title::newFromText( $key )?->getPrefixedDBkey() ?? $key;
	}

	/**
	 * @param string[] $keys
	 * @return string[]
	 */
	public function makeGroupKeys( array $keys ): array {
		$prefix = $this->getTitle()->getPrefixedDBkey() . '/';
		return array_map( static function ( string $key ) use ( $prefix ): string {
			return $prefix . str_replace( ' ', '_', $key );
		}, $keys );
	}

	/**
	 * Overriding the getLabel method and deriving the label from the title.
	 * Mainly to reduce the amount of data stored in the cache.
	 *
	 * @param IContextSource|null $context
	 * @return string
	 */
	public function getLabel( ?IContextSource $context = null ) {
		return $this->getTitle()->getPrefixedText();
	}

	/**
	 * Clear caches to avoid stale data.
	 *
	 * For example JobQueue can run for a longer time, and stale definitions would
	 * cause the total number of messages to be incorrect.
	 *
	 * @since 2016.04
	 */
	public function clearCaches() {
		$this->definitions = null;
		$this->variableNames = null;
	}

	/** @inheritDoc */
	public function load( $code ) {
		if ( $this->isSourceLanguage( $code ) ) {
			return $this->getDefinitions();
		}

		return [];
	}

	/**
	 * Returns of stored translation of message specified by the $key in language
	 * code $code.
	 *
	 * @param string $key Message key
	 * @param string $code Language code
	 * @param int $flags READ_* class constant bitfield
	 * @return string|null Stored translation or null.
	 */
	public function getMessage( $key, $code, $flags = IDBAccessObject::READ_LATEST ) {
		if ( $this->isSourceLanguage( $code ) ) {
			$stuff = $this->load( $code );
			return $stuff[$this->normalizeDefinitionKey( $key )] ?? null;
		}

		$title = Title::makeTitleSafe( $this->getNamespace(), "$key/$code" );
		if ( Hooks::$renderingContext ) {
			$revFlags = IDBAccessObject::READ_NORMAL; // bug T95753
		} else {
			$revFlags = ( $flags & IDBAccessObject::READ_LATEST ) == IDBAccessObject::READ_LATEST
				? IDBAccessObject::READ_LATEST
				: IDBAccessObject::READ_NORMAL;
		}
		$rev = MediaWikiServices::getInstance()
			->getRevisionLookup()
			->getRevisionByTitle( $title, 0, $revFlags );

		if ( !$rev ) {
			return null;
		}

		$content = $rev->getContent( SlotRecord::MAIN );
		return ( $content instanceof TextContent ) ? $content->getText() : null;
	}

	/** @return ValidationRunner */
	public function getValidator() {
		$validator = new ValidationRunner( $this->getId() );
		$validator->setValidators( [
			[ 'id' => 'MediaWikiPlural' ],
			[ 'id' => 'MediaWikiGender' ],
			[ 'id' => 'BraceBalance' ],
			[
				'class' => TranslatablePageVariableValidator::class,
				'params' => $this,
				// Some languages have to replace a variable with its value, so only
				// warn the translator and do not mark the translation as outdated.
				'fuzzy' => false,
			],
		] );

		return $validator;
	}

	public function getInsertablesSuggester(): InsertablesSuggester {
		return new TranslatablePageInsertablesSuggester();
	}

	/** @inheritDoc */
	public function getDescription( ?IContextSource $context = null ) {
		$title = $this->getTitle()->getPrefixedText();
		$target = ":$title";
		$pageLanguageCode = $this->getSourceLanguage();
		$inLanguageCode = $context?->getLanguage()->getCode();
		$languageName = MediaWikiServices::getInstance()->getLanguageNameUtils()
			->getLanguageName( $pageLanguageCode, $inLanguageCode );

		$msg = wfMessage( 'translate-tag-page-desc', $title, $target, $languageName, $pageLanguageCode );
		self::addContext( $msg, $context );

		return $msg->plain();
	}

	/** @inheritDoc */
	public function getRelatedPage(): ?LinkTarget {
		return $this->getTitle();
	}
}

/** @deprecated class alias since 2026.09 */
class_alias( WikiPageMessageGroup::class, 'WikiPageMessageGroup' );
