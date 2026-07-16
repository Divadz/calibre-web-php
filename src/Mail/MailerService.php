<?php

declare(strict_types=1);

namespace App\Mail;

use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

/**
 * Envoi SMTP (cahier des charges §7.6). Utilisé pour "envoyer vers Kindle" (§5.7) : la
 * conversion de format est faite côté serveurs Amazon à réception, aucune dépendance à
 * l'adaptateur de conversion local.
 */
final class MailerService
{
    public function __construct(
        private readonly ?string $host,
        private readonly ?int $port,
        private readonly ?string $username,
        private readonly ?string $password,
        private readonly string $encryption,
        private readonly string $fromAddress,
        private readonly string $fromName,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->host !== null && $this->host !== ''
            && $this->username !== null && $this->username !== '';
    }

    public function sendAttachment(string $toEmail, string $subject, string $body, string $filePath, string $attachmentFilename): void
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('Le serveur SMTP n\'est pas configuré.');
        }

        $mail = new PHPMailer(true);

        try {
            $mail->isSMTP();
            $mail->Host = $this->host;
            $mail->Port = $this->port ?? 587;
            $mail->SMTPAuth = true;
            $mail->Username = $this->username;
            $mail->Password = $this->password ?? '';
            if ($this->encryption !== '') {
                $mail->SMTPSecure = $this->encryption;
            }
            $mail->CharSet = 'UTF-8';

            $mail->setFrom($this->fromAddress, $this->fromName);
            $mail->addAddress($toEmail);
            $mail->Subject = $subject;
            $mail->Body = $body;
            $mail->addAttachment($filePath, $attachmentFilename);

            $mail->send();
        } catch (PHPMailerException $exception) {
            throw new RuntimeException("Échec de l'envoi de l'email : {$mail->ErrorInfo}", previous: $exception);
        }
    }
}
