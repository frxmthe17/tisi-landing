<?php
/**
 * Приём заявок с лендинга и отправка на почту.
 * Настройки — в config.php (скопируйте config.example.php → config.php).
 */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function reply(int $code, bool $ok, string $message = ''): void {
    http_response_code($code);
    echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reply(405, false, 'Method not allowed');

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) reply(500, false, 'config.php не найден');
$cfg = require $cfgFile;

// Ловушка для ботов: настоящий человек это поле не видит и не заполняет.
if (!empty($_POST['website'])) reply(200, true);

// Не больше 5 заявок с одного IP за 10 минут.
$ip = $_SERVER['REMOTE_ADDR'] ?? '0';
$rlFile = sys_get_temp_dir() . '/tisi_rl_' . md5($ip);
$hits = array_filter(
    is_file($rlFile) ? (array) json_decode((string) file_get_contents($rlFile), true) : [],
    fn($t) => is_int($t) && $t > time() - 600
);
if (count($hits) >= 5) reply(429, false, 'Слишком много заявок, попробуйте позже');
$hits[] = time();
@file_put_contents($rlFile, json_encode(array_values($hits)));

$field = function (string $key, int $max = 200): string {
    $v = trim((string) ($_POST[$key] ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
};

$data = [
    'Имя'                 => $field('name', 100),
    'Телефон'             => $field('phone', 40),
    'Клиника'             => $field('clinic', 150),
    'Город'               => $field('city', 60),
    'Кресел'              => $field('chairs', 20),
    'Сейчас ведут запись' => $field('current', 60),
    'Что мешает'          => $field('message', 2000),
    'Согласие'            => $field('consent', 5) === 'да' ? 'да' : 'нет',
    'Страница'            => $field('page', 300),
    'Время'               => date('d.m.Y H:i'),
    'IP'                  => $ip,
];

$digits = preg_replace('/\D/', '', $data['Телефон']);
if (mb_strlen($data['Имя']) < 2 || mb_strlen($data['Клиника']) < 2 || strlen((string) $digits) !== 11 || $data['Согласие'] !== 'да') {
    reply(422, false, 'Заполните обязательные поля');
}

// Письмо
$rows = '';
foreach ($data as $k => $v) {
    if ($v === '') continue;
    $rows .= '<tr><td style="padding:8px 12px;border:1px solid #e5e5e5;background:#f7f6f8;font-weight:600;white-space:nowrap">'
           . htmlspecialchars($k) . '</td><td style="padding:8px 12px;border:1px solid #e5e5e5">'
           . nl2br(htmlspecialchars($v)) . '</td></tr>';
}
$wa = 'https://wa.me/' . $digits;
$html = '<div style="font-family:Arial,sans-serif;font-size:14px;color:#111">'
      . '<h2 style="margin:0 0 12px">Новая заявка на пилот Tisi</h2>'
      . '<table style="border-collapse:collapse">' . $rows . '</table>'
      . '<p style="margin-top:16px"><a href="' . $wa . '">Написать в WhatsApp</a> · <a href="tel:+' . $digits . '">Позвонить</a></p></div>';

$subject = 'Заявка Tisi: ' . str_replace(["\r", "\n"], ' ', $data['Клиника']) . ', ' . $data['Город'];
$sent = send_mail($cfg, $cfg['to'], $subject, $html);

// Копия заявки в файл на сервере — чтобы ничего не потерялось, даже если почта не дошла.
$logDir = __DIR__ . '/leads';
if (!is_dir($logDir)) @mkdir($logDir, 0750);
@file_put_contents($logDir . '/.htaccess', "Require all denied\nDeny from all\n");
@file_put_contents($logDir . '/leads.csv', implode(';', array_map(
    fn($v) => '"' . str_replace('"', '""', $v) . '"', array_values($data)
)) . ';' . ($sent ? 'sent' : 'FAILED') . "\n", FILE_APPEND | LOCK_EX);

$sent ? reply(200, true) : reply(502, false, 'Почта не отправилась');


function send_mail(array $cfg, string $to, string $subject, string $html): bool {
    $from = $cfg['from'];
    $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
        'From: =?UTF-8?B?' . base64_encode($cfg['from_name'] ?? 'Сайт Tisi') . '?= <' . $from . '>',
        'Date: ' . date('r'),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($from, '@'), 1) . '>',
    ];
    $body = chunk_split(base64_encode($html));

    if (empty($cfg['smtp_user'])) {
        return mail($to, $encSubject, $body, implode("\r\n", $headers), '-f' . $from);
    }
    return smtp_send($cfg, $to, "To: <$to>\r\nSubject: $encSubject\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $body);
}

function smtp_send(array $cfg, string $to, string $message): bool {
    $secure = $cfg['smtp_secure'] ?? 'ssl';
    $host = ($secure === 'ssl' ? 'ssl://' : '') . $cfg['smtp_host'];
    $fp = @stream_socket_client($host . ':' . $cfg['smtp_port'], $errno, $errstr, 15);
    if (!$fp) { error_log("SMTP connect: $errstr"); return false; }
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) {
            $out .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $out;
    };
    $cmd = function (string $c, array $okCodes) use ($fp, $read): bool {
        if ($c !== '') fwrite($fp, $c . "\r\n");
        $r = $read();
        if (!in_array((int) substr($r, 0, 3), $okCodes, true)) {
            error_log('SMTP ' . preg_replace('/^AUTH.*|^[A-Za-z0-9+\/=]{8,}$/', '[hidden]', $c) . ' → ' . trim($r));
            return false;
        }
        return true;
    };

    $me = $_SERVER['SERVER_NAME'] ?? 'localhost';
    $ok = $cmd('', [220]) && $cmd("EHLO $me", [250]);
    if ($ok && $secure === 'tls') {
        $ok = $cmd('STARTTLS', [220])
            && stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)
            && $cmd("EHLO $me", [250]);
    }
    $ok = $ok
        && $cmd('AUTH LOGIN', [334])
        && $cmd(base64_encode($cfg['smtp_user']), [334])
        && $cmd(base64_encode($cfg['smtp_pass']), [235])
        && $cmd('MAIL FROM:<' . $cfg['from'] . '>', [250])
        && $cmd('RCPT TO:<' . $to . '>', [250, 251])
        && $cmd('DATA', [354])
        && $cmd(preg_replace('/^\./m', '..', $message) . "\r\n.", [250]);
    $cmd('QUIT', [221]);
    fclose($fp);
    return $ok;
}
