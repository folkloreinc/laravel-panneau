<?php

namespace Panneau\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Panneau\Auth\PasswordResetLinks;
use Panneau\Auth\Users;
use Panneau\Roles\RoleAssignment;
use Panneau\Roles\RoleManager;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Lists, creates, edits and deletes the users of the admin, and gives them a password reset
 * link: those of the user provider of `panneau.auth.guard`. Without an action, a menu. Every
 * action runs without interaction when its arguments and options are given.
 *
 *     php artisan panneau:user create ada@example.com --name=Ada --role=admin --generate
 *     php artisan panneau:user reset ada@example.com --send
 */
final class UserCommand extends Command
{
    private const ACTIONS = ['list', 'create', 'edit', 'delete', 'reset'];

    protected $signature = 'panneau:user
        {action? : list, create, edit, delete or reset}
        {user? : The email of a new user (create), or the id or the email of a user}
        {--name= : The name of the user}
        {--email= : The new email of the user (edit)}
        {--role=* : A role of panneau.roles.roles, replacing the roles of the user}
        {--grant=* : A permission of panneau.roles.grantable to grant, replacing the grants of the user}
        {--password : Ask for a new password (edit)}
        {--generate : Generate a password, and show it once (create, edit)}
        {--force : Delete without asking (delete)}
        {--send : Email the password reset link rather than show it (reset)}';

    protected $description = 'List, create, edit and delete the users of the admin, or give them a password reset link';

    public function handle(Users $users, RoleAssignment $roles, PasswordResetLinks $links): int
    {
        $action = $this->argument('action');
        if (! is_string($action)) {
            if (! $this->input->isInteractive()) {
                $this->components->error('Give an action: '.implode(', ', self::ACTIONS).'.');

                return self::FAILURE;
            }
            $action = (string) select('What do you want to do?', [
                'list' => 'List the users',
                'create' => 'Create a user',
                'edit' => 'Edit a user',
                'delete' => 'Delete a user',
                'reset' => 'Give a user a password reset link',
            ]);
        }

        try {
            return match ($action) {
                'list' => $this->list($users, $roles),
                'create' => $this->create($users, $roles),
                'edit' => $this->edit($users, $roles),
                'delete' => $this->delete($users, $roles),
                'reset' => $this->reset($users, $links),
                default => $this->failWith(sprintf('Unknown action "%s": %s.', $action, implode(', ', self::ACTIONS))),
            };
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->components->error($message);
                }
            }

            return self::FAILURE;
        } catch (LogicException $exception) {
            // Missing arguments, unknown roles, and what the configuration can't do
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function list(Users $users, RoleAssignment $roles): int
    {
        $rows = [];
        foreach ($users->query()->get() as $user) {
            if (! $user instanceof Authenticatable) {
                continue;
            }
            $row = [
                (string) $user->getAuthIdentifier(),
                $this->string($user, 'name'),
                $this->string($user, 'email'),
                $user instanceof MustVerifyEmail ? ($user->hasVerifiedEmail() ? 'yes' : 'no') : '—',
            ];
            if ($roles->enabled()) {
                $row[] = implode(', ', $roles->rolesOf($user)) ?: '—';
                $row[] = implode(', ', $roles->grantsOf($user)) ?: '—';
            }
            $rows[] = $row;
        }
        if ($rows === []) {
            $this->components->info('No users.');

            return self::SUCCESS;
        }
        $this->table(['Id', 'Name', 'Email', 'Verified', ...($roles->enabled() ? ['Roles', 'Grants'] : [])], $rows);

        return self::SUCCESS;
    }

    private function create(Users $users, RoleAssignment $roles): int
    {
        $email = $this->argument('user');
        $email = is_string($email) ? $email : $this->askText('Email', 'Give the email of the new user.');
        $name = $this->option('name');
        $name = is_string($name) ? $name : $this->askText('Name', 'Give the name of the user with --name.');
        [$roleNames, $grants] = $this->roles($roles, ask: true);
        $roles->check($roleNames, $grants);
        $generated = $this->option('generate') === true;
        $password = $generated ? $this->generate() : $this->askPassword('Give --generate, or run the command interactively to type the password.');

        $user = $users->create(['name' => $name, 'email' => $email, 'password' => $password]);
        $roles->assign($user, $roleNames, $grants);

        $this->components->info(sprintf('Created the user %s.', $email));
        $this->details($user, $roles, $generated ? $password : null);

        return self::SUCCESS;
    }

    private function edit(Users $users, RoleAssignment $roles): int
    {
        $user = $this->user($users);
        if ($user === null) {
            return self::FAILURE;
        }
        $name = $this->option('name');
        $email = $this->option('email');
        $askPassword = $this->option('password') === true;
        $generated = $this->option('generate') === true;
        [$roleNames, $grants] = $this->roles($roles, ask: false);
        $nothing = ! is_string($name) && ! is_string($email) && ! $askPassword && ! $generated && $roleNames === [] && $grants === [];
        if ($nothing && $this->input->isInteractive()) {
            $name = text('Name', default: $this->string($user, 'name'), required: true);
            $email = text('Email', default: $this->string($user, 'email'), required: true);
            $askPassword = confirm('Change the password?', default: false);
            [$roleNames, $grants] = $this->roles($roles, ask: true, user: $user);
        }
        $roles->check($roleNames, $grants);
        $password = match (true) {
            $generated => $this->generate(),
            $askPassword => $this->askPassword('--password asks for the password: run the command interactively, or use --generate.'),
            default => null,
        };

        if (is_string($name) || is_string($email)) {
            $users->update($user, [
                'name' => is_string($name) ? $name : $this->string($user, 'name'),
                'email' => is_string($email) ? $email : $this->string($user, 'email'),
            ]);
        }
        if ($password !== null) {
            $users->setPassword($user, $password);
        }
        $roles->assign($user, $roleNames, $grants);

        $this->components->info(sprintf('Saved the user %s.', $this->string($user, 'email')));
        $this->details($user, $roles, $generated ? $password : null);

        return self::SUCCESS;
    }

    private function delete(Users $users, RoleAssignment $roles): int
    {
        // Only Eloquent users are deleted: said before anything is asked
        $users->model();
        $user = $this->user($users);
        if ($user === null) {
            return self::FAILURE;
        }
        $email = $this->string($user, 'email');
        $confirmed = $this->option('force') === true
            || ($this->input->isInteractive() && confirm(sprintf('Delete the user %s?', $email), default: false));
        if (! $confirmed) {
            $this->components->warn('Nothing deleted: confirm, or use --force.');

            return self::FAILURE;
        }
        $roles->revoke($user);
        $users->delete($user);
        $this->components->info(sprintf('Deleted the user %s.', $email));

        return self::SUCCESS;
    }

    private function reset(Users $users, PasswordResetLinks $links): int
    {
        $unavailable = $links->unavailable();
        if ($unavailable !== null) {
            return $this->failWith($unavailable);
        }
        $user = $this->user($users);
        if ($user === null) {
            return self::FAILURE;
        }
        if (! $user instanceof CanResetPassword) {
            return $this->failWith(sprintf('The users of the guard of panneau.auth.guard can\'t reset their password: they need %s.', CanResetPassword::class));
        }
        if (! $links->allows($user)) {
            return $this->failWith(sprintf('The viewPanneau gate refuses %s: they couldn\'t reset their password.', $user->getEmailForPasswordReset()));
        }

        if ($this->option('send') === true) {
            $links->send($user);
            $this->components->info(sprintf('Sent a password reset link to %s.', $user->getEmailForPasswordReset()));

            return self::SUCCESS;
        }
        $url = $links->create($user);
        $this->components->info(sprintf('The password reset link of %s:', $user->getEmailForPasswordReset()));
        $this->line($url);

        return self::SUCCESS;
    }

    /**
     * The user of the `user` argument, asked for without it.
     */
    private function user(Users $users): ?Authenticatable
    {
        $id = $this->argument('user');
        $id = is_string($id) ? $id : $this->askText('Which user? (an id or an email)', 'Give the user: an id or an email.');
        $user = $users->find($id);
        if ($user === null) {
            $this->components->error(sprintf('No user "%s".', $id));
        }

        return $user;
    }

    /**
     * The roles and grants of the options, or asked for when the roles module is on.
     *
     * @return array{list<string>, list<string>}
     */
    private function roles(RoleAssignment $roles, bool $ask, ?Authenticatable $user = null): array
    {
        /** @var list<string> $names */
        $names = array_values(array_map(strval(...), (array) $this->option('role')));
        /** @var list<string> $grants */
        $grants = array_values(array_map(strval(...), (array) $this->option('grant')));
        if ($ask && $names === [] && $grants === [] && $roles->enabled() && $this->input->isInteractive()) {
            $manager = $this->laravel->make(RoleManager::class);
            $options = array_map(fn (array $role): string => $role['label'], $manager->roles());
            if ($options !== []) {
                $names = array_values(array_map(strval(...), multiselect('Roles', $options, default: $user !== null ? $roles->rolesOf($user) : [])));
            }
        }

        return [$names, $grants];
    }

    private function askText(string $label, string $missing): string
    {
        if (! $this->input->isInteractive()) {
            throw new InvalidArgumentException($missing);
        }

        return text($label, required: true);
    }

    private function askPassword(string $missing): string
    {
        if (! $this->input->isInteractive()) {
            throw new InvalidArgumentException($missing);
        }

        return password('Password', required: true);
    }

    private function failWith(string $message): int
    {
        $this->components->error($message);

        return self::FAILURE;
    }

    private function generate(): string
    {
        return Str::password(20);
    }

    private function details(Authenticatable $user, RoleAssignment $roles, ?string $password): void
    {
        $this->components->twoColumnDetail('Id', (string) $user->getAuthIdentifier());
        $this->components->twoColumnDetail('Name', $this->string($user, 'name'));
        $this->components->twoColumnDetail('Email', $this->string($user, 'email'));
        if ($roles->enabled()) {
            $this->components->twoColumnDetail('Roles', implode(', ', $roles->rolesOf($user)) ?: '—');
            $this->components->twoColumnDetail('Grants', implode(', ', $roles->grantsOf($user)) ?: '—');
        }
        if ($password !== null) {
            $this->components->twoColumnDetail('Password', $password);
            $this->components->warn('The password is shown once: give it to the user now.');
        }
    }

    private function string(Authenticatable $user, string $key): string
    {
        $value = data_get($user, $key);

        return is_scalar($value) ? (string) $value : '';
    }
}
