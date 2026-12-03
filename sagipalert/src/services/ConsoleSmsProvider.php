<?php

namespace SagipAlert\Services;

final class ConsoleSmsProvider implements SmsProvider
{
    public function send(string $phone, string $message): array
    {
        $log = sprintf("[%s] SMS to %s: %s\n", date('c'), $phone, $message);
        file_put_contents(dirname(__DIR__, 2) . '/storage/logs/sms.log', $log, FILE_APPEND);
        return ['provider_ref' => 'console-' . bin2hex(random_bytes(8)), 'status' => 'sent'];
    }
}
