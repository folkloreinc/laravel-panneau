<?php

namespace Panneau\Flows;

use Closure;
use InvalidArgumentException;

/**
 * What the end screen of a run says (panneau-js decision 0132): a message, and links, to an
 * item that the run saved or to a URL. The items the run saved are listed without it.
 */
final class FlowResult
{
    private ?string $message = null;

    /**
     * @var list<array<string, string>>
     */
    private array $links = [];

    /**
     * @param  Closure(object): (array{resource: string, id: string}|null)  $locate  The resource
     *                                                                               and the id of an item of the run.
     *
     * @internal
     */
    public function __construct(private readonly Closure $locate) {}

    public function message(string $message): self
    {
        $this->message = $message;

        return $this;
    }

    /**
     * A link of the end screen: to an item of the run, such as `$run->item('selection')`, which
     * opens it as its title does in its list (`/resources/{resource}/{id}`), or to a URL. In the
     * protocol, `{ "label": …, "to": … }`.
     */
    public function link(string $label, object|string $target): self
    {
        if (is_string($target)) {
            $this->links[] = ['label' => $label, 'to' => $target];

            return $this;
        }
        $location = ($this->locate)($target);
        if ($location === null) {
            throw new InvalidArgumentException(sprintf('The link "%s" leads to an item that the run didn\'t save nor read: link to $run->item().', $label));
        }
        $this->links[] = ['label' => $label, 'to' => '/resources/'.rawurlencode($location['resource']).'/'.rawurlencode($location['id'])];

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function toArray(): array
    {
        return array_filter([
            'message' => $this->message,
            'links' => $this->links !== [] ? $this->links : null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
