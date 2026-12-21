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
    $forappStmt = $pdo->prepare(
        "SELECT * FROM payment_report
         WHERE time < :cutoff
           AND payment_Status = 'Unpaid'
           AND Payment_Method = 'cart to cart'
           AND (dec_not_confirmed IS NULL OR dec_not_confirmed != 'manual_receipt')"
    );
    $forappStmt->execute([':cutoff' => $forappCutoff]);
    $userStateStmt = $pdo->prepare("SELECT step, Processing_value FROM user WHERE id = ? LIMIT 1");
    while ($result = $forappStmt->fetch(PDO::FETCH_ASSOC)) {
        $userStateStmt->execute([$result['id_user']]);
        $userState = $userStateStmt->fetch(PDO::FETCH_ASSOC);
        if (
            is_array($userState) &&
            $userState['step'] === 'cart_to_cart_user' &&
            (string) $userState['Processing_value'] === (string) $result['id_order']
        ) {
            continue;
        }
        $expireStmt->execute([$result['id_order']]);
        if ($expireStmt->rowCount() === 0) {
            continue;
        }
        deletemessage($result['id_user'], $result['message_id']);
        $expiredTemplate = $textbotlang['users']['Balance']['transactionExpiredForapp'] ?? $textbotlang['users']['Balance']['transactionExpired'];
        $expiredText = sprintf($expiredTemplate, $windowMin);
        $replyParams = [
            'chat_id' => $result['id_user'],
            'text' => $expiredText,
            'parse_mode' => 'HTML',
        ];
        $decNote = (string) ($result['dec_not_confirmed'] ?? '');
        if (str_starts_with($decNote, 'pre_msg:')) {
            $preMsgId = intval(substr($decNote, 8));
            if ($preMsgId > 0) {
                $replyParams['reply_to_message_id'] = $preMsgId;
                $replyParams['allow_sending_without_reply'] = true;
            }
        }
        telegram('sendmessage', $replyParams);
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