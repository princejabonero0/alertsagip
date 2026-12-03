<?php

namespace SagipAlert\Core;

use RuntimeException;

final class Security
{
    public static function phoneHash(string $phone): string
    {
        $key = (string) env('APP_KEY', '');
        if ($key === '') {
            throw new RuntimeException('APP_KEY is not configured');
        }
        return hash_hmac('sha256', preg_replace('/[^0-9]/', '', $phone) ?? '', $key);
    }

    public static function opaqueHash(string $value): string
    {
        return hash('sha256', $value);
    }

    public static function passwordResetToken(): array
    {
        $raw = bin2hex(random_bytes(32));
        return [$raw, self::opaqueHash($raw)];
    }

    public static function refreshToken(): array
    {
        $raw = bin2hex(random_bytes(48));
        return [$raw, self::opaqueHash($raw)];
    }
}
