<?php

namespace Panneau\Rector;

use Panneau\Upgrade\V1;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\NullableType;
use PhpParser\Node\Stmt;
use Rector\Rector\AbstractRector;

/**
 * Adds `?array $names = null` to the `toItem(object $item)` of a resource, and of a trait, which
 * PHP checks against `Resource::toItem()` in the resources that use it (#424). The method keeps
 * reading every field: it can read only those of `$names` later.
 *
 * @internal
 */
final class ResourceToItemRector extends AbstractRector
{
    public function __construct(private readonly ProjectClasses $classes) {}

    public function getNodeTypes(): array
    {
        return [Stmt\Class_::class, Stmt\Trait_::class];
    }

    /**
     * @param  Stmt\Class_|Stmt\Trait_  $node
     */
    public function refactor(Node $node): ?Node
    {
        $method = $node->getMethod('toItem');
        if ($method === null || count($method->params) !== 1) {
            return null;
        }
        if ($node instanceof Stmt\Class_) {
            $parent = $node->extends !== null ? (string) $this->getName($node->extends) : null;
            if ($parent === null || ! $this->classes->isA($parent, [V1::RESOURCE, 'Panneau\\Resources\\Resource'])) {
                return null;
            }
        }
        $method->params[] = self::namesParam();

        return $node;
    }

    /**
     * The parameter `?array $names = null`.
     */
    public static function namesParam(): Node\Param
    {
        return new Node\Param(
            new Expr\Variable('names'),
            new Expr\ConstFetch(new Node\Name('null')),
            new NullableType(new Identifier('array')),
        );
    }
}
