<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate;

use MediaWiki\Config\HashConfig;
use MediaWiki\Config\MultiConfig;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Settings\Config\ArrayConfigBuilder;
use MediaWiki\Settings\SettingsBuilder;
use MediaWikiIntegrationTestCase;

/**
 * Test that the dynamic configuration of Translate keeps the values that are already set.
 *
 * SettingsBuilder::putConfigValues() merges a value only if the config schema has a merge
 * strategy for it. Otherwise the new value replaces the old value. This test puts the values
 * through the same merge logic, with the merge strategies of the real config schema.
 *
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\HookHandler::getDynamicConfig
 */
class HookHandlerDynamicConfigTest extends MediaWikiIntegrationTestCase {
	private const SENTINEL = 'translate-test-sentinel';

	/** Settings that enable as many of the dynamically configured features as possible. */
	private function getFeatureSettings(): array {
		return [
			'EnablePageTranslation' => true,
			'TranslateUseSandbox' => true,
			'TranslateTranslationDefaultService' => true,
			'TranslateTranslationServices' => [],
			'TranslateMessageNamespaces' => [],
			'TranslateEnableMessageGroupSubscription' => ExtensionRegistry::getInstance()->isLoaded( 'Echo' ),
			'TranslateEnableEventLogging' => false,
			'TranslateEnableLuaIntegration' => false,
		];
	}

	private function makeConfig( array $settings ): MultiConfig {
		return new MultiConfig( [
			new HashConfig( $settings ),
			$this->getServiceContainer()->getMainConfig(),
		] );
	}

	public function testDynamicConfigKeepsExistingArrayValues(): void {
		$featureSettings = $this->getFeatureSettings();

		// Find the settings that the method changes.
		$discoveredConfig = HookHandler::getDynamicConfig( $this->makeConfig( $featureSettings ) )['config'];
		$this->assertNotEmpty( $discoveredConfig, 'The dynamic config must not be empty' );

		// Give each array setting an existing value that the method does not know about.
		$existingValues = [];
		foreach ( $discoveredConfig as $key => $value ) {
			if ( is_array( $value ) ) {
				$existingValues[$key] = array_is_list( $value )
					? [ self::SENTINEL ]
					: [ self::SENTINEL => self::SENTINEL ];
			}
		}
		$this->assertArrayHasKey( 'TranslateMessageNamespaces', $existingValues );
		$this->assertArrayHasKey( 'TranslateTranslationServices', $existingValues );
		$this->assertArrayHasKey( 'SpecialPages', $existingValues );

		$newConfig = HookHandler::getDynamicConfig(
			$this->makeConfig( $existingValues + $featureSettings )
		)['config'];

		// Merge as SettingsBuilder::putConfigValues() does.
		$schema = SettingsBuilder::getInstance()->getConfigSchema();
		$mergeStrategies = [];
		foreach ( array_keys( $newConfig ) as $key ) {
			$strategy = $schema->getMergeStrategyFor( $key );
			if ( $strategy ) {
				$mergeStrategies[$key] = $strategy;
			}
		}
		$builder = new ArrayConfigBuilder();
		$builder->setMulti( $existingValues );
		$builder->setMulti( $newConfig, $mergeStrategies );
		$result = $builder->build();

		foreach ( $existingValues as $key => $existing ) {
			$merged = $result->get( $key );
			if ( array_is_list( $existing ) ) {
				$this->assertContains( self::SENTINEL, $merged, "Existing value of \$wg$key is lost" );
				foreach ( $newConfig[$key] as $item ) {
					$this->assertContains( $item, $merged, "New value of \$wg$key is lost" );
				}
			} else {
				$this->assertArrayHasKey( self::SENTINEL, $merged, "Existing value of \$wg$key is lost" );
				foreach ( $newConfig[$key] as $subKey => $item ) {
					$this->assertSame( $item, $merged[$subKey], "New value \$wg{$key}['$subKey'] is lost" );
				}
			}
		}
	}
}
