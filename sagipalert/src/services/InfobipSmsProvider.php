<?php

namespace SagipAlert\Services;

use RuntimeException;

final class InfobipSmsProvider implements SmsProvider
{
    public function send(string $phone, string $message): array
    {
        $baseUrl = rtrim((string) env('INFOBIP_BASE_URL', ''), '/');
        $apiKey = (string) env('INFOBIP_API_KEY', '');
        $from = (string) env('INFOBIP_FROM_NAME', 'SagipAlert');
        if ($baseUrl === '' || $apiKey === '' || !function_exists('curl_init')) {
            throw new RuntimeException('Infobip SMS is not configured or cURL is unavailable');
        }

        $payload = json_encode([
            'messages' => [[
                'from' => $from,
                'destinations' => [['to' => ltrim($phone, '+')]],
                'text' => $message,
            ]],
        ], JSON_UNESCAPED_UNICODE);

        $curl = curl_init($baseUrl . '/sms/2/text/advanced');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: App ' . $apiKey],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Infobip SMS request failed: ' . ($error ?: $body ?: 'HTTP ' . $status));
        }

        $data = json_decode((string) $body, true);
        $messageId = $data['messages'][0]['messageId'] ?? '';
        return ['status' => 'sent', 'provider_ref' => (string) $messageId];
    }
}
