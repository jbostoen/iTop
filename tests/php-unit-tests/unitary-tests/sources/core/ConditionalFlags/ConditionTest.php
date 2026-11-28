<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Test\UnitTest\Core\ConditionalFlags;

use Combodo\iTop\Core\ConditionalFlags\ConditionFactory;
use Combodo\iTop\Test\UnitTest\ItopTestCase;
use InvalidArgumentException;

/**
 * Pure tests of the condition tree: no database and no datamodel needed.
 */
class ConditionTest extends ItopTestCase {

	protected function MakeObject(array $aValues): object {
		return new class($aValues) {

			public function __construct(private array $aValues) {
			}

			public function Get(string $sAttCode): mixed {
				return $this->aValues[$sAttCode] ?? null;
			}

			public function IsVip(): bool {
				return ($this->aValues['vip'] ?? 0) == 1;
			}
		};
	}

	/**
	 * @dataProvider ValueProvider
	 */
	public function testValueCondition(array $aNode, bool $bExpected): void {
		$oObject = $this->MakeObject(['status' => 'new', 'priority' => 2, 'name' => 'abc', 'empty' => '']);
		$this->assertSame($bExpected, ConditionFactory::FromArray($aNode)->Evaluate($oObject));
	}

	public function ValueProvider(): array {
		return [
			'equals' => [['attribute' => 'status', 'value' => 'new'], true],
			'not equals' => [['attribute' => 'status', 'operator' => '!=', 'value' => 'new'], false],
			'in list, numeric' => [['attribute' => 'priority', 'operator' => 'in', 'value' => [1, 2]], true],
			'not in list' => [['attribute' => 'priority', 'operator' => 'not_in', 'value' => [3, 4]], true],
			'greater than' => [['attribute' => 'priority', 'operator' => '>', 'value' => 1], true],
			'lower or equal' => [['attribute' => 'priority', 'operator' => '<=', 'value' => 2], true],
			'lower than, equal values' => [['attribute' => 'priority', 'operator' => '<', 'value' => 2], false],
			'matches' => [['attribute' => 'name', 'operator' => 'matches', 'value' => '/^a.c$/'], true],
			'empty' => [['attribute' => 'empty', 'operator' => 'empty'], true],
			'not empty' => [['attribute' => 'name', 'operator' => 'not_empty'], true],
			'unknown attribute is empty' => [['attribute' => 'nope', 'operator' => 'empty'], true],
		];
	}

	public function testCombinators(): void {
		$oObject = $this->MakeObject(['status' => 'new', 'vip' => 1]);
		$aTrue = ['attribute' => 'status', 'value' => 'new'];
		$aFalse = ['attribute' => 'status', 'value' => 'closed'];
		$aCallback = ['callback' => 'IsVip', 'reads' => ['vip']];

		$this->assertTrue(ConditionFactory::FromArray(['all' => [$aTrue, $aCallback]])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['all' => [$aTrue, $aFalse]])->Evaluate($oObject));
		$this->assertTrue(ConditionFactory::FromArray(['any' => [$aFalse, $aCallback]])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['any' => [$aFalse]])->Evaluate($oObject));
		$this->assertTrue(ConditionFactory::FromArray(['not' => $aFalse])->Evaluate($oObject));
		$this->assertTrue(ConditionFactory::FromArray(['all' => []])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['any' => []])->Evaluate($oObject));
	}

	public function testCallbackToMissingMethodIsFalse(): void {
		$this->assertFalse(ConditionFactory::FromArray(['callback' => 'DoesNotExist'])->Evaluate($this->MakeObject([])));
	}

	public function testReadAttributes(): void {
		$oCondition = ConditionFactory::FromArray(['all' => [
			['attribute' => 'status', 'value' => 'new'],
			['callback' => 'IsVip', 'reads' => ['vip', 'status']],
			['expression' => "priority IN (1, 2) AND name = 'abc'"],
		]]);
		$this->assertEqualsCanonicalizing(['status', 'vip', 'priority', 'name'], $oCondition->GetReadAttributes());
	}

	public function testExpressionCondition(): void {
		$oObject = $this->MakeObject(['status' => 'new', 'priority' => 2]);
		$this->assertTrue(ConditionFactory::FromArray(['expression' => "status = 'new' AND priority IN (1, 2)"])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['expression' => "status = 'closed' OR priority > 5"])->Evaluate($oObject));
	}

	public function testExpressionWithNumericStrings(): void {
		// - Values coming from forms are strings: they must not make the comparison operators fail.
		$oObject = $this->MakeObject(['priority' => '2', 'ratio' => '1.5', 'code' => '007']);
		$this->assertTrue(ConditionFactory::FromArray(['expression' => 'priority > 1 AND priority < 3'])->Evaluate($oObject));
		$this->assertTrue(ConditionFactory::FromArray(['expression' => 'ratio >= 1'])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['expression' => 'ratio >= 2'])->Evaluate($oObject));
		$this->assertFalse(ConditionFactory::FromArray(['expression' => 'priority > 5'])->Evaluate($oObject));
	}

	/**
	 * @dataProvider MalformedProvider
	 */
	public function testMalformedDefinitions(array $aNode): void {
		$this->expectException(InvalidArgumentException::class);
		ConditionFactory::FromArray($aNode);
	}

	public function MalformedProvider(): array {
		return [
			'no key' => [[]],
			'two keys' => [['all' => [], 'any' => []]],
			'unknown operator' => [['attribute' => 'a', 'operator' => 'zz']],
			'in without list' => [['attribute' => 'a', 'operator' => 'in', 'value' => 1]],
			'all without list' => [['all' => 'x']],
			'broken expression' => [['expression' => 'status = = ']],
		];
	}
}
