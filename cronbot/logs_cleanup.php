<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../function.php';

$cutoff = date('Y/m/d H:i:s', time() - (7 * 86400));
$deletedLogs = 0;
try {
    $stmt = $pdo->prepare("DELETE FROM logs_api WHERE time < :cutoff");
    $stmt->execute([':cutoff' => $cutoff]);
    $deletedLogs = $stmt->rowCount();
} catch (Throwable $e) {
    error_log('logs_cleanup SQL error: ' . $e->getMessage());
}

$maxLogBytes = 10 * 1024 * 1024;
$logFiles = [
    dirname(__DIR__) . '/error_log',
    __DIR__ . '/error_log',
    dirname(__DIR__) . '/storage/log.txt',
];
$rotatedFiles = 0;
foreach ($logFiles as $file) {
    if (is_file($file) && @filesize($file) > $maxLogBytes) {
        if (@file_put_contents($file, '', LOCK_EX) !== false) {
            $rotatedFiles++;
        }
    }
}

if ($deletedLogs > 0 || $rotatedFiles > 0) {
    $setting = config_all('setting');
    $otherreport = config_get('topic', 'otherreport');
    if (strlen((string) ($setting['Channel_Report'] ?? '')) > 0 && intval($otherreport) > 0) {
        $textbotlang = languagechange();
        $tpl = $textbotlang['Admin']['report']['autoCleanup'] ?? "🧹 پاکسازی خودکار ربات\n\n• لاگ API حذف‌شده: %s\n• فایل لاگ پاکسازی‌شده: %s";
        telegram('sendmessage', [
            'chat_id' => $setting['Channel_Report'],
            'message_thread_id' => $otherreport,
            'text' => sprintf($tpl, $deletedLogs, $rotatedFiles),
            'parse_mode' => 'HTML',
        ]);
    }
}
