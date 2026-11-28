<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use InvalidArgumentException;

/**
 * Registers rules from a definition array, or from a PHP file returning one.
 *
 * Format: [class name => [rule definition, ...], ...], see {@see Rule} for a rule definition.
 *
 * @since 3.2.4
 */
class RuleLoader {

	/**
	 * @param array $aDefinitions Rule definitions per class.
	 *
	 * @return int Number of rules registered.
	 * @throws \InvalidArgumentException When a class entry or a rule is malformed. Rules before the faulty one stay registered.
	 */
	public static function LoadFromArray(array $aDefinitions): int {
		$iCount = 0;
		foreach($aDefinitions as $sClass => $aRules) {
			if(!is_string($sClass) || !is_array($aRules)) {
				throw new InvalidArgumentException('Conditional flags definitions must be a list of rules per class name.');
			}
			foreach($aRules as $aRule) {
				if(!is_array($aRule)) {
					throw new InvalidArgumentException("Conditional flags rule of class '$sClass' must be an array.");
				}
				RuleRegistry::RegisterRule($sClass, $aRule);
				$iCount++;
			}
		}
		return $iCount;
	}

	/**
	 * @param string $sFile Path of a PHP file that returns the definitions array.
	 *
	 * @return int Number of rules registered.
	 * @throws \InvalidArgumentException When the file is missing, does not return an array, or contains a malformed rule.
	 */
	public static function LoadFromFile(string $sFile): int {
		if(!is_file($sFile)) {
			throw new InvalidArgumentException("Conditional flags file '$sFile' not found.");
		}
		$aDefinitions = (static function(string $sPath) {
			return require $sPath;
		})($sFile);
		if(!is_array($aDefinitions)) {
			throw new InvalidArgumentException("Conditional flags file '$sFile' must return an array.");
		}
		return self::LoadFromArray($aDefinitions);
	}
}
