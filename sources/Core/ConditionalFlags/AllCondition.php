<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * True when all children are true (AND). An empty list is true.
 *
 * @since 3.2.4
 */
class AllCondition implements iCondition {

	/** @var iCondition[] */
	protected array $aChildren;

	/**
	 * @param iCondition[] $aChildren
	 */
	public function __construct(array $aChildren) {
		$this->aChildren = $aChildren;
	}

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		foreach($this->aChildren as $oChild) {
			if(!$oChild->Evaluate($oObject)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * @inheritDoc
	 */
	public function GetReadAttributes(): array {
		$aResult = [];
		foreach($this->aChildren as $oChild) {
			$aResult = array_merge($aResult, $oChild->GetReadAttributes());
		}
		return array_values(array_unique($aResult));
	}
}
