<?php

namespace Panneau\Console;

use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Passkeys\Passkeys;
use Panneau\Panels\Panels;
use ReflectionClass;
use Throwable;

/**
 * Turns the passkeys of the `panneau` mode on (decision 0040): the contract and the trait of
 * `laravel/passkeys` on the user model of `panneau.auth.guard`, the migration of its table, and
 * `panneau.auth.passkeys` in config/panneau.php. Then says what to check in its config: the
 * relying party and the allowed origins. Run again, it changes nothing.
 *
 * @internal
 */
final class PasskeysInstaller
{
    private readonly Factory $components;

    private readonly Config $config;

    /**
     * What is left to do by hand.
     *
     * @var list<string>
     */
    private array $todo = [];

    public function __construct(
        private readonly Command $command,
        private readonly Application $app,
        private readonly Filesystem $files,
    ) {
        $this->components = new Factory($command->getOutput());
        $this->config = $app->make(Config::class);
    }

    public function install(): int
    {
        $configPath = $this->app->configPath('panneau.php');
        if (! $this->files->exists($configPath)) {
            $this->components->error('config/panneau.php is missing: run php artisan panneau:install first.');

            return Command::FAILURE;
        }
        if ($this->app->configurationIsCached()) {
            $this->components->error('The config is cached: run php artisan config:clear first, so the installer reads the files.');

            return Command::FAILURE;
        }
        $panel = $this->app->make(Panels::class)->default();
        if ($panel->config('auth.mode') !== 'panneau') {
            $this->components->error('Passkeys are a login of Panneau: they need the "panneau" auth mode (panneau.auth.mode). In the "external" mode, the site logs its users in.');

            return Command::FAILURE;
        }

        $this->userModel($panel->config('auth.guard'));
        $migrate = $this->migration();
        $this->writeConfig($configPath);
        if ($migrate) {
            $this->todo[] = 'Run the migrations: php artisan migrate';
        }
        $this->checklist();

        return Command::SUCCESS;
    }

    /**
     * Adds the contract and the trait to the user model, when it is an Eloquent model of the
     * project whose file can be read.
     */
    private function userModel(mixed $guard): void
    {
        $guard = is_string($guard) && $guard !== '' ? $guard : $this->config->get('auth.defaults.guard');
        $provider = $this->config->get('auth.guards.'.(is_string($guard) ? $guard : '').'.provider');
        $model = is_string($provider) && $this->config->get('auth.providers.'.$provider.'.driver') === 'eloquent'
            ? $this->config->get('auth.providers.'.$provider.'.model')
            : null;
        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            $this->todo[] = sprintf('The user model of the guard "%s" isn\'t an Eloquent model: implement %s on its users, with the %s trait.', is_string($guard) ? $guard : '', PasskeyUser::class, PasskeyAuthenticatable::class);

            return;
        }
        $has = is_subclass_of($model, PasskeyUser::class) && in_array(PasskeyAuthenticatable::class, class_uses_recursive($model), true);
        $path = (new ReflectionClass($model))->getFileName();
        // The paths of loaded files are real ones
        $base = realpath($this->app->basePath()) ?: $this->app->basePath();
        $relative = is_string($path) ? ltrim(Str::after($path, $base), '/') : $model;
        if ($has) {
            $this->components->twoColumnDetail($relative, '<fg=yellow>HAS PASSKEYS</>');

            return;
        }
        if (! is_string($path) || ! str_starts_with($path, $base.'/') || str_contains($path, '/vendor/')) {
            $this->todo[] = sprintf('Add %s and the %s trait to %s.', PasskeyUser::class, PasskeyAuthenticatable::class, $model);

            return;
        }
        try {
            $file = new ClassFile((string) $this->files->get($path), $model);
            $changed = $file->implement(PasskeyUser::class);
            $changed = $file->useTrait(PasskeyAuthenticatable::class) || $changed;
        } catch (Throwable $exception) {
            $this->todo[] = sprintf('Add %s and the %s trait to %s: %s', PasskeyUser::class, PasskeyAuthenticatable::class, $model, $exception->getMessage());

            return;
        }
        if ($changed) {
            $this->files->put($path, $file->code());
            $this->components->twoColumnDetail($relative, '<fg=green>PasskeyUser, PasskeyAuthenticatable</>');
        }
    }

    /**
     * Publishes the migration of the passkeys table, unless it exists or was published. Whether
     * there are migrations to run.
     */
    private function migration(): bool
    {
        try {
            $exists = $this->app->make(DatabaseManager::class)->connection()->getSchemaBuilder()->hasTable('passkeys');
        } catch (Throwable) {
            $exists = false;
        }
        if ($exists) {
            return false;
        }
        if ($this->files->glob($this->app->databasePath('migrations/*_create_passkeys_table.php')) === []) {
            // As `vendor:publish --tag=passkeys-migrations` does, dated now
            foreach ($this->files->glob(Passkeys::migrationPath().'/*.php') as $source) {
                $name = date('Y_m_d_His_').preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($source));
                $this->files->ensureDirectoryExists($this->app->databasePath('migrations'));
                $this->files->copy($source, $this->app->databasePath('migrations/'.$name));
                $this->components->twoColumnDetail('database/migrations/'.$name, '<fg=green>WRITTEN</>');
            }
        }

        return true;
    }

    private function writeConfig(string $path): void
    {
        $file = new ConfigFile((string) $this->files->get($path));
        if ($file->set('auth.passkeys', 'true')) {
            $this->files->put($path, $file->code());
            $this->components->twoColumnDetail('config/panneau.php', '<fg=green>auth.passkeys</>');
        } else {
            $this->components->twoColumnDetail('config/panneau.php', '<fg=yellow>PASSKEYS ON</>');
        }
    }

    /**
     * What to check in the config of laravel/passkeys, and what is left to do.
     */
    private function checklist(): void
    {
        $rp = $this->config->get('passkeys.relying_party_id');
        $origins = $this->config->get('passkeys.allowed_origins');
        $origins = is_array($origins) ? array_values(array_filter($origins, is_string(...))) : [];
        $insecure = array_values(array_filter($origins, fn (string $origin): bool => ! str_starts_with($origin, 'https://')
            && ! in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1'], true)));

        $this->command->newLine();
        $this->components->info('Passkeys are on. Check the config of laravel/passkeys (php artisan vendor:publish --tag=passkeys-config to change it):');
        $this->components->bulletList(array_values(array_filter([
            sprintf('passkeys.relying_party_id is "%s": the domain of the admin, without its scheme or port (from APP_URL by default). Passkeys are bound to it.', is_string($rp) ? $rp : ''),
            sprintf('passkeys.allowed_origins is [%s]: the HTTPS origin of the admin, such as https://admin.example.com.', implode(', ', $origins)),
            $origins === [] ? 'passkeys.allowed_origins is empty: passkeys fail until it has the origin of the admin.' : null,
            $insecure !== [] ? sprintf('Browsers allow passkeys on HTTPS only, and on localhost: %s won\'t work.', implode(', ', $insecure)) : null,
            ...$this->todo,
        ])));
    }
}
