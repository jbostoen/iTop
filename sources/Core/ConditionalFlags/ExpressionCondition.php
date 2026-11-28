<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use Expression;
use InvalidArgumentException;
use IssueLog;

/**
 * Evaluates an OQL expression over the attributes of the object itself, for example: status = 'new' AND priority IN (1, 2).
 *
 * Attributes are referenced by their code, without alias and without ":this->". The attributes read are derived from the expression.
 *
 * @since 3.2.4
 */
class ExpressionCondition implements iCondition {

	protected string $sExpression;
	protected Expression $oExpression;

	/** @var string[] */
	protected array $aReads;

	/**
	 * @param string $sExpression OQL condition expression.
	 *
	 * @throws \InvalidArgumentException When the expression cannot be parsed.
	 */
	public function __construct(string $sExpression) {
		$this->sExpression = $sExpression;
		try {
			$this->oExpression = Expression::FromOQL($sExpression);
		}
		catch(\Exception $e) {
			throw new InvalidArgumentException("Invalid expression '$sExpression': ".$e->getMessage(), 0, $e);
		}
		$this->aReads = array_values(array_unique($this->oExpression->ListRequiredFields()));
	}

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		$aArgs = [];
		foreach($this->aReads as $sAttCode) {
			$aArgs[$sAttCode] = $this->NormalizeValue($oObject->Get($sAttCode));
		}
		try {
			return (bool)$this->oExpression->Evaluate($aArgs);
		}
		catch(\Exception $e) {
			// - A broken expression must not break form rendering or saving: the condition is considered not met and the problem is logged.
			if(class_exists(IssueLog::class)) {
				IssueLog::Error("Conditional flags: expression '{$this->sExpression}' could not be evaluated: ".$e->getMessage());
			}
			return false;
		}
	}

	/**
	 * Expression::Evaluate fails on numeric strings used with < or >, so plain numbers in string form are converted.
	 *
	 * @param mixed $mValue
	 *
	 * @return mixed
	 */
	protected function NormalizeValue(mixed $mValue): mixed {
		if(is_string($mValue) && (preg_match('/^-?\d+(\.\d+)?$/', $mValue) === 1)) {
			return str_contains($mValue, '.') ? (float)$mValue : (int)$mValue;
		}
		return $mValue;
	}

	/**
	 * @inheritDoc
	 */
	public function GetReadAttributes(): array {
		return $this->aReads;
	}
}
