<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use InvalidArgumentException;

/**
 * Calls a public method of the object and uses its result as a boolean.
 *
 * The attributes read by the method cannot be detected and must be declared, otherwise no live refresh is possible.
 * The method must not read attribute flags (this would recurse into the flags computation).
 *
 * @since 3.2.4
 */
class CallbackCondition implements iCondition {

	protected string $sMethod;

	/** @var string[] */
	protected array $aReads;

	/**
	 * @param string $sMethod Name of the method to call on the object.
	 * @param string[] $aReads Codes of the attributes the method depends on.
	 */
	public function __construct(string $sMethod, array $aReads = []) {
		if($sMethod === '') {
			throw new InvalidArgumentException('A callback condition requires a method name.');
		}
		$this->sMethod = $sMethod;
		$this->aReads = array_values($aReads);
	}

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		if(!method_exists($oObject, $this->sMethod)) {
			return false;
		}
		return (bool)$oObject->{$this->sMethod}();
	}

	/**
	 * @inheritDoc
	 */
	public function GetReadAttributes(): array {
		return $this->aReads;
	}
}
