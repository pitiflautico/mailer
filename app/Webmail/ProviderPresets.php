<?php

namespace App\Webmail;

/**
 * Provider presets offered by "Add account". Non-secret, prefilled fields only;
 * the shape matches `ProviderPreset` in resources/js/types/mail.ts.
 */
class ProviderPresets
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $host = $this->mailcoreHost();

        return [
            [
                'key' => 'mailcore',
                'label' => 'MailCore (este servidor)',
                'incoming_driver' => 'imap',
                'incoming' => ['host' => $host, 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true],
                'outgoing_driver' => 'smtp',
                'outgoing' => ['host' => $host, 'port' => 587, 'encryption' => 'starttls', 'validate_cert' => true],
                'help' => 'Usa tu dirección de correo completa como usuario y la contraseña de tu buzón.',
            ],
            [
                'key' => 'gmail',
                'label' => 'Gmail',
                'incoming_driver' => 'imap',
                'incoming' => ['host' => 'imap.gmail.com', 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true],
                'outgoing_driver' => 'smtp',
                'outgoing' => ['host' => 'smtp.gmail.com', 'port' => 465, 'encryption' => 'ssl', 'validate_cert' => true],
                'help' => 'Gmail necesita una contraseña de aplicación: activa la verificación en dos pasos y créala en myaccount.google.com/apppasswords.',
            ],
            [
                'key' => 'outlook',
                'label' => 'Outlook / Office 365',
                'incoming_driver' => 'imap',
                'incoming' => ['host' => 'outlook.office365.com', 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true],
                'outgoing_driver' => 'smtp',
                'outgoing' => ['host' => 'smtp.office365.com', 'port' => 587, 'encryption' => 'starttls', 'validate_cert' => true],
                'help' => 'Puede requerir OAuth si el administrador de la organización ha desactivado la autenticación básica; en ese caso no funcionará con contraseña.',
            ],
            [
                'key' => 'imap',
                'label' => 'IMAP genérico',
                'incoming_driver' => 'imap',
                'incoming' => ['host' => '', 'port' => 993, 'encryption' => 'ssl', 'validate_cert' => true],
                'outgoing_driver' => 'smtp',
                'outgoing' => ['host' => '', 'port' => 587, 'encryption' => 'starttls', 'validate_cert' => true],
                'help' => null,
            ],
            [
                'key' => 'mailjet',
                'label' => 'Mailjet (solo envío)',
                'incoming_driver' => 'imap',
                'incoming' => [],
                'outgoing_driver' => 'mailjet',
                'outgoing' => [],
                'help' => 'Mailjet solo envía correo: se combina con una cuenta IMAP para leerlo. Necesitas la API key y el API secret de tu cuenta de Mailjet.',
            ],
        ];
    }

    private function mailcoreHost(): string
    {
        $configured = config('webmail.mailcore_host');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost');
    }
}
