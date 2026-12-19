<?php
declare( strict_types = 1 );

use MediaWiki\Extension\Translate\Validation\Validators\UnicodePluralValidator;

/**
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\Validation\Validators\UnicodePluralValidator
 */
class UnicodePluralValidatorTest extends BaseValidatorTestCase {
	/** @dataProvider provideTestCases */
	public function test( ...$params ) {
		$this->runValidatorTests( new UnicodePluralValidator(), 'plural', ...$params );
	}

	public static function provideTestCases() {
		yield [
			'{{PLURAL|one=a|b}}',
			'a',
			[ 'missing' ],
			'Missing plural is an issue'
		];

		yield [
			'a',
			'{{PLURAL|one=a|b}}',
			[ 'unsupported' ],
			'Plural in an unsupported message is an issue'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=aa|bb}}',
			[],
			'Correct plural syntax is not an issue'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=a|two=b|c}}',
			[ 'forms' ],
			'Extra plural forms are an issue'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=a|two=b|c}}',
			[],
			'Extra plural forms are not an issue for languages without plural rules',
			'x-unknown'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|tuuli=a|b}}',
			[ 'forms' ],
			'Unknown plural forms are an issue even for languages without plural rules',
			'x-unknown'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|a}}',
			[],
			'Fewer plural forms are not an issue for languages without plural rules',
			'x-unknown'
		];

		yield [
			'{{PLURAL|one=%{count} contribution in the last year|%{count} contributions in the last year}}',
			'{{PLURAL|one=%{count} укладзена летась}',
			[ 'syntax' ],
			'Missing closing brace without known plural rules',
			'be-tarask'
		];

		yield [
			'{{PLURAL|one=%{count} contribution on %{date}|%{count} contributions on %{date}}}',
			'{{PLURAL|one=%{count} укладзена %{date}}',
			[ 'syntax' ],
			'A variable closing brace cannot close the plural',
			'be-tarask'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=a|b}} {{PLURAL|one=c|d}',
			[ 'syntax' ],
			'A valid plural does not hide an unclosed plural'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=a|b} {{PLURAL|one=c|d}}',
			[ 'syntax' ],
			'An unclosed plural cannot consume the next plural'
		];

		yield [
			'{{PLURAL|one=a|b}}',
			'{{PLURAL|one=a %{date}|b %{date}}}',
			[],
			'A variable can end the last plural form'
		];
	}
}
