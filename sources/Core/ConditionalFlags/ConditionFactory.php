<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Core\ConditionalFlags;

use InvalidArgumentException;

/**
 * Builds a condition tree from its array definition.
 *
 * A node has exactly one of the following keys:
 * - all: list of nodes, all must be true.
 * - any: list of nodes, at least one must be true.
 * - not: a single node.
 * - attribute: attribute code, with 'operator' (default '=') and 'value'.
 * - callback: method name of the object, with an optional 'reads' list of attribute codes.
 * - expression: OQL expression over the attributes of the object.
 *
 * @since 3.2.4
 */
class ConditionFactory {

	/**
	 * @param array $aNode
	 *
	 * @return \Combodo\iTop\Core\ConditionalFlags\iCondition
	 * @throws \InvalidArgumentException When the definition is malformed.
	 */
	public static function FromArray(array $aNode): iCondition {
		$aKnownKeys = ['all', 'any', 'not', 'attribute', 'callback', 'expression'];
		$aPresent = array_values(array_intersect($aKnownKeys, array_keys($aNode)));
		if(count($aPresent) !== 1) {
			throw new InvalidArgumentException('A condition node must have exactly one of: '.implode(', ', $aKnownKeys).'.');
		}

		switch($aPresent[0]) {
			case 'all':
				return new AllCondition(self::ChildrenFromArray($aNode['all']));
			case 'any':
				return new AnyCondition(self::ChildrenFromArray($aNode['any']));
			case 'not':
				if(!is_array($aNode['not'])) {
					throw new InvalidArgumentException("The 'not' node requires a single condition.");
				}
				return new NotCondition(self::FromArray($aNode['not']));
			case 'attribute':
				return new ValueCondition((string)$aNode['attribute'], (string)($aNode['operator'] ?? '='), $aNode['value'] ?? null);
			case 'callback':
				return new CallbackCondition((string)$aNode['callback'], (array)($aNode['reads'] ?? []));
			default:
				return new ExpressionCondition((string)$aNode['expression']);
		}
	}

	/**
	 * @param mixed $aChildren
	 *
	 * @return iCondition[]
	 */
	protected static function ChildrenFromArray(mixed $aChildren): array {
		if(!is_array($aChildren)) {
			throw new InvalidArgumentException('The all / any nodes require a list of conditions.');
		}
		$aResult = [];
		foreach($aChildren as $aChild) {
			$aResult[] = self::FromArray($aChild);
		}
		return $aResult;
	}
}
