<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$now = time();
$removedCount = 0;
try {
    $stmt = $pdo->prepare(
        "DELETE FROM discountsell
         WHERE time IS NOT NULL
           AND time != ''
           AND time != '0'
           AND CAST(time AS UNSIGNED) > 0
           AND CAST(time AS UNSIGNED) <= :now"
    );
    $stmt->execute([':now' => $now]);
    $removedCount = $stmt->rowCount();
} catch (Throwable $e) {
    error_log('discount_expire SQL error: ' . $e->getMessage());
}

if ($removedCount > 0) {
    $setting = config_all('setting');
    $otherreport = config_get('topic', 'otherreport');
    if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0 && intval($otherreport) > 0) {
        $textbotlang = languagechange();
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => sprintf($textbotlang['Admin']['report']['discountExpiredReport'], $removedCount),
            'parse_mode' => 'HTML',
        ]);
    }
}
