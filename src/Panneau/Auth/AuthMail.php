<?php

namespace Panneau\Auth;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Mail\Mailable as BaseMailable;
use Illuminate\Notifications\Messages\MailMessage;
use Panneau\Panels\Panels;
use Psr\Log\LoggerInterface;

/**
 * The mailer and the sender of Panneau's emails (decision 0037): `panneau.auth.mailer` and
 * `panneau.auth.mail_from`, null by default for the site's default mailer and `mail.from`. The
 * notifications of `Panneau\Auth\Notifications` go through `prepare()`.
 *
 * Outside the `local` and `testing` environments, with the password reset, the email
 * verification or the invitations on, a mailer that doesn't exist, or whose transport is `log`
 * or `array`, sends nothing: `problem()` says so, and the first email of a process logs it as a
 * warning.
 *
 * @internal
 */
final class AuthMail
{
    /**
     * Transports that keep the emails rather than send them.
     */
    private const SILENT_TRANSPORTS = ['log', 'array'];

    private bool $warned = false;

    public function __construct(
        private readonly Config $config,
        private readonly Panels $panels,
        private readonly Application $app,
        private readonly LoggerInterface $log,
    ) {}

    /**
     * The mailer of `panneau.auth.mailer`, or null for the site's default mailer.
     */
    public function mailer(): ?string
    {
        $mailer = $this->panels->config('auth.mailer');

        return is_string($mailer) && $mailer !== '' ? $mailer : null;
    }

    /**
     * The address and the name of `panneau.auth.mail_from`, or null for the site's `mail.from`.
     * Without a name, `mail.from.name`.
     *
     * @return array{address: string, name: string|null}|null
     */
    public function from(): ?array
    {
        $from = $this->panels->config('auth.mail_from');
        $address = is_array($from) ? ($from['address'] ?? null) : $from;
        if (! is_string($address) || $address === '') {
            return null;
        }
        $name = is_array($from) ? ($from['name'] ?? null) : null;
        $name = is_string($name) && $name !== '' ? $name : $this->config->get('mail.from.name');

        return ['address' => $address, 'name' => is_string($name) ? $name : null];
    }

    /**
     * Sends the email of a notification through Panneau's mailer, from Panneau's sender, and
     * logs a warning once when it goes nowhere.
     *
     * @template T of MailMessage|Mailable
     *
     * @param  T  $mail
     * @return T
     */
    public function prepare(MailMessage|Mailable $mail): MailMessage|Mailable
    {
        $mailer = $this->mailer();
        if ($mailer !== null) {
            $mail->mailer($mailer);
        }
        $from = $this->from();
        if ($from !== null && ($mail instanceof MailMessage || ($mail instanceof BaseMailable && $mail->from === []))) {
            $mail->from($from['address'], $from['name']);
        }
        $this->warnOnce();

        return $mail;
    }

    /**
     * Why Panneau's emails go nowhere, or null: outside the `local` and `testing` environments,
     * with the password reset, the email verification or the invitations on, a mailer that
     * doesn't exist or whose transport is `log` or `array`.
     */
    public function problem(): ?string
    {
        if ($this->app->environment('local', 'testing')
            || ($this->panels->config('auth.password_reset') !== true
                && $this->panels->config('auth.email_verification') !== true
                && $this->panels->config('auth.invitations') !== true)) {
            return null;
        }
        $configured = $this->mailer();
        $name = $configured ?? $this->config->get('mail.default');
        $source = $configured !== null ? 'panneau.auth.mailer' : 'mail.default';
        if (! is_string($name) || $name === '') {
            return 'Panneau\'s emails go nowhere: mail.default names no mailer. Set it, or panneau.auth.mailer, to a mailer of config/mail.php that sends.';
        }
        $settings = $this->config->get('mail.mailers.'.$name);
        if (! is_array($settings)) {
            return sprintf('Panneau\'s emails go nowhere: the mailer "%s" of %s is not in the mailers of config/mail.php.', $name, $source);
        }
        $transport = $settings['transport'] ?? null;
        if (is_string($transport) && in_array($transport, self::SILENT_TRANSPORTS, true)) {
            return sprintf(
                'Panneau\'s emails go nowhere: the mailer "%s" of %s has the "%s" transport, which keeps them rather than send them. Set panneau.auth.mailer to a mailer of config/mail.php that sends.',
                $name,
                $source,
                $transport,
            );
        }

        return null;
    }

    private function warnOnce(): void
    {
        if ($this->warned) {
            return;
        }
        $problem = $this->problem();
        if ($problem !== null) {
            $this->warned = true;
            $this->log->warning($problem);
        }
    }
}
