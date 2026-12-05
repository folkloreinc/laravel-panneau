<?php

namespace TestApp\MemoryUsers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Notifications\RoutesNotifications;
use Illuminate\Support\Carbon;

/**
 * A user that isn't an Eloquent model, nor an `Illuminate\Foundation\Auth\User`: a plain object
 * of `MemoryUserDirectory`, as the entities of a repository are. It saves nothing itself but
 * the verification of its address, as `MustVerifyEmail` asks.
 */
class MemoryUser implements Authenticatable, CanResetPassword, MustVerifyEmail
{
    use RoutesNotifications;

    public string $id;

    public string $name;

    public string $email;

    private string $password;

    private ?string $rememberToken;

    private ?string $emailVerifiedAt;

    /**
     * @param  array{id: string, name: string, email: string, password: string, remember_token: string|null, email_verified_at: string|null}  $attributes
     */
    public function __construct(private readonly MemoryUserDirectory $directory, array $attributes)
    {
        $this->id = $attributes['id'];
        $this->name = $attributes['name'];
        $this->email = $attributes['email'];
        $this->password = $attributes['password'];
        $this->rememberToken = $attributes['remember_token'];
        $this->emailVerifiedAt = $attributes['email_verified_at'];
    }

    public function getKey(): string
    {
        return $this->id;
    }

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return $this->password;
    }

    public function getRememberToken(): ?string
    {
        return $this->rememberToken;
    }

    public function setRememberToken($value): void
    {
        $this->rememberToken = $value;
    }

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }

    public function getEmailForPasswordReset(): string
    {
        return $this->email;
    }

    public function sendPasswordResetNotification($token): void {}

    public function hasVerifiedEmail(): bool
    {
        return $this->emailVerifiedAt !== null;
    }

    public function markEmailAsVerified(): bool
    {
        $this->emailVerifiedAt = Carbon::now()->toIso8601String();
        $this->directory->update($this->id, ['email_verified_at' => $this->emailVerifiedAt]);

        return true;
    }

    public function markEmailAsUnverified(): bool
    {
        $this->emailVerifiedAt = null;
        $this->directory->update($this->id, ['email_verified_at' => null]);

        return true;
    }

    public function sendEmailVerificationNotification(): void {}

    public function getEmailForVerification(): string
    {
        return $this->email;
    }

    public function routeNotificationForMail(): string
    {
        return $this->email;
    }
}
