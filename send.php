<?php
/**
 * Приём заявок с формы бронирования «Центр Поля».
 * Отправляет заявку на почту и (если настроено) сообщением от группы ВКонтакте.
 * Настройки — в config.php (в git не хранится, образец: config.example.php).
 * Отвечает JSON: {"ok":true} или {"ok":false}.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function respond(bool $ok, int $code = 200): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(false, 405);
}

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) {
    error_log('centr-polya send.php: нет config.php');
    respond(false, 500);
}
$cfg = require $cfgFile;

/** Значение поля формы: без управляющих символов, обрезанное по длине. */
function field(string $key, int $max = 300): string {
    $v = trim((string)($_POST[$key] ?? ''));
    $v = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
    return mb_substr($v, 0, $max);
}

// Ловушка для ботов: скрытое поле люди не заполняют. Боту отвечаем «ок», чтобы не подбирал.
if (field('website') !== '') {
    respond(true);
}

// Простое ограничение частоты: не больше 5 заявок за 10 минут с одного IP.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rlFile = sys_get_temp_dir() . '/cp_rl_' . md5($ip);
$now = time();
$hits = array_filter(
    is_file($rlFile) ? (array)json_decode((string)file_get_contents($rlFile), true) : [],
    static fn($t) => is_int($t) && $t > $now - 600
);
if (count($hits) >= 5) {
    respond(false, 429);
}
$hits[] = $now;
@file_put_contents($rlFile, json_encode(array_values($hits)), LOCK_EX);

$name  = field('name', 100);
$phone = field('phone', 40);
if ($name === '' || strlen((string)preg_replace('/\D/', '', $phone)) < 10) {
    respond(false, 422);
}

// Дата из календаря приходит как 2026-11-20 — показываем привычно: 20.11.2026
$date = field('date', 10);
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
    $date = $m[3] . '.' . $m[2] . '.' . $m[1];
}

$rows = [
    'Имя'           => $name,
    'Телефон'       => $phone,
    'Дата'          => $date,
    'Время'         => field('time', 10),
    'Поле / формат' => field('field', 100),
    'Комментарий'   => field('comment', 2000),
];
$text = "Новая заявка с сайта centrpolya.ru\n\n";
foreach ($rows as $label => $value) {
    if ($value !== '') {
        $text .= $label . ': ' . $value . "\n";
    }
}
date_default_timezone_set('Europe/Moscow');
$text .= "\nОтправлено: " . date('d.m.Y H:i') . ' (МСК)';

$sent = false;

// --- Почта ---
if (!empty($cfg['mail_to'])) {
    $from    = (string)($cfg['mail_from'] ?? '');
    $subject = '=?UTF-8?B?' . base64_encode('Заявка с сайта: ' . $name . ', ' . $phone) . '?=';
    $headers = implode("\r\n", array_filter([
        $from !== '' ? 'From: =?UTF-8?B?' . base64_encode('Сайт «Центр Поля»') . '?= <' . $from . '>' : '',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
    ]));
    $params = $from !== '' ? '-f' . $from : '';
    foreach ((array)$cfg['mail_to'] as $to) {
        if (@mail((string)$to, $subject, $text, $headers, $params)) {
            $sent = true;
        } else {
            error_log('centr-polya send.php: mail() не отправил письмо на ' . $to);
        }
    }
}

// --- ВКонтакте: сообщение от имени группы ---
function vk_call($method, array $params) {
    $url  = 'https://api.vk.com/method/' . $method;
    $body = http_build_query($params + ['v' => '5.199']);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8]);
        $res = curl_exec($ch);
        curl_close($ch);
    } else {
        $res = @file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => $body, 'timeout' => 8]]));
    }
    return $res ? (json_decode($res, true) ?: []) : [];
}

$vkToken = trim($cfg['vk_token'] ?? '');
if ($vkToken !== '' && !empty($cfg['vk_peer_ids'])) {
    foreach ((array)$cfg['vk_peer_ids'] as $peer) {
        // получатель: числовой ID (123456) или короткий адрес страницы (alex__smr)
        $uid = ctype_digit((string)$peer) ? (int)$peer : 0;
        if (!$uid) {
            $r = vk_call('utils.resolveScreenName', ['access_token' => $vkToken, 'screen_name' => (string)$peer]);
            if (($r['response']['type'] ?? '') === 'user') $uid = (int)$r['response']['object_id'];
        }
        if (!$uid) {
            error_log('centr-polya send.php: ВК не отправил сообщение ' . $peer . ': страница не найдена');
            continue;
        }
        $data = vk_call('messages.send', [
            'access_token' => $vkToken,
            'peer_id'      => $uid,
            'random_id'    => random_int(1, PHP_INT_MAX),
            'message'      => $text,
        ]);
        if (isset($data['response'])) {
            $sent = true;
        } else {
            $err = $data['error']['error_msg'] ?? 'нет ответа';
            error_log('centr-polya send.php: ВК не отправил сообщение ' . $peer . ': ' . $err);
        }
    }
}

respond($sent, $sent ? 200 : 502);
