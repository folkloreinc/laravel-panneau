<?php

namespace Panneau\Flows;

use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A step of a flow: a `ResourceStep`, or a `FlowStep` of its own. Its label is its title and
 * its name in the progress.
 */
abstract class Step
{
    private ?string $label = null;

    private ?string $description = null;

    private bool $optional = false;

    private ?string $submitLabel = null;

    public function __construct(protected readonly string $id)
    {
        if ($id === '') {
            throw new InvalidArgumentException('A step of a flow needs an id.');
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    /**
     * A line under the title of the step.
     */
    public function description(string $description): static
    {
        $this->description = $description;

        return $this;
    }

    /**
     * The user may skip the step ("Skip"). A required step can't be skipped by the user.
     */
    public function optional(bool $optional = true): static
    {
        $this->optional = $optional;

        return $this;
    }

    /**
     * The label of the button that submits the step, such as "Create the edition", in place of
     * "Continue" (or "Finish" on the last step).
     */
    public function submitLabel(string $label): static
    {
        $this->submitLabel = $label;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label ?? Str::ucfirst(str_replace(['-', '_'], ' ', $this->id));
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function isOptional(): bool
    {
        return $this->optional;
    }

    public function getSubmitLabel(): ?string
    {
        return $this->submitLabel;
    }
}
