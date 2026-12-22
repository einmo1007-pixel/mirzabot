<?php

ini_set('error_log', 'error_log');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels/Api/Marzban.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../jdf.php';
require __DIR__ . '/../vendor/autoload.php';

$textbotlang = languagechange();

$order_id = trim((string) ($_GET['order'] ?? $_GET['order_id'] ?? ''));

function variza_finish(bool $ok, string $title, string $detail): never
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<body style="font-family:Tahoma,sans-serif;text-align:center;padding:48px 20px">'
        . '<div style="font-size:44px">' . ($ok ? '&#10003;' : '&#8986;') . '</div>'
        . '<h2 style="color:' . ($ok ? '#2ecc71' : '#3498db') . '">'
        . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>'
        . '<p style="color:#666">' . htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') . '</p>'
        . '</body></html>';
    exit;
}

$pgLang = $textbotlang['paymentGateway'];
$failedTitle = $pgLang['statusFailed'];
$successTitle = $pgLang['statusSuccess'];
$waitingTitle = $pgLang['statusWaiting'];

if ($order_id === '') {
    variza_finish(false, $failedTitle, $pgLang['orderIdMissing']);
}

$payment = select("payment_report", "*", "id_order", $order_id, "select");
if (!$payment) {
    variza_finish(false, $failedTitle, $pgLang['orderNotFound']);
}

if ($payment['payment_Status'] === 'paid') {
    variza_finish(true, $successTitle, $pgLang['paymentSuccess']);
}

if ($payment['Payment_Method'] !== 'variza') {
    variza_finish(false, $failedTitle, $pgLang['wrongGatewayVariza']);
}

variza_finish(false, $waitingTitle, $pgLang['varizaWaitingDetail']);
