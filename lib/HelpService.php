<?php

final class MirzaHelpService
{
    private static bool $columnReady = false;

    private static function db(): ?PDO
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        if (!self::$columnReady) {
            self::$columnReady = true;
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM help")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (!in_array('buttons', $cols, true)) {
                    $pdo->exec("ALTER TABLE help ADD buttons LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
                }
                $legacyTbl = $pdo->query("SHOW TABLES LIKE 'help_buttons'")->fetchColumn();
                if ($legacyTbl !== false) {
                    $legacyRows = $pdo->query("SELECT help_id, btn_text, btn_url FROM help_buttons ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    $grouped = [];
                    foreach ($legacyRows as $lr) {
                        $hid = intval($lr['help_id'] ?? 0);
                        $txt = trim((string) ($lr['btn_text'] ?? ''));
                        $url = trim((string) ($lr['btn_url'] ?? ''));
                        if ($hid > 0 && $txt !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                            $grouped[$hid][] = ['text' => $txt, 'url' => $url];
                        }
                    }
                    $upd = $pdo->prepare("UPDATE help SET buttons = ? WHERE id = ?");
                    foreach ($grouped as $hid => $list) {
                        $upd->execute([json_encode(array_slice($list, 0, 10), JSON_UNESCAPED_UNICODE), $hid]);
                    }
                    $pdo->exec("DROP TABLE IF EXISTS help_buttons");
                }
            } catch (Throwable $e) {
            }
            $legacy = dirname(__DIR__) . '/storage/private/help_buttons.json';
            if (is_file($legacy)) {
                $raw = @file_get_contents($legacy);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && count($decoded) > 0) {
                    $upd = $pdo->prepare("UPDATE help SET buttons = ? WHERE id = ?");
                    foreach ($decoded as $hid => $rows) {
                        $helpId = intval($hid);
                        if ($helpId <= 0 || !is_array($rows)) {
                            continue;
                        }
                        $clean = [];
                        foreach ($rows as $row) {
                            if (!is_array($row)) {
                                continue;
                            }
                            $txt = trim((string) ($row['text'] ?? ''));
                            $url = trim((string) ($row['url'] ?? ''));
                            if ($txt !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                                $clean[] = ['text' => $txt, 'url' => $url];
                            }
                        }
                        if (count($clean) > 0) {
                            $upd->execute([json_encode(array_slice($clean, 0, 10), JSON_UNESCAPED_UNICODE), $helpId]);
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
        $stmt = $pdo->prepare("SELECT buttons FROM help WHERE id = ? LIMIT 1");
        $stmt->execute([$helpId]);
        $raw = $stmt->fetchColumn();
        $rows = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if (!is_array($rows)) {
            return [];
        }
        $valid = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $text = trim((string) ($row['text'] ?? ''));
            $url = trim((string) ($row['url'] ?? ''));
            if ($text !== '' && filter_var($url, FILTER_VALIDATE_URL)) {
                $valid[] = ['text' => $text, 'url' => $url];
            }
        }
        return array_slice($valid, 0, 10);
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
        $buttons = self::getButtons($helpId);
        if (count($buttons) >= 10) {
            return false;
        }
        $buttons[] = ['text' => $text, 'url' => $url];
        $stmt = $pdo->prepare("UPDATE help SET buttons = ? WHERE id = ?");
        $stmt->execute([json_encode($buttons, JSON_UNESCAPED_UNICODE), $helpId]);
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
        if (!isset($buttons[$index])) {
            return false;
        }
        array_splice($buttons, $index, 1);
        $val = count($buttons) > 0 ? json_encode($buttons, JSON_UNESCAPED_UNICODE) : null;
        $stmt = $pdo->prepare("UPDATE help SET buttons = ? WHERE id = ?");
        $stmt->execute([$val, $helpId]);
        return true;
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
