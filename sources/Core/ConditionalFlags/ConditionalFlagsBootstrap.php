<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use Combodo\iTop\Service\Events\EventData;
use Combodo\iTop\Service\Events\EventService;
use Combodo\iTop\Service\Events\iEventServiceSetup;
use IssueLog;

/**
 * Loads the conditional flags rules of the modules once the datamodel is available.
 *
 * Every module can ship a file named conditional_flags.php in its root folder, returning the rules per class
 * (see {@see RuleLoader}). The modules of the current environment are scanned, there is nothing to declare.
 *
 * @since 3.2.4
 */
class ConditionalFlagsBootstrap implements iEventServiceSetup {

	public const RULES_FILE_NAME = 'conditional_flags.php';

	/**
	 * @inheritDoc
	 */
	public function RegisterEventsAndListeners() {
		EventService::RegisterListener('APPLICATION_EVENT_METAMODEL_STARTED', [$this, 'OnMetaModelStarted']);
	}

	/**
	 * @param \Combodo\iTop\Service\Events\EventData $oEventData
	 *
	 * @return void
	 */
	public function OnMetaModelStarted(EventData $oEventData): void {
		if(!defined('MODULESROOT')) {
			return;
		}
		$this->LoadModuleFiles(MODULESROOT);
	}

	/**
	 * @param string $sModulesRoot Folder containing the module folders.
	 *
	 * @return int Number of rules registered.
	 */
	public function LoadModuleFiles(string $sModulesRoot): int {
		$iCount = 0;
		$aFiles = glob(rtrim($sModulesRoot, '/\\').'/*/'.self::RULES_FILE_NAME) ?: [];
		foreach($aFiles as $sFile) {
			try {
				$iCount += RuleLoader::LoadFromFile($sFile);
			}
			catch(\Throwable $e) {
				// - A faulty rules file must not prevent iTop from starting.
				IssueLog::Error("Conditional flags: could not load '$sFile': ".$e->getMessage());
			}
		}
		return $iCount;
	}
}
