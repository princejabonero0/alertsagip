<?php

namespace SagipAlert\Services;

use RuntimeException;

final class SemaphoreSmsProvider implements SmsProvider
{
    public function send(string $phone, string $message): array
    {
        $apiKey = (string) env('SMS_API_KEY', '');
        if ($apiKey === '' || !function_exists('curl_init')) {
            throw new RuntimeException('Semaphore SMS is not configured or cURL is unavailable');
        }

        $payload = http_build_query([
            'apikey' => $apiKey,
            'number' => $phone,
            'message' => $message,
            'sendername' => (string) env('SMS_SENDER_NAME', 'SagipAlert'),
        ]);

        $curl = curl_init((string) env('SEMAPHORE_API_URL', 'https://semaphore.co/api/v4/messages'));
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Semaphore SMS request failed: ' . ($error ?: $body ?: 'HTTP ' . $status));
        }

        $data = json_decode((string) $body, true);
        $first = is_array($data) ? ($data[0] ?? null) : null;
        return [
            'status' => 'sent',
            'provider_ref' => is_array($first) ? (string) ($first['message_id'] ?? $first['reference_id'] ?? '') : '',
        ];
    }
}
