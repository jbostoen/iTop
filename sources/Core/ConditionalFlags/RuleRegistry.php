<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * Holds the conditional flags rules per class.
 *
 * Modules register their rules once the datamodel is loaded. A class without rule costs a single array lookup.
 *
 * @since 3.2.4
 */
class RuleRegistry {

	/** @var array<string, Rule[]> Rules by class, indexed by rule id. */
	protected static array $aRules = [];

	/** @var callable|null Called with the class name when the first rule of that class is registered (default: connects the event listeners). */
	protected static $fnOnClassRegistered = [ConditionalFlagsEventListener::class, 'EnsureConnected'];

	/** @var array<string, Rule[]> Resolved rules per class (including parents). */
	protected static array $aRulesCache = [];

	/** Incremented on each change, lets consumers invalidate what they derived from the rules. */
	protected static int $iVersion = 0;

	/**
	 * @param string $sClass
	 * @param array $aDefinition See {@see Rule}.
	 *
	 * @return \Combodo\iTop\Core\ConditionalFlags\Rule
	 * @throws \InvalidArgumentException When the definition is malformed.
	 */
	public static function RegisterRule(string $sClass, array $aDefinition): Rule {
		$oRule = new Rule($sClass, $aDefinition);
		$bFirstOfClass = !isset(self::$aRules[$sClass]);
		self::$aRules[$sClass][$oRule->GetId()] = $oRule;
		self::$aRulesCache = [];
		self::$iVersion++;
		if($bFirstOfClass && self::$fnOnClassRegistered !== null) {
			call_user_func(self::$fnOnClassRegistered, $sClass);
		}
		return $oRule;
	}

	/**
	 * @param callable|null $fnOnClassRegistered Hook called when a class gets its first rule. Null disables it (unit tests without event service).
	 *
	 * @return void
	 */
	public static function SetClassRegisteredHook(?callable $fnOnClassRegistered): void {
		self::$fnOnClassRegistered = $fnOnClassRegistered;
	}

	/**
	 * @param string $sClass
	 *
	 * @return bool True when the class or one of its parents has rules.
	 */
	public static function HasRules(string $sClass): bool {
		return count(self::GetRules($sClass)) > 0;
	}

	/**
	 * Rules of the class and of its parent classes, parents first.
	 *
	 * @param string $sClass
	 *
	 * @return Rule[]
	 */
	public static function GetRules(string $sClass): array {
		if(count(self::$aRules) === 0) {
			return [];
		}
		if(isset(self::$aRulesCache[$sClass])) {
			return self::$aRulesCache[$sClass];
		}
		$aParents = class_exists($sClass) ? array_values(class_parents($sClass)) : [];
		$aClasses = array_reverse(array_merge([$sClass], $aParents));
		$aResult = [];
		foreach($aClasses as $sCandidate) {
			foreach(self::$aRules[$sCandidate] ?? [] as $sId => $oRule) {
				// - A rule of a subclass replaces the rule of its parents that has the same id.
				$aResult[$sId] = $oRule;
			}
		}
		$aResult = array_values($aResult);
		self::$aRulesCache[$sClass] = $aResult;
		return $aResult;
	}

	/**
	 * Attributes read by the conditions of the rules of the class.
	 *
	 * @param string $sClass
	 *
	 * @return string[]
	 */
	public static function GetReadAttributes(string $sClass): array {
		$aResult = [];
		foreach(self::GetRules($sClass) as $oRule) {
			$aResult = array_merge($aResult, $oRule->GetCondition()->GetReadAttributes());
		}
		return array_values(array_unique($aResult));
	}

	/**
	 * Attributes whose value influences the flags of $sAttCode: the ones the matching rules read.
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return string[]
	 */
	public static function GetControllingAttributes(string $sClass, string $sAttCode): array {
		$aResult = [];
		foreach(self::GetRules($sClass) as $oRule) {
			if(in_array($sAttCode, $oRule->GetTargetAttributes(), true)) {
				$aResult = array_merge($aResult, $oRule->GetCondition()->GetReadAttributes());
			}
		}
		return array_values(array_unique($aResult));
	}

	/**
	 * Attributes whose flags depend on the value of $sAttCode, on forms (rules scoped to a transition only are ignored).
	 *
	 * @param string $sClass
	 * @param string $sAttCode
	 *
	 * @return string[]
	 */
	public static function GetControlledAttributes(string $sClass, string $sAttCode): array {
		$aResult = [];
		foreach(self::GetRules($sClass) as $oRule) {
			if(!self::IsFormRule($oRule) || !in_array($sAttCode, $oRule->GetCondition()->GetReadAttributes(), true)) {
				continue;
			}
			$aResult = array_merge($aResult, $oRule->GetTargetAttributes());
		}
		return array_values(array_unique($aResult));
	}

	/**
	 * Attributes that a rule can hide on a form, they have to be rendered (hidden) to be shown again without reloading the page.
	 *
	 * @param string $sClass
	 *
	 * @return string[]
	 */
	public static function GetHideableAttributes(string $sClass): array {
		$aResult = [];
		foreach(self::GetRules($sClass) as $oRule) {
			if(self::IsFormRule($oRule)) {
				$aResult = array_merge($aResult, $oRule->GetTargets()[Rule::EFFECT_HIDDEN] ?? []);
			}
		}
		return array_values(array_unique($aResult));
	}

	/**
	 * @param \Combodo\iTop\Core\ConditionalFlags\Rule $oRule
	 *
	 * @return bool
	 */
	protected static function IsFormRule(Rule $oRule): bool {
		return $oRule->AppliesToScope(Rule::SCOPE_CREATE) || $oRule->AppliesToScope(Rule::SCOPE_EDIT);
	}

	/**
	 * @return void
	 */
	public static function Reset(): void {
		self::$aRules = [];
		self::$aRulesCache = [];
		self::$iVersion++;
	}

	/**
	 * @return int
	 */
	public static function GetVersion(): int {
		return self::$iVersion;
	}
}
