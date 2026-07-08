<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Rules\Registry;
use PHPStan\Rules\Rule;
use PhpParser\Node;

final class SimpleRuleRegistry implements Registry
{
    /** @var array<class-string<Node>, list<Rule<Node>>> */
    private array $rulesByNodeType = [];

    /** @param list<Rule<Node>> $rules */
    public function __construct(array $rules)
    {
        foreach ($rules as $rule) {
            $this->rulesByNodeType[$rule->getNodeType()][] = $rule;
        }
    }

    public function getRules(string $nodeType): array
    {
        $rules = [];
        foreach ($this->rulesByNodeType as $registeredType => $registeredRules) {
            if (is_a($nodeType, $registeredType, true)) {
                array_push($rules, ...$registeredRules);
            }
        }

        return $rules;
    }
}
