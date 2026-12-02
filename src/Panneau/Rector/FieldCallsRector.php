<?php

namespace Panneau\Rector;

use LogicException;
use Panneau\Upgrade\Legacy\LaravelFolklore;
use Panneau\Upgrade\Php;
use Panneau\Upgrade\Unknown;
use Panneau\Upgrade\V1;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Rector\Rector\AbstractRector;

/**
 * Converts the 1.x fields that a chain makes, `TextLocalized::make('title')->isRequired()
 * ->withTransLabel('fields.title')`, to 5.x: `Text::make('title')->localized()->required()
 * ->label(__('fields.title'))`. What it can't convert is left out of the chain, with a
 * `// TODO(panneau-5)` comment above it.
 *
 * @internal
 */
final class FieldCallsRector extends AbstractRector
{
    private const FIELDS = 'Panneau\\Fields\\';

    /**
     * The attribute of the array items and expressions that make a field of a group, of a
     * repeater or of a block type, rather than a field at the top of a resource.
     */
    private const NESTED = 'panneau_nested';

    /**
     * 1.x field classes: the 5.x class, the calls it adds, and what's left to do. A call is a
     * method name (`localized`), `accept:` and a MIME pattern (`accept(['video/*'])`), or a method
     * name and `:false` (`hashed(false)`): see calls(). laravel-folklore 1.1's classes are in
     * `LaravelFolklore`, with their calls as a map of arguments (`FieldConversion`).
     *
     * @var array<string, array{0: string, 1: list<string>, 2?: string}>
     */
    private const CLASSES = [
        self::FIELDS.'Text' => [self::FIELDS.'Text', []],
        self::FIELDS.'TextLocalized' => [self::FIELDS.'Text', ['localized']],
        self::FIELDS.'Html' => [self::FIELDS.'RichText', []],
        self::FIELDS.'HtmlLocalized' => [self::FIELDS.'RichText', ['localized']],
        self::FIELDS.'Email' => [self::FIELDS.'Email', []],
        self::FIELDS.'Url' => [self::FIELDS.'Url', []],
        self::FIELDS.'UrlLocalized' => [self::FIELDS.'Url', ['localized']],
        self::FIELDS.'Telephone' => [self::FIELDS.'Tel', [], 'a Tel: its values are in E.164 (+15145550199). List its column in panneau.phones.columns and run panneau:convert-phones (--dry-run -v first), or its forms refuse the numbers kept as typed'],
        self::FIELDS.'Password' => [self::FIELDS.'Password', ['hashed:false'], 'a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text'],
        self::FIELDS.'Number' => [self::FIELDS.'Number', []],
        self::FIELDS.'Color' => [self::FIELDS.'Color', []],
        self::FIELDS.'Date' => [self::FIELDS.'Date', []],
        self::FIELDS.'DateTime' => [self::FIELDS.'DateTime', []],
        self::FIELDS.'Select' => [self::FIELDS.'Select', []],
        self::FIELDS.'Radios' => [self::FIELDS.'Select', []],
        self::FIELDS.'Toggle' => [self::FIELDS.'Boolean', []],
        self::FIELDS.'Embed' => [self::FIELDS.'Embed', []],
        self::FIELDS.'EmbedLocalized' => [self::FIELDS.'Embed', ['localized']],
        self::FIELDS.'Upload' => [self::FIELDS.'Media', []],
        self::FIELDS.'Uploads' => [self::FIELDS.'Media', ['multiple']],
        self::FIELDS.'UploadLocalized' => [self::FIELDS.'Media', ['localized']],
        self::FIELDS.'Media' => [self::FIELDS.'Media', []],
        self::FIELDS.'Medias' => [self::FIELDS.'Media', ['multiple']],
        self::FIELDS.'MediaLocalized' => [self::FIELDS.'Media', ['localized']],
        self::FIELDS.'Image' => [self::FIELDS.'Image', []],
        self::FIELDS.'ImageUpload' => [self::FIELDS.'Image', []],
        self::FIELDS.'Images' => [self::FIELDS.'Image', ['multiple']],
        self::FIELDS.'ImageLocalized' => [self::FIELDS.'Image', ['localized']],
        self::FIELDS.'Video' => [self::FIELDS.'Media', ['accept:video/*']],
        self::FIELDS.'VideoUpload' => [self::FIELDS.'Media', ['accept:video/*']],
        self::FIELDS.'Videos' => [self::FIELDS.'Media', ['accept:video/*', 'multiple']],
        self::FIELDS.'VideoLocalized' => [self::FIELDS.'Media', ['accept:video/*', 'localized']],
        self::FIELDS.'Audio' => [self::FIELDS.'Media', ['accept:audio/*']],
        self::FIELDS.'AudioUpload' => [self::FIELDS.'Media', ['accept:audio/*']],
        self::FIELDS.'Audios' => [self::FIELDS.'Media', ['accept:audio/*', 'multiple']],
        self::FIELDS.'AudioLocalized' => [self::FIELDS.'Media', ['accept:audio/*', 'localized']],
        self::FIELDS.'Document' => [self::FIELDS.'Media', [], 'a document: name a library of documents with resource(), or accept()'],
        self::FIELDS.'DocumentUpload' => [self::FIELDS.'Media', [], 'a document: name a library of documents with resource(), or accept()'],
        self::FIELDS.'Documents' => [self::FIELDS.'Media', ['multiple'], 'documents: name a library of documents with resource(), or accept()'],
        self::FIELDS.'DocumentLocalized' => [self::FIELDS.'Media', ['localized'], 'a document: name a library of documents with resource(), or accept()'],
        self::FIELDS.'Items' => [self::FIELDS.'Repeater', [], 'a repeater: give it its fields() or types()'],
        self::FIELDS.'Fields' => [self::FIELDS.'Group', []],
        self::FIELDS.'Item' => [self::FIELDS.'Relation', [], 'a relation: name the related resource with resource()'],
        self::FIELDS.'ResourceItem' => [self::FIELDS.'Relation', []],
        self::FIELDS.'ResourceItems' => [self::FIELDS.'Relation', ['multiple']],
    ];

    /**
     * 1.x builder methods: the 5.x method (null: removed), and what's left to do.
     *
     * @var array<string, array{0: string|null, 1?: string}>
     */
    private const METHODS = [
        'withTransLabel' => ['label'],
        'withLabel' => ['label'],
        'withTransHelpText' => ['help'],
        'withHelpText' => ['help'],
        'isRequired' => ['required'],
        'isNotRequired' => [null],
        'isDisabled' => ['readOnly'],
        'isEnabled' => [null],
        'isText' => [null],
        'isNullable' => [null],
        'isNotNullable' => [null],
        'showInForm' => [null],
        // A TODO in a group or a block, where notInForm() doesn't apply (#357)
        'hideInForm' => ['notInForm'],
        'withFields' => ['fields'],
        // onlyForTypes() and exceptForTypes() are 5.x methods, with the same ids
        'onlyTypes' => [null, '%s was only for some types (onlyTypes()): onlyForTypes()'],
        'exceptTypes' => [null, '%s was not for some types (exceptTypes()): exceptForTypes()'],
        'withDefaultValue' => ['default'],
        'withOptions' => ['options'],
        'withRules' => ['rules'],
        'withSettings' => ['settings'],
        'withResource' => ['resource'],
        'withButton' => [null],
        'withoutReset' => [null],
        'uploadOnly' => [null],
        'withEndpoint' => [null],
        'withAttributes' => [null, '%s had attributes for the JS (withAttributes()): settings(), or a JS plugin'],
        'withComponents' => [null, '%s had its own components (withComponents()): a JS plugin'],
        'withComponent' => [null, '%s had its own component (withComponent()): a JS plugin'],
        'withSiblingFields' => [null, '%s had sibling fields (withSiblingFields()): the layout()'],
        'withQuery' => [null, '%s had a query (withQuery()): the scope() of the related resource'],
        'withTypes' => [null, '%s had types (withTypes()): a resource whose scope() has the types'],
        'withoutType' => [null, "%s left out a type (withoutType()): exceptTypes('id'), by id"],
    ];

    /**
     * The files with a class that extends a 1.x resource or type through the project's classes,
     * by path: 1.x code, though the file may name no 1.x class itself.
     *
     * @var array<string, true>
     */
    private array $oneXFiles = [];

    public function __construct(private readonly ProjectClasses $classes) {}

    public function getNodeTypes(): array
    {
        return [Stmt\Class_::class, ArrayItem::class, Stmt\Expression::class, Stmt\Return_::class];
    }

    /**
     * @param  Stmt\Class_|ArrayItem|Stmt\Expression|Stmt\Return_  $node
     */
    public function refactor(Node $node): ?Node
    {
        if ($node instanceof Stmt\Class_) {
            // Visited before the fields it makes
            $this->markBlockTypeFields($node);
            $parent = $node->extends !== null ? (string) $this->getName($node->extends) : null;
            if ($parent !== null && $this->classes->isA($parent, [V1::RESOURCE, V1::RESOURCE_TYPE, ...LaravelFolklore::BLOCK_TYPE_BASES])) {
                $this->oneXFiles[$this->getFile()->getFilePath()] = true;
            }

            return null;
        }
        $expr = $node instanceof ArrayItem ? $node->value : $node->expr;
        $assign = $expr instanceof Expr\Assign ? $expr : null;
        $chain = $assign !== null ? $assign->expr : $expr;
        if ($chain === null) {
            return null;
        }
        $todos = [];
        $this->markNestedFields($chain);
        $nested = $node->getAttribute(self::NESTED) === true;
        // Fields that arrow functions make, such as in array_map() (#197)
        $inArrows = false;
        foreach ($this->arrowFunctions($chain) as $arrow) {
            // A group that an arrow function makes gives its fields too
            $this->markNestedFields($arrow->expr);
            $field = $this->convert($arrow->expr, $todos, $nested || $arrow->expr->getAttribute(self::NESTED) === true);
            if ($field !== null) {
                $arrow->expr = $field;
                $inArrows = true;
            }
        }
        $converted = $this->convert($chain, $todos, $nested);
        if ($converted === null) {
            // A 1.x class that keeps its name, with something left to do
            return Todo::add($node, $todos) || $inArrows ? $node : null;
        }
        if ($assign !== null) {
            $assign->expr = $converted;
        } elseif ($node instanceof ArrayItem) {
            $node->value = $converted;
        } else {
            $node->expr = $converted;
        }
        Todo::add($node, $todos);

        return $node;
    }

    /**
     * The 5.x chain, or null when it isn't a chain that makes a 1.x field.
     *
     * @param  list<string>  $todos
     * @param  bool  $nested  Whether it is a field of a group, a repeater or a block type
     */
    private function convert(Expr $chain, array &$todos, bool $nested = false): ?Expr
    {
        $calls = [];
        $root = $chain;
        while ($root instanceof Expr\MethodCall) {
            array_unshift($calls, $root);
            $root = $root->var;
        }
        $isMake = $root instanceof Expr\StaticCall && $root->class instanceof Name && $this->isName($root->name, 'make');
        if ((! $isMake && ! ($root instanceof Expr\New_ && $root->class instanceof Name))) {
            return null;
        }
        /** @var Expr\StaticCall|Expr\New_ $root */
        $class = (string) $this->getName($root->class);
        $base = $this->classes->nearest($class, array_keys(LaravelFolklore::withV1Fields()));
        if ($base === null) {
            return null;
        }
        $folklore = LaravelFolklore::conversion($class);
        $conversion = match (true) {
            isset(self::CLASSES[$class]) => ['target' => self::CLASSES[$class][0], 'calls' => self::calls(self::CLASSES[$class][1]), 'todo' => self::CLASSES[$class][2] ?? null],
            $folklore !== null => ['target' => $folklore->convertTo ?? $folklore->class, 'calls' => $folklore->calls, 'todo' => $folklore->todo],
            default => null,
        };
        $name = $this->fieldName($root);
        $isOwnClass = $conversion === null && ! LaravelFolklore::owns($class);
        $target = $conversion['target'] ?? $class;
        $added = $conversion['calls'] ?? [];
        $todo = $conversion['todo'] ?? null;
        // A class of laravel-folklore that keeps its name: its calls and its TODO in 1.x code only
        // (a file or a chain), since 5.x code that uses the class is written for 5.x (#348)
        $undecided = [];
        if (! isset(self::CLASSES[$class]) && $target === $class && ! $this->isOneXFile() && ! $this->isOneXChain($root, $calls)) {
            // Neither 1.x nor 5.x (a trait, a helper): a TODO says what 1.x code needs (#364)
            $undecided = $this->isFiveXFile() ? [] : $added;
            $added = [];
            $todo = null;
        }
        // The calls the chain already has, on a second run of a class that keeps its name, by
        // their 5.x name too (a withResource() becomes the resource() a conversion would add)
        $existing = [];
        foreach ($calls as $call) {
            $method = $this->getName($call->name);
            $existing[] = $method;
            $existing[] = $method !== null ? (self::METHODS[$method][0] ?? null) : null;
        }
        $added = array_filter($added, fn (string $method): bool => ! in_array($method, $existing, true), ARRAY_FILTER_USE_KEY);
        $undecided = array_filter($undecided, fn (string $method): bool => ! in_array($method, $existing, true), ARRAY_FILTER_USE_KEY);
        if ($undecided !== []) {
            // Until the chain calls these methods, with any arguments
            $todos[] = sprintf(
                '%s may be a 1.x %s: add %s if it is 1.x code (%s), or call %s as 5.x code wants, to settle it',
                $name,
                class_basename($class),
                implode('', array_map(fn (string $method, array $arguments): string => '->'.$method.'('.implode(', ', array_map(self::literal(...), $arguments)).')', array_keys($undecided), $undecided)),
                LaravelFolklore::conversion($class)->target ?? $class,
                implode(', ', array_map(fn (string $method): string => $method.'()', array_keys($undecided))),
            );
        }
        if ($class === self::FIELDS.'Password' && $added !== [] && ! $this->isOneXFile() && ! $this->isOneXChain($root, $calls)) {
            // The same class in 5.x, which hashes: a Password of a file of 5.x code, or whose
            // hashed(false) was removed, stays as it is. Elsewhere (a trait, a helper), a TODO
            // asks to say who hashes, until the chain says hashed() or hashed(false) (#363)
            $added = [];
            if (! $this->isFiveXFile()) {
                $todos[] = "{$name} is a Password, which 5.x hashes in the field: add hashed(false) if the repository or the model hashes it, as in 1.x, or hashed() to settle it";
            }
        }
        // Only on a chain it converts: a class that keeps its name, and whose chain already has
        // its calls, is 5.x code, or one whose TODO was handled (#363)
        if ($todo !== null && ($target !== $class || $added !== [])) {
            $todos[] = $name.' is '.$todo;
        }

        $args = Php::args($root);
        $label = $args[1] ?? null;
        $changed = $root instanceof Expr\New_ || $target !== $class || $added !== [] || $label !== null;
        // The calls are changed in place, so that the chain keeps its layout
        $kept = [];
        $hasResource = false;
        foreach ($calls as $call) {
            $method = $this->getName($call->name);
            $hasResource = $hasResource || in_array($method, ['resource', 'withResource'], true);
            if ($method === null || in_array($method, LaravelFolklore::keptMethods($target), true)
                || ($isOwnClass && $this->classes->declares($class, $method))) {
                $kept[] = $call;

                continue;
            }
            if (! isset(self::METHODS[$method]) && $method !== 'isTextarea') {
                // A 1.x method that the 5.x class doesn't have would throw: it's left out
                if (! $isOwnClass && $this->lacks($target, $method)) {
                    $changed = true;
                    $todos[] = sprintf('%s called %s(), which %s doesn\'t have in 5.x: settings(), or a JS plugin', $name, $method, class_basename($target));

                    continue;
                }
                $kept[] = $call;

                continue;
            }
            $changed = true;
            if ($method === 'isTextarea') {
                if ($target === self::FIELDS.'Text') {
                    $target = self::FIELDS.'Textarea';
                } else {
                    $todos[] = "{$name} was a textarea (isTextarea()): Textarea, or a JS plugin";
                }

                continue;
            }
            [$new] = self::METHODS[$method];
            if (isset(self::METHODS[$method][1])) {
                $todos[] = sprintf(self::METHODS[$method][1], $name);
            }
            if ($new === null) {
                continue;
            }
            $call->name = new Node\Identifier($new);
            if (in_array($method, ['withTransLabel', 'withTransHelpText'], true)) {
                $call->args = [new Arg($this->nodeFactory->createFuncCall('__', Php::args($call)))];
            } elseif ($method === 'withRules' && $this->isCallable($call)) {
                // 1.x called it with the request (#355)
                $todos[] = "{$name} gets its rules from a closure (withRules()): 5.x calls it with a Panneau\\Forms\\ValidationContext, not the request. Use \$context->item for the item being updated, such as ->ignore(\$context->item?->id)";
            } elseif ($method === 'isRequired' && $call->args !== []) {
                // Only the isRequired(?array $locales) of a localized field takes an argument: a
                // list of locales becomes requiredLocales(), and the argument of another call
                // (isRequired(null), or isRequired(true) that 1.x ignored) is dropped (#357)
                $locales = Php::args($call)[0]->value ?? null;
                if ($locales instanceof Expr\Array_) {
                    $call->name = new Node\Identifier('requiredLocales');
                } else {
                    if ($locales !== null && Php::value($locales) === Unknown::Value) {
                        $todos[] = sprintf('%1$s was required with isRequired(%2$s): requiredLocales(%2$s) if it is a list of locales, to require only those', $name, Php::describe($locales, 40));
                    }
                    $call->args = [];
                }
            }
            if ($method === 'isRequired' && $nested) {
                // 1.x only validated it at the top of a resource (#358)
                $todos[] = "{$name} was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove {$call->name->toString()}()";
            } elseif ($method === 'hideInForm' && $nested) {
                $todos[] = "{$name} was hidden from the form (hideInForm()): notInForm() only applies to the fields at the top of a resource, not in a group or a block";
            }
            $kept[] = $call;
        }
        if (! $changed) {
            return null;
        }
        if ($target === self::FIELDS.'Relation' && $class === self::FIELDS.'ResourceItem' && ! $hasResource) {
            $todos[] = "{$name} is a relation: name the related resource with resource()";
        }

        if ($root instanceof Expr\StaticCall) {
            $root->class = new FullyQualified($target);
            $root->args = array_slice($root->args, 0, 1);
            $field = $root;
        } else {
            $field = new Expr\StaticCall(new FullyQualified($target), 'make', array_slice($args, 0, 1));
        }
        foreach ($added as $method => $arguments) {
            $field = new Expr\MethodCall($field, $method, $this->nodeFactory->createArgs($arguments));
        }
        if ($label !== null) {
            $field = new Expr\MethodCall($field, 'label', [$label]);
        }
        foreach ($kept as $call) {
            $call->var = $field;
            $field = $call;
        }

        return $field;
    }

    /**
     * A literal argument of a `FieldConversion`, as PHP code: `false`, `'blocks'`, `['image/*']`.
     */
    private static function literal(mixed $value): string
    {
        if (is_array($value)) {
            return '['.implode(', ', array_map(self::literal(...), $value)).']';
        }

        return $value === null ? 'null' : var_export($value, true);
    }

    /**
     * The calls of `CLASSES`, as the arguments of each method: `localized` gives `localized()`,
     * `accept:video/*` gives `accept(['video/*'])`, and `hashed:false` gives `hashed(false)`.
     *
     * @param  list<string>  $calls
     * @return array<string, list<mixed>>
     */
    private static function calls(array $calls): array
    {
        $parsed = [];
        foreach ($calls as $call) {
            [$method, $value] = array_pad(explode(':', $call, 2), 2, null);
            $parsed[$method] = match (true) {
                $value === null => [],
                $method === 'accept' => [[$value]],
                $value === 'false' => [false],
                default => throw new LogicException("FieldCallsRector: no call {$call}."),
            };
        }

        return $parsed;
    }

    /**
     * Marks the fields that the calls of a chain give to a group or a repeater (`withFields([...])`,
     * `fields([...])`), in an array or made by arrow functions.
     */
    private function markNestedFields(Expr $chain): void
    {
        for ($call = $chain; $call instanceof Expr\MethodCall; $call = $call->var) {
            $fields = Php::args($call)[0]->value ?? null;
            if ($fields === null || ! $this->isNames($call->name, ['withFields', 'fields'])) {
                continue;
            }
            if ($fields instanceof Expr\Array_) {
                foreach ($fields->items as $item) {
                    $item->setAttribute(self::NESTED, true);
                }
            }
            foreach ([$fields, ...$this->arrowFunctions($fields)] as $arrow) {
                if ($arrow instanceof Expr\ArrowFunction) {
                    $arrow->expr->setAttribute(self::NESTED, true);
                }
            }
        }
    }

    /**
     * Marks the fields that the `fields()` of a 1.x block type returns: the fields of a block.
     */
    private function markBlockTypeFields(Stmt\Class_ $class): void
    {
        $parent = $class->extends !== null ? (string) $this->getName($class->extends) : null;
        if ($parent === null || ! $this->classes->isA($parent, [V1::RESOURCE_TYPE, ...LaravelFolklore::BLOCK_TYPE_BASES])
            || ! ResourceTypesRector::isBlockType((string) $this->getName($class), $parent, $this->classes)) {
            return;
        }
        // The arrays it returns, also through array_merge(parent::fields(), [...]): items that
        // aren't fields, such as options, are left alone by the rule anyway
        foreach ((new NodeFinder)->findInstanceOf($class->getMethod('fields')->stmts ?? [], Stmt\Return_::class) as $return) {
            foreach ($return->expr !== null ? (new NodeFinder)->findInstanceOf($return->expr, Expr\Array_::class) : [] as $array) {
                foreach ($array->items as $item) {
                    $item->setAttribute(self::NESTED, true);
                }
            }
        }
    }

    /**
     * The arrow functions in an expression, outside the array items and statements in it, which
     * the rule visits on their own: their comments go above them.
     *
     * @return list<Expr\ArrowFunction>
     */
    private function arrowFunctions(Node $node): array
    {
        $found = [];
        foreach ($node->getSubNodeNames() as $name) {
            $children = $node->{$name};
            foreach (is_array($children) ? $children : [$children] as $child) {
                if (! $child instanceof Node || $child instanceof ArrayItem || $child instanceof Stmt) {
                    continue;
                }
                if ($child instanceof Expr\ArrowFunction) {
                    $found[] = $child;
                }
                array_push($found, ...$this->arrowFunctions($child));
            }
        }

        return $found;
    }

    /**
     * Whether the file has 1.x code, as it was before the rules ran: a class of `Panneau\Support`
     * (`Resource`, `ResourceType`…, not the 5.x `Facade`), a 1.x field class that 5.x doesn't have
     * under its name, or a class that extends a 1.x resource or type through the project's
     * classes. Tells a 1.x class from the class of the same name of 5.x or laravel-folklore 2.
     */
    private function isOneXFile(): bool
    {
        if (isset($this->oneXFiles[$this->getFile()->getFilePath()])) {
            return true;
        }
        // Names of the package only, not of a namespace of the project (App\Panneau\Support)
        $content = $this->getFile()->getOriginalFileContent();
        if (preg_match('/(?<![\\w\\\\])Panneau\\\\Support\\\\(?!Facade\\b)/', $content) === 1) {
            return true;
        }
        // The renamed field classes of 1.x and of laravel-folklore 1.1
        $renamed = array_keys(array_filter(self::CLASSES, fn (array $conversion, string $class): bool => $conversion[0] !== $class, ARRAY_FILTER_USE_BOTH));
        foreach ([...$renamed, ...LaravelFolklore::renamedFields()] as $class) {
            if (preg_match('/(?<![\\w\\\\])'.preg_quote($class, '/').'(?![\\w\\\\])/', $content) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the file has 5.x code, as it was before the rules ran: a class of the 5.x resources,
     * lists, forms or layouts of the package.
     */
    private function isFiveXFile(): bool
    {
        return preg_match('/(?<![\\w\\\\])Panneau\\\\(Resources|Lists|Forms|Layout)\\\\/', $this->getFile()->getOriginalFileContent()) === 1;
    }

    /**
     * Whether a chain is 1.x on its own: made with `new` or with a label as the second argument of
     * `make()`, or calling a 1.x builder method, in a file that may have no other 1.x code.
     *
     * @param  list<Expr\MethodCall>  $calls
     */
    private function isOneXChain(Expr\StaticCall|Expr\New_ $root, array $calls): bool
    {
        if ($root instanceof Expr\New_ || isset(Php::args($root)[1])) {
            return true;
        }
        foreach ($calls as $call) {
            if (isset(self::METHODS[(string) $this->getName($call->name)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a call is given a closure or a first-class callable.
     */
    private function isCallable(Expr\MethodCall $call): bool
    {
        $value = Php::args($call)[0]->value ?? null;

        return $value instanceof Expr\Closure || $value instanceof Expr\ArrowFunction
            || ($value instanceof Expr\CallLike && $value->isFirstClassCallable());
    }

    /**
     * Whether a 5.x field class of the package lacks a method. Classes it can't load, such as
     * the fields of other packages, are trusted.
     */
    private function lacks(string $class, string $method): bool
    {
        return str_starts_with($class, self::FIELDS) && class_exists($class) && ! method_exists($class, $method);
    }

    /**
     * The name of the field, for the comments: its first argument, as written.
     */
    private function fieldName(Expr\StaticCall|Expr\New_ $root): string
    {
        $name = Php::args($root)[0]->value ?? null;

        return $name instanceof Node\Scalar\String_ ? "'{$name->value}'" : 'The field';
    }
}
