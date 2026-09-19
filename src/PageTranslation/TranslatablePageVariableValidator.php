<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\PageTranslation;

use MediaWiki\Extension\Translate\MessageGroups\WikiPageMessageGroup;
use MediaWiki\Extension\Translate\MessageLoading\Message;
use MediaWiki\Extension\Translate\Validation\MessageValidator;
use MediaWiki\Extension\Translate\Validation\ValidationIssue;
use MediaWiki\Extension\Translate\Validation\ValidationIssues;

/**
 * Checks that the translation uses the variables defined with <tvar> in the
 * translation unit. Text that only looks like a variable, for example an amount
 * of money written as $1, is not a variable and is not checked.
 *
 * @license GPL-2.0-or-later
 * @since 2026.12
 */
class TranslatablePageVariableValidator implements MessageValidator {
	public function __construct( private readonly WikiPageMessageGroup $group ) {
	}

	public function getIssues( Message $message, string $targetLanguage ): ValidationIssues {
		$issues = new ValidationIssues();
		$translation = $message->translation() ?? '';

		$names = $this->group->getUnitVariableNames( $message->key() );
		if ( !$names ) {
			return $issues;
		}

		// Same matching as rendering, so that $1 is not found inside $10
		$markers = [];
		foreach ( $names as $name ) {
			$markers[$name] = "\0$name\0";
		}
		// A nested declaration can be consumed by an outer tvar in the definition.
		$definition = strtr( $message->definition(), $markers );
		$marked = strtr( $translation, $markers );
		$missingVariables = array_keys( array_filter(
			$markers,
			static fn ( string $marker ): bool =>
				str_contains( $definition, $marker ) && !str_contains( $marked, $marker )
		) );

		if ( $missingVariables ) {
			$issues->add( new ValidationIssue(
				'variable',
				'missing',
				'translate-checks-page-variables',
				[
					[ 'PLAIN-PARAMS', $missingVariables ],
					[ 'COUNT', count( $missingVariables ) ]
				]
			) );
		}

		return $issues;
	}
}
