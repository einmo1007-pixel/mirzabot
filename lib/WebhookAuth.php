<?php

final class MirzaWebhookAuth
{
    public static function validHeader(string $expected): bool
    {
        if ($expected === '') {
            return false;
        }
        $provided = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
        return is_string($provided) && $provided !== '' && hash_equals($expected, $provided);
    }

    public static function validQuery(string $expected): bool
    {
        if ($expected === '') {
            return false;
        }
        $provided = $_GET['secret'] ?? '';
        return is_string($provided) && $provided !== '' && hash_equals($expected, $provided);
    }

    public static function valid(string $expected): bool
    {
        if ($expected === '') {
            return false;
        }
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        if ($method !== '' && strtoupper($method) !== 'POST') {
            return false;
        }
        return self::validHeader($expected) || self::validQuery($expected);
    }
}
