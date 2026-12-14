<?php

namespace Panneau\Fields;

use Panneau\Forms\ValidationContext;

class Number extends Field
{
    /** @internal */
    protected bool $integer = false;

    public function type(): string
    {
        return 'number';
    }

    /**
     * Only whole numbers.
     */
    public function integer(bool $integer = true): static
    {
        $this->integer = $integer;

        return $this->settings(['step' => 1]);
    }

    /**
     * Writes the number without a thousands separator (`settings.grouping: false`), in the form
     * and in lists: a year reads `2026`, not `2,026` in English or `2 026` in French. For a year,
     * a vintage or an edition. Without it, the number takes the grouping of the user's locale.
     * The value is a number either way.
     */
    public function withoutGrouping(): static
    {
        return $this->settings(['grouping' => false]);
    }

    protected function valueRules(ValidationContext $context): array
    {
        return [$this->integer ? 'integer' : 'numeric'];
    }

    protected function sortsByValue(): bool
    {
        return true;
    }
}
