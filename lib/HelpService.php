<?php

final class MirzaHelpService
{
    private static bool $schemaReady = false;

    private static function db(): ?PDO
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        if (!self::$schemaReady) {
            self::$schemaReady = true;
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM help")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (!in_array('buttons', $cols, true)) {
                    $pdo->exec("ALTER TABLE help ADD buttons LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
                }
                if (!in_array('sort_order', $cols, true)) {
                    $pdo->exec("ALTER TABLE help ADD sort_order INT NOT NULL DEFAULT 0");
                }
                if (!in_array('active', $cols, true)) {
                    $pdo->exec("ALTER TABLE help ADD active TINYINT(1) NOT NULL DEFAULT 1");
                }
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS help_categories (
                        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                        slug VARCHAR(120) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                        title VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                        sort_order INT NOT NULL DEFAULT 0,
                        active TINYINT(1) NOT NULL DEFAULT 1,
                        grouped TINYINT(1) NOT NULL DEFAULT 1,
                        is_system TINYINT(1) NOT NULL DEFAULT 0,
                        UNIQUE KEY uniq_slug (slug)
                    )"
                );
                $seed = $pdo->prepare(
                    "INSERT IGNORE INTO help_categories (slug, title, sort_order, active, grouped, is_system)
                     VALUES (?, ?, ?, 1, ?, 1)"
                );
                $seed->execute(['__connect__', 'آموزش‌های اتصال', 10, 1]);
                $seed->execute(['__other__', 'سایر آموزش‌ها', 20, 0]);
                $seed->execute(['__faq__', 'سوالات متداول', 30, 1]);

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

    public static function getCategories(bool $activeOnly = false): array
    {
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        $sql = $activeOnly
            ? "SELECT * FROM help_categories WHERE active = 1 ORDER BY sort_order ASC, id ASC"
            : "SELECT * FROM help_categories ORDER BY sort_order ASC, id ASC";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['id'] = intval($r['id']);
            $r['sort_order'] = intval($r['sort_order']);
            $r['active'] = !empty($r['active']);
            $r['grouped'] = !empty($r['grouped']);
            $r['is_system'] = !empty($r['is_system']);
        }
        return $rows;
    }

    public static function findCategoryById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        foreach (self::getCategories(false) as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    public static function findCategoryBySlug(string $slug): ?array
    {
        foreach (self::getCategories(false) as $c) {
            if ($c['slug'] === $slug) {
                return $c;
            }
        }
        return null;
    }

    public static function categoryLabel(array $cat, array $helpLang = []): string
    {
        $slug = (string) ($cat['slug'] ?? '');
        if ($slug === '__connect__' && !empty($helpLang['secConnect'])) {
            return (string) $helpLang['secConnect'];
        }
        if ($slug === '__other__' && !empty($helpLang['secOther'])) {
            return (string) $helpLang['secOther'];
        }
        if ($slug === '__faq__' && !empty($helpLang['secFaq'])) {
            return (string) $helpLang['secFaq'];
        }
        return (string) ($cat['title'] ?? $slug);
    }

    public static function addCustomCategory(string $title, bool $grouped = true, int $sortOrder = 25): ?array
    {
        $title = trim($title);
        if ($title === '') {
            return null;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return null;
        }
        $slug = 'cat_' . bin2hex(random_bytes(4));
        $stmt = $pdo->prepare(
            "INSERT INTO help_categories (slug, title, sort_order, active, grouped, is_system)
             VALUES (?, ?, ?, 1, ?, 0)"
        );
        $stmt->execute([$slug, $title, $sortOrder, $grouped ? 1 : 0]);
        return self::findCategoryBySlug($slug);
    }

    public static function toggleCategoryActive(int $id): ?bool
    {
        $cat = self::findCategoryById($id);
        $pdo = self::db();
        if ($cat === null || $pdo === null) {
            return null;
        }
        $newVal = !$cat['active'];
        $stmt = $pdo->prepare("UPDATE help_categories SET active = ? WHERE id = ?");
        $stmt->execute([$newVal ? 1 : 0, $id]);
        return $newVal;
    }

    public static function toggleCategoryGrouped(int $id): ?bool
    {
        $cat = self::findCategoryById($id);
        $pdo = self::db();
        if ($cat === null || $pdo === null) {
            return null;
        }
        $newVal = !$cat['grouped'];
        $stmt = $pdo->prepare("UPDATE help_categories SET grouped = ? WHERE id = ?");
        $stmt->execute([$newVal ? 1 : 0, $id]);
        return $newVal;
    }

    public static function setCategoryOrder(int $id, int $order): bool
    {
        $pdo = self::db();
        if ($id <= 0 || $pdo === null) {
            return false;
        }
        $stmt = $pdo->prepare("UPDATE help_categories SET sort_order = ? WHERE id = ?");
        $stmt->execute([$order, $id]);
        return true;
    }

    public static function deleteCustomCategory(int $id): bool
    {
        $cat = self::findCategoryById($id);
        $pdo = self::db();
        if ($cat === null || $cat['is_system'] || $pdo === null) {
            return false;
        }
        $upd = $pdo->prepare("UPDATE help SET category = '__other__' WHERE category = ?");
        $upd->execute([$cat['slug']]);
        $del = $pdo->prepare("DELETE FROM help_categories WHERE id = ? AND is_system = 0");
        $del->execute([$id]);
        return $del->rowCount() > 0;
    }

    public static function toggleItemActive(string $nameOs): ?bool
    {
        $pdo = self::db();
        if ($pdo === null) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT active FROM help WHERE name_os = ? LIMIT 1");
        $stmt->execute([$nameOs]);
        $cur = $stmt->fetchColumn();
        if ($cur === false) {
            return null;
        }
        $newVal = empty($cur);
        $upd = $pdo->prepare("UPDATE help SET active = ? WHERE name_os = ?");
        $upd->execute([$newVal ? 1 : 0, $nameOs]);
        return $newVal;
    }

    public static function setItemOrder(string $nameOs, int $order): bool
    {
        $pdo = self::db();
        if ($pdo === null) {
            return false;
        }
        $stmt = $pdo->prepare("UPDATE help SET sort_order = ? WHERE name_os = ?");
        $stmt->execute([$order, $nameOs]);
        return true;
    }

    public static function getItemsByCategory(string $slug, bool $activeOnly = true): array
    {
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        if ($slug === '__other__') {
            $cond = $activeOnly ? "AND active = 1" : "";
            $stmt = $pdo->query("SELECT * FROM help WHERE (category = '__other__' OR category = '' OR category = '0' OR category IS NULL) {$cond} ORDER BY sort_order ASC, id ASC");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $sql = $activeOnly
            ? "SELECT * FROM help WHERE category = ? AND active = 1 ORDER BY sort_order ASC, id ASC"
            : "SELECT * FROM help WHERE category = ? ORDER BY sort_order ASC, id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$slug]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function buildUserMenu(array $textbotlang, array $setting): string
    {
        $pdo = self::db();
        $rows = [];
        if ($pdo !== null) {
            $allCats = self::getCategories(false);
            $cats = array_values(array_filter($allCats, static function (array $c): bool {
                return !empty($c['active']);
            }));
            $helpLang = $textbotlang['Admin']['Help'] ?? [];
            $allItems = $pdo->query("SELECT * FROM help WHERE active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $byCat = [];
            $knownSlugs = [];
            foreach ($allCats as $c) {
                $knownSlugs[] = $c['slug'];
            }
            $otherActive = self::findCategoryBySlug('__other__');
            $otherIsActive = $otherActive ? $otherActive['active'] : true;
            foreach ($allItems as $item) {
                $cRaw = trim((string) ($item['category'] ?? ''));
                if ($cRaw === '' || $cRaw === '0') {
                    $cRaw = '__other__';
                }
                $byCat[$cRaw][] = $item;
            }
            foreach ($cats as $cat) {
                $slug = $cat['slug'];
                $items = $byCat[$slug] ?? [];
                if (count($items) === 0) {
                    continue;
                }
                if ($cat['grouped']) {
                    $rows[] = [['text' => self::categoryLabel($cat, $helpLang), 'callback_data' => 'helpctg_id_' . $cat['id']]];
                } else {
                    foreach ($items as $it) {
                        $rows[] = [['text' => (string) $it['name_os'], 'callback_data' => 'helpos_' . $it['id']]];
                    }
                }
            }
            foreach ($byCat as $cSlug => $items) {
                if (in_array($cSlug, $knownSlugs, true)) {
                    continue;
                }
                if (!$otherIsActive) {
                    continue;
                }
                foreach ($items as $it) {
                    $rows[] = [['text' => (string) $it['name_os'], 'callback_data' => 'helpos_' . $it['id']]];
                }
            }
        }
        if (($setting['linkappstatus'] ?? '0') == '1') {
            $rows[] = [['text' => $textbotlang['keyboard']['appDownloadLink'], 'callback_data' => 'linkappdownlod']];
        }
        $rows[] = [['text' => $textbotlang['users']['backbtn'], 'callback_data' => 'backuser']];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"inline_keyboard":[]}';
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
        self::db();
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
            "INSERT INTO help (name_os, Media_os, Description_os, type_Media_os, category, sort_order, active)
             VALUES (?, '', ?, '', ?, ?, 1)"
        );

        $added = 0;
        $skipped = 0;
        foreach ($items as $idx => $item) {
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
            $cat = $useCategories ? (string) ($item['category'] ?? '__other__') : '__other__';
            $insertStmt->execute([$name, $desc, $cat, ($idx + 1) * 10]);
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
