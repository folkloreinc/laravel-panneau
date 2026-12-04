<?php

namespace Panneau\Console;

use LogicException;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;

/**
 * Adds an interface and a trait to a class of the project, such as its user model, keeping the
 * rest of its code as written: the names are imported when they can be, and fully qualified
 * otherwise.
 *
 * @internal
 */
final class ClassFile
{
    private Parser $parser;

    public function __construct(private string $code, private readonly string $class)
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
    }

    public function code(): string
    {
        return $this->code;
    }

    /**
     * Makes the class implement an interface, unless it already names it. Returns whether the
     * code changed.
     *
     * @param  class-string  $interface
     */
    public function implement(string $interface): bool
    {
        return $this->edit($interface, function (Stmt\Class_ $class, Name $name) use ($interface): bool {
            foreach ($class->implements as $implemented) {
                if ($this->resolved($implemented) === $interface) {
                    return false;
                }
            }
            $class->implements[] = $name;

            return true;
        });
    }

    /**
     * Makes the class use a trait, unless it already does. Returns whether the code changed.
     *
     * @param  class-string  $trait
     */
    public function useTrait(string $trait): bool
    {
        return $this->edit($trait, function (Stmt\Class_ $class, Name $name) use ($trait): bool {
            $uses = array_values(array_filter($class->stmts, fn (Stmt $stmt): bool => $stmt instanceof Stmt\TraitUse));
            foreach ($uses as $use) {
                foreach ($use->traits as $used) {
                    if ($this->resolved($used) === $trait) {
                        return false;
                    }
                }
            }
            // After the traits it uses, or first
            $position = $uses === [] ? 0 : array_search(end($uses), $class->stmts, true) + 1;
            array_splice($class->stmts, $position, 0, [new Stmt\TraitUse([$name])]);

            return true;
        });
    }

    /**
     * Edits the class, with the name to write for a class: imported, or fully qualified when
     * another class of that short name is.
     *
     * @param  callable(Stmt\Class_, Name): bool  $edit
     */
    private function edit(string $added, callable $edit): bool
    {
        $old = $this->parser->parse($this->code) ?? [];
        $tokens = $this->parser->getTokens();
        $traverser = new NodeTraverser(new CloningVisitor);
        /** @var list<Stmt> $statements */
        $statements = $traverser->traverse($old);

        $namespace = (new NodeFinder)->findFirstInstanceOf($statements, Stmt\Namespace_::class);
        $class = $this->findClass($statements);
        $imports = $this->imports($statements);
        $short = class_basename($added);
        $import = null;
        if (($imports[strtolower($short)] ?? null) === $added) {
            $name = new Name($short);
        } elseif (isset($imports[strtolower($short)]) || strtolower($short) === strtolower($class->name?->toString() ?? '')) {
            $name = new Name\FullyQualified($added);
        } else {
            $name = new Name($short);
            $import = new Stmt\Use_([new Node\UseItem(new Name($added))]);
        }

        if (! $edit($class, $name)) {
            return false;
        }
        if ($import !== null) {
            $this->addImport($namespace !== null ? $namespace->stmts : $statements, $import, $namespace, $statements);
        }
        $this->code = (new Standard)->printFormatPreserving($statements, $old, $tokens);

        return true;
    }

    /**
     * @param  list<Stmt>  $siblings
     * @param  list<Stmt>  $statements
     */
    private function addImport(array $siblings, Stmt\Use_ $import, ?Stmt\Namespace_ $namespace, array &$statements): void
    {
        $last = null;
        foreach ($siblings as $index => $statement) {
            if ($statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
                $last = $index;
            }
        }
        if ($last === null) {
            foreach ($siblings as $index => $statement) {
                if (! $statement instanceof Stmt\Declare_) {
                    $last = $index - 1;
                    break;
                }
            }
        }
        array_splice($siblings, ($last ?? -1) + 1, 0, [$import]);
        if ($namespace !== null) {
            $namespace->stmts = $siblings;
        } else {
            $statements = $siblings;
        }
    }

    /**
     * The imported classes, by lowercase short name.
     *
     * @param  list<Stmt>  $statements
     * @return array<string, string>
     */
    private function imports(array $statements): array
    {
        $imports = [];
        foreach ((new NodeFinder)->findInstanceOf($statements, Stmt\Use_::class) as $use) {
            if ($use->type !== Stmt\Use_::TYPE_NORMAL) {
                continue;
            }
            foreach ($use->uses as $item) {
                $imports[strtolower($item->getAlias()->toString())] = $item->name->toString();
            }
        }
        foreach ((new NodeFinder)->findInstanceOf($statements, Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $item) {
                $imports[strtolower($item->getAlias()->toString())] = $group->prefix->toString().'\\'.$item->name->toString();
            }
        }

        return $imports;
    }

    /**
     * The class name a name stands for, from the imports and the namespace.
     */
    private function resolved(Name $name): string
    {
        if ($name instanceof Name\FullyQualified) {
            return $name->toString();
        }
        $statements = $this->parser->parse($this->code) ?? [];
        $imports = $this->imports($statements);
        $first = strtolower($name->getFirst());
        if (isset($imports[$first])) {
            return $name->isQualified() ? $imports[$first].'\\'.$name->slice(1)?->toString() : $imports[$first];
        }
        $namespace = (new NodeFinder)->findFirstInstanceOf($statements, Stmt\Namespace_::class);

        return ltrim(($namespace?->name?->toString() ?? '').'\\'.$name->toString(), '\\');
    }

    /**
     * @param  list<Stmt>  $statements
     */
    private function findClass(array $statements): Stmt\Class_
    {
        $short = class_basename($this->class);
        foreach ((new NodeFinder)->findInstanceOf($statements, Stmt\Class_::class) as $class) {
            if ($class->name !== null && $class->name->toString() === $short) {
                return $class;
            }
        }

        throw new LogicException(sprintf('The class %s isn\'t in its file.', $this->class));
    }
}
