<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\MessageGroupProcessing;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Extension\Translate\MessageLoading\MessageHandle;
use MediaWiki\Extension\Translate\Utilities\Utilities;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Storage\PageUpdateStatus;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use StatusValue;

/**
 * Parse, validate and import translations from a CSV file
 * @since 2022.06
 * @license GPL-2.0-or-later
 * @author Abijeet Patro
 */
class CsvTranslationImporter {

	public function __construct(
		private readonly WikiPageFactory $wikiPageFactory,
	) {
	}

	/**
	 * Parse and validate the CSV file
	 *
	 * @return StatusValue<array<int,array{messageTitle:string,translations:array<string,string>}>|null>
	 */
	public function parseFile( string $csvFilePath ): StatusValue {
		if ( !file_exists( $csvFilePath ) || !is_file( $csvFilePath ) ) {
			return StatusValue::newFatal(
				'CSV file does not exist, is not readable or is not a file'
			);
		}

		$indexedLanguageCodes = [];
		$currentRowCount = -1;
		$importData = [];
		$invalidRows = [
			'emptyTitleRows' => [],
			'invalidTitleRows' => [],
			'groupNotFoundRows' => []
		];

		$csvRows = $this->readCsvRows( $csvFilePath );
		if ( $csvRows === null ) {
			return StatusValue::newFatal( 'CSV file could not be opened' );
		}

		foreach ( $csvRows as $csvRow ) {
			// Increment the row count at the beginning since we have a bunch of jump statements
			// at various placaes
			++$currentRowCount;

			if ( $this->isCsvRowEmpty( $csvRow ) ) {
				continue;
			}

			if ( $currentRowCount === 0 ) {
				// Validate the header
				$status = $this->getLanguagesFromHeader( $csvRow );
				if ( !$status->isGood() ) {
					return $status;
				}
				$indexedLanguageCodes = $status->getValue();
				continue;
			}

			$rowData = [ 'translations' => [] ];
			$messageTitle = isset( $csvRow[0] ) ? trim( $csvRow[0] ) : null;
			if ( !$messageTitle ) {
				$invalidRows['emptyTitleRows'][] = $currentRowCount + 1;
				continue;
			}

			$handle = $this->getMessageHandleIfValid( $messageTitle );
			if ( $handle === null ) {
				$invalidRows['invalidTitleRows'][] = $currentRowCount + 1;
				continue;
			}

			// Ensure that the group is present
			$group = $handle->getGroup();
			if ( !$group ) {
				$invalidRows['groupNotFoundRows'][] = $currentRowCount + 1;
				continue;
			}

			$sourceLanguage = $group->getSourceLanguage();

			$rowData['messageTitle'] = $messageTitle;
			foreach ( $indexedLanguageCodes as $languageCode => $index ) {
				if ( $sourceLanguage === $languageCode ) {
					continue;
				}

				$rowData['translations'][$languageCode] = $csvRow[$index] ?? null;
			}
			$importData[] = $rowData;
		}

		$status = new StatusValue();
		if ( $invalidRows['emptyTitleRows'] ) {
			$status->fatal(
				'Empty message titles found on row(s): ' . implode( ',', $invalidRows['emptyTitleRows'] )
			);
		}

		if ( $invalidRows['invalidTitleRows'] ) {
			$status->fatal(
				'Invalid message title(s) found on row(s): ' . implode( ',', $invalidRows['invalidTitleRows'] )
			);
		}

		if ( $invalidRows['groupNotFoundRows'] ) {
			$status->fatal(
				'Group not found for message(s) on row(s) ' . implode( ',', $invalidRows['invalidTitleRows'] )
			);
		}

		if ( !$status->isGood() ) {
			return $status;
		}

		return StatusValue::newGood( $importData );
	}

	/**
	 * Import the data returned from the parseFile method
	 *
	 * @param array<int,array{messageTitle:string,translations:array<string,string>}> $messagesWithTranslations
	 * @param UserIdentity $user
	 * @param string $comment
	 * @param null|callable(Title,PageUpdateStatus[],int,int):void $progressReporter If not null,
	 *  called with the current message title, the per-language import results for that message, the number
	 *  of messages to import and the number of messages imported so far
	 */
	public function importData(
		array $messagesWithTranslations,
		UserIdentity $user,
		string $comment,
		?callable $progressReporter = null
	): StatusValue {
		$commentStoreComment = CommentStoreComment::newUnsavedComment( $comment );

		// Loop over each translation to import
		$importStatus = new StatusValue();
		$failedStatuses = [];
		$currentTranslation = 0;
		foreach ( $messagesWithTranslations as $messageTranslation ) {
			$messageTitleText = $messageTranslation['messageTitle'];
			$messageTitle = Title::newFromText( $messageTitleText );
			$messageHandle = new MessageHandle( $messageTitle );

			$translationImportStatuses = [];

			// Import each translation for the current message
			$translations = $messageTranslation['translations'];
			foreach ( $translations as $languageCode => $translation ) {
				// Skip empty translations
				if ( $translation === null || trim( $translation ) === '' ) {
					continue;
				}

				$translationTitle = $messageHandle->getTitleForLanguage( $languageCode );

				// Perform the update for the translation page
				$updater = $this->wikiPageFactory->newFromTitle( $translationTitle )
					->newPageUpdater( $user );
				$content = ContentHandler::makeContent( $translation, $translationTitle );
				$updater->setContent( SlotRecord::MAIN, $content );
				$updater->setFlags( EDIT_FORCE_BOT );
				$updater->saveRevision( $commentStoreComment );

				$status = $updater->getStatus();
				$translationImportStatuses[] = $status;
				if ( !$status->isOK() ) {
					$failedStatuses[ $translationTitle->getPrefixedText() ] = $status;
				}
			}

			++$currentTranslation;
			if ( $progressReporter ) {
				$progressReporter(
					$messageTitle,
					$translationImportStatuses,
					count( $messagesWithTranslations ),
					$currentTranslation
				);
			}
		}

		if ( $failedStatuses ) {
			foreach ( $failedStatuses as $failedStatus ) {
				$importStatus->merge( $failedStatus );
			}

			$importStatus->setResult( false, $failedStatuses );
		}

		return $importStatus;
	}

	/**
	 * @return StatusValue<array<string,int>|null> If good, contains a mapping from language codes
	 *  to column indices (counting from the message title column)
	 */
	private function getLanguagesFromHeader( array $csvHeader ): StatusValue {
		if ( count( $csvHeader ) < 2 ) {
			return StatusValue::newFatal(
				'CSV has < 2 columns. Assuming that there are no languages to import'
			);
		}

		$languageCodesInHeader = array_slice( $csvHeader, 2 );
		if ( $languageCodesInHeader === [] ) {
			return StatusValue::newFatal( 'No languages found for import' );
		}

		$invalidLanguageCodes = [];
		$indexedLanguageCodes = [];
		// First two columns are message title and definition
		$originalLanguageIndex = 2;
		foreach ( $languageCodesInHeader as $languageCode ) {
			if ( !Utilities::isSupportedLanguageCode( strtolower( $languageCode ) ) ) {
				$invalidLanguageCodes[] = $languageCode;
			} else {
				// Language codes maybe in upper case, convert to lower case for further use.
				$indexedLanguageCodes[ strtolower( $languageCode ) ] = $originalLanguageIndex;
			}
			++$originalLanguageIndex;
		}

		if ( $invalidLanguageCodes ) {
			return StatusValue::newFatal(
				'Invalid language codes detected in CSV header: ' . implode( ', ', $invalidLanguageCodes )
			);
		}

		return StatusValue::newGood( $indexedLanguageCodes );
	}

	private function getMessageHandleIfValid( string $messageTitle ): ?MessageHandle {
		$title = Title::newFromText( $messageTitle );
		if ( $title === null ) {
			return null;
		}

		$handle = new MessageHandle( $title );
		if ( $handle->isValid() ) {
			return $handle;
		}

		return null;
	}

	/**
	 * Read all rows of the CSV file. The CSV methods of SplFileObject are
	 * deprecated in PHP 8.6, so this uses fgetcsv() on a stream (T445718).
	 *
	 * @return (string|null)[][]|null The rows, or null if the file cannot be opened
	 */
	private function readCsvRows( string $csvFilePath ): ?array {
		$csvFile = fopen( $csvFilePath, 'r' );
		if ( $csvFile === false ) {
			return null;
		}

		$csvRows = [];
		try {
			while ( !feof( $csvFile ) ) {
				$csvRow = fgetcsv( $csvFile, null, ',', '"', '\\' );
				if ( $csvRow !== false ) {
					$csvRows[] = $csvRow;
				}
			}
		} finally {
			fclose( $csvFile );
		}

		return $csvRows;
	}

	/** @param (string|null)[] $csvRow */
	private function isCsvRowEmpty( array $csvRow ): bool {
		return count( $csvRow ) === 1 && ( $csvRow[0] === null || trim( $csvRow[0] ) === '' );
	}
}
