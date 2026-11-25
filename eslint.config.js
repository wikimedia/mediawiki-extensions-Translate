'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	resources: [ 'resources/**' ],
	qunit: [ 'tests/qunit/**' ]
};

// Shared by resources and QUnit tests (was resources/.eslintrc.json)
const resourcesConfig = [
	wikimedia( 'client', 'jquery', 'mediawiki' ),
	{
		languageOptions: {
			globals: {
				Chart: 'readonly',
				moment: 'readonly'
			}
		},
		rules: {
			'max-len': 'off',
			'no-var': 'off',
			'prefer-arrow-callback': 'off',
			'no-jquery/no-class-state': 'off',
			'no-jquery/no-global-selector': 'off',
			'no-jquery/no-sizzle': 'warn',
			'no-jquery/no-visibility': 'error',
			'compat/compat': 'warn',
			'no-jquery/no-extend': 'warn',
			'es-x/no-resizable-and-growable-arraybuffers': 'warn',
			'no-jquery/no-done-fail': 'warn',
			'mediawiki/no-unlabeled-buttonwidget': 'warn'
		}
	}
];

module.exports = defineConfig( [
	globalIgnores( [
		'resources/lib/',
		'vendor/',
		'docs/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json',

		// Upstream Fluent spec fixtures, kept verbatim from
		// github.com/projectfluent/fluent (their own indentation style)
		'tests/phpunit/data/fluent/'
	] ),

	// Gruntfile.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},
	{
		files: [ 'tests/phpunit/data/**' ],
		rules: {
			'yml/no-empty-sequence-entry': 'off'
		}
	},
	{
		files: [ 'tests/jest/**' ],
		extends: [ wikimedia( 'jest' ) ]
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.resources,
		extends: [ resourcesConfig ]
	},
	{
		files: [ 'resources/src/ve-translate/**' ],
		languageOptions: {
			globals: {
				ve: 'readonly'
			}
		}
	},

	// QUnit tests
	{
		files: rootDirs.qunit,
		extends: [ resourcesConfig, wikimedia( 'qunit' ) ],
		languageOptions: {
			sourceType: 'commonjs'
		},
		rules: {
			'no-jquery/no-done-fail': 'warn'
		}
	}
] );
