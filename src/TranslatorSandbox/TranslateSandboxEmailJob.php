<?php
declare( strict_types = 1 );

namespace MediaWiki\Extension\Translate\TranslatorSandbox;

use MediaWiki\JobQueue\Job;
use MediaWiki\Mail\MailAddress;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

class TranslateSandboxEmailJob extends Job {

	public static function newJob( array $params ): self {
		return new self( Title::newMainPage(), $params );
	}

	public function __construct( Title $title, array $params ) {
		parent::__construct( 'TranslateSandboxEmailJob', $title, $params );
	}

	public function run(): bool {
		$status = MediaWikiServices::getInstance()
			->getEmailer()
			->send(
				[ new MailAddress( $this->params['to'], $this->params['toName'], $this->params['toRealName'] ) ],
				new MailAddress( $this->params['from'] ),
				$this->params['subj'],
				$this->params['body'],
				null,
				[ 'replyTo' => new MailAddress( $this->params['replyto'] ) ]
			);

		return $status->isOK();
	}
}
