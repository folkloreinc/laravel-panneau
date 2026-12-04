<?php

namespace Panneau\Auth\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseVerifyEmail;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Panneau\Auth\Notifications\Concerns\SendsThroughPanneauMailer;

/**
 * The email that verifies the address of an admin user, whose link opens the page of the app
 * (`{path}/auth/verify-email`). It has its own callbacks: `VerifyEmail::toMailUsing()` of the
 * site doesn't change it, and `toMailUsing()` on this class changes only it. It goes through
 * `panneau.auth.mailer`, from `panneau.auth.mail_from`.
 */
class VerifyEmail extends BaseVerifyEmail
{
    use SendsThroughPanneauMailer;

    /**
     * @var (\Closure(mixed, string): (MailMessage|Mailable))|null
     */
    public static $toMailCallback;

    /**
     * @var (\Closure(mixed): string)|null
     */
    public static $createUrlCallback;

    public function __construct(public readonly string $url) {}

    /**
     * @param  mixed  $notifiable
     */
    protected function verificationUrl($notifiable): string
    {
        return $this->url;
    }
}
