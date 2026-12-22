<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$file = dirname(__DIR__) . '/storage/private/scheduled_unpins.json';
if (!is_file($file)) {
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
    $items = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : [];
    if (!is_array($items) || count($items) === 0) {
        return;
    }
    $now = time();
    $remaining = [];
    foreach ($items as $item) {
        $chatId = (string) ($item['chat_id'] ?? '');
        $messageId = intval($item['message_id'] ?? 0);
        $unpinAt = intval($item['unpin_at'] ?? 0);
        if ($chatId === '' || $messageId <= 0 || $unpinAt <= 0) {
            continue;
        }
        if ($unpinAt <= $now) {
            telegram('unpinChatMessage', [
                'chat_id' => $chatId,
                'message_id' => $messageId,
            ]);
            continue;
        }
        $remaining[] = $item;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($remaining, JSON_UNESCAPED_UNICODE));
    fflush($fh);
    flock($fh, LOCK_UN);
} finally {
    fclose($fh);
}
