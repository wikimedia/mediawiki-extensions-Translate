<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\PageTranslation;

use Exception;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use SplObjectStorage;

/**
 * Exception thrown when a translatable page move is not possible
 * @author Abijeet Patro
 * @license GPL-2.0-or-later
 * @since 2021.09
 */
class ImpossiblePageMove extends Exception {

	/** @param SplObjectStorage<Title,Status> $blockers */
	public function __construct(
		private readonly SplObjectStorage $blockers,
	) {
		parent::__construct();
	}

	/** @return SplObjectStorage<Title,Status> */
	public function getBlockers(): SplObjectStorage {
		return $this->blockers;
	}
}
