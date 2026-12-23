<?php

final class MirzaAutoDiscountService
{
    private static bool $tableReady = false;

    private static function db(): ?PDO
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        if (!self::$tableReady) {
            self::$tableReady = true;
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS auto_discounts (
                    id VARCHAR(32) PRIMARY KEY,
                    name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                    percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    agent VARCHAR(64) NOT NULL DEFAULT 'allusers',
                    panel VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
                    product VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'all',
                    min_price BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    days VARCHAR(64) NOT NULL DEFAULT '[]',
                    expires_at INT UNSIGNED NOT NULL DEFAULT 0,
                    active TINYINT(1) NOT NULL DEFAULT 1,
                    created_at INT UNSIGNED NOT NULL DEFAULT 0
                )"
            );
            $legacy = dirname(__DIR__) . '/storage/private/auto_discounts.json';
            if (is_file($legacy)) {
                $raw = @file_get_contents($legacy);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && count($decoded) > 0) {
                    $ins = $pdo->prepare(
                        "INSERT IGNORE INTO auto_discounts
                         (id, name, percent, agent, panel, product, min_price, days, expires_at, active, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    );
                    foreach ($decoded as $entry) {
                        if (!is_array($entry) || empty($entry['id'])) {
                            continue;
                        }
                        $ins->execute([
                            substr((string) $entry['id'], 0, 32),
                            (string) ($entry['name'] ?? ''),
                            max(1, min(99, intval($entry['percent'] ?? 10))),
                            (string) ($entry['agent'] ?? 'allusers'),
                            (string) ($entry['panel'] ?? 'all'),
                            (string) ($entry['product'] ?? 'all'),
                            max(0, intval($entry['min_price'] ?? 0)),
                            json_encode(self::normalizeDays($entry['days'] ?? [])),
                            max(0, intval($entry['expires_at'] ?? 0)),
                            !empty($entry['active']) ? 1 : 0,
                            max(0, intval($entry['created_at'] ?? time())),
                        ]);
                    }
                }
                @unlink($legacy);
            }
        }
        return $pdo;
    }

    public static function all(): array
    {
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        $rows = $pdo->query("SELECT * FROM auto_discounts ORDER BY created_at DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $days = json_decode((string) ($r['days'] ?? '[]'), true);
            $r['days'] = is_array($days) ? self::normalizeDays($days) : [];
            $r['percent'] = intval($r['percent'] ?? 0);
            $r['min_price'] = intval($r['min_price'] ?? 0);
            $r['expires_at'] = intval($r['expires_at'] ?? 0);
            $r['active'] = !empty($r['active']);
            $r['created_at'] = intval($r['created_at'] ?? 0);
        }
        return $rows;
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
        $pdo = self::db();
        if ($pdo !== null) {
            $stmt = $pdo->prepare(
                "INSERT INTO auto_discounts
                 (id, name, percent, agent, panel, product, min_price, days, expires_at, active, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $entry['id'],
                $entry['name'],
                $entry['percent'],
                $entry['agent'],
                $entry['panel'],
                $entry['product'],
                $entry['min_price'],
                json_encode($entry['days']),
                $entry['expires_at'],
                $entry['active'] ? 1 : 0,
                $entry['created_at'],
            ]);
        }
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
        $pdo = self::db();
        if ($pdo === null) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT active FROM auto_discounts WHERE id = ? LIMIT 1");
        $stmt->execute([$id]);
        $cur = $stmt->fetchColumn();
        if ($cur === false) {
            return null;
        }
        $newState = empty($cur);
        $upd = $pdo->prepare("UPDATE auto_discounts SET active = ? WHERE id = ?");
        $upd->execute([$newState ? 1 : 0, $id]);
        return $newState;
    }

    public static function delete(string $id): bool
    {
        $pdo = self::db();
        if ($pdo === null) {
            return false;
        }
        $stmt = $pdo->prepare("DELETE FROM auto_discounts WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->rowCount() > 0;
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
