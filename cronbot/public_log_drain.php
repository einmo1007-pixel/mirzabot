<?php
chdir(__DIR__);
ini_set('error_log', 'error_log');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../function.php';

$setting = config_all('setting');
$channel = trim((string) ($setting['trust_channel'] ?? ''));
if ($channel === '') {
    return;
}

$queueFile = dirname(__DIR__) . '/storage/private/public_log_queue.jsonl';
if (!is_file($queueFile)) {
    return;
}

$fh = @fopen($queueFile, 'c+');
if ($fh === false) {
    return;
}

$events = [];
$remaining = [];
try {
    if (!flock($fh, LOCK_EX)) {
        return;
    }
    $raw = stream_get_contents($fh);
    $lines = is_string($raw) ? preg_split('/\r?\n/', $raw) : [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $decoded = json_decode($line, true);
        if (!is_array($decoded)) {
            continue;
        }
        if (count($events) < 10) {
            $events[] = $decoded;
        } else {
            $remaining[] = $line;
        }
    }
    if (count($events) === 0) {
        flock($fh, LOCK_UN);
        return;
    }
    $payload = count($remaining) > 0 ? implode("\n", $remaining) . "\n" : '';
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, $payload);
    fflush($fh);
    flock($fh, LOCK_UN);
} finally {
    fclose($fh);
}

$failed = [];
foreach ($events as $event) {
    $type = (string) ($event['type'] ?? 'topup');
    $amount = number_format(max(0, intval($event['amount'] ?? 0)));
    $volume = max(0, intval($event['volume'] ?? 0));
    $duration = max(0, intval($event['duration'] ?? 0));
    $ts = intval($event['ts'] ?? time());
    $timeText = jdate('Y/m/d H:i', $ts);

    if ($type === 'buy') {
        $text = "🛍 <b>خرید سرویس جدید</b>\n\n";
        if ($volume > 0) {
            $text .= "💾 حجم: <code>{$volume} GB</code>\n";
        }
        if ($duration > 0) {
            $text .= "📅 اعتبار: {$duration} روز\n";
        }
        $text .= "💰 مبلغ: {$amount} تومان\n";
        $text .= "🕒 زمان: {$timeText}";
    } elseif ($type === 'extend') {
        $text = "♻️ <b>تمدید سرویس</b>\n\n";
        if ($volume > 0) {
            $text .= "💾 حجم: <code>{$volume} GB</code>\n";
        }
        if ($duration > 0) {
            $text .= "📅 اعتبار: {$duration} روز\n";
        }
        $text .= "💰 مبلغ: {$amount} تومان\n";
        $text .= "🕒 زمان: {$timeText}";
    } elseif ($type === 'extra_volume') {
        $text = "➕ <b>خرید حجم اضافه</b>\n\n💾 حجم: <code>{$volume} GB</code>\n💰 مبلغ: {$amount} تومان\n🕒 زمان: {$timeText}";
    } elseif ($type === 'extra_time') {
        $text = "⏳ <b>خرید زمان اضافه</b>\n\n📅 مدت: {$duration} روز\n💰 مبلغ: {$amount} تومان\n🕒 زمان: {$timeText}";
    } else {
        $text = "💳 <b>شارژ کیف پول</b>\n\n💰 مبلغ: {$amount} تومان\n🕒 زمان: {$timeText}";
    }

    $resp = telegram('sendmessage', [
        'chat_id' => $channel,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_notification' => true,
    ]);
    if (!is_array($resp) || empty($resp['ok'])) {
        $failed[] = json_encode($event, JSON_UNESCAPED_UNICODE);
    }
}

if (count($failed) > 0) {
    @file_put_contents($queueFile, implode("\n", $failed) . "\n", FILE_APPEND | LOCK_EX);
}
