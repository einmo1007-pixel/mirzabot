<?php

final class MirzaAutoDiscountService
{
    private static function filePath(): string
    {
        $dir = dirname(__DIR__) . '/storage/private';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return '';
        }
        return $dir . '/auto_discounts.json';
    }

    public static function all(): array
    {
        $file = self::filePath();
        if ($file === '' || !is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? array_values($decoded) : [];
    }

    private static function mutate(callable $mutator): void
    {
        $file = self::filePath();
        if ($file === '') {
            return;
        }
        $fh = @fopen($file, 'c+');
        if ($fh === false) {
            return;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($fh);
            $data = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
            if (!is_array($data)) {
                $data = [];
            }
            $data = array_values($mutator(array_values($data)));
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($data, JSON_UNESCAPED_UNICODE));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    public static function create(array $rule): array
    {
        $percent = max(1, min(99, intval($rule['percent'] ?? 0)));
        $days = self::normalizeDays($rule['days'] ?? []);
        $entry = [
            'id' => bin2hex(random_bytes(4)),
            'name' => trim((string) ($rule['name'] ?? '')),
            'percent' => $percent,
            'agent' => trim((string) ($rule['agent'] ?? 'allusers')) ?: 'allusers',
            'panel' => trim((string) ($rule['panel'] ?? 'all')) ?: 'all',
            'product' => trim((string) ($rule['product'] ?? 'all')) ?: 'all',
            'min_price' => max(0, intval($rule['min_price'] ?? 0)),
            'days' => $days,
            'expires_at' => max(0, intval($rule['expires_at'] ?? 0)),
            'active' => !isset($rule['active']) || (bool) $rule['active'],
            'created_at' => time(),
        ];
        self::mutate(static function (array $rules) use ($entry): array {
            $rules[] = $entry;
            return $rules;
        });
        return $entry;
    }

    public static function normalizeDays($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $clean = [];
        foreach ($raw as $d) {
            $n = intval($d);
            if ($n >= 0 && $n <= 6 && !in_array($n, $clean, true)) {
                $clean[] = $n;
            }
        }
        sort($clean);
        return $clean;
    }

    public static function formatDays(array $days, array $labels, string $allLabel = 'All days'): string
    {
        $days = self::normalizeDays($days);
        if (count($days) === 0 || count($days) === 7) {
            return $allLabel;
        }
        $names = [];
        foreach ($days as $d) {
            $names[] = (string) ($labels[(string) $d] ?? $labels[$d] ?? (string) $d);
        }
        return implode('، ', $names);
    }

    public static function toggle(string $id): ?bool
    {
        $newState = null;
        self::mutate(static function (array $rules) use ($id, &$newState): array {
            foreach ($rules as &$r) {
                if ((string) ($r['id'] ?? '') === $id) {
                    $r['active'] = empty($r['active']);
                    $newState = (bool) $r['active'];
                    break;
                }
            }
            return $rules;
        });
        return $newState;
    }

    public static function delete(string $id): bool
    {
        $deleted = false;
        self::mutate(static function (array $rules) use ($id, &$deleted): array {
            $filtered = [];
            foreach ($rules as $r) {
                if ((string) ($r['id'] ?? '') === $id) {
                    $deleted = true;
                    continue;
                }
                $filtered[] = $r;
            }
            return $filtered;
        });
        return $deleted;
    }

    public static function findBest(string $agent, string $panel, string $product, int $price, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $best = null;
        foreach (self::all() as $rule) {
            if (empty($rule['active'])) {
                continue;
            }
            $exp = intval($rule['expires_at'] ?? 0);
            if ($exp > 0 && $now >= $exp) {
                continue;
            }
            $rAgent = (string) ($rule['agent'] ?? 'allusers');
            if ($rAgent !== 'allusers' && $rAgent !== 'all' && $rAgent !== $agent) {
                continue;
            }
            $rPanel = (string) ($rule['panel'] ?? 'all');
            if ($rPanel !== 'all' && $rPanel !== '/all' && $rPanel !== $panel) {
                continue;
            }
            $rProduct = (string) ($rule['product'] ?? 'all');
            if ($rProduct !== 'all' && $rProduct !== $product) {
                continue;
            }
            $rDays = self::normalizeDays($rule['days'] ?? []);
            if (count($rDays) > 0 && !in_array((int) date('w', $now), $rDays, true)) {
                continue;
            }
            if ($price < intval($rule['min_price'] ?? 0)) {
                continue;
            }
            $pct = intval($rule['percent'] ?? 0);
            if ($pct <= 0 || $pct >= 100) {
                continue;
            }
            if ($best === null || $pct > intval($best['percent'])) {
                $best = $rule;
            }
        }
        return $best;
    }

    public static function applyDiscount(int $price, int $percent): int
    {
        if ($price <= 0 || $percent <= 0 || $percent >= 100) {
            return $price;
        }
        return max(0, (int) round($price - ($price * $percent / 100)));
    }
}
