# 0040: `panneau:install --passkeys` turns passkeys on in one command

- Status: accepted
- Date: 2026-12-04
- Issue: [#413](https://github.com/folkloreinc/laravel-panneau/issues/413), with [folkloreinc/panneau-js#648](https://github.com/folkloreinc/panneau-js/issues/648) for the app

## Context

Passkeys work ([decision 0019](0019-passkeys.md)), but turning them on is four steps by hand: the contract and the trait of `laravel/passkeys` on the user model, the migration of its table, `panneau.auth.passkeys`, and a look at its config (`passkeys.relying_party_id`, `passkeys.allowed_origins`). A step forgotten shows up as a failed ceremony in the browser, far from its cause. Passkeys stay off by default.

## Decision

- **`panneau:install --passkeys`** runs alone, as `--agents` does, on a project that runs Panneau: it needs `config/panneau.php`, an uncached config, and the `panneau` mode, and fails otherwise. The interactive install asks for it when the config it reads is in the `panneau` mode with passkeys off.
- **The user model** of `panneau.auth.guard`, when it is an Eloquent model whose file is in the project (not in `vendor`), gets `implements PasskeyUser` and `use PasskeyAuthenticatable;`, each only when it lacks it. The file is edited with `nikic/php-parser`'s format-preserving printer (`Panneau\Console\ClassFile`, internal): the rest of the file stays as written, the names are imported, or fully qualified when another class has that short name. Any other user provider, or a file it can't parse, is left to do, in the list it prints.
- **The migration** of `laravel/passkeys` is published, as `vendor:publish --tag=passkeys-migrations` would, when the `passkeys` table doesn't exist and no `*_create_passkeys_table.php` is in `database/migrations`. It isn't run: the command says to.
- **`panneau.auth.passkeys`** is set to `true` in `config/panneau.php`, in place (`ConfigFile`).
- **The config of `laravel/passkeys`** isn't written: its defaults come from `APP_URL`, which is right for most sites. The command shows the relying party and the allowed origins it reads, says what they should be (the domain of the admin, its HTTPS origin), and says when an origin isn't HTTPS or `localhost`, where browsers refuse passkeys.
- **Run again, it changes nothing**: every step checks before it writes.

## Consequences

- A site turns passkeys on with one command, then `php artisan migrate`.
- `ClassFile` can add other contracts and traits to a class of the project, if a later installer needs it.
