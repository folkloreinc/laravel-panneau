<?php

namespace Panneau\Tests;

use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Panneau\Panels\Panels;
use Panneau\ServiceProvider;
use Panneau\Support\Facade;
use Panneau\Tests\Concerns\ValidatesItemValues;
use Panneau\Tests\Concerns\ValidatesOpenApi;
use Symfony\Component\HttpFoundation\Response;

class TestCase extends BaseTestCase
{
    use ValidatesItemValues;
    use ValidatesOpenApi;

    /**
     * Path of the API in the tests. Every response under it is checked against openapi.json.
     */
    protected const API = '/panneau/api';

    /**
     * The tests ignore the skeleton's .env: `testbench workbench:build`, which serves the
     * conformance app, writes one (with `APP_URL=http://localhost:8000`) that would change them.
     *
     * @var bool
     */
    protected $loadEnvironmentVariables = false;

    /**
     * Checks every response of the Panneau API against the protocol's OpenAPI document, and
     * the values of the items it holds against the definition (#344).
     *
     * @param  string  $method
     * @param  string  $uri
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $cookies
     * @param  array<string, mixed>  $files
     * @param  array<string, mixed>  $server
     * @param  string|null  $content
     * @return TestResponse<Response>
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->captureItemDefinitions();
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $path = (string) parse_url($uri, PHP_URL_PATH);
        // Requests that no route matched are not Panneau's
        $route = $response->baseRequest?->route();
        $api = $route instanceof Route ? $this->apiOf($route, $path) : null;
        if ($api !== null) {
            // The method that ran: a multipart update is a `POST` with `_method`, as the REST
            // adapter of `@panneau/data` sends it
            $method = $response->baseRequest?->getMethod() ?? $method;
            $this->assertMatchesOpenApi($method, substr($path, strlen($api)), $response);
            $operation = self::operationOf($method, substr($path, strlen($api)));
            if ($operation !== null && ($response->isSuccessful() || $response->getStatusCode() === 412)) {
                $this->assertItemsOfResponseMatchDefinition(strtolower($method), $operation[0], $operation[1], json_decode((string) $response->getContent(), true));
            }
        }

        return $response;
    }

    /**
     * The path of the API that a request of a route of Panneau is under: `/panneau/api`, or the
     * API of another panel (decision 0033), `/{path}/api`, for the routes of that panel.
     */
    private function apiOf(Route $route, string $path): ?string
    {
        if (str_starts_with($path, self::API.'/')) {
            return self::API;
        }
        foreach ($this->app->make(Panels::class)->all() as $panel) {
            if ($panel->isDefault() || ! $panel->owns($route) || ! str_starts_with((string) $route->getName(), $panel->routeName('api.'))) {
                continue;
            }
            $base = trim((string) $panel->config('path'), '/');
            $api = ($base !== '' ? '/'.$base : '').'/api';
            if (str_starts_with($path, $api.'/')) {
                return $api;
            }
        }

        return null;
    }

    /**
     * The rate limiters count in the cache: in memory, rather than in the skeleton's default
     * store, the database, which has no cache table. The tests use the in-memory database of
     * Testbench, even when the skeleton has the `database.sqlite` of the conformance app.
     */
    protected function getEnvironmentSetUp($app): void
    {
        $config = $app['config'];
        $config->set('cache.default', 'array');
        if ($config->get('database.default') === 'sqlite' && $config->get('database.connections.sqlite.database') === $app->databasePath('database.sqlite')) {
            $config->set('database.default', 'testing');
        }
    }

    protected function getPackageProviders($app): array
    {
        return [ServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Panneau' => Facade::class];
    }
}
