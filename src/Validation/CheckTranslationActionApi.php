<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\Validation;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\Translate\MessageLoading\FatMessage;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Title\Title;
use Wikimedia\ParamValidator\ParamValidator;

/** @license GPL-2.0-or-later */
class CheckTranslationActionApi extends ApiBase {
	public function execute(): void {
		$params = $this->extractRequestParams();

		$title = Title::newFromText( $params[ 'title' ] );
		if ( !$title ) {
			$this->dieWithError( [ 'apierror-invalidtitle', wfEscapeWikiText( $params['title'] ) ] );
		}
		$handle = new MessageHandle( $title );
		$translation = $params[ 'translation' ];

		$this->getResult()->addValue( null, 'validation', $this->validateTranslation( $handle, $translation ) );
	}

	private function validateTranslation( MessageHandle $handle, string $translation ): array {
		$emptyResult = [ 'errors' => [], 'warnings' => [], 'blocksConfirmation' => false ];
		if ( $handle->isDoc() || !$handle->isValid() ) {
			return $emptyResult;
		}

		$messageValidator = $handle->getGroup()->getValidator();
		if ( !$messageValidator ) {
			return $emptyResult;
		}

		$definition = $this->getDefinition( $handle );
		if ( $definition === null ) {
			// Very unlikely to happen since the handle is already found to be valid
			return $emptyResult;
		}

		$message = new FatMessage( $handle->getKey(), $definition );
		$message->setTranslation( $translation );

		$language = $handle->getCode();
		$result = $messageValidator->validateMessage( $message, $language );
		return [
			'errors' => $result->getDescriptiveErrors( $this->getContext() ),
			'warnings' => $result->getDescriptiveWarnings( $this->getContext() ),
			'blocksConfirmation' => $result->hasErrors() || (
				$result->hasWarnings() && $messageValidator->quickValidate( $message, $language )->hasIssues()
			),
		];
	}

	private function getDefinition( MessageHandle $handle ): ?string {
		$group = $handle->getGroup();
		if ( !$group ) {
			return null;
		}
		if ( method_exists( $group, 'getMessageContent' ) ) {
			// @phan-suppress-next-line PhanUndeclaredMethod
			return $group->getMessageContent( $handle );
		} else {
			return $group->getMessage( $handle->getKey(), $group->getSourceLanguage() );
		}
	}

	protected function getAllowedParams(): array {
		return [
			'title' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'translation' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}

	public function isInternal(): bool {
		return true;
	}
}
