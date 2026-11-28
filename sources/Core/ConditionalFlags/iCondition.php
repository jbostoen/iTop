<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

/**
 * A node of a condition tree. Evaluated against an object that exposes Get($sAttCode).
 *
 * @since 3.2.4
 */
interface iCondition {

	/**
	 * @param object $oObject Object providing the attribute values (a DBObject at runtime).
	 *
	 * @return bool
	 */
	public function Evaluate(object $oObject): bool;

	/**
	 * @return string[] Codes of the attributes read by this condition (used to know which fields trigger a refresh).
	 */
	public function GetReadAttributes(): array;
}
