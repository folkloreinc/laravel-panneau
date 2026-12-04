<?php

namespace Panneau\Auth\Notifications;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Lang;
use Panneau\Auth\AuthMail;

/**
 * The email of an invitation to the admin (decision 0038), whose link opens the page of the app
 * (`{path}/auth/invitation`), where the user chooses their password. It says who invited them,
 * when the operation was given someone. `toMailUsing()` changes it. It goes through
 * `panneau.auth.mailer`, from `panneau.auth.mail_from`, as the other emails of Panneau.
 */
class Invitation extends Notification
{
    /**
     * @var (Closure(mixed, Invitation): (MailMessage|Mailable))|null
     */
    public static ?Closure $toMailCallback = null;

    public function __construct(
        public readonly string $url,
        public readonly string $admin,
        public readonly int $expire,
        public readonly ?string $inviter = null,
    ) {}

    /**
     * Changes the email: the callback gets the notifiable and the notification, with its `url`,
     * `admin`, `expire` (minutes) and `inviter`.
     *
     * @param  (Closure(mixed, Invitation): (MailMessage|Mailable))|null  $callback
     */
    public static function toMailUsing(?Closure $callback): void
    {
        static::$toMailCallback = $callback;
    }

    /**
     * @param  mixed  $notifiable
     * @return list<string>
     */
    public function via($notifiable): array
    {
        return ['mail'];
    }

    /**
     * @param  mixed  $notifiable
     */
    public function toMail($notifiable): MailMessage|Mailable
    {
        $mail = static::$toMailCallback !== null
            ? (static::$toMailCallback)($notifiable, $this)
            : $this->buildMailMessage();

        return Container::getInstance()->make(AuthMail::class)->prepare($mail);
    }

    protected function buildMailMessage(): MailMessage
    {
        $days = (int) ceil($this->expire / 1440);

        return (new MailMessage)
            ->subject(Lang::get('You are invited to :admin', ['admin' => $this->admin]))
            ->line($this->inviter !== null
                ? Lang::get(':inviter invited you to :admin.', ['inviter' => $this->inviter, 'admin' => $this->admin])
                : Lang::get('You are invited to :admin.', ['admin' => $this->admin]))
            ->line(Lang::get('Choose your password to log in.'))
            ->action(Lang::get('Choose your password'), $this->url)
            ->line($this->expire >= 1440
                ? Lang::choice('This link will expire in :count day.|This link will expire in :count days.', $days, ['count' => $days])
                : Lang::get('This link will expire in :count minutes.', ['count' => $this->expire]));
    }
}
