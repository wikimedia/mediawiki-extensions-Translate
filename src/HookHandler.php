<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\Translate;

use ALItem;
use ALTree;
use MediaWiki\Api\ApiRawMessage;
use MediaWiki\ChangeTags\Hook\ChangeTagsListActiveHook;
use MediaWiki\ChangeTags\Hook\ListDefinedTagsHook;
use MediaWiki\Config\Config;
use MediaWiki\Config\ConfigException;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Content\Content;
use MediaWiki\Content\TextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\Extension\Translate\LogFormatter as TranslateLogFormatter;
use MediaWiki\Extension\Translate\MessageBundleTranslation\ScribuntoHookHandler;
use MediaWiki\Extension\Translate\MessageGroupProcessing\DeleteTranslatableBundleJob;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroupSubscriptionHookHandler;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MessageGroupSubscriptionNotificationJob;
use MediaWiki\Extension\Translate\MessageGroupProcessing\MoveTranslatableBundleJob;
use MediaWiki\Extension\Translate\MessageGroupProcessing\RevTagStore;
use MediaWiki\Extension\Translate\MessageGroupProcessing\TranslatableBundleLogFormatter;
use MediaWiki\Extension\Translate\MessageGroups\AggregateMessageGroup;
use MediaWiki\Extension\Translate\MessageLoading\FatMessage;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\PageTranslation\DeleteTranslatableBundleSpecialPage;
use MediaWiki\Extension\Translate\PageTranslation\DiscourageActionApi;
use MediaWiki\Extension\Translate\PageTranslation\Hooks;
use MediaWiki\Extension\Translate\PageTranslation\MarkForTranslationActionApi;
use MediaWiki\Extension\Translate\PageTranslation\MigrateTranslatablePageSpecialPage;
use MediaWiki\Extension\Translate\PageTranslation\PageTranslationSpecialPage;
use MediaWiki\Extension\Translate\PageTranslation\PrepareTranslatablePageSpecialPage;
use MediaWiki\Extension\Translate\PageTranslation\RenderTranslationPageJob;
use MediaWiki\Extension\Translate\PageTranslation\UpdateTranslatablePageJob;
use MediaWiki\Extension\Translate\SystemUsers\FuzzyBot;
use MediaWiki\Extension\Translate\SystemUsers\TranslateUserManager;
use MediaWiki\Extension\Translate\TranslatorInterface\TranslateEditAddons;
use MediaWiki\Extension\Translate\TranslatorSandbox\ManageTranslatorSandboxSpecialPage;
use MediaWiki\Extension\Translate\TranslatorSandbox\TranslateSandboxEmailJob;
use MediaWiki\Extension\Translate\TranslatorSandbox\TranslationStashActionApi;
use MediaWiki\Extension\Translate\TranslatorSandbox\TranslationStashSpecialPage;
use MediaWiki\Extension\Translate\TranslatorSandbox\TranslatorSandboxActionApi;
use MediaWiki\Extension\Translate\TtmServer\SearchableTtmServer;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use MediaWiki\Hook\LinkTargetIsAlwaysKnownBatchHook;
use MediaWiki\Html\Html;
use MediaWiki\Language\Language;
use MediaWiki\Language\LanguageNameUtils;
use MediaWiki\Logging\LogFormatter;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Parser\Hook\ParserFirstCallInitHook;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\ResourceLoader\Context;
use MediaWiki\ResourceLoader\Hook\ResourceLoaderRegisterModulesHook;
use MediaWiki\ResourceLoader\ResourceLoader;
use MediaWiki\Revision\Hook\RevisionRecordInsertedHook;
use MediaWiki\Revision\RevisionLookup;
use MediaWiki\Search\SearchEngine;
use MediaWiki\Settings\SettingsBuilder;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\SpecialPage\SpecialPageFactory;
use MediaWiki\Specials\SpecialSearch;
use MediaWiki\StubObject\StubUserLang;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;
use MediaWiki\User\Hook\UserGetReservedNamesHook;
use MediaWiki\User\User;
use MediaWiki\Xml\XmlSelect;
use StatusValue;
use Wikimedia\Parsoid\Core\ContentMetadataCollector;
use Wikimedia\Parsoid\Core\LinkTarget;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Hooks for Translate extension.
 * Contains class with basic non-feature specific hooks.
 * Main subsystems, like page translation, should have their own hook handler. *
 * Most of the hooks on this class are still old style static functions, but new new hooks should
 * use the new style hook handlers with interfaces.
 *
 * @author Niklas Laxström
 * @license GPL-2.0-or-later
 */
class HookHandler implements
	ChangeTagsListActiveHook,
	LinkTargetIsAlwaysKnownBatchHook,
	ListDefinedTagsHook,
	ParserFirstCallInitHook,
	RevisionRecordInsertedHook,
	UserGetReservedNamesHook,
	ResourceLoaderRegisterModulesHook
{
	private const USER_MERGE_TABLES = [
		'translate_stash' => 'ts_user',
		'translate_reviews' => 'trr_user',
	];

	public function __construct(
		private readonly RevisionLookup $revisionLookup,
		private readonly IConnectionProvider $dbProvider,
		private readonly Config $config,
		private readonly LanguageNameUtils $languageNameUtils,
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly SpecialPageFactory $specialPageFactory,
	) {
	}

	/** Do late setup that depends on configuration. */
	public static function setupTranslate(): void {
		/*
		 * Text that will be shown in translations if the translation is outdated.
		 * Must be something that does not conflict with actual content.
		 */
		if ( !defined( 'TRANSLATE_FUZZY' ) ) {
			define( 'TRANSLATE_FUZZY', '!!FUZZY!!' );
		}

		$settingsBuilder = SettingsBuilder::getInstance();
		$dynamicConfig = self::getDynamicConfig( $settingsBuilder->getConfig() );

		$settingsBuilder->registerHookHandlers( $dynamicConfig['hooks'] );
		$settingsBuilder->putConfigValues( $dynamicConfig['config'] );
		// Apply the values immediately, as the old code that set globals did.
		// Then the callbacks of other extensions can read the values, and the values
		// that getDynamicConfig() calculated from the current config do not become old.
		$settingsBuilder->apply();
	}

	/**
	 * Get the configuration values and the hook handlers that depend on other configuration.
	 *
	 * The caller gives the returned configuration values to SettingsBuilder::putConfigValues().
	 * That method merges a value only if the config schema has a merge strategy for it.
	 * The schema has merge strategies for core settings, but not for the settings of Translate.
	 * Thus for the settings of Translate, this method must return the full value.
	 *
	 * @internal For use by setupTranslate() and by tests only
	 * @param Config $config The configuration that is loaded at this time
	 * @return array{config:array,hooks:array}
	 *  - config: Configuration values to put, keyed by the setting name
	 *  - hooks: Hook handlers to register, keyed by the hook name
	 */
	public static function getDynamicConfig( Config $config ): array {
		$newConfig = [];
		$hooks = [];

		$hooks['PageSaveComplete'][] = TranslateEditAddons::onSaveComplete( ... );

		// Page translation setup check and init if enabled.
		if ( $config->get( ConfigNames::EnablePageTranslation ) ) {
			// Special page and the right to use it
			$newConfig[MainConfigNames::SpecialPages]['PageTranslation'] = [
				'class' => PageTranslationSpecialPage::class,
				'services' => [
					'LanguageFactory',
					'LinkBatchFactory',
					'JobQueueGroup',
					'PermissionManager',
					'Translate:TranslatablePageMarker',
					'Translate:TranslatablePageParser',
					'Translate:MessageGroupMetadata',
					'Translate:TranslatablePageView',
					'Translate:TranslatablePageStateStore',
					'FormatterFactory'
				]
			];
			$newConfig[MainConfigNames::SpecialPages]['PageTranslationDeletePage'] = [
				'class' => DeleteTranslatableBundleSpecialPage::class,
				'services' => [
					'PermissionManager',
					'Translate:TranslatableBundleDeleter',
					'Translate:TranslatableBundleFactory',
				]
			];

			// right-pagetranslation action-pagetranslation
			$newConfig[MainConfigNames::AvailableRights][] = 'pagetranslation';

			$newConfig[MainConfigNames::SpecialPages]['PageMigration'] = MigrateTranslatablePageSpecialPage::class;
			$newConfig[MainConfigNames::SpecialPages]['PagePreparation'] = PrepareTranslatablePageSpecialPage::class;

			// log-description-pagetranslation log-name-pagetranslation logentry-pagetranslation-mark
			// logentry-pagetranslation-unmark logentry-pagetranslation-moveok
			// logentry-pagetranslation-movenok logentry-pagetranslation-deletefok
			// logentry-pagetranslation-deletefnok logentry-pagetranslation-deletelok
			// logentry-pagetranslation-deletelnok logentry-pagetranslation-encourage
			// logentry-pagetranslation-discourage logentry-pagetranslation-prioritylanguages
			// logentry-pagetranslation-associate logentry-pagetranslation-dissociate
			if ( !in_array( 'pagetranslation', $config->get( MainConfigNames::LogTypes ) ) ) {
				$newConfig[MainConfigNames::LogTypes][] = 'pagetranslation';
			}
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/mark'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/unmark'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/moveok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/movenok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/deletelok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/deletefok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/deletelnok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/deletefnok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/encourage'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/discourage'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/prioritylanguages'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/associate'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['pagetranslation/dissociate'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::ActionFilteredLogs]['pagetranslation'] = [
				'mark' => [ 'mark' ],
				'unmark' => [ 'unmark' ],
				'move' => [ 'moveok', 'movenok' ],
				'delete' => [ 'deletefok', 'deletefnok', 'deletelok', 'deletelnok' ],
				'encourage' => [ 'encourage' ],
				'discourage' => [ 'discourage' ],
				'prioritylanguages' => [ 'prioritylanguages' ],
				'aggregategroups' => [ 'associate', 'dissociate' ],
			];
			if ( !in_array( 'messagebundle', $config->get( MainConfigNames::LogTypes ) ) ) {
				$newConfig[MainConfigNames::LogTypes][] = 'messagebundle';
			}
			$newConfig[MainConfigNames::LogActionsHandlers]['messagebundle/moveok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['messagebundle/movenok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['messagebundle/deletefok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['messagebundle/deletefnok'] =
				TranslatableBundleLogFormatter::class;
			$newConfig[MainConfigNames::ActionFilteredLogs]['messagebundle'] = [
				'move' => [ 'moveok', 'movenok' ],
				'delete' => [ 'deletefok', 'deletefnok' ],
			];

			$newConfig[MainConfigNames::LogActionsHandlers]['import/translatable-bundle'] =
				TranslatableBundleLogFormatter::class;

			$newConfig[MainConfigNames::JobClasses]['RenderTranslationPageJob'] = RenderTranslationPageJob::class;
			$newConfig[MainConfigNames::JobClasses]['NonPrioritizedRenderTranslationPageJob'] =
				RenderTranslationPageJob::class;
			$newConfig[MainConfigNames::JobClasses]['MoveTranslatableBundleJob'] = MoveTranslatableBundleJob::class;
			$newConfig[MainConfigNames::JobClasses]['DeleteTranslatableBundleJob'] = DeleteTranslatableBundleJob::class;
			$newConfig[MainConfigNames::JobClasses]['UpdateTranslatablePageJob'] = UpdateTranslatablePageJob::class;

			// API modules
			$newConfig[MainConfigNames::APIModules]['markfortranslation'] = [
				'class' => MarkForTranslationActionApi::class,
				'services' => [
					'Translate:TranslatablePageMarker',
					'Translate:MessageGroupMetadata',
				]
			];
			$newConfig[MainConfigNames::APIModules]['discouragetranslation'] = [
				'class' => DiscourageActionApi::class,
				'services' => [
					'JobQueueGroup'
				]
			];

			// Namespaces
			$newConfig[MainConfigNames::NamespacesWithSubpages][NS_TRANSLATIONS] = true;
			$newConfig[MainConfigNames::NamespacesWithSubpages][NS_TRANSLATIONS_TALK] = true;

			// Standard protection and register it for filtering
			$newConfig[MainConfigNames::NamespaceProtection][NS_TRANSLATIONS] = [ 'translate' ];
			// No merge strategy exists for this setting. Thus give the full value.
			$newConfig[ConfigNames::MessageNamespaces] = array_merge(
				$config->get( ConfigNames::MessageNamespaces ),
				[ NS_TRANSLATIONS ]
			);

			/// Page translation hooks

			/// Register our CSS and metadata
			$hooks['BeforePageDisplay'][] = Hooks::onBeforePageDisplay( ... );

			// Disable VE
			$hooks['VisualEditorBeforeEditor'][] = Hooks::onVisualEditorBeforeEditor( ... );

			// Check syntax for \<translate>
			$hooks['MultiContentSave'][] = Hooks::tpSyntaxCheck( ... );
			$hooks['EditFilterMergedContent'][] = Hooks::tpSyntaxCheckForEditContent( ... );

			// Add transtag to page props for discovery
			$hooks['PageSaveComplete'][] = Hooks::addTranstagAfterSave( ... );

			$hooks['RevisionRecordInserted'][] = Hooks::updateTranstagOnNullRevisions( ... );

			// Register different ways to show language links
			$hooks['ParserFirstCallInit'][] = self::setupParserHooks( ... );
			$hooks['LanguageLinks'][] = Hooks::addLanguageLinks( ... );
			$hooks['SkinTemplateGetLanguageLink'][] = Hooks::formatLanguageLink( ... );

			// Allow templates to query whether they are transcluded in a translatable/translated page
			$hooks['GetMagicVariableIDs'][] = Hooks::onGetMagicVariableIDs( ... );
			$hooks['ParserGetVariableValueSwitch'][] = Hooks::onParserGetVariableValueSwitch( ... );

			// Strip \<translate> tags etc. from source pages when rendering
			$hooks['ParserBeforeInternalParse'][] = Hooks::renderTagPage( ... );
			// Strip \<translate> tags etc. from source pages when preprocessing
			$hooks['ParserBeforePreprocess'][] = Hooks::preprocessTagPage( ... );

			$hooks['BeforeParserFetchTemplateRevisionRecord'][] =
				Hooks::fetchTranslatableTemplateAndTitle( ... );

			// Set the page content language
			$hooks['PageContentLanguage'][] = Hooks::onPageContentLanguage( ... );

			// Prevent editing of certain pages in translations namespace
			$hooks['getUserPermissionsErrorsExpensive'][] =
				Hooks::onGetUserPermissionsErrorsExpensive( ... );
			// Prevent editing of translation pages directly
			$hooks['getUserPermissionsErrorsExpensive'][] = Hooks::preventDirectEditing( ... );
			// Prevent moving of translatable pages directly
			$hooks['MovePageIsValidMove'][] = Hooks::preventMoves( ... );

			// Our custom header for translation pages
			$hooks['ArticleViewHeader'][] = Hooks::translatablePageHeader( ... );

			// Edit notice shown on translatable pages
			$hooks['TitleGetEditNotices'][] = Hooks::onTitleGetEditNotices( ... );

			// Custom move page that can move all the associated pages too
			$hooks['SpecialPage_initList'][] = Hooks::replaceMovePage( ... );
			// Locking during page moves
			$hooks['getUserPermissionsErrorsExpensive'][] = Hooks::lockedPagesCheck( ... );
			// Disable action=delete
			$hooks['ArticleConfirmDelete'][] = Hooks::disableDelete( ... );

			// Replace subpage logic behavior
			$hooks['SkinSubPageSubtitle'][] = Hooks::replaceSubtitle( ... );

			// Replace edit tab with translation tab for translation pages, and add
			// "mark for translation" tab/link on source translatable pages
			$hooks['SkinTemplateNavigation::Universal'][] = Hooks::onSkinTemplateNavigation__Universal( ... );

			// Update translated page when translation unit is moved
			$hooks['PageMoveComplete'][] = Hooks::onMovePageTranslationUnits( ... );

			// Update translated page when translation unit is deleted
			$hooks['ArticleDeleteComplete'][] = Hooks::onDeleteTranslationUnit( ... );

			// Prevent editing of translation pages.
			$hooks['ReplaceTextFilterPageTitlesForEdit'][] = Hooks::onReplaceTextFilterPageTitlesForEdit( ... );
			// Prevent renaming of translatable pages and their translation and translation units
			$hooks['ReplaceTextFilterPageTitlesForRename'][] =
				Hooks::onReplaceTextFilterPageTitlesForRename( ... );

			// Auto-create translated categories when not empty
			$hooks['LinksUpdateComplete'][] = Hooks::onLinksUpdateComplete( ... );
		}

		if ( $config->get( ConfigNames::UseSandbox ) ) {
			$newConfig[MainConfigNames::SpecialPages]['ManageTranslatorSandbox'] = [
				'class' => ManageTranslatorSandboxSpecialPage::class,
				'services' => [
					'Translate:TranslationStashReader',
					'UserOptionsLookup',
					'Translate:TranslateSandbox',
				],
				'args' => [
					static function () {
						return new ServiceOptions(
							ManageTranslatorSandboxSpecialPage::CONSTRUCTOR_OPTIONS,
							MediaWikiServices::getInstance()->getMainConfig()
						);
					}
				]
			];
			$newConfig[MainConfigNames::SpecialPages]['TranslationStash'] = [
				'class' => TranslationStashSpecialPage::class,
				'services' => [
					'LanguageNameUtils',
					'Translate:TranslationStashReader',
					'UserOptionsLookup',
					'LanguageFactory',
				],
				'args' => [
					static function () {
						return new ServiceOptions(
							TranslationStashSpecialPage::CONSTRUCTOR_OPTIONS,
							MediaWikiServices::getInstance()->getMainConfig()
						);
					}
				]
			];
			$newConfig[MainConfigNames::DefaultUserOptions]['translate-sandbox'] = '';
			// right-translate-sandboxmanage action-translate-sandboxmanage
			$newConfig[MainConfigNames::AvailableRights][] = 'translate-sandboxmanage';

			// log-name-translatorsandbox log-description-translatorsandbox
			if ( !in_array( 'translatorsandbox', $config->get( MainConfigNames::LogTypes ) ) ) {
				$newConfig[MainConfigNames::LogTypes][] = 'translatorsandbox';
			}
			// logentry-translatorsandbox-promoted logentry-translatorsandbox-rejected
			$newConfig[MainConfigNames::LogActionsHandlers]['translatorsandbox/promoted'] =
				TranslateLogFormatter::class;
			$newConfig[MainConfigNames::LogActionsHandlers]['translatorsandbox/rejected'] =
				TranslateLogFormatter::class;

			// This is no longer used for new entries since 2016.07.
			// logentry-newusers-tsbpromoted
			$newConfig[MainConfigNames::LogActionsHandlers]['newusers/tsbpromoted'] = LogFormatter::class;

			$newConfig[MainConfigNames::JobClasses]['TranslateSandboxEmailJob'] = TranslateSandboxEmailJob::class;

			$newConfig[MainConfigNames::APIModules]['translationstash'] = [
				'class' => TranslationStashActionApi::class,
				'services' => [
					'DBLoadBalancerFactory',
					'UserFactory',
					'Translate:MessageIndex'
				]
			];
			$newConfig[MainConfigNames::APIModules]['translatesandbox'] = [
				'class' => TranslatorSandboxActionApi::class,
				'services' => [
					'UserFactory',
					'UserNameUtils',
					'UserOptionsManager',
					'WikiPageFactory',
					'UserOptionsLookup',
					'Translate:TranslateSandbox',
					'ObjectCacheFactory',
				],
				'args' => [
					static function () {
						return new ServiceOptions(
							TranslatorSandboxActionApi::CONSTRUCTOR_OPTIONS,
							MediaWikiServices::getInstance()->getMainConfig()
						);
					}
				]
			];
		}

		$newConfig[MainConfigNames::NamespaceRobotPolicies][NS_TRANSLATIONS] = 'noindex';

		// If no service has been configured, we use a built-in fallback.
		if ( $config->get( ConfigNames::TranslationDefaultService ) === true ) {
			$newConfig[ConfigNames::TranslationDefaultService] = 'TTMServer';

			$translationServices = $config->get( ConfigNames::TranslationServices );
			if ( !isset( $translationServices['TTMServer'] ) ) {
				// No merge strategy exists for this setting. Thus give the full value.
				$translationServices['TTMServer'] = [
					'database' => false,
					'cutoff' => 0.75,
					'type' => 'ttmserver',
					'public' => false,
				];
				$newConfig[ConfigNames::TranslationServices] = $translationServices;
			}
		}

		if ( $config->get( ConfigNames::EnableMessageGroupSubscription ) ) {
			if ( !ExtensionRegistry::getInstance()->isLoaded( 'Echo' ) ) {
				throw new ConfigException(
					'Translate: Message group subscriptions (TranslateEnableMessageGroupSubscription) are ' .
					'enabled but Echo extension is not installed'
				);
			}
			MessageGroupSubscriptionHookHandler::registerHooks( $hooks );
			$newConfig[MainConfigNames::JobClasses]['MessageGroupSubscriptionNotificationJob'] =
				MessageGroupSubscriptionNotificationJob::class;
		}

		if ( $config->get( ConfigNames::EnableEventLogging ) ) {
			if ( !ExtensionRegistry::getInstance()->isLoaded( 'EventLogging' ) ) {
				throw new ConfigException(
					'Translate: Event logging (TranslateEnableEventLogging) is ' .
					'enabled but EventLogging extension is not installed'
				);
			}
		}

		if ( $config->get( ConfigNames::EnableLuaIntegration ) ) {
			if ( ExtensionRegistry::getInstance()->isLoaded( 'Scribunto' ) ) {
				$hooks['ScribuntoExternalLibraries'][] = static function ( string $engine, array &$extraLibraries ) {
					$scribuntoHookHandler = new ScribuntoHookHandler();
					$scribuntoHookHandler->onScribuntoExternalLibraries( $engine, $extraLibraries );
				};
			} else {
				wfLogWarning(
					'Translate: Lua integration (TranslateEnableLuaIntegration) is ' .
					'enabled but Scribunto extension is not installed'
				);
			}
		}

		return [ 'config' => $newConfig, 'hooks' => $hooks ];
	}

	/**
	 * Prevents anyone from registering or logging in as FuzzyBot
	 * @inheritDoc
	 */
	public function onUserGetReservedNames( &$reservedUsernames ): void {
		$reservedUsernames[] = FuzzyBot::getName();
		$reservedUsernames[] = TranslateUserManager::getName();
	}

	/** Used for setting an AbuseFilter variable. */
	public static function onAbuseFilterAlterVariables(
		VariableHolder &$vars, Title $title, User $user
	): void {
		$handle = new MessageHandle( $title );

		// Only set this variable if we are in a proper namespace to avoid
		// unnecessary overhead in non-translation pages
		if ( $handle->isMessageNamespace() ) {
			$vars->setLazyLoadVar(
				'translate_source_text',
				'translate-get-source',
				[ 'handle' => $handle ]
			);
			$vars->setLazyLoadVar(
				'translate_target_language',
				'translate-get-target-language',
				[ 'handle' => $handle ]
			);
		}
	}

	/** Computes the translate_source_text and translate_target_language AbuseFilter variables */
	public static function onAbuseFilterComputeVariable(
		string $method,
		VariableHolder $vars,
		array $parameters,
		?string &$result
	): bool {
		if ( $method !== 'translate-get-source' && $method !== 'translate-get-target-language' ) {
			return true;
		}

		$handle = $parameters['handle'];
		$value = '';
		if ( $handle->isValid() ) {
			if ( $method === 'translate-get-source' ) {
				$group = $handle->getGroup();
				$value = $group->getMessage( $handle->getKey(), $group->getSourceLanguage() );
			} else {
				$value = $handle->getCode();
			}
		}

		$result = $value;

		return false;
	}

	/** Register AbuseFilter variables provided by Translate. */
	public static function onAbuseFilterBuilder( array &$builderValues ): void {
		// The following messages are generated here:
		// * abusefilter-edit-builder-vars-translate-source-text
		// * abusefilter-edit-builder-vars-translate-target-language
		$builderValues['vars']['translate_source_text'] = 'translate-source-text';
		$builderValues['vars']['translate_target_language'] = 'translate-target-language';
	}

	/**
	 * Hook: ParserFirstCallInit
	 * Registers \<languages> tag with the parser.
	 */
	public static function setupParserHooks( Parser $parser ): void {
		// For nice language list in-page
		$parser->setHook( 'languages', Hooks::languages( ... ) );
	}

	/**
	 * Hook: PageContentLanguage
	 * Set the correct page content language for translation units.
	 * @param Title $title
	 * @param Language|StubUserLang|string &$pageLang
	 */
	public static function onPageContentLanguage( Title $title, &$pageLang ): void {
		$handle = new MessageHandle( $title );
		if ( $handle->isMessageNamespace() ) {
			$pageLang = $handle->getEffectiveLanguage();
		}
	}

	/**
	 * Hook: LanguageGetTranslatedLanguageNames
	 * Hook: TranslateSupportedLanguages
	 */
	public static function translateMessageDocumentationLanguage( array &$names, ?string $code ): void {
		global $wgTranslateDocumentationLanguageCode;
		if ( $wgTranslateDocumentationLanguageCode ) {
			// Special case the autonyms
			if (
				$wgTranslateDocumentationLanguageCode === $code ||
				$code === null
			) {
				$code = 'en';
			}

			$names[$wgTranslateDocumentationLanguageCode] =
				wfMessage( 'translate-documentation-language' )->inLanguage( $code )->plain();
		}
	}

	/** Hook: SpecialSearchProfiles */
	public static function searchProfile( array &$profiles ): void {
		global $wgTranslateMessageNamespaces;
		$insert = [];
		$insert['translation'] = [
			'message' => 'translate-searchprofile',
			'tooltip' => 'translate-searchprofile-tooltip',
			'namespaces' => $wgTranslateMessageNamespaces,
		];

		// Insert translations before 'all'
		$index = array_search( 'all', array_keys( $profiles ) );

		// Or just at the end if all is not found
		if ( $index === false ) {
			wfWarn( '"all" not found in search profiles' );
			$index = count( $profiles );
		}

		$profiles = array_merge(
			array_slice( $profiles, 0, $index ),
			$insert,
			array_slice( $profiles, $index )
		);
	}

	/** Hook: SpecialSearchProfileForm */
	public static function searchProfileForm(
		SpecialSearch $search,
		string &$form,
		string $profile,
		string $term,
		array $opts
	): void {
		if ( $profile !== 'translation' ) {
			return;
		}

		if ( Services::getInstance()->getTtmServerFactory()->getDefaultForQuerying() instanceof SearchableTtmServer ) {
			$href = SpecialPage::getTitleFor( 'SearchTranslations' )
				->getFullUrl( [ 'query' => $term ] );
			$form = Html::successBox(
				$search->msg( 'translate-searchprofile-note', $href )->parse(),
				'plainlinks'
			);
			$search->getOutput()->addModuleStyles( 'mediawiki.codex.messagebox.styles' );
			return;
		}

		if ( !$search->getSearchEngine()->supports( 'title-suffix-filter' ) ) {
			return;
		}

		$hidden = '';
		foreach ( $opts as $key => $value ) {
			$hidden .= Html::hidden( $key, $value );
		}

		$context = $search->getContext();
		$code = $context->getLanguage()->getCode();
		$selected = $context->getRequest()->getVal( 'languagefilter' );

		$languages = Utilities::getLanguageNames( $code );
		ksort( $languages );

		$selector = new XmlSelect( 'languagefilter', 'languagefilter' );
		$selector->setDefault( $selected );
		$selector->addOption( wfMessage( 'translate-search-nofilter' )->text(), '-' );
		foreach ( $languages as $code => $name ) {
			$selector->addOption( "$code - $name", $code );
		}

		$selector = $selector->getHTML();

		$label = Html::label(
			wfMessage( 'translate-search-languagefilter' )->text(),
			'languagefilter'
		) . "\u{00A0}";

		$form .= Html::rawElement(
			'fieldset',
			[ 'id' => 'mw-searchoptions' ],
			$hidden . $label . $selector
		);
	}

	/** Hook: SpecialSearchSetupEngine */
	public static function searchProfileSetupEngine(
		SpecialSearch $search,
		string $profile,
		SearchEngine $engine
	): void {
		if ( $profile !== 'translation' ) {
			return;
		}

		$context = $search->getContext();
		$selected = $context->getRequest()->getVal( 'languagefilter' );
		if ( $selected !== '-' && $selected ) {
			$engine->setFeatureData( 'title-suffix-filter', "/$selected" );
			$search->setExtraParam( 'languagefilter', $selected );
		}
	}

	public static function maybeRemoveCategories(
		LinkTarget $linkTarget, ContentMetadataCollector $parserOutput
	) {
		$handle = new MessageHandle( $linkTarget );
		if ( $handle->isMessageNamespace() && !$handle->isDoc() ) {
			'@phan-var ParserOutput $parserOutput';
			$names = $parserOutput->getCategoryNames();
			$parserCategories = [];
			foreach ( $names as $name ) {
				$parserCategories[$name] = $parserOutput->getCategorySortKey( $name );
			}
			$parserOutput->setExtensionData( 'translate-fake-categories', $parserCategories );
			$parserOutput->setCategories( [] );
		}
	}

	/** Hook: ParserAfterTidy */
	public static function preventCategorization( Parser $parser, string &$html ): void {
		if ( $parser->getOptions()->getInterfaceMessage() ) {
			return;
		}
		self::maybeRemoveCategories(
			TitleValue::newFromPage( $parser->getPage() ),
			$parser->getOutput()
		);
	}

	/** Hook: OutputPageParserOutput */
	public static function showFakeCategories( OutputPage $outputPage, ParserOutput $parserOutput ): void {
		$fakeCategories = $parserOutput->getExtensionData( 'translate-fake-categories' );
		if ( $fakeCategories ) {
			$outputPage->addCategoryLinks( $fakeCategories );
		}
	}

	/**
	 * Hook: MakeGlobalVariablesScript
	 * Adds $wgTranslateDocumentationLanguageCode to ResourceLoader configuration
	 * when Special:Translate is shown.
	 */
	public static function addConfig( array &$vars, OutputPage $out ): void {
		global $wgTranslateDocumentationLanguageCode,
			$wgTranslatePermissionUrl,
			$wgTranslateUseSandbox;

		$title = $out->getTitle();
		if ( $title->isSpecial( 'Translate' ) ||
			$title->isSpecial( 'TranslationStash' ) ||
			$title->isSpecial( 'SearchTranslations' )
		) {
			$user = $out->getUser();
			$vars['TranslateRight'] = $user->isAllowedAll( 'translate', 'edit' );
			$vars['TranslateMessageReviewRight'] = $user->isAllowed( 'translate-messagereview' );
			$vars['DeleteRight'] = $user->isAllowed( 'delete' );
			$vars['TranslateManageRight'] = $user->isAllowed( 'translate-manage' );
			$vars['wgTranslateDocumentationLanguageCode'] = $wgTranslateDocumentationLanguageCode;
			$vars['wgTranslatePermissionUrl'] = $wgTranslatePermissionUrl;
			$vars['wgTranslateUseSandbox'] = $wgTranslateUseSandbox;
		}
	}

	/** Hook: AdminLinks */
	public static function onAdminLinks( ALTree $tree ): void {
		global $wgTranslateUseSandbox;

		if ( $wgTranslateUseSandbox ) {
			$sectionLabel = wfMessage( 'adminlinks_users' )->text();
			$row = $tree->getSection( $sectionLabel )->getRow( 'main' );
			$row->addItem( ALItem::newFromSpecialPage( 'TranslateSandbox' ) );
		}
	}

	/**
	 * Hook: MergeAccountFromTo
	 * For UserMerge extension.
	 */
	public function onMergeAccountFromTo( User $oldUser, User $newUser ): void {
		$dbw = $this->dbProvider->getPrimaryDatabase();

		// Update the non-duplicate rows, we'll just delete
		// the duplicate ones later
		foreach ( self::USER_MERGE_TABLES as $table => $field ) {
			$dbw->newUpdateQueryBuilder()
				->update( $table )
				->ignore()
				->set( [ $field => $newUser->getId() ] )
				->where( [ $field => $oldUser->getId() ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/**
	 * Hook: DeleteAccount
	 * For UserMerge extension.
	 */
	public function onDeleteAccount( User $oldUser ): void {
		$dbw = $this->dbProvider->getPrimaryDatabase();

		// Delete any remaining rows that didn't get merged
		foreach ( self::USER_MERGE_TABLES as $table => $field ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( $table )
				->where( [ $field => $oldUser->getId() ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/**
	 * Make Special:MyLanguage links red if the target page doesn't exist.
	 *
	 * Page existence is checked via a single batched DB query to avoid one
	 * query per Special:MyLanguage link.
	 *
	 * @inheritDoc
	 */
	public function onLinkTargetIsAlwaysKnownBatch( array $links, array &$isAlwaysKnown ): void {
		$targets = [];
		foreach ( $links as $index => $link ) {
			if ( isset( $isAlwaysKnown[$index] ) ) {
				continue;
			}
			if ( !$link->inNamespace( NS_SPECIAL ) ) {
				continue;
			}
			[ $name, $subpage ] = $this->specialPageFactory->resolveAlias( $link->getDBkey() );
			if ( $name !== 'MyLanguage' || $subpage === null || $subpage === '' ) {
				continue;
			}
			$realTarget = Title::newFromText( $subpage );
			if ( $realTarget ) {
				$targets[$index] = $realTarget;
			} else {
				$isAlwaysKnown[$index] = false;
			}
		}

		if ( !$targets ) {
			return;
		}

		$this->linkBatchFactory->newLinkBatch( $targets )
			->setCaller( __METHOD__ )
			->execute();

		foreach ( $targets as $index => $realTarget ) {
			if ( !$realTarget->exists() ) {
				$isAlwaysKnown[$index] = false;
			}
		}
	}

	/** @inheritDoc */
	public function onParserFirstCallInit( $parser ) {
		$parser->setFunctionHook( 'translation', $this->translateRenderParserFunction( ... ) );
	}

	private function translateRenderParserFunction( Parser $parser ): string {
		if ( $parser->getOptions()->getInterfaceMessage() ) {
			return '';
		}
		$pageReference = $parser->getPage();
		$linkTarget = TitleValue::newFromPage( $pageReference );
		$handle = new MessageHandle( $linkTarget );
		$code = $handle->getCode();
		if ( $this->languageNameUtils->isKnownLanguageTag( $code ) ) {
			return '/' . $code;
		}
		return '';
	}

	/**
	 * Runs the configured validator to ensure that the message meets the required criteria.
	 * Hook: EditFilterMergedContent
	 * @return bool true if message is valid, false otherwise.
	 */
	public static function validateMessage(
		IContextSource $context,
		Content $content,
		StatusValue $status,
		string $summary,
		User $user
	): bool {
		if ( !$content instanceof TextContent ) {
			// Not interested
			return true;
		}

		$title = $context->getTitle();
		if ( !$title ) {
			return true;
		}

		$handle = new MessageHandle( $title );

		if ( !$handle->isValid() ) {
			return true;
		}

		// Don't bother validating if FuzzyBot or translation admin are saving.
		if ( $user->isAllowed( 'translate-manage' ) || $user->equals( FuzzyBot::getUser() ) ) {
			return true;
		}

		// Check the namespace, and perform validations for all messages excluding documentation.
		if ( $handle->isMessageNamespace() && !$handle->isDoc() ) {
			$group = $handle->getGroup();

			if ( method_exists( $group, 'getMessageContent' ) ) {
				// @phan-suppress-next-line PhanUndeclaredMethod
				$definition = $group->getMessageContent( $handle );
			} else {
				$definition = $group->getMessage( $handle->getKey(), $group->getSourceLanguage() );
			}

			$message = new FatMessage( $handle->getKey(), $definition );
			$message->setTranslation( $content->getText() );

			$messageValidator = $group->getValidator();
			if ( !$messageValidator ) {
				return true;
			}

			$validationResponse = $messageValidator->validateMessage( $message, $handle->getCode() );
			if ( $validationResponse->hasErrors() ) {
				$errors = $validationResponse->getDescriptiveErrors( $context );
				$formattedErrors = '';
				foreach ( $errors as $error ) {
					$formattedErrors .= Html::rawElement( 'li', [], $error );
				}
				$formattedErrors = Html::rawElement( 'ul', [], $formattedErrors );
				$status->fatal( new ApiRawMessage(
					$context->msg( 'translate-syntax-errors' )->rawParams( $formattedErrors )->parse(),
					'translate-validation-failed',
					[
						'validation' => [
							'errors' => $errors,
							'warnings' => $validationResponse->getDescriptiveWarnings( $context )
						]
					]
				) );
				return false;
			}
		}

		return true;
	}

	/** @inheritDoc */
	public function onRevisionRecordInserted( $revisionRecord ): void {
		$parentId = $revisionRecord->getParentId();
		if ( $parentId === 0 || $parentId === null ) {
			// No parent, bail out.
			return;
		}

		$prevRev = $this->revisionLookup->getRevisionById( $parentId );
		if ( !$prevRev || !$revisionRecord->hasSameContent( $prevRev ) ) {
			// Not a null revision, bail out.
			return;
		}

		// List of tags that should be copied over when updating
		// tp:tag and tp:mark handling is in Hooks::updateTranstagOnNullRevisions.
		$tagsToCopy = [ RevTagStore::FUZZY_TAG, RevTagStore::TRANSVER_PROP ];

		$db = $this->dbProvider->getPrimaryDatabase();
		$db->insertSelect(
			'revtag',
			'revtag',
			[
				'rt_type' => 'rt_type',
				'rt_page' => 'rt_page',
				'rt_revision' => $revisionRecord->getId(),
				'rt_value' => 'rt_value',

			],
			[
				'rt_type' => $tagsToCopy,
				'rt_revision' => $parentId,
			],
			__METHOD__
		);
	}

	/** @inheritDoc */
	public function onListDefinedTags( &$tags ): void {
		$tags[] = 'translate-translation-pages';
	}

	/** @inheritDoc */
	public function onChangeTagsListActive( &$tags ): void {
		if ( $this->config->get( 'EnablePageTranslation' ) ) {
			$tags[] = 'translate-translation-pages';
		}
	}

	public static function getLanguageJson( Context $context ): array {
		return [
			'supportedLanguages' => Utilities::getLanguageNames( $context->getLanguage() ),
			'undeterminedLanguageCode' => AggregateMessageGroup::UNDETERMINED_LANGUAGE_CODE
		];
	}

	/* @inheritDoc */
	public function onResourceLoaderRegisterModules( ResourceLoader $resourceLoader ): void {
		$dir = dirname( __DIR__ );

		$modules = [];

		if ( ExtensionRegistry::getInstance()->isLoaded( 'VisualEditor' ) ) {
			$modules[ 'ext.translate.ve' ] = [
				'localBasePath' => $dir,
				'remoteExtPath' => 'Translate',
				'scripts' => [
					'resources/src/ve-translate/ve.ce.MWTranslateAnnotationNode.js',
					'resources/src/ve-translate/ve.dm.MWTranslateAnnotationNode.js',
					'resources/src/ve-translate/ve.ui.MWTranslateAnnotationContextItem.js',
				],
				'dependencies' => [
					'ext.visualEditor.mwcore',
				],
				'messages' => [
					'visualeditor-annotations-translate-start',
					'visualeditor-annotations-translate-end',
					'visualeditor-annotations-translate-description',
					'visualeditor-annotations-tvar-start',
					'visualeditor-annotations-tvar-end',
					'visualeditor-annotations-tvar-description',
				],
			];
		}

		if ( $modules ) {
			$resourceLoader->register( $modules );
		}
	}

}
