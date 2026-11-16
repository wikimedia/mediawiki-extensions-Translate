<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\TranslatorInterface;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\ConfirmEdit\CaptchaTriggers;
use MediaWiki\Extension\ConfirmEdit\hCaptcha\HCaptcha;
use MediaWiki\Extension\ConfirmEdit\Services\CaptchaFactory;
use MediaWiki\Extension\ConfirmEdit\SimpleCaptcha\SimpleCaptcha;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Wikimedia\TestingAccessWrapper;

/**
 * @author Siebrand Mazeland
 * @license GPL-2.0-or-later
 * @covers \MediaWiki\Extension\Translate\TranslatorInterface\TranslateSpecialPage
 * @group Database
 */
class TranslateSpecialPageTest extends SpecialPageTestBase {

	protected function newSpecialPage( ?CaptchaFactory $captchaFactory = null ): TranslateSpecialPage {
		$services = $this->getServiceContainer();
		return new TranslateSpecialPage(
			$services->getContentLanguage(),
			$services->getLanguageFactory(),
			$services->getLanguageNameUtils(),
			$services->get( 'Translate:HookRunner' ),
			$services->getMainConfig(),
			$captchaFactory
		);
	}

	public function testMessageSelectorTabsUseSpanNotAnchor(): void {
		[ $html ] = $this->executeSpecialPage( '', null, 'en' );

		// Tab <li> elements must contain <span>, not <a href="#">
		$this->assertStringContainsString( 'tux-message-selector', $html );
		$this->assertStringNotContainsString( '<a href="#">', $html );
	}

	public function testMessageSelectorTabsHaveSpanChildren(): void {
		[ $html ] = $this->executeSpecialPage( '', null, 'en' );

		// Each tab class must be accompanied by a <span> inside its <li>
		$tabClasses = [
			'tux-tab-all', 'tux-tab-untranslated', 'tux-tab-outdated', 'tux-tab-translated', 'tux-tab-unproofread'
		];
		foreach ( $tabClasses as $tabClass ) {
			$this->assertMatchesRegularExpression(
				'/<li[^>]+' . preg_quote( $tabClass, '/' ) . '[^>]*>[^<]*<span/',
				$html,
				"Tab $tabClass should contain a <span> child"
			);
		}
	}

	private function getCaptchaConfigVars( ?CaptchaFactory $captchaFactory ): array {
		$page = $this->newSpecialPage( $captchaFactory );
		$page->setContext( RequestContext::getMain() );
		return TestingAccessWrapper::newFromObject( $page )->getCaptchaConfigVars();
	}

	/** @param SimpleCaptcha[] $instances CAPTCHA instance for each action */
	private function newCaptchaFactory( array $instances ): CaptchaFactory {
		$factory = $this->createMock( CaptchaFactory::class );
		$factory->method( 'getGlobalInstance' )->willReturnCallback(
			static fn ( string $action ) => $instances[$action]
		);
		return $factory;
	}

	/**
	 * @param string $class
	 * @param bool $canSkip
	 * @param string[] $triggeredActions
	 */
	private function newCaptcha( string $class, bool $canSkip, array $triggeredActions ): SimpleCaptcha {
		$captcha = $this->createMock( $class );
		$captcha->method( 'canSkipCaptcha' )->willReturn( $canSkip );
		$captcha->method( 'triggersCaptcha' )->willReturnCallback(
			static fn ( string $action ) => in_array( $action, $triggeredActions, true )
		);
		return $captcha;
	}

	public function testCaptchaConfigVarsWithoutConfirmEdit(): void {
		$this->assertSame( [], $this->getCaptchaConfigVars( null ) );
	}

	public function testCaptchaConfigVarsWhenUserCanSkipCaptcha(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$captcha = $this->newCaptcha( HCaptcha::class, true, [ CaptchaTriggers::EDIT ] );
		$factory = $this->newCaptchaFactory( [ CaptchaTriggers::EDIT => $captcha ] );

		$this->assertSame( [], $this->getCaptchaConfigVars( $factory ) );
	}

	public function testCaptchaConfigVarsWhenNotTriggered(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$captcha = $this->newCaptcha( HCaptcha::class, false, [] );
		$factory = $this->newCaptchaFactory( [ CaptchaTriggers::EDIT => $captcha ] );

		$this->assertSame( [], $this->getCaptchaConfigVars( $factory ) );
	}

	public function testCaptchaConfigVarsForOtherCaptchaType(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$captcha = $this->newCaptcha( SimpleCaptcha::class, false, [ CaptchaTriggers::EDIT ] );
		$factory = $this->newCaptchaFactory( [ CaptchaTriggers::EDIT => $captcha ] );

		$this->assertSame( [], $this->getCaptchaConfigVars( $factory ) );
	}

	public function testCaptchaConfigVarsForHCaptchaOnEdit(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$captcha = $this->newCaptcha( HCaptcha::class, false, [ CaptchaTriggers::EDIT ] );
		$captcha->method( 'getSiteKeyForAction' )->willReturn( 'edit-key' );
		$factory = $this->newCaptchaFactory( [ CaptchaTriggers::EDIT => $captcha ] );

		$this->assertSame( [
			'wgConfirmEditCaptchaNeededForGenericEdit' => 'hcaptcha',
			'wgConfirmEditHCaptchaSiteKey' => 'edit-key',
		], $this->getCaptchaConfigVars( $factory ) );
	}

	public function testCaptchaConfigVarsForHCaptchaOnCreateOnly(): void {
		$this->markTestSkippedIfExtensionNotLoaded( 'ConfirmEdit' );
		$editCaptcha = $this->newCaptcha( HCaptcha::class, false, [ CaptchaTriggers::CREATE ] );
		$createCaptcha = $this->newCaptcha( HCaptcha::class, false, [ CaptchaTriggers::CREATE ] );
		// The sitekey must come from the instance for the triggered action.
		$createCaptcha->method( 'getSiteKeyForAction' )->willReturn( 'create-key' );
		$factory = $this->newCaptchaFactory( [
			CaptchaTriggers::EDIT => $editCaptcha,
			CaptchaTriggers::CREATE => $createCaptcha,
		] );

		$this->assertSame( [
			'wgConfirmEditCaptchaNeededForGenericEdit' => 'hcaptcha',
			'wgConfirmEditHCaptchaSiteKey' => 'create-key',
		], $this->getCaptchaConfigVars( $factory ) );
	}
}
