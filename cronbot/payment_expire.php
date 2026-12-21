<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require __DIR__ . '/../vendor/autoload.php';
$ManagePanel = new ManagePanel();
$setting = config_all('setting');
$textbotlang = languagechange();
$expireStmt = $pdo->prepare("UPDATE payment_report SET payment_Status = 'expire' WHERE id_order = ? AND payment_Status = 'Unpaid'");
$forappEnabled = config_get('pay', 'forapp_status', 'offforapp') === 'onforapp';
if ($forappEnabled) {
    $windowMin = max(5, min(1440, intval(config_get('pay', 'forapp_window_min', '30'))));
    $forappCutoff = date('Y/m/d H:i:s', time() - ($windowMin * 60));
    $forappStmt = $pdo->prepare("SELECT * FROM payment_report WHERE time < :cutoff AND payment_Status = 'Unpaid' AND Payment_Method = 'cart to cart'");
    $forappStmt->execute([':cutoff' => $forappCutoff]);
    while ($result = $forappStmt->fetch(PDO::FETCH_ASSOC)) {
        $expireStmt->execute([$result['id_order']]);
        if ($expireStmt->rowCount() === 0) {
            continue;
        }
        deletemessage($result['id_user'], $result['message_id']);
        sendmessage($result['id_user'], $textbotlang['users']['Balance']['transactionExpired'], null, 'HTML');
    }
}

$month_date_time_start = time() - 86400;
$month_date_time_start = date('Y/m/d H:i:s', $month_date_time_start);
$stmt = $pdo->prepare("SELECT * FROM payment_report WHERE time < :mp1 AND payment_Status = 'Unpaid'");
$stmt->execute([':mp1' => $month_date_time_start]);

while ($result = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $expireStmt->execute([$result['id_order']]);
    if ($expireStmt->rowCount() === 0) {
        continue;
    }
    deletemessage($result['id_user'], $result['message_id']);
}