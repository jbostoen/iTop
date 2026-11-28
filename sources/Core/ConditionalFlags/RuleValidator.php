<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use MetaModel;

/**
 * Checks a rule against the datamodel: attribute codes must exist, and a mandatory target must be nullable,
 * as a field that is never optional cannot be conditionally required.
 *
 * @since 3.2.4
 */
class RuleValidator {

	/**
	 * @param Rule $oRule
	 * @param string $sClass Class the rule is evaluated for.
	 *
	 * @return string[] Error messages, empty when the rule is valid.
	 */
	public static function GetErrors(Rule $oRule, string $sClass): array {
		$aErrors = [];
		$sRule = "Conditional flags rule '{$oRule->GetId()}' of class '{$oRule->GetClass()}'";

		foreach($oRule->GetCondition()->GetReadAttributes() as $sAttCode) {
			if(!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
				$aErrors[] = "$sRule reads the unknown attribute '$sAttCode' of '$sClass'.";
			}
		}
		foreach($oRule->GetTargets() as $sEffect => $aAttCodes) {
			foreach($aAttCodes as $sAttCode) {
				if(!MetaModel::IsValidAttCode($sClass, $sAttCode)) {
					$aErrors[] = "$sRule targets the unknown attribute '$sAttCode' of '$sClass'.";
					continue;
				}
				if(($sEffect === Rule::EFFECT_MANDATORY) && !MetaModel::GetAttributeDef($sClass, $sAttCode)->IsNullAllowed()) {
					$aErrors[] = "$sRule makes '$sAttCode' mandatory, but it is already always mandatory (null not allowed) in the datamodel.";
				}
			}
		}

		return $aErrors;
	}
}
