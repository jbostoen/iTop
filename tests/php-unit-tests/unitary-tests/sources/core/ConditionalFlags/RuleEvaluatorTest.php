<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Test\UnitTest\Core\ConditionalFlags;

use Combodo\iTop\Core\ConditionalFlags\Rule;
use Combodo\iTop\Core\ConditionalFlags\RuleEvaluator;
use Combodo\iTop\Core\ConditionalFlags\RuleRegistry;
use Combodo\iTop\Test\UnitTest\ItopTestCase;
use InvalidArgumentException;

/**
 * Tests of rules, registry and evaluator: no database and no datamodel needed.
 */
class RuleEvaluatorTest extends ItopTestCase {

	protected function setUp(): void {
		parent::setUp();
		RuleRegistry::SetClassRegisteredHook(null);
		RuleRegistry::Reset();
	}

	protected function tearDown(): void {
		RuleRegistry::Reset();
		parent::tearDown();
	}

	protected function MakeObject(array $aValues, array $aChanges = []): object {
		return new class($aValues, $aChanges) {

			public function __construct(private array $aValues, private array $aChanges) {
			}

			public function Get(string $sAttCode): mixed {
				return $this->aValues[$sAttCode] ?? null;
			}

			public function ListChanges(): array {
				return $this->aChanges;
			}
		};
	}

	protected function UrgentRule(array $aOverride = []): array {
		return array_merge([
			'id' => 'urgent',
			'when' => ['all' => [
				['attribute' => 'priority', 'operator' => 'in', 'value' => [1, 2]],
				['expression' => "origin = 'phone'"],
			]],
			'then' => [['mandatory' => 'reason'], ['read_only' => ['workaround']], ['hidden' => 'internal']],
			'reason' => 'Because urgent.',
		], $aOverride);
	}

	public function testFlagsWhenAllConditionsHold(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule());
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'phone']);

		$aFlags = (new RuleEvaluator())->ComputeFlags($oObject, Rule::SCOPE_EDIT, [$oRule]);

		$this->assertSame(OPT_ATT_MANDATORY, $aFlags['reason']['flags']);
		$this->assertSame(OPT_ATT_READONLY, $aFlags['workaround']['flags']);
		$this->assertSame(OPT_ATT_HIDDEN, $aFlags['internal']['flags']);
		$this->assertSame(['Because urgent.'], $aFlags['reason']['reasons']);
	}

	public function testNoFlagsWhenOneConditionFails(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule());
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'mail']);

		$this->assertSame([], (new RuleEvaluator())->ComputeFlags($oObject, Rule::SCOPE_EDIT, [$oRule]));
	}

	public function testScopeLimitsTheRule(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule(['scope' => ['create']]));
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'phone']);
		$oEvaluator = new RuleEvaluator();

		$this->assertSame([], $oEvaluator->ComputeFlags($oObject, Rule::SCOPE_EDIT, [$oRule]));
		$this->assertArrayHasKey('reason', $oEvaluator->ComputeFlags($oObject, Rule::SCOPE_CREATE, [$oRule]));
	}

	public function testMandatoryEmptyFieldIsRevealed(): void {
		$oRule = new Rule('Ticket', [
			'id' => 'reveal',
			'when' => ['attribute' => 'priority', 'value' => 1],
			'then' => [['hidden' => 'reason'], ['mandatory' => 'reason']],
		]);
		$oEvaluator = new RuleEvaluator();

		$aEmpty = $oEvaluator->ComputeFlags($this->MakeObject(['priority' => 1, 'reason' => '']), Rule::SCOPE_EDIT, [$oRule]);
		$this->assertSame(OPT_ATT_MANDATORY, $aEmpty['reason']['flags']);

		$aFilled = $oEvaluator->ComputeFlags($this->MakeObject(['priority' => 1, 'reason' => 'x']), Rule::SCOPE_EDIT, [$oRule]);
		$this->assertSame(OPT_ATT_HIDDEN | OPT_ATT_MANDATORY, $aFilled['reason']['flags']);
	}

	public function testMandatoryViolationOnCreate(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule());
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'phone', 'reason' => '']);

		$aViolations = (new RuleEvaluator())->FindViolations($oObject, true, ['priority', 'origin'], [$oRule]);

		$this->assertSame([['type' => 'mandatory', 'rule' => 'urgent', 'attribute' => 'reason']], $aViolations);
	}

	public function testMandatoryViolationOnUpdateOnlyWhenRelevantAttributeChanged(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule());
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'phone', 'reason' => '']);
		$oEvaluator = new RuleEvaluator();

		// - An unrelated change does not re-raise a violation that was already stored.
		$this->assertSame([], $oEvaluator->FindViolations($oObject, false, ['title'], [$oRule]));
		// - Changing a controlling attribute does.
		$this->assertCount(1, $oEvaluator->FindViolations($oObject, false, ['priority'], [$oRule]));
	}

	public function testStrictRuleRejectsChangesOfLockedAttributes(): void {
		$oObject = $this->MakeObject(['priority' => 1, 'origin' => 'phone', 'reason' => 'x']);
		$oEvaluator = new RuleEvaluator();

		$oLenient = new Rule('Ticket', $this->UrgentRule());
		$this->assertSame([], $oEvaluator->FindViolations($oObject, false, ['workaround', 'internal'], [$oLenient]));

		$oStrict = new Rule('Ticket', $this->UrgentRule(['strict' => true]));
		$aViolations = $oEvaluator->FindViolations($oObject, false, ['workaround', 'internal'], [$oStrict]);
		$this->assertSame(['workaround', 'internal'], array_column($aViolations, 'attribute'));
		$this->assertSame(['locked', 'locked'], array_column($aViolations, 'type'));
	}

	public function testRegistryIncludesParentClassRules(): void {
		RuleRegistry::RegisterRule(RuleEvaluatorTestParent::class, $this->UrgentRule(['id' => 'parent-rule']));
		RuleRegistry::RegisterRule(RuleEvaluatorTestChild::class, $this->UrgentRule(['id' => 'child-rule']));

		$this->assertSame(['parent-rule'], $this->RuleIds(RuleEvaluatorTestParent::class));
		$this->assertSame(['parent-rule', 'child-rule'], $this->RuleIds(RuleEvaluatorTestChild::class));
		$this->assertSame([], $this->RuleIds('UnrelatedClass'));
		$this->assertTrue(RuleRegistry::HasRules(RuleEvaluatorTestChild::class));
		$this->assertFalse(RuleRegistry::HasRules('UnrelatedClass'));
	}

	public function testControllingAttributes(): void {
		RuleRegistry::RegisterRule('Ticket', $this->UrgentRule());

		$this->assertEqualsCanonicalizing(['priority', 'origin'], RuleRegistry::GetControllingAttributes('Ticket', 'reason'));
		$this->assertSame([], RuleRegistry::GetControllingAttributes('Ticket', 'title'));
	}

	/**
	 * @dataProvider MalformedRuleProvider
	 */
	public function testMalformedRules(array $aDefinition): void {
		$this->expectException(InvalidArgumentException::class);
		new Rule('Ticket', $aDefinition);
	}

	public function MalformedRuleProvider(): array {
		$aWhen = ['attribute' => 'a', 'value' => 1];
		return [
			'no id' => [['when' => $aWhen, 'then' => [['hidden' => 'b']]]],
			'no when' => [['id' => 'x', 'then' => [['hidden' => 'b']]]],
			'no then' => [['id' => 'x', 'when' => $aWhen]],
			'unknown effect' => [['id' => 'x', 'when' => $aWhen, 'then' => [['bold' => 'b']]]],
			'unknown scope' => [['id' => 'x', 'when' => $aWhen, 'then' => [['hidden' => 'b']], 'scope' => ['delete']]],
		];
	}

	public function testTransitionScope(): void {
		$aWhen = ['attribute' => 'priority', 'value' => 1];
		$oAnyTransition = new Rule('Ticket', ['id' => 'any', 'when' => $aWhen, 'then' => [['mandatory' => 'a']], 'scope' => ['transition']]);
		$oOneTransition = new Rule('Ticket', ['id' => 'one', 'when' => $aWhen, 'then' => [['mandatory' => 'b']], 'scope' => ['transition:ev_resolve']]);
		$oObject = $this->MakeObject(['priority' => 1]);
		$oEvaluator = new RuleEvaluator();
		$aRules = [$oAnyTransition, $oOneTransition];

		$this->assertSame([], $oEvaluator->FindViolations($oObject, false, ['priority'], $aRules));
		$this->assertSame(['a'], array_column($oEvaluator->FindViolations($oObject, false, ['priority'], $aRules, 'ev_assign'), 'attribute'));
		$this->assertSame(['a', 'b'], array_column($oEvaluator->FindViolations($oObject, false, ['priority'], $aRules, 'ev_resolve'), 'attribute'));
		// - Transition rules never produce form flags.
		$this->assertSame([], $oEvaluator->ComputeFlags($oObject, Rule::SCOPE_EDIT, $aRules));
	}

	public function testControlledAndHideableAttributesForForms(): void {
		RuleRegistry::RegisterRule('Ticket', $this->UrgentRule());
		RuleRegistry::RegisterRule('Ticket', ['id' => 'tr', 'when' => ['attribute' => 'status', 'value' => 'new'], 'then' => [['hidden' => 'other']], 'scope' => ['transition']]);

		$this->assertEqualsCanonicalizing(['reason', 'workaround', 'internal'], RuleRegistry::GetControlledAttributes('Ticket', 'priority'));
		$this->assertSame([], RuleRegistry::GetControlledAttributes('Ticket', 'title'));
		// - A rule scoped to a transition only does not refresh forms.
		$this->assertSame([], RuleRegistry::GetControlledAttributes('Ticket', 'status'));
		$this->assertSame(['internal'], RuleRegistry::GetHideableAttributes('Ticket'));
	}

	public function testTransitionRuleAppliesEvenWhenReadAttributesDidNotChange(): void {
		$oRule = new Rule('Ticket', ['id' => 'one', 'when' => ['attribute' => 'origin', 'value' => 'mail'], 'then' => [['mandatory' => 'solution']], 'scope' => ['transition:ev_resolve']]);
		$oObject = $this->MakeObject(['origin' => 'mail', 'solution' => '']);

		$aViolations = (new RuleEvaluator())->FindViolations($oObject, false, ['status'], [$oRule], 'ev_resolve');

		$this->assertSame(['solution'], array_column($aViolations, 'attribute'));
	}

	public function testStrictRuleOnCreateOnlyRejectsFilledLockedAttributes(): void {
		$oRule = new Rule('Ticket', $this->UrgentRule(['strict' => true]));
		$oEvaluator = new RuleEvaluator();
		// - On creation every attribute is listed as changed, including the empty ones.
		$aChanged = ['priority', 'origin', 'reason', 'workaround', 'internal'];

		$oEmpty = $this->MakeObject(['priority' => 1, 'origin' => 'phone', 'reason' => 'x', 'workaround' => '', 'internal' => '']);
		$this->assertSame([], $oEvaluator->FindViolations($oEmpty, true, $aChanged, [$oRule]));

		$oFilled = $this->MakeObject(['priority' => 1, 'origin' => 'phone', 'reason' => 'x', 'workaround' => 'w', 'internal' => '']);
		$this->assertSame(['workaround'], array_column($oEvaluator->FindViolations($oFilled, true, $aChanged, [$oRule]), 'attribute'));
	}

	public function testChildRuleReplacesParentRuleWithSameId(): void {
		RuleRegistry::RegisterRule(RuleEvaluatorTestParent::class, $this->UrgentRule(['id' => 'same', 'reason' => 'parent']));
		RuleRegistry::RegisterRule(RuleEvaluatorTestChild::class, $this->UrgentRule(['id' => 'same', 'reason' => 'child']));

		$aRules = RuleRegistry::GetRules(RuleEvaluatorTestChild::class);

		$this->assertCount(1, $aRules);
		$this->assertSame('child', $aRules[0]->GetReason());
		$this->assertSame('parent', RuleRegistry::GetRules(RuleEvaluatorTestParent::class)[0]->GetReason());
	}

	public function testReadAttributesOfClass(): void {
		RuleRegistry::RegisterRule('Ticket', $this->UrgentRule());

		$this->assertEqualsCanonicalizing(['priority', 'origin'], RuleRegistry::GetReadAttributes('Ticket'));
		$this->assertSame([], RuleRegistry::GetReadAttributes('Other'));
	}

	protected function RuleIds(string $sClass): array {
		return array_map(fn(Rule $oRule) => $oRule->GetId(), RuleRegistry::GetRules($sClass));
	}
}

class RuleEvaluatorTestParent {
}

class RuleEvaluatorTestChild extends RuleEvaluatorTestParent {
}
