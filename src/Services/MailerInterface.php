<?php
declare(strict_types=1);

namespace AmbienteSeguro\Services;

interface MailerInterface {
    public function isConfigured(): bool;

    public function send(string $toEmail, string $subject, string $bodyText): bool;
}
