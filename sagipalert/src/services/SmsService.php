<?php

namespace SagipAlert\Services;

use SagipAlert\Core\Database;
use SagipAlert\Core\Security;

final class SmsService
{
    public static function provider(): SmsProvider
    {
        $provider = strtolower((string) env('SMS_PROVIDER', 'console'));
        return match ($provider) {
            'console', 'mock' => new ConsoleSmsProvider(),
            'semaphore' => new SemaphoreSmsProvider(),
            'twilio' => new TwilioSmsProvider(),
            'infobip' => new InfobipSmsProvider(),
            default => new ConsoleSmsProvider(),
        };
    }

    public static function queueAndSend(
        ?int $reportId,
        ?int $incidentId,
        string $phone,
        string $template,
        string $language,
        string $body
    ): void {
        $database = Database::connection();
        $phoneHash = Security::phoneHash($phone);
        $dedup = $incidentId === null
            ? null
            : $incidentId . ':' . $phoneHash . ':' . $template;

        $insert = $database->prepare(
            'INSERT INTO sms_logs (report_id, incident_id, phone_hash, to_number, template, language, body, provider, status, dedup_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'queued\', ?)
             ON CONFLICT (dedup_key) WHERE dedup_key IS NOT NULL DO NOTHING
             RETURNING id'
        );
        $insert->execute([$reportId, $incidentId, $phoneHash, $phone, $template, $language, $body, env('SMS_PROVIDER', 'console'), $dedup]);
        $smsId = $insert->fetchColumn();
        if ($smsId === false) {
            return;
        }

        try {
            $result = self::provider()->send($phone, $body);
            $database->prepare(
                'UPDATE sms_logs SET status = ?, provider_ref = ?, attempts = attempts + 1, sent_at = now(), updated_at = now() WHERE id = ?'
            )->execute([$result['status'] ?? 'sent', $result['provider_ref'] ?? null, (int) $smsId]);
        } catch (\Throwable $exception) {
            $database->prepare(
                'UPDATE sms_logs SET status = \'failed\', error = ?, attempts = attempts + 1, updated_at = now() WHERE id = ?'
            )->execute([$exception->getMessage(), (int) $smsId]);
        }
    }
}
