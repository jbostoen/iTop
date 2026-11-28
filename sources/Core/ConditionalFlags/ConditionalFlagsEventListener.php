<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use Combodo\iTop\Service\Events\EventData;
use Combodo\iTop\Service\Events\EventService;
use Dict;
use IssueLog;

/**
 * Connects the conditional flags rules to the object lifecycle events:
 * - attribute flags (console and portal forms read them),
 * - check to write (console, portal, REST, import, synchronization and background tasks all go through it).
 *
 * The listeners are registered once, when the first rule is registered. Evaluation is skipped at once for classes without rule.
 *
 * @since 3.2.4
 */
class ConditionalFlagsEventListener {

	protected static bool $bConnected = false;

	/** @var array<string, Rule[]> Rules that passed the validation, per class. */
	protected static array $aValidRules = [];
	protected static int $iValidRulesVersion = -1;

	protected static ?RuleEvaluator $oEvaluator = null;

	/**
	 * @param string $sClass Class that got its first rule (unused, the listeners are global).
	 *
	 * @return void
	 */
	public static function EnsureConnected(string $sClass = ''): void {
		if(self::$bConnected || !defined('EVENT_DB_CHECK_TO_WRITE')) {
			return;
		}
		self::$bConnected = true;
		EventService::RegisterListener(\EVENT_DB_SET_ATTRIBUTES_FLAGS, [self::class, 'OnSetAttributesFlags']);
		EventService::RegisterListener(\EVENT_DB_SET_INITIAL_ATTRIBUTES_FLAGS, [self::class, 'OnSetInitialAttributesFlags']);
		EventService::RegisterListener(\EVENT_DB_CHECK_TO_WRITE, [self::class, 'OnCheckToWrite']);
	}

	/**
	 * Flags of an existing object.
	 *
	 * @param \Combodo\iTop\Service\Events\EventData $oEventData
	 *
	 * @return void
	 */
	public static function OnSetAttributesFlags(EventData $oEventData): void {
		/** @var \cmdbAbstractObject $oObject */
		$oObject = $oEventData->Get('object');
		$aRules = self::GetValidRules(get_class($oObject));
		if(count($aRules) === 0) {
			return;
		}
		$sTargetState = (string)($oEventData->Get('target_state') ?? '');
		foreach(self::GetEvaluator()->ComputeFlags($oObject, Rule::SCOPE_EDIT, $aRules) as $sAttCode => $aData) {
			$oObject->AddAttributeFlags($sAttCode, $aData['flags'], $sTargetState, self::ReasonToText($aData['reasons']));
		}
	}

	/**
	 * Flags of an object being created.
	 *
	 * @param \Combodo\iTop\Service\Events\EventData $oEventData
	 *
	 * @return void
	 */
	public static function OnSetInitialAttributesFlags(EventData $oEventData): void {
		/** @var \cmdbAbstractObject $oObject */
		$oObject = $oEventData->Get('object');
		$aRules = self::GetValidRules(get_class($oObject));
		if(count($aRules) === 0) {
			return;
		}
		foreach(self::GetEvaluator()->ComputeFlags($oObject, Rule::SCOPE_CREATE, $aRules) as $sAttCode => $aData) {
			$oObject->AddInitialAttributeFlags($sAttCode, $aData['flags'], self::ReasonToText($aData['reasons']));
		}
	}

	/**
	 * Validation of the values about to be written.
	 *
	 * @param \Combodo\iTop\Service\Events\EventData $oEventData
	 *
	 * @return void
	 */
	public static function OnCheckToWrite(EventData $oEventData): void {
		/** @var \cmdbAbstractObject $oObject */
		$oObject = $oEventData->Get('object');
		$aRules = self::GetValidRules(get_class($oObject));
		if(count($aRules) === 0) {
			return;
		}
		$aViolations = self::GetEvaluator()->FindViolations($oObject, (bool)$oEventData->Get('is_new'), array_keys($oObject->ListChanges()), $aRules);
		foreach($aViolations as $aViolation) {
			$sKey = ($aViolation['type'] === RuleEvaluator::VIOLATION_MANDATORY) ? 'Core:ConditionalFlags:Mandatory' : 'Core:ConditionalFlags:Locked';
			$oObject->AddCheckIssue(Dict::Format($sKey, $oObject->GetLabel($aViolation['attribute']), $aViolation['rule']));
		}
	}

	/**
	 * Rules of the class that are consistent with the datamodel. Invalid rules are logged once and ignored.
	 *
	 * @param string $sClass
	 *
	 * @return Rule[]
	 */
	protected static function GetValidRules(string $sClass): array {
		if(self::$iValidRulesVersion !== RuleRegistry::GetVersion()) {
			self::$aValidRules = [];
			self::$iValidRulesVersion = RuleRegistry::GetVersion();
		}
		if(isset(self::$aValidRules[$sClass])) {
			return self::$aValidRules[$sClass];
		}
		$aValid = [];
		foreach(RuleRegistry::GetRules($sClass) as $oRule) {
			$aErrors = RuleValidator::GetErrors($oRule, $sClass);
			if(count($aErrors) === 0) {
				$aValid[] = $oRule;
				continue;
			}
			foreach($aErrors as $sError) {
				IssueLog::Error($sError);
			}
		}
		self::$aValidRules[$sClass] = $aValid;
		return $aValid;
	}

	protected static function GetEvaluator(): RuleEvaluator {
		return self::$oEvaluator ??= new RuleEvaluator();
	}

	/**
	 * @param string[] $aReasons Texts or dictionary keys.
	 *
	 * @return string|null
	 */
	protected static function ReasonToText(array $aReasons): ?string {
		if(count($aReasons) === 0) {
			return null;
		}
		return implode(' ', array_map(fn(string $sReason) => Dict::S($sReason, $sReason), $aReasons));
	}
}
