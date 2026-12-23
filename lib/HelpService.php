<?php

final class MirzaHelpService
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
                "CREATE TABLE IF NOT EXISTS help_buttons (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    help_id INT UNSIGNED NOT NULL,
                    btn_text VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                    btn_url VARCHAR(2048) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                    INDEX idx_help_id (help_id)
                )"
            );
            $legacy = dirname(__DIR__) . '/storage/private/help_buttons.json';
            if (is_file($legacy)) {
                $raw = @file_get_contents($legacy);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && count($decoded) > 0) {
                    $ins = $pdo->prepare(
                        "INSERT INTO help_buttons (help_id, btn_text, btn_url, sort_order)
                         VALUES (?, ?, ?, ?)"
                    );
                    foreach ($decoded as $hid => $rows) {
                        $helpId = intval($hid);
                        if ($helpId <= 0 || !is_array($rows)) {
                            continue;
                        }
                        foreach (array_values($rows) as $ord => $row) {
                            if (!is_array($row)) {
                                continue;
                            }
                            $txt = trim((string) ($row['text'] ?? ''));
                            $url = trim((string) ($row['url'] ?? ''));
                            if ($txt !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                                $ins->execute([$helpId, $txt, $url, $ord]);
                            }
                        }
                    }
                }
                @unlink($legacy);
            }
        }
        return $pdo;
    }

    public static function getButtons(int $helpId): array
    {
        if ($helpId <= 0) {
            return [];
        }
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT id, btn_text, btn_url FROM help_buttons WHERE help_id = ? ORDER BY sort_order ASC, id ASC LIMIT 10");
        $stmt->execute([$helpId]);
        $valid = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $text = trim((string) ($row['btn_text'] ?? ''));
            $url = trim((string) ($row['btn_url'] ?? ''));
            if ($text !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                $valid[] = ['id' => intval($row['id']), 'text' => $text, 'url' => $url];
            }
        }
        return $valid;
    }

    public static function addButton(int $helpId, string $text, string $url): bool
    {
        $text = trim($text);
        $url = trim($url);
        if ($helpId <= 0 || $text === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return false;
        }
        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM help_buttons WHERE help_id = ?");
        $cntStmt->execute([$helpId]);
        $count = (int) $cntStmt->fetchColumn();
        if ($count >= 10) {
            return false;
        }
        $stmt = $pdo->prepare("INSERT INTO help_buttons (help_id, btn_text, btn_url, sort_order) VALUES (?, ?, ?, ?)");
        $stmt->execute([$helpId, $text, $url, $count]);
        return true;
    }

    public static function removeButton(int $helpId, int $index): bool
    {
        if ($helpId <= 0 || $index < 0) {
            return false;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return false;
        }
        $buttons = self::getButtons($helpId);
        if (!isset($buttons[$index]['id'])) {
            return false;
        }
        $stmt = $pdo->prepare("DELETE FROM help_buttons WHERE id = ? AND help_id = ?");
        $stmt->execute([intval($buttons[$index]['id']), $helpId]);
        return $stmt->rowCount() > 0;
    }

    public static function importDefaults(PDO $pdo, bool $useCategories = false): array
    {
        $file = __DIR__ . '/default_help.json';
        if (!is_file($file)) {
            return ['added' => 0, 'skipped' => 0];
        }
        $raw = @file_get_contents($file);
        $items = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($items)) {
            return ['added' => 0, 'skipped' => 0];
        }

        $checkStmt = $pdo->prepare("SELECT id FROM help WHERE name_os = ? LIMIT 1");
        $insertStmt = $pdo->prepare(
            "INSERT INTO help (name_os, Media_os, Description_os, type_Media_os, category)
             VALUES (?, '', ?, '', ?)"
        );

        $added = 0;
        $skipped = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name_os'] ?? ''));
            $desc = (string) ($item['description'] ?? '');
            if ($name === '') {
                continue;
            }
            $checkStmt->execute([$name]);
            $existingId = $checkStmt->fetchColumn();
            if ($existingId !== false) {
                $skipped++;
                continue;
            }
            $cat = $useCategories ? (string) ($item['category'] ?? '0') : '0';
            $insertStmt->execute([$name, $desc, $cat]);
            $newId = (int) $pdo->lastInsertId();
            if ($newId > 0 && !empty($item['buttons']) && is_array($item['buttons'])) {
                foreach ($item['buttons'] as $btn) {
                    if (is_array($btn)) {
                        self::addButton($newId, (string) ($btn['text'] ?? ''), (string) ($btn['url'] ?? ''));
                    }
                }
            }
            $added++;
        }
        return ['added' => $added, 'skipped' => $skipped];
    }
}
