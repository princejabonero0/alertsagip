<?php

namespace SagipAlert\Core;

final class RoomSecurity
{
    public static function token(int $incidentId): string
    {
        return hash_hmac('sha256', (string) $incidentId, (string) env('APP_KEY', ''));
    }
}
