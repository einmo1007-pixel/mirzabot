<?php

final class MirzaTelegramTransport
{
    private static array $pools = [];

    public static function execute(array $handles, string $scope = 'default'): array
    {
        if (count($handles) === 0) {
            return [];
        }
        if (!function_exists('curl_multi_init')) {
            $results = [];
            foreach ($handles as $index => $handle) {
                $raw = curl_exec($handle);
                $errno = curl_errno($handle);
                $results[$index] = [
                    'raw' => $errno === 0 ? $raw : false,
                    'errno' => $errno,
                    'error' => curl_error($handle),
                ];
            }
            return $results;
        }
        $now = microtime(true);
        foreach (self::$pools as $poolKey => $entry) {
            if (!$entry->busy && ($now - $entry->born >= 10 || $now - $entry->used >= 5)) {
                unset(self::$pools[$poolKey]);
            }
        }

        $key = hash('sha256', $scope);
        $entry = self::$pools[$key] ?? null;
        if ($entry === null || $entry->busy) {
            $multi = curl_multi_init();
            if ($multi === false) {
                $results = [];
                foreach ($handles as $index => $handle) {
                    $results[$index] = [
                        'raw' => false,
                        'errno' => CURLE_FAILED_INIT,
                        'error' => 'Telegram transport initialization failed.',
                    ];
                }
                return $results;
            }
            $entry = (object) ['multi' => $multi, 'born' => $now, 'used' => $now, 'busy' => false];
            curl_multi_setopt($entry->multi, CURLMOPT_MAXCONNECTS, 8);
            if (count(self::$pools) >= 4) {
                foreach (self::$pools as $oldKey => $old) {
                    if (!$old->busy) {
                        unset(self::$pools[$oldKey]);
                        break;
                    }
                }
            }
            if (!isset(self::$pools[$key]) && count(self::$pools) < 4) {
                self::$pools[$key] = $entry;
            }
        }

        $entry->busy = true;
        $added = [];
        $results = [];
        $codes = [];
        $status = CURLM_OK;
        try {
            foreach ($handles as $index => $handle) {
                $status = curl_multi_add_handle($entry->multi, $handle);
                if ($status !== CURLM_OK) {
                    break;
                }
                $added[$index] = $handle;
            }
            if ($status === CURLM_OK) {
                do {
                    do {
                        $status = curl_multi_exec($entry->multi, $running);
                    } while ($status === CURLM_CALL_MULTI_PERFORM);
                    while ($message = curl_multi_info_read($entry->multi)) {
                        $codes[spl_object_id($message['handle'])] = $message['result'];
                    }
                    if ($status !== CURLM_OK || $running === 0) {
                        break;
                    }
                    if (curl_multi_select($entry->multi, 0.1) === -1) {
                        usleep(1000);
                    }
                } while (true);
            }
            foreach ($handles as $index => $handle) {
                $code = $codes[spl_object_id($handle)] ?? curl_errno($handle);
                if ($status !== CURLM_OK && $code === CURLE_OK) {
                    $code = CURLE_FAILED_INIT;
                }
                $results[$index] = [
                    'raw' => $code === CURLE_OK ? curl_multi_getcontent($handle) : false,
                    'errno' => $code,
                    'error' => $status !== CURLM_OK ? 'Telegram transport initialization failed.' : curl_error($handle),
                ];
            }
            return $results;
        } finally {
            foreach ($added as $handle) {
                curl_multi_remove_handle($entry->multi, $handle);
            }
            $entry->busy = false;
            $entry->used = microtime(true);
            if ($status !== CURLM_OK && (self::$pools[$key] ?? null) === $entry) {
                unset(self::$pools[$key]);
            }
        }
    }
}
