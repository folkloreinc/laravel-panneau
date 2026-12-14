<?php

namespace Panneau\Operations;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Panneau\Auth\Authorizer;
use Panneau\Contracts\Repositories\FindsItemHeaders;
use Panneau\Exceptions\SourceUnavailableException;
use Panneau\Fields\Field;
use Panneau\Media\MediaReferences;
use Panneau\Repositories\PartialItems;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The header of an item, as `GET /resources/{resource}/{id}/header` answers it (panneau-js
 * decision 0123), and the item of its page, which the data of its widgets gets: the light read of
 * the page of an item, through the repository's `findHeader()` when it `FindsItemHeaders`, else
 * its `find()`.
 *
 * The item is found and authorized as `GET /resources/{resource}/{id}` finds it: within the scope
 * of the resource (with the current context), and the user must be able to view it (`view`). A
 * user who can't view it gets a `403` when they can list the resource (`viewAny`), and a `404`
 * otherwise, as for an item that doesn't exist: a user who can't view the resource at all
 * learns nothing of its items.
 *
 * @internal
 */
final class ShowItemHeader
{
    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly ItemSerializer $serializer,
    ) {}

    /**
     * The header of an item: only its `id`, `version`, `abilities`, its type, its `siteUrl`, the field of its
     * title, and the fields that the URLs of the resource's actions name (`{slug}`), as
     * `getItemHeaderKeys()` of `@panneau/protocol` lists them, without the fields the user can't
     * see.
     *
     * @return array<string, mixed>
     *
     * @throws NotFoundHttpException When the resource or the item doesn't exist, the item is out
     *                               of the scope, or the user can't view the resource at all.
     * @throws AuthorizationException When the user can list the resource but can't view the item.
     * @throws SourceUnavailableException When the repository can't read the item right now.
     */
    public function handle(?Authenticatable $user, Resource|string $resource, string $id, Request $request): array
    {
        $resource = $this->resource($resource);
        $item = $this->find($user, $resource, $id, $request);
        $names = array_map(fn (Field $field): string => $field->name(), $this->fields($resource));
        $data = $this->checking($resource, fn (): array => $this->serializer->serialize(
            $resource,
            $item,
            $names,
            $this->authorizer->itemAbilities($user, $resource, $item),
            new MediaReferences($this->resources, $request),
            $this->authorizer->hiddenFields($user, $resource, $resource->typeOf($item)),
        ));

        // The title and the image come with any field asked for: only the keys of the header
        return array_intersect_key($data, array_flip(['id', 'version', 'abilities', Resource::ITEM_TYPE, Resource::SITE_URL, ...$names]));
    }

    /**
     * Finds and authorizes the item of the page of an item.
     *
     * @throws NotFoundHttpException
     * @throws AuthorizationException
     * @throws SourceUnavailableException
     */
    public function find(?Authenticatable $user, Resource $resource, string $id, Request $request): object
    {
        $repository = $this->resources->repository($resource);
        $scope = $resource->repositoryScope($request);
        $item = $repository instanceof FindsItemHeaders
            ? $repository->findHeader($id, $scope, $this->fields($resource))
            : $repository->find($id, $scope);
        if ($item === null) {
            throw new NotFoundHttpException;
        }
        if (! $this->checking($resource, fn (): bool => $this->authorizer->allowsItem($user, $resource, 'view', $item))) {
            // A user who can't view the resource at all: a 404, as for an item that doesn't exist
            if (! $this->authorizer->allowsResource($user, $resource, 'viewAny')) {
                throw new NotFoundHttpException;
            }
            throw new AuthorizationException;
        }

        return $item;
    }

    /**
     * Runs checks on the item of the page of an item: the policies, the abilities, the values of
     * the header, the ability of a widget. On an item of the light read (`FindsItemHeaders`), an
     * attribute that it didn't load throws rather than reading as null (`PartialItems`).
     *
     * @template T
     *
     * @param  Closure(): T  $check
     * @return T
     */
    public function checking(Resource $resource, Closure $check): mixed
    {
        return $this->resources->repository($resource) instanceof FindsItemHeaders
            ? PartialItems::strictly($resource->id(), $check)
            : $check();
    }

    /**
     * @throws NotFoundHttpException
     */
    public function resource(Resource|string $resource): Resource
    {
        if ($resource instanceof Resource) {
            return $resource;
        }

        return $this->resources->find($resource) ?? throw new NotFoundHttpException(sprintf('No resource "%s".', $resource));
    }

    /**
     * The fields of the header: the field of the title, and those that the URLs of the actions
     * of the resource name (`{slug}`), in the order of the fields.
     *
     * @return list<Field>
     */
    private function fields(Resource $resource): array
    {
        $names = array_filter([$resource->itemTitle()], fn (?string $name): bool => $name !== null);
        foreach ($this->resources->actions($resource) as $action) {
            $url = $action->toDefinition()['url'] ?? null;
            if (is_string($url) && preg_match_all('/\{([^}]+)\}/', $url, $matches) > 0) {
                array_push($names, ...$matches[1]);
            }
        }

        return array_values(array_filter(
            $resource->allFields(),
            fn (Field $field): bool => in_array($field->name(), $names, true),
        ));
    }
}
