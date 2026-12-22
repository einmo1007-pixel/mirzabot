<?php

final class MirzaHelpService
{
    private static function privateDir(): string
    {
        $dir = dirname(__DIR__) . '/storage/private';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return '';
        }
        return $dir;
    }

    private static function buttonsFile(): string
    {
        $dir = self::privateDir();
        return $dir !== '' ? $dir . '/help_buttons.json' : '';
    }

    private static function readAll(): array
    {
        $file = self::buttonsFile();
        if ($file === '' || !is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    private static function mutate(callable $mutator): void
    {
        $file = self::buttonsFile();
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
            $data = $mutator($data);
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($data, JSON_UNESCAPED_UNICODE));
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
    }

    public static function getButtons(int $helpId): array
    {
        $all = self::readAll();
        $rows = $all[(string) $helpId] ?? [];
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
        return $valid;
    }

    public static function addButton(int $helpId, string $text, string $url): bool
    {
        $text = trim($text);
        $url = trim($url);
        if ($helpId <= 0 || $text === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        self::mutate(static function (array $all) use ($helpId, $text, $url): array {
            $k = (string) $helpId;
            $list = is_array($all[$k] ?? null) ? $all[$k] : [];
            $list[] = ['text' => $text, 'url' => $url];
            $all[$k] = array_slice($list, 0, 10);
            return $all;
        });
        return true;
    }

    public static function removeButton(int $helpId, int $index): bool
    {
        $removed = false;
        self::mutate(static function (array $all) use ($helpId, $index, &$removed): array {
            $k = (string) $helpId;
            if (!isset($all[$k][$index])) {
                return $all;
            }
            array_splice($all[$k], $index, 1);
            if (count($all[$k]) === 0) {
                unset($all[$k]);
            }
            $removed = true;
            return $all;
        });
        return $removed;
    }

    public static function importDefaults(PDO $pdo, bool $useCategories = false): array
    {
        $file = dirname(__DIR__) . '/default_help.json';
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
