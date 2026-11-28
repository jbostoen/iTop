<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use InvalidArgumentException;

/**
 * Compares the value of one attribute with a hardcoded value.
 *
 * Operators: =, !=, <, <=, >, >=, in, not_in, empty, not_empty, matches (regular expression, delimiters included).
 *
 * @since 3.2.4
 */
class ValueCondition implements iCondition {

	public const OPERATORS = ['=', '!=', '<', '<=', '>', '>=', 'in', 'not_in', 'empty', 'not_empty', 'matches'];

	protected string $sAttCode;
	protected string $sOperator;
	protected mixed $mExpected;

	/**
	 * @param string $sAttCode
	 * @param string $sOperator One of {@see self::OPERATORS}.
	 * @param mixed $mExpected Scalar, or a list for in / not_in. Ignored by empty / not_empty.
	 */
	public function __construct(string $sAttCode, string $sOperator, mixed $mExpected = null) {
		if(!in_array($sOperator, self::OPERATORS, true)) {
			throw new InvalidArgumentException("Unknown operator '$sOperator' for attribute '$sAttCode'.");
		}
		if(in_array($sOperator, ['in', 'not_in'], true) && !is_array($mExpected)) {
			throw new InvalidArgumentException("Operator '$sOperator' on attribute '$sAttCode' requires a list of values.");
		}
		$this->sAttCode = $sAttCode;
		$this->sOperator = $sOperator;
		$this->mExpected = $mExpected;
	}

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		$mValue = $oObject->Get($this->sAttCode);

		switch($this->sOperator) {
			case 'empty':
				return $this->IsEmpty($oObject, $mValue);
			case 'not_empty':
				return !$this->IsEmpty($oObject, $mValue);
			case 'in':
				return $this->IsIn($mValue);
			case 'not_in':
				return !$this->IsIn($mValue);
			case 'matches':
				return is_scalar($mValue) && (preg_match((string)$this->mExpected, (string)$mValue) === 1);
			case '=':
				return $this->Compare($mValue) === 0;
			case '!=':
				return $this->Compare($mValue) !== 0;
		}

		$iResult = $this->Compare($mValue);
		if($iResult === null) {
			return false;
		}
		return match($this->sOperator) {
			'<' => $iResult < 0,
			'<=' => $iResult <= 0,
			'>' => $iResult > 0,
			'>=' => $iResult >= 0,
		};
	}

	/**
	 * @inheritDoc
	 */
	public function GetReadAttributes(): array {
		return [$this->sAttCode];
	}

	/**
	 * @param object $oObject
	 * @param mixed $mValue
	 *
	 * @return bool
	 */
	protected function IsEmpty(object $oObject, mixed $mValue): bool {
		// - Prefer the attribute-aware check of the object (external keys, sets, dates...).
		if(method_exists($oObject, 'HasAValue')) {
			return !$oObject->HasAValue($this->sAttCode);
		}
		return ($mValue === null) || ($mValue === '');
	}

	/**
	 * @param mixed $mValue
	 *
	 * @return bool
	 */
	protected function IsIn(mixed $mValue): bool {
		foreach($this->mExpected as $mCandidate) {
			if($this->AreEqual($mValue, $mCandidate)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Comparison result, null when the values cannot be ordered (non scalar).
	 *
	 * @param mixed $mValue
	 *
	 * @return int|null
	 */
	protected function Compare(mixed $mValue): ?int {
		if(!is_scalar($mValue) && $mValue !== null) {
			return null;
		}
		if($this->AreEqual($mValue, $this->mExpected)) {
			return 0;
		}
		if(is_numeric($mValue) && is_numeric($this->mExpected)) {
			return ($mValue + 0) <=> ($this->mExpected + 0);
		}
		return strcmp((string)$mValue, (string)$this->mExpected) <=> 0;
	}

	/**
	 * Values coming from forms are strings while hardcoded values may be integers: numerics are compared numerically, the rest as strings.
	 *
	 * @param mixed $mLeft
	 * @param mixed $mRight
	 *
	 * @return bool
	 */
	protected function AreEqual(mixed $mLeft, mixed $mRight): bool {
		if(is_numeric($mLeft) && is_numeric($mRight)) {
			return ($mLeft + 0) == ($mRight + 0);
		}
		if((is_scalar($mLeft) || $mLeft === null) && (is_scalar($mRight) || $mRight === null)) {
			return (string)$mLeft === (string)$mRight;
		}
		return false;
	}
}
