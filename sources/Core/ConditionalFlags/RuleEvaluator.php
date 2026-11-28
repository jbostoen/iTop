<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * Evaluates the conditional flags rules against the current values of an object.
 *
 * Pure with regard to the datamodel: it only needs Get() on the object (HasAValue() and ListChanges() when available),
 * and the OPT_ATT_* constants.
 *
 * @since 3.2.4
 */
class RuleEvaluator {

	public const VIOLATION_MANDATORY = 'mandatory';
	public const VIOLATION_LOCKED = 'locked';

	/**
	 * Flags to apply on the attributes of the object, for the given context.
	 *
	 * A hidden attribute that is mandatory and empty is made visible, otherwise the form could not be completed.
	 *
	 * @param object $oObject
	 * @param string $sScope {@see Rule::SCOPE_CREATE} or {@see Rule::SCOPE_EDIT}.
	 * @param Rule[]|null $aRules Rules to evaluate, by default the ones registered for the class of the object.
	 *
	 * @return array<string, array{flags: int, reasons: string[]}> By attribute code.
	 */
	public function ComputeFlags(object $oObject, string $sScope, ?array $aRules = null): array {
		$aRules ??= RuleRegistry::GetRules(get_class($oObject));
		$aResult = [];

		foreach($aRules as $oRule) {
			if(!$oRule->AppliesToScope($sScope) || !$oRule->GetCondition()->Evaluate($oObject)) {
				continue;
			}
			foreach($oRule->GetTargets() as $sEffect => $aAttCodes) {
				$iFlag = $this->EffectToFlag($sEffect);
				foreach($aAttCodes as $sAttCode) {
					$aResult[$sAttCode]['flags'] = ($aResult[$sAttCode]['flags'] ?? 0) | $iFlag;
					if($oRule->GetReason() !== '') {
						$aResult[$sAttCode]['reasons'][] = $oRule->GetReason();
					}
				}
			}
		}

		foreach($aResult as $sAttCode => $aData) {
			$aResult[$sAttCode]['reasons'] = array_values(array_unique($aData['reasons'] ?? []));
			$bMandatory = ($aData['flags'] & \OPT_ATT_MANDATORY) === \OPT_ATT_MANDATORY;
			if($bMandatory && !$this->HasValue($oObject, $sAttCode)) {
				$aResult[$sAttCode]['flags'] &= ~\OPT_ATT_HIDDEN;
			}
		}

		return $aResult;
	}

	/**
	 * Violations of the rules by the values the object is about to write.
	 *
	 * - A mandatory attribute must have a value. On update, only checked when the attribute or an attribute read by the rule changed.
	 * - For strict rules, a hidden or read-only attribute must not be changed.
	 *
	 * @param object $oObject
	 * @param bool $bIsNew
	 * @param string[] $aChangedAttCodes Codes of the attributes modified in this write.
	 * @param Rule[]|null $aRules Rules to evaluate, by default the ones registered for the class of the object.
	 * @param string|null $sStimulus Code of the stimulus being applied, enables the rules with a transition scope.
	 *
	 * @return array<int, array{type: string, rule: string, attribute: string}>
	 */
	public function FindViolations(object $oObject, bool $bIsNew, array $aChangedAttCodes, ?array $aRules = null, ?string $sStimulus = null): array {
		$aRules ??= RuleRegistry::GetRules(get_class($oObject));
		$sScope = $bIsNew ? Rule::SCOPE_CREATE : Rule::SCOPE_EDIT;
		$aViolations = [];

		foreach($aRules as $oRule) {
			if(!$oRule->AppliesToContext($sScope, $sStimulus) || !$oRule->GetCondition()->Evaluate($oObject)) {
				continue;
			}
			// - A transition always triggers the rules scoped to it, even if none of the attributes read by the rule changed.
			$bTransition = ($sStimulus !== null && $sStimulus !== '') && ($oRule->AppliesToScope(Rule::SCOPE_TRANSITION) || $oRule->AppliesToScope(Rule::SCOPE_TRANSITION.':'.$sStimulus));
			$bRelevant = $bIsNew || $bTransition || (count(array_intersect($aChangedAttCodes, $oRule->GetCondition()->GetReadAttributes())) > 0);

			foreach($oRule->GetTargets() as $sEffect => $aAttCodes) {
				foreach($aAttCodes as $sAttCode) {
					// - On creation, every attribute is listed as changed: only a filled one counts as a change.
					$bChanged = in_array($sAttCode, $aChangedAttCodes, true) && (!$bIsNew || $this->HasValue($oObject, $sAttCode));
					if($sEffect === Rule::EFFECT_MANDATORY) {
						if(($bRelevant || $bChanged) && !$this->HasValue($oObject, $sAttCode)) {
							$aViolations[] = ['type' => self::VIOLATION_MANDATORY, 'rule' => $oRule->GetId(), 'attribute' => $sAttCode];
						}
						continue;
					}
					if($oRule->IsStrict() && $bChanged) {
						$aViolations[] = ['type' => self::VIOLATION_LOCKED, 'rule' => $oRule->GetId(), 'attribute' => $sAttCode];
					}
				}
			}
		}

		return $aViolations;
	}

	/**
	 * @param string $sEffect
	 *
	 * @return int
	 */
	protected function EffectToFlag(string $sEffect): int {
		return match($sEffect) {
			Rule::EFFECT_HIDDEN => \OPT_ATT_HIDDEN,
			Rule::EFFECT_READ_ONLY => \OPT_ATT_READONLY,
			default => \OPT_ATT_MANDATORY,
		};
	}

	/**
	 * @param object $oObject
	 * @param string $sAttCode
	 *
	 * @return bool
	 */
	protected function HasValue(object $oObject, string $sAttCode): bool {
		if(method_exists($oObject, 'HasAValue')) {
			return (bool)$oObject->HasAValue($sAttCode);
		}
		$mValue = $oObject->Get($sAttCode);
		return ($mValue !== null) && ($mValue !== '');
	}
}
