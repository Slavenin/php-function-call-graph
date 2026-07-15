<?php

declare(strict_types=1);

namespace PhpCallGraph\PhpStan;

use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PhpParser\Node;

/**
 * Records the full transitive ancestry of every analyzed class into
 * {@see AncestryStorage}. PHPStan's reflection resolves parents/interfaces
 * across vendor code the php-parser declaration pass can't see, so this is what
 * lets an interface call resolve to a concrete project implementor whose
 * `implements` clause sits on an un-indexed vendor base class.
 *
 * @implements Rule<InClassNode>
 */
final class ClassAncestryRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof InClassNode) {
            return [];
        }

        $reflection = $node->getClassReflection();
        $self = $reflection->getName();

        try {
            $ancestors = [];
            foreach ($reflection->getAncestors() as $ancestor) {
                $name = $ancestor->getName();
                if ($name !== $self) {
                    $ancestors[$name] = true;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        AncestryStorage::add($self, array_keys($ancestors));

        return [];
    }
}
