<?php

namespace SagipAlert\Core;

final class Validator
{
    public static function requiredString(mixed $value, int $maxLength = 255): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $maxLength) {
            return null;
        }
        return $value;
    }

    public static function latitude(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $latitude = (float) $value;
        return $latitude >= -90 && $latitude <= 90 ? $latitude : null;
    }

    public static function longitude(mixed $value): ?float
    {
        if (!is_numeric($value)) {
            return null;
        }
        $longitude = (float) $value;
        return $longitude >= -180 && $longitude <= 180 ? $longitude : null;
    }

    public static function mobile(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $mobile = preg_replace('/[^0-9+]/', '', trim($value));
        if ($mobile === null) {
            return null;
        }
        if (preg_match('/^09[0-9]{9}$/', $mobile) === 1) {
            return '+63' . substr($mobile, 1);
        }
        if (preg_match('/^639[0-9]{9}$/', $mobile) === 1) {
            return '+' . $mobile;
        }
        if (preg_match('/^\+639[0-9]{9}$/', $mobile) === 1) {
            return $mobile;
        }
        return null;
    }
}
