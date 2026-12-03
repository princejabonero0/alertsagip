<?php

namespace SagipAlert\Services;

final class RealtimePublisher
{
    public static function publishLocation(int $incidentId, array $location): void
    {
        self::publish('/publish/location', ['incidentId' => $incidentId, 'location' => $location]);
    }

    public static function publishStatus(int $incidentId, array $status): void
    {
        self::publish('/publish/status', ['incidentId' => $incidentId, 'status' => $status]);
    }

    private static function publish(string $path, array $payload): void
    {
        if ((string) env('WEBSOCKET_ENABLED', 'false') !== 'true' || !function_exists('curl_init')) {
            return;
        }

        $secret = (string) env('REALTIME_PUBLISH_SECRET', env('APP_KEY', ''));
        $baseUrl = rtrim((string) env('WEBSOCKET_URL', 'http://127.0.0.1:9090'), '/');
        $curl = curl_init($baseUrl . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Realtime-Secret: ' . $secret],
        ]);
        curl_exec($curl);
        curl_close($curl);
    }
}
