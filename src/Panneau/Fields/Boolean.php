<?php

namespace Panneau\Fields;

use Panneau\Forms\ValidationContext;

class Boolean extends Field
{
    public function type(): string
    {
        return 'boolean';
    }

    /**
     * Shows the value as a switch (`settings.widget: "switch"`), the control for a setting that
     * is on or off: published, available, free, featured. Without it, clients show a checkbox,
     * which stays the control for a statement the user makes, such as a consent.
     * `switch(false)` sends `"checkbox"`.
     */
    public function switch(bool $switch = true): static
    {
        return $this->settings(['widget' => $switch ? 'switch' : 'checkbox']);
    }

    protected function valueRules(ValidationContext $context): array
    {
        return ['boolean'];
    }

    protected function serializeValue(mixed $value): mixed
    {
        return $value === null ? null : (bool) $value;
    }

    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    protected function sortsByValue(): bool
    {
        return true;
    }
}
