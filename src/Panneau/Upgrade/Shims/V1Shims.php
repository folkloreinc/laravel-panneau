<?php

namespace Panneau\Upgrade\Shims;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Facade;
use Panneau\Upgrade\V1;

/**
 * Lets a 1.x project boot while it is being upgraded, so that the audit can run (#192, #196):
 * the 1.x contracts become empty interfaces, and the 1.x methods of the facade
 * (`Panneau::router()`, `Panneau::serving()`) do nothing. Only `panneau:install --upgrade` and
 * `--check` turn them on, and `package:discover` while `config/panneau.php` is still a 1.x
 * config, which `composer require` runs before the upgrade: never the site or the admin.
 *
 * @internal
 */
final class V1Shims extends Facade
{
    private static bool $registered = false;

    /**
     * Whether a command line upgrades a project.
     *
     * @param  list<string>  $argv
     * @param  array<string, mixed>  $config  The project's config/panneau.php.
     */
    public static function requested(array $argv, array $config = []): bool
    {
        if (in_array('panneau:install', $argv, true)) {
            return array_intersect(['--upgrade', '--check'], $argv) !== [];
        }

        return in_array('package:discover', $argv, true)
            && array_intersect(V1::CONFIG_KEYS, array_keys($config)) !== [];
    }

    public static function register(Container $app): void
    {
        if (self::$registered) {
            // Another app of the same process (the tests): the autoloader is still there
            self::$resolvedInstance['panneau'] = new V1Panneau($app);

            return;
        }
        self::$registered = true;
        spl_autoload_register(static function (string $class): void {
            if (isset(V1::CONTRACTS[$class])) {
                require_once __DIR__.'/v1-contracts.php';
            }
        });
        // What the facade resolves to, not the container's `panneau`: the package's own code
        // keeps the 5.x instance
        self::$resolvedInstance['panneau'] = new V1Panneau($app);
    }
}
