# Conditional attribute flags

Hide, make read-only or make mandatory an attribute depending on the values of other attributes of the same object. One rule definition drives the console, the portal, REST, import, synchronization and background tasks.

## Declaring rules

A module ships a file named `conditional_flags.php` in its root folder. It returns the rules per class. Rules of a parent class apply to its subclasses; a rule of a subclass replaces a rule of its parents that has the same id.

```php
<?php

return [
	'UserRequest' => [
		[
			'id' => 'urgent-by-phone',
			'when' => ['all' => [
				['attribute' => 'priority', 'operator' => 'in', 'value' => [1, 2]],
				['expression' => "origin = 'phone'"],
			]],
			'then' => [
				['mandatory' => 'urgency_reason'],
				['read_only' => ['workaround']],
				['hidden' => 'internal_note'],
			],
			'reason' => 'Urgent requests received by phone need a reason.',
		],
	],
];
```

Rules can also be registered from code, once the datamodel is loaded: `RuleLoader::LoadFromArray()`, `RuleLoader::LoadFromFile()` or `RuleRegistry::RegisterRule()`.

## Rule keys

- `id`: unique identifier of the rule within its class.
- `when`: a condition node (below).
- `then`: list of effects. Each entry is `effect => attribute code` or `effect => [attribute codes]`. Effects: `hidden`, `read_only`, `mandatory`.
- `scope` (optional): where the rule applies. `create`, `edit` (default: both), `transition` (any stimulus) and `transition:<stimulus code>`. Transition scopes are evaluated when the object is written while a stimulus is applied, and only enforce (they do not change form flags).
- `strict` (optional, default `false`): when `true`, changing a hidden or read-only target is rejected on write. Mandatory is always enforced.
- `reason` (optional): text, or dictionary key, shown as the reason of the flag.

## Conditions

A node has exactly one of these keys.

- `all`: list of nodes, all must be true (AND). Use it when several conditions must be met together.
- `any`: list of nodes, at least one must be true (OR).
- `not`: a single node.
- `attribute`: attribute code, with `operator` (default `=`) and `value`. Operators: `=`, `!=`, `<`, `<=`, `>`, `>=`, `in`, `not_in` (list of values), `empty`, `not_empty`, `matches` (regular expression, delimiters included).
- `callback`: name of a public method of the object returning a boolean, with `reads`, the list of attribute codes it depends on. The method should not read attribute flags.
- `expression`: an OQL condition over the attributes of the object, written with plain attribute codes, for example `status = 'new' AND priority IN (1, 2)`. The attributes read are detected automatically. Decimal literals are not supported by the OQL parser.

## What is enforced

- Forms (console, portal): flags are computed from the rules. A hidden attribute that is mandatory and empty stays visible.
- Live refresh while editing: changing an attribute read by a rule refreshes the fields the rule targets, so they appear, disappear, lock or become required without reloading the form. In the console, fields that a rule can hide are rendered hidden for that purpose. In the portal, only the fields of the form can be refreshed; an attribute that is not in the portal form cannot control one.
- Background tasks (cron), imports, synchronization and REST: the rules are enforced on write like everywhere else.
- Write (all channels): a mandatory attribute must have a value. On update this is only checked when the attribute, or an attribute read by the rule, is part of the change, so unrelated edits are not blocked by older data. Strict rules also reject changes of hidden / read-only attributes.
- A rule cannot make an attribute mandatory if the attribute is never optional in the datamodel (`null_allowed=false`). Such rules, and rules that refer to unknown attributes, are logged and ignored.

Hiding is not access control: profiles and field permissions are separate.

## Configuration

`conditional_flags_mode` in the iTop configuration file:

- `enforce` (default): flags are applied, violations are rejected.
- `dry_run`: flags are applied, violations are only written to the log. Use it to see the effect of new rules on real data.
- `off`: the rules are ignored.

`MetaModel::SkipCheckToWrite()` (used by bulk loads) also skips the write checks of the rules.

## Limits

- The flags of an object are computed once per object, and dropped when an attribute read by a rule is set, so they follow the values. Flags that were added by other code outside the flag events are dropped with them.
- Rules scoped to a transition (`transition`, `transition:<stimulus>`) are enforced on write only. Transition forms take their field list from the lifecycle, and are not refreshed live.
