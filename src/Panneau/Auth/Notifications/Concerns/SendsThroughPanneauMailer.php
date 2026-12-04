<?php

namespace Panneau\Auth\Notifications\Concerns;

use Illuminate\Container\Container;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Panneau\Auth\AuthMail;

/**
 * Sends the email of a notification of Panneau through `panneau.auth.mailer`, from
 * `panneau.auth.mail_from` (decision 0037): every notification of `Panneau\Auth\Notifications`
 * uses it, on the `toMail()` of Laravel's.
 *
 * @internal
 */
trait SendsThroughPanneauMailer
{
    /**
     * @param  mixed  $notifiable
     * @return MailMessage|Mailable
     */
    public function toMail($notifiable)
    {
        /** @var mixed $mail What the callback of `toMailUsing()` returns */
        $mail = parent::toMail($notifiable);

        return $mail instanceof MailMessage || $mail instanceof Mailable
            ? Container::getInstance()->make(AuthMail::class)->prepare($mail)
            : $mail;
    }
}
