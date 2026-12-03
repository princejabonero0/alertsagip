<?php

namespace SagipAlert\Services;

use RuntimeException;

final class TwilioSmsProvider implements SmsProvider
{
    public function send(string $phone, string $message): array
    {
        $accountSid = (string) env('TWILIO_ACCOUNT_SID', '');
        $authToken = (string) env('TWILIO_AUTH_TOKEN', '');
        $from = (string) env('TWILIO_FROM_NUMBER', '');
        if ($accountSid === '' || $authToken === '' || $from === '' || !function_exists('curl_init')) {
            throw new RuntimeException('Twilio SMS is not configured or cURL is unavailable');
        }

        $curl = curl_init("https://api.twilio.com/2010-04-01/Accounts/{$accountSid}/Messages.json");
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['To' => $phone, 'From' => $from, 'Body' => $message]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD => $accountSid . ':' . $authToken,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if ($body === false || $status < 200 || $status >= 300) {
            throw new RuntimeException('Twilio SMS request failed: ' . ($error ?: $body ?: 'HTTP ' . $status));
        }

        $data = json_decode((string) $body, true);
        return ['status' => 'sent', 'provider_ref' => (string) ($data['sid'] ?? '')];
    }
}
