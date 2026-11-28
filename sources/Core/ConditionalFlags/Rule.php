<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use InvalidArgumentException;

/**
 * A conditional flags rule: when the condition holds, the effects apply to the target attributes.
 *
 * Definition array:
 * - id: unique identifier of the rule within its class.
 * - when: condition node, see {@see ConditionFactory}.
 * - then: list of effects, each one as [effect => attribute code | list of attribute codes], effect being hidden, read_only or mandatory.
 * - scope (optional): list of contexts the rule applies to: 'create', 'edit', 'transition' (any stimulus) and / or 'transition:<stimulus code>'.
 *   Default: create and edit. A transition scope is only evaluated when the object is written while a stimulus is applied.
 * - strict (optional): when true, writing a hidden or read-only attribute is rejected. Default false.
 * - reason (optional): text or dictionary key shown to the user as the reason of the flag.
 *
 * @since 3.2.4
 */
class Rule {

	public const EFFECT_HIDDEN = 'hidden';
	public const EFFECT_READ_ONLY = 'read_only';
	public const EFFECT_MANDATORY = 'mandatory';
	public const EFFECTS = [self::EFFECT_HIDDEN, self::EFFECT_READ_ONLY, self::EFFECT_MANDATORY];

	public const SCOPE_CREATE = 'create';
	public const SCOPE_EDIT = 'edit';
	public const SCOPE_TRANSITION = 'transition';
	public const SCOPES = [self::SCOPE_CREATE, self::SCOPE_EDIT];

	protected string $sClass;
	protected string $sId;
	protected iCondition $oCondition;

	/** @var array<string, string[]> Attribute codes per effect. */
	protected array $aTargets = [];

	/** @var string[] */
	protected array $aScopes;
	protected bool $bStrict;
	protected string $sReason;

	/**
	 * @param string $sClass Class the rule belongs to (subclasses inherit it).
	 * @param array $aDefinition See the class description.
	 *
	 * @throws \InvalidArgumentException When the definition is malformed.
	 */
	public function __construct(string $sClass, array $aDefinition) {
		$this->sClass = $sClass;
		$this->sId = (string)($aDefinition['id'] ?? '');
		if($this->sId === '') {
			throw new InvalidArgumentException("A conditional flags rule of class '$sClass' requires an id.");
		}
		if(!isset($aDefinition['when']) || !is_array($aDefinition['when'])) {
			throw new InvalidArgumentException("Rule '{$this->sId}' of class '$sClass' requires a 'when' condition.");
		}
		$this->oCondition = ConditionFactory::FromArray($aDefinition['when']);

		if(empty($aDefinition['then']) || !is_array($aDefinition['then'])) {
			throw new InvalidArgumentException("Rule '{$this->sId}' of class '$sClass' requires a non empty 'then' list.");
		}
		foreach($aDefinition['then'] as $aEffect) {
			foreach((array)$aEffect as $sEffect => $mAttCodes) {
				if(!in_array($sEffect, self::EFFECTS, true)) {
					throw new InvalidArgumentException("Rule '{$this->sId}' of class '$sClass': unknown effect '$sEffect'.");
				}
				foreach((array)$mAttCodes as $sAttCode) {
					$this->aTargets[$sEffect][] = (string)$sAttCode;
				}
			}
		}
		if(count($this->aTargets) === 0) {
			throw new InvalidArgumentException("Rule '{$this->sId}' of class '$sClass' has no effect.");
		}

		$this->aScopes = array_values((array)($aDefinition['scope'] ?? self::SCOPES));
		foreach($this->aScopes as $sScope) {
			if(!in_array($sScope, self::SCOPES, true) && (preg_match('/^transition(:\w+)?$/', (string)$sScope) !== 1)) {
				throw new InvalidArgumentException("Rule '{$this->sId}' of class '$sClass': unknown scope '$sScope'.");
			}
		}
		$this->bStrict = (bool)($aDefinition['strict'] ?? false);
		$this->sReason = (string)($aDefinition['reason'] ?? '');
	}

	public function GetClass(): string {
		return $this->sClass;
	}

	public function GetId(): string {
		return $this->sId;
	}

	public function GetCondition(): iCondition {
		return $this->oCondition;
	}

	/**
	 * @return array<string, string[]> Target attribute codes per effect.
	 */
	public function GetTargets(): array {
		return $this->aTargets;
	}

	/**
	 * @return string[] Every attribute code the rule targets, whatever the effect.
	 */
	public function GetTargetAttributes(): array {
		return array_values(array_unique(array_merge(...array_values($this->aTargets))));
	}

	public function AppliesToScope(string $sScope): bool {
		return in_array($sScope, $this->aScopes, true);
	}

	/**
	 * @param string $sScope {@see self::SCOPE_CREATE} or {@see self::SCOPE_EDIT}.
	 * @param string|null $sStimulus Code of the stimulus being applied, if any.
	 *
	 * @return bool True when the rule applies to the base scope, or to the transition (any or this stimulus) when one is being applied.
	 */
	public function AppliesToContext(string $sScope, ?string $sStimulus = null): bool {
		if($this->AppliesToScope($sScope)) {
			return true;
		}
		if($sStimulus === null || $sStimulus === '') {
			return false;
		}
		return $this->AppliesToScope(self::SCOPE_TRANSITION) || $this->AppliesToScope(self::SCOPE_TRANSITION.':'.$sStimulus);
	}

	public function IsStrict(): bool {
		return $this->bStrict;
	}

	public function GetReason(): string {
		return $this->sReason;
	}
}
