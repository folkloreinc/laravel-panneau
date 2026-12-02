<?php

namespace Panneau\Upgrade;

/**
 * A 1.x field class of a package, and what it becomes in 5.x: what an `Extension` gives for
 * each of them.
 *
 * ```php
 * new FieldConversion(
 *     class: 'Acme\\Widgets\\Fields\\Gallery',
 *     component: 'gallery',
 *     target: 'the Images field of acme/laravel-widgets 2',
 *     convertTo: 'Acme\\Widgets\\Fields\\Images',
 *     calls: ['multiple' => [], 'accept' => [['image/*']]],
 *     todo: 'a gallery: check its slides',
 * );
 * ```
 *
 * @experimental The upgrade's extensions may change in a 5.x minor release (#348).
 */
final class FieldConversion
{
    /**
     * @param  string  $class  the 1.x class
     * @param  string  $component  the component it sends to the JS in 1.x
     * @param  string  $target  what it becomes, as `--check` says it; `manual: …` when it moves by hand
     * @param  string|null  $convertTo  the 5.x class that `FieldCallsRector` writes; null: it keeps its name
     * @param  array<string, list<mixed>>  $calls  the calls that `FieldCallsRector` adds, by method, with their
     *                                             arguments: literals only (null, booleans, numbers, strings and arrays of
     *                                             them). For a class that keeps its name, only in a file of 1.x code, so
     *                                             that 5.x code that already uses the class isn't changed.
     * @param  string|null  $todo  what is left to do, as a TODO after the name of the field
     * @param  list<string>  $keeps  methods of the 5.x class that have the name of a 1.x builder method,
     *                               which `FieldCallsRector` would otherwise convert or remove
     */
    public function __construct(
        public readonly string $class,
        public readonly string $component,
        public readonly string $target,
        public readonly ?string $convertTo = null,
        public readonly array $calls = [],
        public readonly ?string $todo = null,
        public readonly array $keeps = [],
    ) {}
}
