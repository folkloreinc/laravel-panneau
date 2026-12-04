<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passkeys\PasskeysServiceProvider;
use Panneau\Tests\TestCase;

/**
 * `panneau:install --passkeys` (decision 0040), on an empty project: the contract and the trait of
 * laravel/passkeys on the user model, its migration, and `panneau.auth.passkeys`.
 */
class InstallPasskeysCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $project;

    /**
     * The class of the user model of the project, unique to the test: each test loads its own.
     */
    private string $model;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir().'/panneau-passkeys-'.bin2hex(random_bytes(4));
        $files = new Filesystem;
        $files->ensureDirectoryExists($this->project.'/bootstrap');
        $files->ensureDirectoryExists($this->project.'/app/Models');
        $files->ensureDirectoryExists($this->project.'/database/migrations');
        $files->put($this->project.'/bootstrap/providers.php', "<?php\n\nreturn [\n    App\\Providers\\AppServiceProvider::class,\n];\n");
        $files->put($this->project.'/composer.json', json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]]));
        $this->app->setBasePath($this->project);
        $this->app->useAppPath($this->project.'/app');
        $this->app->useConfigPath($this->project.'/config');
        $this->app->useBootstrapPath($this->project.'/bootstrap');
        $this->app->useDatabasePath($this->project.'/database');
        $this->app->register(PasskeysServiceProvider::class);

        $this->artisan('panneau:install', ['--guard' => 'web', '--login-url' => '/login', '--resource' => '', '--no-js' => true])->assertSuccessful();
        $this->setConfig('auth.mode', "'panneau'");
        $this->app['config']->set('panneau.auth.mode', 'panneau');
        $this->app['config']->set('passkeys.relying_party_id', 'admin.example.com');
        $this->app['config']->set('passkeys.allowed_origins', ['https://admin.example.com']);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->project);

        parent::tearDown();
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->project.'/'.$path);
    }

    private function setConfig(string $key, string $value): void
    {
        $path = $this->project.'/config/panneau.php';
        $code = (string) file_get_contents($path);
        $code = preg_replace("/'".preg_quote(explode('.', $key)[1], '/')."' => [^,]+,/", "'".explode('.', $key)[1]."' => ".$value.',', $code, 1);
        file_put_contents($path, $code);
    }

    /**
     * Writes and loads a user model of the project, the provider of the guard.
     */
    private function userModel(string $body = '', string $imports = ''): string
    {
        $class = 'User'.bin2hex(random_bytes(4));
        $this->model = 'App\\Models\\'.$class;
        $path = $this->project.'/app/Models/'.$class.'.php';
        file_put_contents($path, <<<PHP
            <?php

            namespace App\\Models;

            use Illuminate\\Foundation\\Auth\\User as Authenticatable;
            use Illuminate\\Notifications\\Notifiable;
            {$imports}

            class {$class} extends Authenticatable
            {
                use Notifiable;
            {$body}
                protected \$fillable = ['name', 'email', 'password'];
            }

            PHP);
        require $path;
        $this->app['config']->set('auth.providers.users', ['driver' => 'eloquent', 'model' => $this->model]);

        return 'app/Models/'.$class.'.php';
    }

    public function test_it_turns_passkeys_on(): void
    {
        $model = $this->userModel();

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->expectsOutputToContain('passkeys.relying_party_id is "admin.example.com"')
            ->expectsOutputToContain('Run the migrations')
            ->assertSuccessful();

        $code = $this->read($model);
        $this->assertStringContainsString('use Laravel\\Passkeys\\Contracts\\PasskeyUser;', $code);
        $this->assertStringContainsString('use Laravel\\Passkeys\\PasskeyAuthenticatable;', $code);
        $this->assertStringContainsString('extends Authenticatable implements PasskeyUser', $code);
        $this->assertStringContainsString("    use Notifiable;\n    use PasskeyAuthenticatable;\n", $code);
        $this->assertCount(1, glob($this->project.'/database/migrations/*_create_passkeys_table.php') ?: []);
        $config = require $this->project.'/config/panneau.php';
        $this->assertTrue($config['auth']['passkeys']);
        exec('php -l '.escapeshellarg($this->project.'/'.$model).' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
    }

    public function test_run_again_it_changes_nothing(): void
    {
        $model = $this->userModel();
        $this->artisan('panneau:install', ['--passkeys' => true])->assertSuccessful();
        $files = [$model, 'config/panneau.php'];
        $before = array_map($this->read(...), $files);
        $migrations = glob($this->project.'/database/migrations/*') ?: [];

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->expectsOutputToContain('PASSKEYS ON')
            ->assertSuccessful();

        $this->assertSame($before, array_map($this->read(...), $files));
        $this->assertSame($migrations, glob($this->project.'/database/migrations/*') ?: []);
    }

    public function test_a_model_with_passkeys_and_an_existing_table_are_left_alone(): void
    {
        $model = $this->userModel(
            "    use PasskeyAuthenticatable;\n",
            "use Laravel\\Passkeys\\Contracts\\PasskeyUser;\nuse Laravel\\Passkeys\\PasskeyAuthenticatable;",
        );
        // The class implements the contract: rewrite it, then load it
        $code = str_replace('extends Authenticatable', 'extends Authenticatable implements PasskeyUser', $this->read($model));
        file_put_contents($this->project.'/'.$model, $code);
        $this->app['db']->connection()->getSchemaBuilder()->create('passkeys', fn ($table) => $table->id());

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->doesntExpectOutputToContain('Run the migrations')
            ->assertSuccessful();

        $this->assertSame($code, $this->read($model));
        $this->assertSame([], glob($this->project.'/database/migrations/*') ?: []);
    }

    public function test_a_model_it_cant_edit_is_left_to_do(): void
    {
        $this->app['config']->set('auth.providers.users', ['driver' => 'database', 'table' => 'users']);

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->expectsOutputToContain('isn\'t an Eloquent model: implement Laravel\\Passkeys\\Contracts\\PasskeyUser')
            ->assertSuccessful();

        $config = require $this->project.'/config/panneau.php';
        $this->assertTrue($config['auth']['passkeys']);
    }

    public function test_it_says_when_an_origin_is_not_https(): void
    {
        $this->userModel();
        $this->app['config']->set('passkeys.allowed_origins', ['http://admin.example.com']);

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->expectsOutputToContain('http://admin.example.com won\'t work')
            ->assertSuccessful();
    }

    public function test_passkeys_need_the_panneau_mode(): void
    {
        $this->userModel();
        $this->app['config']->set('panneau.auth.mode', 'external');

        $this->artisan('panneau:install', ['--passkeys' => true])
            ->expectsOutputToContain('they need the "panneau" auth mode')
            ->assertFailed();

        $config = require $this->project.'/config/panneau.php';
        $this->assertFalse($config['auth']['passkeys']);
    }

    public function test_the_interactive_install_asks_in_the_panneau_mode(): void
    {
        $model = $this->userModel();

        $this->artisan('panneau:install', ['--no-js' => true])
            ->expectsQuestion('Guard of the admin users', 'web')
            ->expectsQuestion('Where are unauthenticated users sent?', '/login')
            ->expectsQuestion('Create a first resource for a model? (class name, empty to skip)', '')
            ->expectsConfirmation('Create a resource for the users of the admin, to invite them and send them reset links?', 'no')
            ->expectsConfirmation('Turn passkeys on, to log in with a passkey?', 'yes')
            ->assertSuccessful();

        $this->assertStringContainsString('implements PasskeyUser', $this->read($model));
        $config = require $this->project.'/config/panneau.php';
        $this->assertTrue($config['auth']['passkeys']);
    }

    public function test_the_interactive_install_does_not_ask_in_the_external_mode(): void
    {
        $this->app['config']->set('panneau.auth.mode', 'external');

        $this->artisan('panneau:install', ['--no-js' => true])
            ->expectsQuestion('Guard of the admin users', 'web')
            ->expectsQuestion('Where are unauthenticated users sent?', '/login')
            ->expectsQuestion('Create a first resource for a model? (class name, empty to skip)', '')
            ->expectsConfirmation('Create a resource for the users of the admin, to invite them and send them reset links?', 'no')
            ->assertSuccessful();
    }
}
