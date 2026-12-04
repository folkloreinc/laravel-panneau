<?php

namespace Panneau\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Panneau\Casts\AsDateRange;
use Panneau\Casts\AsMoney;
use Panneau\Fields\DateRange;
use Panneau\Fields\Money;
use Panneau\Panels\Panels;
use Panneau\Upgrade\Upgrader;
use Throwable;

/**
 * Writes what belongs to the project: the config, a service provider with the resources and
 * the `viewPanneau` gate, the routes file, optionally a first resource and its policy, a resource
 * of the users of the admin and its policy (`--users`, decision 0039), and the JS entry of the app with its Vite input and npm packages. With `--upgrade`, migrates a 1.3 or
 * 1.4 project instead (see Upgrader); with `--agents`, sets up the MCP server (see AgentsInstaller);
 * with `--passkeys`, turns the passkeys on (see PasskeysInstaller).
 *
 * @internal
 */
final class InstallCommand extends Command
{
    protected $signature = 'panneau:install
        {--guard= : The guard of the admin users}
        {--login-url= : Where unauthenticated users are sent}
        {--resource= : An Eloquent model to create a first resource and its policy for}
        {--users : Create a resource for the users of the admin, with the invitations and the reset links}
        {--passkeys : Turn the passkeys of the panneau auth mode on, in a project that runs Panneau}
        {--no-js : Skip the JS entry, the Vite config and the npm packages}
        {--agents : Set up the MCP server of the agents in a project that runs Panneau}
        {--oauth : With --agents, OAuth with laravel/passport when the users\' model has no HasApiTokens yet}
        {--user= : With --agents, a user (id or email) to check what the guard returns}
        {--upgrade : Upgrade a 1.3 or 1.4 project: convert its config, write the 5.x files, and list what to move by hand}
        {--check : With --upgrade, only report what the project has and what each part becomes, without writing anything}
        {--force : Overwrite existing files}';

    protected $description = 'Install Panneau: config, service provider, routes, a first resource and the JS entry';

    /**
     * Columns never turned into fields.
     */
    private const SKIPPED_COLUMNS = ['created_at', 'updated_at', 'deleted_at', 'password', 'remember_token', 'email_verified_at'];

    public function __construct(private readonly Filesystem $files)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        if ($this->option('agents')) {
            $user = $this->option('user');

            return (new AgentsInstaller($this, $this->laravel, $this->files, $this->laravel->make(Packages::class), $this->input->isInteractive(), (bool) $this->option('oauth'), is_string($user) && $user !== '' ? $user : null))->install();
        }
        if ($this->option('passkeys')) {
            return $this->passkeys()->install();
        }
        if ($this->option('upgrade') || $this->option('check')) {
            $upgrader = new Upgrader($this, $this->files, base_path(), (bool) $this->option('force'), $this->input->isInteractive());

            return $this->option('check') ? $upgrader->check() : $upgrader->upgrade(! $this->option('no-js'));
        }

        $namespace = $this->laravel->getNamespace();
        $guard = $this->option('guard') ?? $this->ask('Guard of the admin users', $this->defaultGuard());
        $loginUrl = $this->option('login-url') ?? $this->ask('Where are unauthenticated users sent?', '/login');
        $asking = $this->option('resource') === null && $this->input->isInteractive();
        $model = $this->option('resource') ?? $this->ask('Create a first resource for a model? (class name, empty to skip)');
        // Asked with the first resource: the other options don't ask
        $users = $this->option('users') || ($asking && $this->confirm('Create a resource for the users of the admin, to invite them and send them reset links?', true));

        $usersModel = null;
        if ($users) {
            $usersModel = $this->usersModel(is_string($guard) && $guard !== '' ? $guard : $this->defaultGuard());
            if ($usersModel === null) {
                return self::FAILURE;
            }
        }

        $resources = [];
        if (is_string($model) && trim($model) !== '') {
            $modelClass = $this->qualifyModel(trim($model), $namespace);
            if (! is_subclass_of($modelClass, Model::class)) {
                $this->components->error(sprintf('%s is not an Eloquent model.', $modelClass));

                return self::FAILURE;
            }
            // The users get the resource of users
            if ($modelClass !== $usersModel) {
                $resources[] = $this->writeResource($modelClass, $namespace);
                $this->writePolicy($modelClass, $namespace);
            }
        }
        $keptUsersPolicy = false;
        if ($usersModel !== null) {
            $resources[] = $this->writeUsersResource($usersModel, $namespace);
            $keptUsersPolicy = ! $this->writeUsersPolicy($usersModel, $namespace);
        }

        $this->writeConfig(is_string($guard) && $guard !== '' ? $guard : null, is_string($loginUrl) ? $loginUrl : '/login');
        $this->writeProvider($namespace, $resources);
        $this->write(base_path('routes/panneau.php'), $this->stub('routes'));
        if (! $this->option('no-js')) {
            $js = $this->js();
            $this->write(base_path(JsInstaller::ENTRY), $this->stub('entry'));
            $js->updatePackageJson();
            $js->updateViteConfig();
        }

        // In the panneau mode of a config already there: passkeys are off by default
        $panel = $this->laravel->make(Panels::class)->default();
        $passkeys = $asking && $panel->config('auth.mode') === 'panneau' && $panel->config('auth.passkeys') !== true
            && $this->confirm('Turn passkeys on, to log in with a passkey?', false);

        $provider = $namespace.'Providers\\PanneauServiceProvider';
        if (ServiceProvider::addProviderToBootstrapFile($provider, $this->laravel->getBootstrapProvidersPath())) {
            $this->components->info(sprintf('Added %s to bootstrap/providers.php.', $provider));
        }

        if ($passkeys && $this->passkeys()->install() !== self::SUCCESS) {
            return self::FAILURE;
        }

        $path = '/'.trim((string) $panel->config('path', 'panneau'), '/');
        $this->newLine();
        $this->components->info('Panneau is installed. Next steps:');
        $this->components->bulletList(array_values(array_filter([
            'Decide who can use the admin in the viewPanneau gate of app/Providers/PanneauServiceProvider.php: nobody can until then.',
            'Add resources in app/Panneau/Resources, and a policy for each of them: resources without a policy are denied.',
            $keptUsersPolicy ? 'The policy of the users was kept: make sure it refuses create() (users are invited) and the deletion of oneself.' : null,
            $this->option('no-js') ? null : 'Run npm install, then npm run dev, and open '.$path.'.',
            'The admin API is at '.rtrim($path, '/').'/api.',
        ])));

        return self::SUCCESS;
    }

    private function passkeys(): PasskeysInstaller
    {
        return new PasskeysInstaller($this, $this->laravel, $this->files);
    }

    private function js(): JsInstaller
    {
        return new JsInstaller($this->files, $this->components, base_path());
    }

    private function defaultGuard(): string
    {
        $guard = $this->laravel['config']->get('auth.defaults.guard');

        return is_string($guard) ? $guard : 'web';
    }

    private function writeConfig(?string $guard, string $loginUrl): void
    {
        $config = (string) $this->files->get(__DIR__.'/../../config/panneau.php');
        $config = str_replace("'guard' => null,", "'guard' => ".var_export($guard, true).',', $config);
        $config = str_replace("'login_url' => '/login',", "'login_url' => ".var_export($loginUrl, true).',', $config);

        $this->write(config_path('panneau.php'), $config);
    }

    /**
     * @param  list<string>  $resources
     */
    private function writeProvider(string $namespace, array $resources): void
    {
        $list = implode('', array_map(fn (string $resource): string => '            \\'.$resource."::class,\n", $resources));

        $this->write(app_path('Providers/PanneauServiceProvider.php'), $this->stub('provider', [
            'namespace' => $namespace,
            'resources' => $list,
        ]));
    }

    /**
     * @param  class-string<Model>  $modelClass
     * @return string The resource class.
     */
    private function writeResource(string $modelClass, string $namespace): string
    {
        $basename = class_basename($modelClass);
        $class = Str::plural($basename).'Resource';
        [$fields, $imports, $text] = $this->guessFields($modelClass);
        $quoted = fn (array $names): string => implode(', ', array_map(fn (string $name): string => var_export($name, true), $names));
        // Short texts first, then the other simple fields
        $columns = array_slice(array_values(array_unique([...$text, ...array_keys(array_filter(
            $fields,
            fn (string $field): bool => ! str_starts_with($field, 'Textarea::'),
        ))])), 0, 3);

        $this->write(app_path('Panneau/Resources/'.$class.'.php'), $this->stub('resource', [
            'namespace' => $namespace,
            'class' => $class,
            'model' => $basename,
            'imports' => implode("\n", array_map(fn (string $import): string => 'use '.$import.';', [$modelClass, ...$imports])),
            'fields' => implode('', array_map(fn (string $field): string => '            '.$field.",\n", $fields)),
            'columns' => $quoted($columns),
            'search' => $quoted(array_slice($text, 0, 2)),
        ]));

        return $namespace.'Panneau\\Resources\\'.$class;
    }

    /**
     * The model of the users of a guard, or null when its provider isn't Eloquent.
     *
     * @return class-string<Model>|null
     */
    private function usersModel(string $guard): ?string
    {
        $config = $this->laravel['config'];
        $provider = $config->get('auth.guards.'.$guard.'.provider');
        $model = is_string($provider) && $config->get('auth.providers.'.$provider.'.driver') === 'eloquent'
            ? $config->get('auth.providers.'.$provider.'.model')
            : null;
        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            $this->components->error(sprintf('The resource of users needs a guard with an Eloquent user provider, and the guard "%s" has none.', $guard));

            return null;
        }

        return $model;
    }

    /**
     * The resource of the users (decision 0039): their name and email, their roles and grants
     * with the roles module, when they verified their address and last logged in when the model
     * has it, and the actions of the invitations and of the password reset.
     *
     * @param  class-string<Model>  $modelClass
     * @return string The resource class.
     */
    private function writeUsersResource(string $modelClass, string $namespace): string
    {
        $model = new $modelClass;
        $basename = class_basename($modelClass);
        $roles = $this->laravel['config']->get('panneau.roles.enabled') === true;
        try {
            $lastLogin = $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'last_login_at');
        } catch (Throwable) {
            $lastLogin = false;
        }
        $verifies = $model instanceof MustVerifyEmail;

        $imports = [
            $modelClass,
            'Illuminate\\Validation\\Rule',
            'Panneau\\Auth\\Actions\\InviteUser',
            'Panneau\\Auth\\Actions\\ResendInvitation',
            'Panneau\\Auth\\Actions\\SendPasswordResetLink',
            'Panneau\\Fields\\Email',
            'Panneau\\Fields\\Text',
            'Panneau\\Forms\\ValidationContext',
            'Panneau\\Lists\\ResourceList',
            'Panneau\\Resources\\Resource',
        ];
        $fields = [];
        $columns = ['name', 'email'];
        $hooks = '';
        if ($roles) {
            array_push($imports, 'Illuminate\\Contracts\\Auth\\Authenticatable', 'Panneau\\Roles\\Fields\\Grants', 'Panneau\\Roles\\Fields\\Roles', 'Panneau\\Roles\\RoleManager');
            array_push($fields, 'Roles::make()', 'Grants::make()');
            $columns[] = 'roles';
            $hooks = "\n    /**\n     * Their roles and grants go with them.\n     */\n    public function deleted(object \$item): void\n    {\n"
                ."        if (\$item instanceof Authenticatable) {\n            app(RoleManager::class)->forget(\$item);\n        }\n    }\n";
        }
        if ($verifies || $lastLogin) {
            $imports[] = 'Panneau\\Fields\\DateTime';
        }
        if ($verifies) {
            $fields[] = "DateTime::make('email_verified_at')->label('Verified')->readOnly()";
            $columns[] = 'email_verified_at';
        }
        if ($lastLogin) {
            $fields[] = "DateTime::make('last_login_at')->label('Last login')->readOnly()";
            $columns[] = 'last_login_at';
        }
        $imports = array_values(array_unique($imports));
        sort($imports);

        $this->write(app_path('Panneau/Resources/UsersResource.php'), $this->stub('users-resource', [
            'namespace' => $namespace,
            'imports' => implode("\n", array_map(fn (string $import): string => 'use '.$import.';', $imports)),
            'model' => $basename,
            'policy' => $basename.'Policy',
            'ownRoles' => $roles ? ' or changes their own roles (the Roles and Grants fields)' : '',
            'fields' => implode('', array_map(fn (string $field): string => '            '.$field.",\n", $fields)),
            'columns' => implode(', ', array_map(fn (string $name): string => var_export($name, true), $columns)),
            'hooks' => $hooks,
        ]));

        return $namespace.'Panneau\\Resources\\UsersResource';
    }

    /**
     * The policy of the users: nobody creates them from the resource, nor deletes themselves.
     *
     * @param  class-string<Model>  $modelClass
     * @return bool Whether it was written, rather than kept.
     */
    private function writeUsersPolicy(string $modelClass, string $namespace): bool
    {
        $basename = class_basename($modelClass);
        $path = app_path('Policies/'.$basename.'Policy.php');
        if ($this->files->exists($path) && ! $this->option('force')) {
            $this->components->twoColumnDetail('app/Policies/'.$basename.'Policy.php', '<fg=yellow>KEPT</>');

            return false;
        }
        $roles = $this->laravel['config']->get('panneau.roles.enabled') === true;
        $imports = [$modelClass, 'Illuminate\\Contracts\\Auth\\Authenticatable', ...($roles ? ['Panneau\\Roles\\ResourcePolicy'] : [])];
        sort($imports);
        $this->write($path, $this->stub($roles ? 'users-roles-policy' : 'users-policy', [
            'namespace' => $namespace,
            'imports' => implode("\n", array_map(fn (string $import): string => 'use '.$import.';', $imports)),
            'class' => $basename.'Policy',
            'model' => $basename,
        ]));

        return true;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function writePolicy(string $modelClass, string $namespace): void
    {
        $basename = class_basename($modelClass);
        $path = app_path('Policies/'.$basename.'Policy.php');
        if ($this->files->exists($path) && ! $this->option('force')) {
            $this->components->twoColumnDetail('app/Policies/'.$basename.'Policy.php', '<fg=yellow>KEPT</>');

            return;
        }

        // With the roles module, the policy checks the permissions of the user's roles
        $roles = $this->laravel['config']->get('panneau.roles.enabled') === true;
        $this->write($path, $this->stub($roles ? 'roles-policy' : 'policy', [
            'namespace' => $namespace,
            'class' => $basename.'Policy',
            'model' => $basename,
            'modelClass' => $modelClass,
            'variable' => Str::camel($basename),
            'plural' => Str::plural(Str::snake($basename, ' ')),
            'resource' => Str::kebab(Str::plural($basename)),
        ]));
    }

    /**
     * Fields guessed from the model's table: field code keyed by column, the imports, and
     * the text columns.
     *
     * @param  class-string<Model>  $modelClass
     * @return array{array<string, string>, list<string>, list<string>}
     */
    private function guessFields(string $modelClass): array
    {
        $model = new $modelClass;
        try {
            $columns = $model->getConnection()->getSchemaBuilder()->getColumns($model->getTable());
        } catch (Throwable) {
            $columns = [];
        }

        $fields = [];
        $imports = [];
        $text = [];
        [$casted, $covered] = $this->castFields($model, $columns);
        foreach ($columns as $column) {
            $name = (string) $column['name'];
            if (isset($casted[$name])) {
                [$attribute, $code, $fieldClass] = $casted[$name];
                $fields[$attribute] = $code;
                $imports[$fieldClass] = $fieldClass;

                continue;
            }
            if (in_array($name, $covered, true) || $name === $model->getKeyName() || in_array($name, self::SKIPPED_COLUMNS, true)
                || in_array($name, $model->getHidden(), true)
                || str_ends_with($name, '_id') || str_ends_with($name, '_token')) {
                continue;
            }
            $guess = $this->guessField((string) $column['type_name'], (string) $column['type']);
            if ($guess === null) {
                continue;
            }
            [$fieldClass, $length] = $guess;
            $code = class_basename($fieldClass).'::make('.var_export($name, true).')';
            if (! $column['nullable'] && $column['default'] === null && class_basename($fieldClass) !== 'Boolean') {
                $code .= '->required()';
            }
            if ($length !== null) {
                $code .= '->max('.$length.')';
            }
            $fields[$name] = $code;
            $imports[$fieldClass] = $fieldClass;
            if (class_basename($fieldClass) === 'Text') {
                $text[] = $name;
            }
        }

        if (count($fields) === 0) {
            $fields['name'] = "Text::make('name')->required()";
            $imports[] = 'Panneau\\Fields\\Text';
            $text[] = 'name';
        }
        $imports = array_values(array_unique($imports));
        sort($imports);

        return [$fields, $imports, $text];
    }

    /**
     * The fields of the attributes that the `AsDateRange` and `AsMoney` casts keep in several
     * columns, keyed by their first column (the start, the amount), and the other columns they
     * cover.
     *
     * @param  list<array<string, mixed>>  $columns
     * @return array{array<string, array{string, string, class-string}>, list<string>}
     */
    private function castFields(Model $model, array $columns): array
    {
        $types = [];
        foreach ($columns as $column) {
            $types[(string) $column['name']] = strtolower((string) $column['type_name']);
        }
        $fields = [];
        $covered = [];
        foreach ($model->getCasts() as $attribute => $cast) {
            $range = AsDateRange::fromCast($cast);
            if ($range !== null && isset($types[$range->start])) {
                $code = 'DateRange::make('.var_export($attribute, true).')'
                    .($types[$range->start] !== 'date' ? '->time()' : '')
                    .($range->allDay !== null ? '->allDay()' : '')
                    .($range->timeZone !== null ? '->chooseTimeZone()' : '');
                $fields[$range->start] = [$attribute, $code, DateRange::class];
                $covered = [...$covered, $range->end, ...array_filter([$range->timeZone, $range->allDay])];
            }
            $money = AsMoney::fromCast($cast);
            if ($money !== null && isset($types[$money->amount])) {
                $code = 'Money::make('.var_export($attribute, true).')'
                    .($money->currency !== null ? '->currency('.var_export($money->currency, true).')' : '');
                $fields[$money->amount] = [$attribute, $code, Money::class];
                $covered = [...$covered, ...array_filter([$money->currencyColumn])];
            }
        }

        return [$fields, $covered];
    }

    /**
     * @return array{class-string, int|null}|null
     */
    private function guessField(string $typeName, string $type): ?array
    {
        $typeName = strtolower($typeName);
        $length = preg_match('/^(?:var)?char(?:acter varying)?\((\d+)\)/i', $type, $matches) === 1 ? (int) $matches[1] : null;

        return match (true) {
            in_array($typeName, ['varchar', 'char', 'character varying', 'string', 'nvarchar'], true) => ['Panneau\\Fields\\Text', $length],
            in_array($typeName, ['text', 'tinytext', 'mediumtext', 'longtext'], true) => ['Panneau\\Fields\\Textarea', null],
            in_array($typeName, ['boolean', 'bool'], true) || $type === 'tinyint(1)' => ['Panneau\\Fields\\Boolean', null],
            in_array($typeName, ['integer', 'int', 'bigint', 'smallint', 'mediumint', 'tinyint', 'int2', 'int4', 'int8', 'decimal', 'numeric', 'float', 'double', 'real'], true) => ['Panneau\\Fields\\Number', null],
            $typeName === 'date' => ['Panneau\\Fields\\Date', null],
            in_array($typeName, ['datetime', 'timestamp', 'timestamptz', 'datetime2'], true) => ['Panneau\\Fields\\DateTime', null],
            in_array($typeName, ['time', 'timetz'], true) => ['Panneau\\Fields\\Time', null],
            default => null,
        };
    }

    private function qualifyModel(string $model, string $namespace): string
    {
        $model = ltrim(str_replace('/', '\\', $model), '\\');
        if (class_exists($model)) {
            return $model;
        }

        return class_exists($namespace.'Models\\'.$model) ? $namespace.'Models\\'.$model : $namespace.$model;
    }

    /**
     * @param  array<string, string>  $replacements
     */
    private function stub(string $name, array $replacements = []): string
    {
        $stub = (string) $this->files->get(__DIR__.'/../../stubs/'.$name.'.stub');
        foreach ($replacements as $key => $value) {
            $stub = str_replace('{{ '.$key.' }}', $value, $stub);
        }

        return $stub;
    }

    private function write(string $path, string $contents): void
    {
        $relative = ltrim(Str::after($path, base_path()), '/');
        if ($this->files->exists($path) && ! $this->option('force')) {
            $this->components->twoColumnDetail($relative, '<fg=yellow>KEPT (use --force to overwrite)</>');

            return;
        }
        $this->files->ensureDirectoryExists(dirname($path));
        $this->files->put($path, $contents);
        $this->components->twoColumnDetail($relative, '<fg=green>WRITTEN</>');
    }
}
