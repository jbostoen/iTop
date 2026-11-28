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
use MetaModel;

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

	public const MODE_ENFORCE = 'enforce';
	public const MODE_DRY_RUN = 'dry_run';
	public const MODE_OFF = 'off';

	protected static bool $bConnected = false;
	protected static ?string $sModeOverride = null;

	/** @var array<string, bool> Objects (by id and event) being processed, protects against re-entrance (a callback condition reading flags). */
	protected static array $aRunning = [];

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
	 * Operating mode, from the configuration parameter conditional_flags_mode:
	 * - enforce (default): flags are applied and violations are rejected on write.
	 * - dry_run: flags are applied, violations are only logged.
	 * - off: the rules are ignored.
	 *
	 * @return string
	 */
	public static function GetMode(): string {
		if(self::$sModeOverride !== null) {
			return self::$sModeOverride;
		}
		try {
			$sMode = (string)MetaModel::GetConfig()->Get('conditional_flags_mode');
		}
		catch(\Throwable $e) {
			return self::MODE_ENFORCE;
		}
		return in_array($sMode, [self::MODE_DRY_RUN, self::MODE_OFF], true) ? $sMode : self::MODE_ENFORCE;
	}

	/**
	 * @param string|null $sMode One of the MODE_* constants, null to use the configuration again. Meant for batch scripts and tests.
	 *
	 * @return void
	 */
	public static function SetModeOverride(?string $sMode): void {
		self::$sModeOverride = $sMode;
	}

	/**
	 * Whether a change of the attribute can alter the flags computed from the rules of the object class.
	 * Used to drop the flags cached by the object when such an attribute is set.
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return bool
	 */
	public static function IsControllingAttribute(string $sClass, string $sAttCode): bool {
		return in_array($sAttCode, RuleRegistry::GetReadAttributes($sClass), true);
	}

	/**
	 * @param string $sClass
	 *
	 * @return bool True when the class has rules and the feature is not switched off.
	 */
	public static function HasActiveRules(string $sClass): bool {
		return RuleRegistry::HasRules($sClass) && (self::GetMode() !== self::MODE_OFF);
	}

	/**
	 * Attributes whose form flags depend on the value of the given attribute, so the form can refresh them when it changes.
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return string[]
	 */
	public static function GetControlledAttributes(string $sClass, string $sAttCode): array {
		if(!RuleRegistry::HasRules($sClass) || (self::GetMode() === self::MODE_OFF)) {
			return [];
		}
		return RuleRegistry::GetControlledAttributes($sClass, $sAttCode);
	}

	/**
	 * Attributes whose value influences the form flags of the given attribute.
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return string[]
	 */
	public static function GetControllingAttributes(string $sClass, string $sAttCode): array {
		if(!RuleRegistry::HasRules($sClass) || (self::GetMode() === self::MODE_OFF)) {
			return [];
		}
		return RuleRegistry::GetControllingAttributes($sClass, $sAttCode);
	}

	/**
	 * Whether a rule can hide the attribute, then the form has to render it (hidden) to be able to show it again.
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return bool
	 */
	public static function IsHideableAttribute(string $sClass, string $sAttCode): bool {
		if(!RuleRegistry::HasRules($sClass) || (self::GetMode() === self::MODE_OFF)) {
			return false;
		}
		return in_array($sAttCode, RuleRegistry::GetHideableAttributes($sClass), true);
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
		$aRules = self::GetActiveRules($oObject);
		$sKey = spl_object_id($oObject).':flags';
		if(count($aRules) === 0 || isset(self::$aRunning[$sKey])) {
			return;
		}
		self::$aRunning[$sKey] = true;
		try {
			$sTargetState = (string)($oEventData->Get('target_state') ?? '');
			foreach(self::GetEvaluator()->ComputeFlags($oObject, Rule::SCOPE_EDIT, $aRules) as $sAttCode => $aData) {
				$oObject->AddAttributeFlags($sAttCode, $aData['flags'], $sTargetState, self::ReasonToText($aData['reasons']));
			}
		}
		finally {
			unset(self::$aRunning[$sKey]);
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
		$aRules = self::GetActiveRules($oObject);
		$sKey = spl_object_id($oObject).':initial';
		if(count($aRules) === 0 || isset(self::$aRunning[$sKey])) {
			return;
		}
		self::$aRunning[$sKey] = true;
		try {
			foreach(self::GetEvaluator()->ComputeFlags($oObject, Rule::SCOPE_CREATE, $aRules) as $sAttCode => $aData) {
				$oObject->AddInitialAttributeFlags($sAttCode, $aData['flags'], self::ReasonToText($aData['reasons']));
			}
		}
		finally {
			unset(self::$aRunning[$sKey]);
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
		$aRules = self::GetActiveRules($oObject);
		if(count($aRules) === 0) {
			return;
		}
		$sStimulus = $oEventData->Get('stimulus_applied');
		$aViolations = self::GetEvaluator()->FindViolations($oObject, (bool)$oEventData->Get('is_new'), array_keys($oObject->ListChanges()), $aRules, is_string($sStimulus) ? $sStimulus : null);
		$bDryRun = self::GetMode() === self::MODE_DRY_RUN;
		foreach($aViolations as $aViolation) {
			$sKey = ($aViolation['type'] === RuleEvaluator::VIOLATION_MANDATORY) ? 'Core:ConditionalFlags:Mandatory' : 'Core:ConditionalFlags:Locked';
			$sMessage = Dict::Format($sKey, $oObject->GetLabel($aViolation['attribute']), $aViolation['rule']);
			if($bDryRun) {
				IssueLog::Warning("Conditional flags (dry run) on ".get_class($oObject)." #".$oObject->GetKey().": $sMessage");
				continue;
			}
			$oObject->AddCheckIssue($sMessage);
		}
	}

	/**
	 * Valid rules of the object class, none when the feature is switched off.
	 *
	 * @param object $oObject
	 *
	 * @return Rule[]
	 */
	protected static function GetActiveRules(object $oObject): array {
		if(self::GetMode() === self::MODE_OFF) {
			return [];
		}
		return self::GetValidRules(get_class($oObject));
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
