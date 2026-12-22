<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\FileFormatSupport;

use InvalidArgumentException;
use MediaWiki\Extension\Translate\MessageGroups\FileBasedMessageGroup;
use ReflectionClass;
use Wikimedia\ObjectFactory\ObjectFactory;

/**
 * A factory class used to instantiate instances of pre-provided File formats
 *
 * @author Abijeet Patro
 * @author Eugene Wang'ombe
 * @license GPL-2.0-or-later
 * @since 2023.05
 */
class FileFormatFactory {
	/**
	 * @var (string|array)[]
	 * @phpcs-require-sorted-array
	 */
	private const FORMATS = [
		'Amd' => AmdFormat::class,
		'AndroidXml' => AndroidXmlFormat::class,
		'Apple' => AppleFormat::class,
		'Dtd' => DtdFormat::class,
		'FlatPhp' => FlatPhpFormat::class,
		'Fluent' => FluentFormat::class,
		'Gettext' => GettextFormat::class,
		'Ini' => IniFormat::class,
		'Java' => JavaFormat::class,
		'Json' => JsonFormat::class,
		'PlainText' => PlainTextFormat::class,
		'Yaml' => [
			'class' => YamlFormat::class,
			'services' => [ 'Translate:Yaml' ],
		]
	];

	public function __construct(
		private readonly ObjectFactory $objectFactory,
	) {
	}

	/**
	 * Returns a FileFormat class instance based on the $format passed
	 *
	 * @param string $format FileFormat identifier
	 * @param FileBasedMessageGroup $group
	 * @return SimpleFormat
	 */
	public function create( string $format, FileBasedMessageGroup $group ): SimpleFormat {
		if ( !isset( self::FORMATS[$format] ) ) {
			throw new InvalidArgumentException(
				"FileFormatSupport: Unknown file format '$format' specified for group '{$group->getId()}'"
			);
		}

		return $this->objectFactory->createObject(
			$this->getSpec( $format ),
			[ 'extraArgs' => [ $group ] ]
		);
	}

	private function getSpec( string $format ): array {
		$spec = self::FORMATS[$format];
		return is_string( $spec ) ? [ 'class' => $spec ] : $spec;
	}

	/**
	 * @deprecated since 2026.12 Use create() with a registered format identifier.
	 * Retained for custom formats configured via FILES.class.
	 */
	public function loadInstance( string $class, FileBasedMessageGroup $group ): SimpleFormat {
		if ( !class_exists( $class ) ) {
			throw new InvalidArgumentException(
				"Could not find FileFormat class '$class' specified for group '{$group->getId()}'."
			);
		}

		// Resolve legacy aliases such as YamlFFS without matching custom subclasses.
		$canonicalClass = ( new ReflectionClass( $class ) )->getName();
		foreach ( array_keys( self::FORMATS ) as $format ) {
			if ( $this->getClassname( $format ) === $canonicalClass ) {
				wfDeprecatedMsg(
					"FILES.class is deprecated since Translate 2026.12. " .
					"Replace 'class: $class' with 'format: $format' in group '{$group->getId()}'.",
					'2026.12',
					'Translate'
				);
				return $this->create( $format, $group );
			}
		}

		return new $class( $group );
	}

	public function getClassname( string $format ): string {
		if ( !isset( self::FORMATS[$format] ) ) {
			throw new InvalidArgumentException( "Unknown format $format" );
		}

		return $this->getSpec( $format )['class'];
	}
}
