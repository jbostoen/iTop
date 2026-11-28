<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * Negation of a single child.
 *
 * @since 3.2.4
 */
class NotCondition implements iCondition {

	protected iCondition $oChild;

	/**
	 * @param iCondition $oChild
	 */
	public function __construct(iCondition $oChild) {
		$this->oChild = $oChild;
	}

	/**
	 * @inheritDoc
	 */
	public function Evaluate(object $oObject): bool {
		return !$this->oChild->Evaluate($oObject);
	}

	/**
	 * @inheritDoc
	 */
	public function GetReadAttributes(): array {
		return $this->oChild->GetReadAttributes();
	}
}
