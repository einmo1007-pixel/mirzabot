<?php

final class MirzaTicketService
{
    public const STATUS_KEYS = [
        'Unseen' => 'statusUnseen',
        'Customerresponse' => 'statusCustomer',
        'Pending' => 'statusPending',
        'Answered' => 'statusAnswered',
        'close' => 'statusClose',
    ];

    public const REACTIONS = ['👍', '✅', '❤️', '👀'];

    private static bool $columnsReady = false;

    private static function db(): ?PDO
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        if (!self::$columnsReady) {
            self::$columnsReady = true;
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM support_message")->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if (!in_array('subject', $cols, true)) {
                    $pdo->exec("ALTER TABLE support_message ADD subject VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
                }
                if (!in_array('media', $cols, true)) {
                    $pdo->exec("ALTER TABLE support_message ADD media LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
                }
                if (!in_array('reactions', $cols, true)) {
                    $pdo->exec("ALTER TABLE support_message ADD reactions VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
                }
                $legacyTbl = $pdo->query("SHOW TABLES LIKE 'ticket_meta'")->fetchColumn();
                if ($legacyTbl !== false) {
                    $legacyRows = $pdo->query("SELECT tracking, subject, media, reactions FROM ticket_meta")->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    $upd = $pdo->prepare("UPDATE support_message SET subject = ?, media = ?, reactions = ? WHERE Tracking = ?");
                    foreach ($legacyRows as $lr) {
                        $upd->execute([$lr['subject'] ?? '', $lr['media'] ?? '[]', $lr['reactions'] ?? '[]', $lr['tracking']]);
                    }
                    $pdo->exec("DROP TABLE IF EXISTS ticket_meta");
                }
            } catch (Throwable $e) {
            }
            $legacy = dirname(__DIR__) . '/storage/private/ticket_meta.json';
            if (is_file($legacy)) {
                $raw = @file_get_contents($legacy);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && count($decoded) > 0) {
                    $upd = $pdo->prepare("UPDATE support_message SET subject = ?, media = ?, reactions = ? WHERE Tracking = ?");
                    foreach ($decoded as $tk => $entry) {
                        $cleanTk = self::cleanTracking((string) $tk);
                        if ($cleanTk === '' || !is_array($entry)) {
                            continue;
                        }
                        $upd->execute([
                            (string) ($entry['subject'] ?? ''),
                            json_encode(is_array($entry['media'] ?? null) ? $entry['media'] : [], JSON_UNESCAPED_UNICODE),
                            json_encode(is_array($entry['reactions'] ?? null) ? $entry['reactions'] : [], JSON_UNESCAPED_UNICODE),
                            $cleanTk,
                        ]);
                    }
                }
                @unlink($legacy);
            }
        }
        return $pdo;
    }

    public static function cleanTracking(string $tracking): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '', $tracking) ?? '';
    }

    public static function newTracking(): string
    {
        return bin2hex(random_bytes(4));
    }

    public static function statusLabel(string $status, array $tkLang = []): string
    {
        $key = self::STATUS_KEYS[$status] ?? '';
        if ($key !== '' && isset($tkLang[$key])) {
            return (string) $tkLang[$key];
        }
        return '⚪ ' . $status;
    }

    public static function statusIcon(string $status): string
    {
        return match ($status) {
            'close' => '🔒',
            'Answered' => '✅',
            'Pending' => '⏳',
            'Customerresponse' => '🔵',
            default => '🟢',
        };
    }

    public static function isClosed(string $status): bool
    {
        return strtolower($status) === 'close';
    }

    public static function getMeta(string $tracking): array
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return ['subject' => '', 'media' => [], 'reactions' => []];
        }
        $pdo = self::db();
        if ($pdo === null) {
            return ['subject' => '', 'media' => [], 'reactions' => []];
        }
        $stmt = $pdo->prepare("SELECT subject, media, reactions FROM support_message WHERE Tracking = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([$tracking]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['subject' => '', 'media' => [], 'reactions' => []];
        }
        $media = json_decode((string) ($row['media'] ?? '[]'), true);
        $reactions = json_decode((string) ($row['reactions'] ?? '[]'), true);
        return [
            'subject' => (string) ($row['subject'] ?? ''),
            'media' => is_array($media) ? $media : [],
            'reactions' => is_array($reactions) ? $reactions : [],
        ];
    }

    public static function setSubject(string $tracking, string $subject): void
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return;
        }
        $subject = trim($subject);
        if (function_exists('mb_substr')) {
            $subject = mb_substr($subject, 0, 120, 'UTF-8');
        } else {
            $subject = substr($subject, 0, 120);
        }
        $stmt = $pdo->prepare("UPDATE support_message SET subject = ? WHERE Tracking = ?");
        $stmt->execute([$subject, $tracking]);
    }

    public static function appendMedia(string $tracking, array $mediaItems): void
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '' || count($mediaItems) === 0) {
            return;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return;
        }
        $meta = self::getMeta($tracking);
        $existing = $meta['media'];
        foreach ($mediaItems as $item) {
            if (!is_array($item) || empty($item['type']) || empty($item['file_id'])) {
                continue;
            }
            $existing[] = [
                'type' => $item['type'] === 'video' ? 'video' : 'photo',
                'file_id' => (string) $item['file_id'],
                'ts' => time(),
            ];
        }
        $mediaJson = json_encode(array_slice($existing, -20), JSON_UNESCAPED_UNICODE);
        $stmt = $pdo->prepare("UPDATE support_message SET media = ? WHERE Tracking = ?");
        $stmt->execute([$mediaJson, $tracking]);
    }

    public static function toggleReaction(string $tracking, string $emoji): array
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '' || !in_array($emoji, self::REACTIONS, true)) {
            return [];
        }
        $pdo = self::db();
        if ($pdo === null) {
            return [];
        }
        $meta = self::getMeta($tracking);
        $reactions = $meta['reactions'];
        if (in_array($emoji, $reactions, true)) {
            $reactions = array_values(array_diff($reactions, [$emoji]));
        } else {
            $reactions[] = $emoji;
        }
        $reactJson = json_encode($reactions, JSON_UNESCAPED_UNICODE);
        $stmt = $pdo->prepare("UPDATE support_message SET reactions = ? WHERE Tracking = ?");
        $stmt->execute([$reactJson, $tracking]);
        return $reactions;
    }

    public static function deleteMeta(string $tracking): void
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return;
        }
        $pdo = self::db();
        if ($pdo === null) {
            return;
        }
        $stmt = $pdo->prepare("UPDATE support_message SET subject = NULL, media = NULL, reactions = NULL WHERE Tracking = ?");
        $stmt->execute([$tracking]);
    }

    public static function create(PDO $pdo, array $data): string
    {
        $tracking = self::cleanTracking((string) ($data['tracking'] ?? '')) ?: self::newTracking();
        $idsupport = (string) ($data['idsupport'] ?? '');
        $iduser = (string) ($data['iduser'] ?? '');
        $department = (string) ($data['name_departman'] ?? '');
        $text = (string) ($data['text'] ?? '');
        $result = (string) ($data['result'] ?? '');
        $status = (string) ($data['status'] ?? 'Unseen');
        $time = date('Y/m/d H:i:s');

        $stmt = $pdo->prepare(
            "INSERT INTO support_message (Tracking, idsupport, iduser, name_departman, text, result, time, status)
             VALUES (:Tracking, :idsupport, :iduser, :name_departman, :text, :result, :time, :status)"
        );
        $stmt->execute([
            ':Tracking' => $tracking,
            ':idsupport' => $idsupport,
            ':iduser' => $iduser,
            ':name_departman' => $department,
            ':text' => $text,
            ':result' => $result,
            ':time' => $time,
            ':status' => $status,
        ]);

        if (!empty($data['subject'])) {
            self::setSubject($tracking, (string) $data['subject']);
        }
        if (!empty($data['media']) && is_array($data['media'])) {
            self::appendMedia($tracking, $data['media']);
        }
        return $tracking;
    }

    public static function addReply(PDO $pdo, string $tracking, string $senderRole, string $message, array $mediaItems = []): ?array
    {
        $tracking = self::cleanTracking($tracking);
        $head = self::findThreadHead($pdo, $tracking);
        if (!$head) {
            return null;
        }
        $time = date('Y/m/d H:i:s');
        if ($senderRole === 'admin') {
            $stmt = $pdo->prepare(
                "INSERT INTO support_message (Tracking, idsupport, iduser, name_departman, text, result, time, status)
                 VALUES (:Tracking, :idsupport, :iduser, :name_departman, '', :result, :time, 'Answered')"
            );
            $stmt->execute([
                ':Tracking' => $tracking,
                ':idsupport' => $head['idsupport'],
                ':iduser' => $head['iduser'],
                ':name_departman' => $head['name_departman'],
                ':result' => $message,
                ':time' => $time,
            ]);
            self::setStatus($pdo, $tracking, 'Answered');
        } else {
            $stmt = $pdo->prepare(
                "INSERT INTO support_message (Tracking, idsupport, iduser, name_departman, text, result, time, status)
                 VALUES (:Tracking, :idsupport, :iduser, :name_departman, :text, '', :time, 'Customerresponse')"
            );
            $stmt->execute([
                ':Tracking' => $tracking,
                ':idsupport' => $head['idsupport'],
                ':iduser' => $head['iduser'],
                ':name_departman' => $head['name_departman'],
                ':text' => $message,
                ':time' => $time,
            ]);
            self::setStatus($pdo, $tracking, 'Customerresponse');
        }
        if (count($mediaItems) > 0) {
            self::appendMedia($tracking, $mediaItems);
        }
        return $head;
    }

    public static function findThreadHead(PDO $pdo, string $tracking): ?array
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM support_message WHERE Tracking = ? ORDER BY id ASC LIMIT 1");
        $stmt->execute([$tracking]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function getThread(PDO $pdo, string $tracking): array
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return [];
        }
        $stmt = $pdo->prepare("SELECT * FROM support_message WHERE Tracking = ? ORDER BY id ASC");
        $stmt->execute([$tracking]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function setStatus(PDO $pdo, string $tracking, string $status): bool
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '' || !array_key_exists($status, self::STATUS_KEYS)) {
            return false;
        }
        $stmt = $pdo->prepare("UPDATE support_message SET status = ? WHERE Tracking = ?");
        $stmt->execute([$status, $tracking]);
        return $stmt->rowCount() > 0;
    }

    public static function deleteThread(PDO $pdo, string $tracking): int
    {
        $tracking = self::cleanTracking($tracking);
        if ($tracking === '') {
            return 0;
        }
        $stmt = $pdo->prepare("DELETE FROM support_message WHERE Tracking = ?");
        $stmt->execute([$tracking]);
        self::deleteMeta($tracking);
        return $stmt->rowCount();
    }

    public static function listByUser(PDO $pdo, string $userId, int $page = 1, int $perPage = 8): array
    {
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $countStmt = $pdo->prepare("SELECT COUNT(DISTINCT Tracking) FROM support_message WHERE iduser = ?");
        $countStmt->execute([$userId]);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT s.Tracking, s.name_departman, s.status, s.time, s.text, s.iduser, s.idsupport
             FROM support_message s
             INNER JOIN (
                 SELECT Tracking, MAX(id) AS max_id
                 FROM support_message
                 WHERE iduser = ?
                 GROUP BY Tracking
             ) latest ON s.id = latest.max_id
             ORDER BY latest.max_id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute([$userId]);
        return [
            'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'page' => $page,
        ];
    }

    public static function listForAdmin(PDO $pdo, string $filter = 'open', int $page = 1, int $perPage = 8, string $search = ''): array
    {
        $page = max(1, $page);
        $offset = ($page - 1) * $perPage;
        $where = [];
        $params = [];

        if ($filter === 'open') {
            $where[] = "s.status IN ('Unseen', 'Customerresponse')";
        } elseif ($filter === 'Pending' || $filter === 'Answered' || $filter === 'close') {
            $where[] = "s.status = ?";
            $params[] = $filter;
        }

        $search = trim($search);
        if ($search !== '') {
            $where[] = "(s.Tracking LIKE ? OR s.iduser LIKE ? OR s.text LIKE ? OR s.name_departman LIKE ?)";
            $like = '%' . $search . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $whereSql = count($where) > 0 ? 'WHERE ' . implode(' AND ', $where) : '';
        $baseJoin = "FROM support_message s
                     INNER JOIN (
                         SELECT Tracking, MAX(id) AS max_id
                         FROM support_message
                         GROUP BY Tracking
                     ) latest ON s.id = latest.max_id";

        $countStmt = $pdo->prepare("SELECT COUNT(*) {$baseJoin} {$whereSql}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $stmt = $pdo->prepare("SELECT s.* {$baseJoin} {$whereSql} ORDER BY s.id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($params);

        return [
            'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [],
            'total' => $total,
            'pages' => max(1, (int) ceil($total / $perPage)),
            'page' => $page,
        ];
    }

    public static function countsByFilter(PDO $pdo): array
    {
        $sql = "SELECT s.status, COUNT(*) AS cnt
                FROM support_message s
                INNER JOIN (
                    SELECT Tracking, MAX(id) AS max_id
                    FROM support_message
                    GROUP BY Tracking
                ) latest ON s.id = latest.max_id
                GROUP BY s.status";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $counts = ['open' => 0, 'Pending' => 0, 'Answered' => 0, 'close' => 0, 'all' => 0];
        foreach ($rows as $r) {
            $st = (string) ($r['status'] ?? '');
            $c = (int) ($r['cnt'] ?? 0);
            $counts['all'] += $c;
            if ($st === 'Unseen' || $st === 'Customerresponse') {
                $counts['open'] += $c;
            } elseif (isset($counts[$st])) {
                $counts[$st] += $c;
            }
        }
        return $counts;
    }

    public static function snippet(string $text, int $len = 28, string $emptyLabel = '-'): string
    {
        $clean = strip_tags($text);
        if (function_exists('iconv')) {
            $fixed = @iconv('UTF-8', 'UTF-8//IGNORE', $clean);
            if (is_string($fixed)) {
                $clean = $fixed;
            }
        }
        $clean = trim((string) (preg_replace('/\s+/u', ' ', $clean) ?? preg_replace('/\s+/', ' ', $clean)));
        if ($clean === '') {
            return $emptyLabel;
        }
        if (function_exists('mb_strlen') && mb_strlen($clean, 'UTF-8') > $len) {
            return mb_substr($clean, 0, $len, 'UTF-8') . '…';
        }
        if (strlen($clean) > $len) {
            return substr($clean, 0, $len) . '…';
        }
        return $clean;
    }

    public static function formatThread(PDO $pdo, string $tracking, bool $forAdmin = false, array $tkLang = []): string
    {
        $rows = self::getThread($pdo, $tracking);
        if (count($rows) === 0) {
            return (string) ($tkLang['notFound'] ?? 'Ticket not found.');
        }
        $head = $rows[0];
        $latest = $rows[count($rows) - 1];
        $meta = self::getMeta($tracking);
        $subject = $meta['subject'] !== ''
            ? htmlspecialchars($meta['subject'], ENT_QUOTES, 'UTF-8')
            : (string) ($tkLang['noSubject'] ?? '-');
        $dept = htmlspecialchars((string) ($head['name_departman'] ?? ''), ENT_QUOTES, 'UTF-8');
        $status = self::statusLabel((string) ($latest['status'] ?? 'Unseen'), $tkLang);

        $header = sprintf((string) ($tkLang['title'] ?? '🎫 <b>#%s</b>'), $tracking) . "\n";
        $header .= sprintf((string) ($tkLang['labelSubject'] ?? '%s'), $subject) . "\n";
        $header .= sprintf((string) ($tkLang['labelDept'] ?? '%s'), $dept) . "\n";
        $header .= sprintf((string) ($tkLang['labelStatus'] ?? '%s'), $status) . "\n";
        if ($forAdmin) {
            $header .= sprintf((string) ($tkLang['labelUserId'] ?? '<code>%s</code>'), htmlspecialchars((string) ($head['iduser'] ?? ''), ENT_QUOTES, 'UTF-8')) . "\n";
        }
        if (count($meta['media']) > 0) {
            $header .= sprintf((string) ($tkLang['labelMediaCount'] ?? '%s'), count($meta['media'])) . "\n";
        }
        if (count($meta['reactions']) > 0) {
            $header .= sprintf((string) ($tkLang['labelReactions'] ?? '%s'), implode(' ', $meta['reactions'])) . "\n";
        }
        $header .= "━━━━━━━━━━━━━━\n";

        $messages = [];
        foreach ($rows as $row) {
            $t = htmlspecialchars((string) ($row['time'] ?? ''), ENT_QUOTES, 'UTF-8');
            $uText = trim((string) ($row['text'] ?? ''));
            $aText = trim((string) ($row['result'] ?? ''));
            if ($uText !== '') {
                $messages[] = sprintf((string) ($tkLang['roleUser'] ?? '%s'), $t) . "\n" . htmlspecialchars($uText, ENT_QUOTES, 'UTF-8');
            }
            if ($aText !== '') {
                $messages[] = sprintf((string) ($tkLang['roleAdmin'] ?? '%s'), $t) . "\n" . htmlspecialchars($aText, ENT_QUOTES, 'UTF-8');
            }
        }

        $body = implode("\n\n", $messages);
        if (strlen($header . $body) > 3900) {
            $messages = array_slice($messages, -8);
            $body = "…\n\n" . implode("\n\n", $messages);
            if (strlen($header . $body) > 3900) {
                $body = substr($body, -3400);
            }
        }

        return $header . $body;
    }

    public static function userTicketKeyboard(string $tracking, string $status, int $mediaCount, array $tkLang = []): string
    {
        $rows = [];
        if (self::isClosed($status)) {
            $rows[] = [['text' => (string) ($tkLang['btnReopen'] ?? '🔓'), 'callback_data' => "tktoggle_{$tracking}"]];
        } else {
            $rows[] = [
                ['text' => (string) ($tkLang['btnReply'] ?? '✍️'), 'callback_data' => "tkreply_{$tracking}"],
                ['text' => (string) ($tkLang['btnClose'] ?? '🔒'), 'callback_data' => "tktoggle_{$tracking}"],
            ];
        }
        if ($mediaCount > 0) {
            $rows[] = [['text' => sprintf((string) ($tkLang['btnMediaList'] ?? '%s'), $mediaCount), 'callback_data' => "tkmedia_{$tracking}"]];
        }
        $rows[] = [['text' => (string) ($tkLang['btnBackMyList'] ?? '↪️'), 'callback_data' => 'supporttickets']];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"inline_keyboard":[]}';
    }

    public static function adminTicketKeyboard(string $tracking, string $status, string $userId, int $mediaCount, array $tkLang = []): string
    {
        $toggleText = self::isClosed($status)
            ? (string) ($tkLang['btnReopenAdmin'] ?? '🔓')
            : (string) ($tkLang['btnClose'] ?? '🔒');
        $rows = [
            [
                ['text' => (string) ($tkLang['btnReplyShort'] ?? '✍️'), 'callback_data' => "admtkreply_{$tracking}"],
                ['text' => $toggleText, 'callback_data' => "admtktoggle_{$tracking}"],
            ],
            [
                ['text' => (string) ($tkLang['btnStatus'] ?? '🔄'), 'callback_data' => "admtkstatusmenu_{$tracking}"],
                ['text' => (string) ($tkLang['btnManageUser'] ?? '👤'), 'callback_data' => "manageuser_{$userId}"],
            ],
        ];
        if ($mediaCount > 0) {
            $rows[] = [['text' => sprintf((string) ($tkLang['btnMediaList'] ?? '%s'), $mediaCount), 'callback_data' => "admtkmedia_{$tracking}"]];
        }
        $reactRow = [];
        foreach (self::REACTIONS as $idx => $emoji) {
            $reactRow[] = ['text' => $emoji, 'callback_data' => "admtkreact_{$tracking}_{$idx}"];
        }
        $rows[] = $reactRow;
        $rows[] = [
            ['text' => (string) ($tkLang['btnDelete'] ?? '🗑'), 'callback_data' => "admtkdel_{$tracking}"],
            ['text' => (string) ($tkLang['btnBackAdminList'] ?? '↪️'), 'callback_data' => 'admtk_list_open_1'],
        ];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"inline_keyboard":[]}';
    }

    public static function adminNotificationKeyboard(string $tracking, array $tkLang = []): string
    {
        return json_encode([
            'inline_keyboard' => [
                [
                    ['text' => (string) ($tkLang['btnReplyShort'] ?? '✍️'), 'callback_data' => "admtkreply_{$tracking}"],
                    ['text' => (string) ($tkLang['btnPendingShort'] ?? '⏳'), 'callback_data' => "admtksetst_{$tracking}_Pending"],
                ],
                [
                    ['text' => (string) ($tkLang['btnCloseShort'] ?? '🔒'), 'callback_data' => "admtktoggle_{$tracking}"],
                    ['text' => (string) ($tkLang['btnViewFull'] ?? '👁'), 'callback_data' => "admtkview_{$tracking}"],
                ],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"inline_keyboard":[]}';
    }
}
