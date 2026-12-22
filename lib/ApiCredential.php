<?php

final class MirzaApiCredential
{
    private static function path(): string
    {
        return dirname(__DIR__) . '/storage/private/api-token';
    }

    public static function read(): string
    {
        $path = self::path();
        if (is_file($path)) {
            return trim((string) file_get_contents($path));
        }
        $legacy = dirname(__DIR__) . '/api/hash.txt';
        if (is_file($legacy)) {
            return trim((string) file_get_contents($legacy));
        }
        return '';
    }

    public static function write(string $token): void
    {
        $dir = dirname(self::path());
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create private credential directory');
        }
        @chmod($dir, 0700);
        $oldMask = umask(0077);
        $tmp = null;
        try {
            $tmp = tempnam($dir, '.token-');
            if (
                $tmp === false
                || file_put_contents($tmp, trim($token), LOCK_EX) === false
                || !rename($tmp, self::path())
            ) {
                throw new RuntimeException('Cannot store API credential');
            }
            @chmod(self::path(), 0600);
        } finally {
            umask($oldMask);
            if (is_string($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
        $legacy = dirname(__DIR__) . '/api/hash.txt';
        if (is_file($legacy)) {
            @unlink($legacy);
        }
    }

    public static function redactHeaders($headers): array
    {
        return is_array($headers) ? self::redactAuditFields($headers) : [];
    }

    public static function redactAuditFields(array $fields): array
    {
        $sensitive = [
            'authorization',
            'cookie',
            'token',
            'bot_token',
            'api_token',
            'x_api_key',
            'api_key',
            'apikey',
            'dl_token',
            'secret',
            'secret_code',
            'client_secret',
            'password',
            'password_panel',
            'passwd',
            'api_password',
            'initdata',
            'init_data',
            'initdataunsafe',
            'tgwebappdata',
            'x_cron_token',
            'x_cron_task_token',
        ];
        foreach ($fields as $name => $value) {
            $key = str_replace('-', '_', strtolower((string) $name));
            if (in_array($key, $sensitive, true)) {
                $fields[$name] = '[redacted]';
            } elseif (is_array($value)) {
                $fields[$name] = self::redactAuditFields($value);
            }
        }
        return $fields;
    }
}
