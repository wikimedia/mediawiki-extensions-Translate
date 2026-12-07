<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Utilities;

use InvalidArgumentException;
use MediaWiki\Extension\Translate\ConfigNames;
use MediaWiki\MediaWikiServices;
use RuntimeException;
use Spyc;
use function spyc_load;
use function yaml_emit;
use function yaml_parse;

/**
 * A wrapper class to provide interface to parse
 * and generate YAML files with phpyaml or spyc backend.
 * @author Ævar Arnfjörð Bjarmason
 * @author Niklas Laxström
 * @copyright Copyright © 2009-2013, Niklas Laxström, Ævar Arnfjörð Bjarmason
 * @license GPL-2.0-or-later
 */
class Yaml {
	/**
	 * Get the name of the YAML library to use.
	 *
	 * If $wgTranslateYamlLibrary is null, use phpyaml if it is installed, else spyc.
	 *
	 * @return string 'phpyaml', 'spyc' or the configured value
	 * @since 2026.12
	 */
	public static function getLibrary(): string {
		$configuredLibrary = MediaWikiServices::getInstance()->getMainConfig()->get( ConfigNames::YamlLibrary );
		if ( $configuredLibrary !== null ) {
			return $configuredLibrary;
		}

		return function_exists( 'yaml_parse' ) ? 'phpyaml' : 'spyc';
	}

	public static function loadString( string $text ): array {
		switch ( self::getLibrary() ) {
			case 'phpyaml':
				// Harden: do not support unserializing objects.
				$previousValue = ini_set( 'yaml.decode_php', '0' );
				$ret = yaml_parse( $text );
				if ( $previousValue !== false ) {
					ini_set( 'yaml.decode_php', $previousValue );
				}

				if ( $ret === false ) {
					// Convert failures to exceptions
					throw new InvalidArgumentException( 'Invalid Yaml string' );
				}

				return $ret;
			case 'spyc':
				$yaml = spyc_load( $text );

				return self::fixSpycSpaces( $yaml );
			default:
				throw new RuntimeException( 'Unknown Yaml library' );
		}
	}

	private static function fixSpycSpaces( array &$yaml ): array {
		foreach ( $yaml as $key => &$value ) {
			if ( is_array( $value ) ) {
				self::fixSpycSpaces( $value );
			} elseif ( is_string( $value ) && $key === 'header' ) {
				$value = preg_replace( '~^\*~m', ' *', $value ) . "\n";
			}
		}

		return $yaml;
	}

	public static function load( string $file ): array {
		$text = file_get_contents( $file );

		return self::loadString( $text );
	}

	public static function dump( array $text ): string {
		switch ( self::getLibrary() ) {
			case 'phpyaml':
				return yaml_emit( $text, YAML_UTF8_ENCODING );
			case 'spyc':
				return Spyc::YAMLDump( $text );
			default:
				throw new RuntimeException( 'Unknown Yaml library' );
		}
	}
}
