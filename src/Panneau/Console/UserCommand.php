<?php

namespace Panneau\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Validation\Factory as Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Panneau\Auth\AdminUsers;
use Panneau\Auth\AuthMail;
use Panneau\Auth\Invitations;
use Panneau\Auth\PasswordResetLinks;
use Panneau\Panels\Panels;
use Panneau\Roles\RoleManager;
use Symfony\Component\Console\Output\OutputInterface;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * The users of the admin from the command line (decision 0036): list, create, edit, delete, and
 * a password reset link, through `Panneau\Auth\AdminUsers` (the user provider of
 * `panneau.auth.guard`, the actions and the `UserStore` of `panneau.auth`) on the default panel. Without an action, a menu. Every action runs
 * without interaction when its arguments and options are given.
 *
 *     php artisan panneau:user create ada@example.com --name=Ada --role=admin --generate
 *     php artisan panneau:user create ada@example.com --name=Ada --role=admin --invite
 *     php artisan panneau:user reset ada@example.com --send
 */
final class UserCommand extends Command
{
    private const ACTIONS = [
        'list' => 'List the users',
        'create' => 'Create a user',
        'edit' => 'Edit a user',
        'delete' => 'Delete a user',
        'reset' => 'Make a password reset link',
    ];

    protected $signature = 'panneau:user
        {action? : list, create, edit, delete or reset (a menu without it)}
        {user? : The email of the user to create, or the id or the email of a user}
        {--name= : create, edit: the name of the user}
        {--email= : edit: a new email}
        {--role=* : create, edit: a role of the user, replacing those they have}
        {--grant=* : create, edit: a permission of panneau.roles.grantable to grant, replacing their grants}
        {--password : edit: set a new password, asked for}
        {--generate : create, edit: generate the password, and show it once}
        {--invite : create: email an invitation to choose their password, rather than set one}
        {--send : reset: email the link rather than print it, or a new invitation to a user that has not accepted}
        {--force : delete: do not ask to confirm}';

    protected $description = 'List, create, invite, edit and delete the users of the admin, or make a password reset link';

    public function handle(AdminUsers $users, RoleManager $roles, PasswordResetLinks $links, Invitations $invitations, Gate $gate, Validator $validator): int
    {
        $action = $this->argument('action');
        if ($action === null) {
            if (! $this->input->isInteractive()) {
                $this->components->error(sprintf('Give an action: %s.', implode(', ', array_keys(self::ACTIONS))));

                return self::FAILURE;
            }
            $action = select('What do you want to do?', self::ACTIONS);
        }
        if (! is_string($action) || ! array_key_exists($action, self::ACTIONS)) {
            $this->components->error(sprintf('Unknown action "%s": %s.', is_string($action) ? $action : '', implode(', ', array_keys(self::ACTIONS))));

            return self::FAILURE;
        }

        try {
            return match ($action) {
                'list' => $this->list($users, $roles),
                'create' => $this->create($users, $roles, $invitations, $gate, $validator),
                'edit' => $this->edit($users, $roles, $validator),
                'delete' => $this->delete($users),
                'reset' => $this->reset($users, $links, $invitations, $gate),
            };
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->components->error($message);
                }
            }
        } catch (InvalidArgumentException|LogicException $exception) {
            $this->components->error($exception->getMessage());
        }

        return self::FAILURE;
    }

    private function list(AdminUsers $users, RoleManager $roles): int
    {
        $withRoles = $this->rolesEnabled();
        $rows = [];
        $verifies = false;
        foreach ($users->all() as $user) {
            $verifies = $verifies || $user instanceof MustVerifyEmail;
            $rows[] = array_filter([
                'id' => (string) $user->getAuthIdentifier(),
                'name' => $users->nameOf($user) ?? '',
                'email' => $users->emailOf($user) ?? '',
                'verified' => $user instanceof MustVerifyEmail ? ($user->hasVerifiedEmail() ? 'yes' : 'no') : '',
                'roles' => $withRoles ? implode(', ', $roles->rolesOf($user)) : null,
                'grants' => $withRoles ? implode(', ', $roles->grantsOf($user)) : null,
            ], fn (?string $value): bool => $value !== null);
        }
        if ($rows === []) {
            $this->components->info('No users.');

            return self::SUCCESS;
        }
        if (! $verifies) {
            $rows = array_map(function (array $row): array {
                unset($row['verified']);

                return $row;
            }, $rows);
        }
        $this->table(array_map(ucfirst(...), array_keys($rows[0])), $rows);

        return self::SUCCESS;
    }

    private function create(AdminUsers $users, RoleManager $roles, Invitations $invitations, Gate $gate, Validator $validator): int
    {
        $interactive = $this->input->isInteractive();
        $invite = (bool) $this->option('invite');
        if ($invite) {
            if ($this->option('generate')) {
                throw new InvalidArgumentException('--invite and --generate: the invited user chooses their password.');
            }
            $unavailable = $invitations->unavailable();
            if ($unavailable !== null) {
                throw new LogicException($unavailable);
            }
            $this->ensureMailSends();
        }
        $email = $this->argument('user');
        if (! is_string($email) || $email === '') {
            if (! $interactive) {
                throw new InvalidArgumentException('Give the email of the user to create.');
            }
            $email = text('Email', required: true, validate: fn (string $value): ?string => filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'An email address.' : null);
        }
        $name = $this->option('name');
        if (! is_string($name) || $name === '') {
            if (! $interactive) {
                throw new InvalidArgumentException('Give the name of the user with --name.');
            }
            $name = text('Name', required: true);
        }
        [$roleNames, $grants] = $this->rolesAndGrants($roles, $interactive);
        if ($invite) {
            $user = $invitations->invite($email, $name, roles: $roleNames, grants: $grants);
            $this->components->info(sprintf('Sent an invitation to "%s" (id %s).', $email, $user->getAuthIdentifier()));
            $this->details($users, $roles, $user, null);
            $this->warnIfRefused($gate, $user, $email);

            return self::SUCCESS;
        }
        $generated = (bool) $this->option('generate');
        $password = $generated ? $users->generatePassword() : $this->askPassword($validator, 'Give --generate to create a user without interaction.');

        $user = $users->create(['name' => $name, 'email' => $email, 'password' => $password]);
        if ($roleNames !== null || $grants !== null) {
            $roles->assign($user, $roleNames, $grants);
        }

        $this->components->info(sprintf('Created "%s" (id %s).', $email, $user->getAuthIdentifier()));
        $this->details($users, $roles, $user, $generated ? $password : null);

        return self::SUCCESS;
    }

    private function edit(AdminUsers $users, RoleManager $roles, Validator $validator): int
    {
        $interactive = $this->input->isInteractive();
        $user = $this->findUser($users);
        $name = $this->option('name');
        $email = $this->option('email');
        $setPassword = (bool) $this->option('password') || (bool) $this->option('generate');
        $given = is_string($name) || is_string($email) || $setPassword || $this->option('role') !== [] || $this->option('grant') !== [];
        // Nothing to change given: ask for each
        $ask = $interactive && ! $given;
        if ($ask) {
            $name = text('Name', default: $users->nameOf($user) ?? '', required: true);
            $email = text('Email', default: $users->emailOf($user) ?? '', required: true, validate: fn (string $value): ?string => filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'An email address.' : null);
        } elseif (! $given) {
            throw new InvalidArgumentException('Nothing to change: give --name, --email, --role, --grant, --password or --generate.');
        }
        [$roleNames, $grants] = $this->rolesAndGrants($roles, $ask, $user);
        $generated = (bool) $this->option('generate');
        $password = null;
        if ($generated) {
            $password = $users->generatePassword();
        } elseif ($this->option('password') || ($ask && confirm('Set a new password?', default: false))) {
            $password = $this->askPassword($validator, '--password asks for the password: give --generate without interaction.');
        }

        $currentName = $users->nameOf($user) ?? '';
        $currentEmail = $users->emailOf($user) ?? '';
        $name = is_string($name) && $name !== '' ? $name : $currentName;
        $email = is_string($email) && $email !== '' ? $email : $currentEmail;
        if ($name !== $currentName || $email !== $currentEmail) {
            $user = $users->update($user, $name, $email);
        }
        if ($password !== null) {
            $users->setPassword($user, $password);
        }
        if ($roleNames !== null || $grants !== null) {
            $roles->assign($user, $roleNames, $grants);
        }

        $this->components->info(sprintf('Saved "%s".', $users->emailOf($user) ?? $user->getAuthIdentifier()));
        $this->details($users, $roles, $user, $generated ? $password : null);

        return self::SUCCESS;
    }

    private function delete(AdminUsers $users): int
    {
        $user = $this->findUser($users);
        $label = $users->emailOf($user) ?? (string) $user->getAuthIdentifier();
        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                throw new InvalidArgumentException('Give --force to delete a user without interaction.');
            }
            if (! confirm(sprintf('Delete "%s"?', $label), default: false)) {
                $this->components->info('Nothing deleted.');

                return self::SUCCESS;
            }
        }
        $users->delete($user);
        $this->components->info(sprintf('Deleted "%s".', $label));

        return self::SUCCESS;
    }

    private function reset(AdminUsers $users, PasswordResetLinks $links, Invitations $invitations, Gate $gate): int
    {
        // A user that hasn't accepted their invitation gets a new one
        $user = null;
        if ($this->option('send') && $invitations->unavailable() === null) {
            $user = $this->findUser($users);
            if ($invitations->pending($user)) {
                $this->ensureMailSends();
                $invitations->send($user);
                $this->components->info(sprintf('Sent a new invitation to "%s".', $user->getEmailForVerification()));
                $this->warnIfRefused($gate, $user, $user->getEmailForVerification());

                return self::SUCCESS;
            }
        }
        $unavailable = $links->unavailable();
        if ($unavailable !== null) {
            $argument = $this->argument('user');
            throw new LogicException($unavailable.sprintf(' To set a password, run: php artisan panneau:user edit %s --password', is_string($argument) ? $argument : '{user}'));
        }
        $user ??= $this->findUser($users);
        if (! $user instanceof CanResetPassword) {
            throw new LogicException(sprintf('%s does not implement %s.', $user::class, CanResetPassword::class));
        }
        $panel = $this->laravel->make(Panels::class)->current();
        if ($gate->forUser($user)->denies($panel->gate())) {
            throw new LogicException(sprintf('The %s gate refuses "%s": the reset would refuse them too.', $panel->gate(), $user->getEmailForPasswordReset()));
        }

        if ($this->option('send')) {
            $this->ensureMailSends(' The link is printed without --send.');
            $links->send($user);
            $this->components->info(sprintf('Sent a password reset link to "%s".', $user->getEmailForPasswordReset()));

            return self::SUCCESS;
        }
        $this->components->info(sprintf('A password reset link for "%s": it replaces their earlier links.', $user->getEmailForPasswordReset()));
        $this->line($links->create($user));

        return self::SUCCESS;
    }

    private function ensureMailSends(string $hint = ''): void
    {
        $problem = $this->laravel->make(AuthMail::class)->problem();
        if ($problem !== null) {
            throw new LogicException($problem.$hint);
        }
    }

    /**
     * The invitation is sent, but the gate would refuse it: the roles may come later.
     */
    private function warnIfRefused(Gate $gate, Authenticatable $user, string $email): void
    {
        $panel = $this->laravel->make(Panels::class)->current();
        if ($gate->forUser($user)->denies($panel->gate())) {
            $this->components->warn(sprintf('The %s gate refuses "%s": they can accept the invitation once it allows them.', $panel->gate(), $email));
        }
    }

    private function findUser(AdminUsers $users): Authenticatable
    {
        $id = $this->argument('user');
        if (! is_string($id) || $id === '') {
            if (! $this->input->isInteractive()) {
                throw new InvalidArgumentException('Give the id or the email of the user.');
            }
            $id = text('User (id or email)', required: true);
        }
        $user = $users->find($id);
        if ($user === null) {
            throw new InvalidArgumentException(sprintf('No user "%s".', $id));
        }

        return $user;
    }

    /**
     * The roles and grants of the options, checked before anything is saved; or, asked for, the
     * roles. Null leaves them as they are.
     *
     * @return array{list<string>|null, list<string>|null}
     */
    private function rolesAndGrants(RoleManager $roles, bool $ask, ?Authenticatable $user = null): array
    {
        /** @var list<string> $names */
        $names = array_values(array_map(strval(...), (array) $this->option('role')));
        /** @var list<string> $grants */
        $grants = array_values(array_map(strval(...), (array) $this->option('grant')));
        if (! $this->rolesEnabled()) {
            if ($names !== [] || $grants !== []) {
                throw new InvalidArgumentException('--role and --grant need the roles module: set panneau.roles.enabled.');
            }

            return [null, null];
        }
        $unknown = $roles->unknown($names, $grants);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('Unknown roles or permissions: %s.', implode(', ', $unknown)));
        }
        if ($names === [] && $ask && $roles->roles() !== []) {
            /** @var list<string> $names */
            $names = array_values(array_map(strval(...), multiselect(
                'Roles',
                array_map(fn (array $role): string => $role['label'], $roles->roles()),
                default: $user !== null ? $roles->rolesOf($user) : [],
            )));

            return [$names, $grants !== [] ? $grants : null];
        }

        return [$names !== [] ? $names : null, $grants !== [] ? $grants : null];
    }

    private function askPassword(Validator $validator, string $withoutInteraction): string
    {
        if (! $this->input->isInteractive()) {
            throw new InvalidArgumentException($withoutInteraction);
        }

        return password('Password', required: true, validate: fn (string $value): ?string => $validator
            ->make(['password' => $value], ['password' => [Password::default()]])
            ->errors()
            ->first('password') ?: null);
    }

    private function details(AdminUsers $users, RoleManager $roles, Authenticatable $user, #[\SensitiveParameter] ?string $password): void
    {
        $this->components->twoColumnDetail('Name', $users->nameOf($user) ?? '—');
        $this->components->twoColumnDetail('Email', $users->emailOf($user) ?? '—');
        if ($this->rolesEnabled()) {
            $this->components->twoColumnDetail('Roles', implode(', ', $roles->rolesOf($user)) ?: '—');
            $this->components->twoColumnDetail('Grants', implode(', ', $roles->grantsOf($user)) ?: '—');
        }
        if ($password !== null) {
            $this->components->warn('The password is shown once: keep it now.');
            // Raw: a generated password can hold `<…>`, which the console would read as a style
            $this->output->writeln($password, OutputInterface::OUTPUT_RAW);
        }
    }

    private function rolesEnabled(): bool
    {
        return $this->laravel['config']->get('panneau.roles.enabled') === true;
    }
}
