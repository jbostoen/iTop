<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * True when at least one child is true (OR). An empty list is false.
 *
 * @since 3.2.4
 */
class AnyCondition extends AllCondition {

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		foreach($this->aChildren as $oChild) {
			if($oChild->Evaluate($oObject)) {
				return true;
			}
		}
		return false;
	}
}
