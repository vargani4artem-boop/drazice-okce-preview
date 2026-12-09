<?php
/**
 * Dražice OKCE 50-200 (Bogemia) — Direct Backup Lead Handler (PHP 5.6 – 8.3 compatible)
 * Handles JSON POST from assets/js/app.js (Order modal, Callback modal, 6-step Quiz).
 * 1) Validates & saves every lead to protected leads_log/leads.jsonl (zero data loss).
 * 2) Sends instant UTF-8 email backup notification via Hosting Ukraine mail().
 * 3) Bitrix24 CRM delivery: configure EITHER Make.com webhook in app.js OR $BITRIX24_WEBHOOK_URL here (never both simultaneously!).
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';

if ($method === 'OPTIONS') {
    http_response_code(200);
    echo json_encode(array('success' => true));
    exit;
}

if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(array('success' => false, 'error' => 'Method Not Allowed'));
    exit;
}

// ==================== CONFIGURATION ====================
$SITE_LABEL = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'drazice-okce';
$RECIPIENT_EMAILS = array('xmavar@gmail.com');
$FROM_EMAIL = 'noreply@bogemia.ua';
// IMPORTANT: Keep empty while Make.com webhook in assets/js/app.js sends leads to Bitrix24 (prevents duplicate CRM leads).
$BITRIX24_WEBHOOK_URL = '';
// =======================================================

$raw = file_get_contents('php://input');
$data = json_decode($raw ? $raw : '', true);
if (!is_array($data)) {
    $data = $_POST;
}

function okce_clean($v, $maxLen) {
    $s = trim((string)($v !== null ? $v : ''));
    $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s);
    if ($cleaned !== null) {
        $s = $cleaned;
    }
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $maxLen, 'UTF-8');
    }
    return substr($s, 0, $maxLen);
}

$nameRaw     = isset($data['name']) ? $data['name'] : (isset($data['client_name']) ? $data['client_name'] : '');
$phoneRaw    = isset($data['phone']) ? $data['phone'] : (isset($data['client_phone']) ? $data['client_phone'] : '');
$subjectRaw  = isset($data['subject']) ? $data['subject'] : (isset($data['form_subject']) ? $data['form_subject'] : 'Заявка з лендінгу Dražice OKCE 50-200');
$channelRaw  = isset($data['channel']) ? $data['channel'] : 'Телефонний дзвінок';
$offerRaw    = isset($data['offer']) ? $data['offer'] : '';
$deliveryRaw = isset($data['delivery']) ? $data['delivery'] : '';
$messageRaw  = isset($data['message']) ? $data['message'] : '';

$name     = okce_clean($nameRaw, 120);
$phone    = okce_clean($phoneRaw, 40);
$subject  = okce_clean($subjectRaw, 200);
$channel  = okce_clean($channelRaw, 60);
$offer    = okce_clean($offerRaw, 200);
$delivery = okce_clean($deliveryRaw, 250);
$message  = okce_clean($messageRaw, 3000);
$utm      = (isset($data['utm']) && is_array($data['utm'])) ? $data['utm'] : array();

$digits = preg_replace('/\D+/', '', $phone);
if ($digits === null) {
    $digits = '';
}
$nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
if ($nameLen < 2 || strlen($digits) < 9 || strlen($digits) > 15) {
    http_response_code(400);
    echo json_encode(array('success' => false, 'error' => 'Invalid name or phone'));
    exit;
}

$ip = isset($_SERVER['HTTP_X_FORWARDED_FOR'])
    ? $_SERVER['HTTP_X_FORWARDED_FOR']
    : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');

$record = array(
    'timestamp' => date('Y-m-d H:i:s T'),
    'ip'        => $ip,
    'subject'   => $subject,
    'name'      => $name,
    'phone'     => $phone,
    'channel'   => $channel,
    'offer'     => $offer,
    'delivery'  => $delivery,
    'message'   => $message,
    'utm'       => $utm,
);

// 1) Persistent protected backup log (leads_log/.htaccess denies direct web access)
$logDir = __DIR__ . '/leads_log';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0750, true);
}
$jsonFlags = 0;
if (defined('JSON_UNESCAPED_UNICODE')) {
    $jsonFlags |= JSON_UNESCAPED_UNICODE;
}
if (defined('JSON_UNESCAPED_SLASHES')) {
    $jsonFlags |= JSON_UNESCAPED_SLASHES;
}
$logWritten = (@file_put_contents(
    $logDir . '/leads.jsonl',
    json_encode($record, $jsonFlags) . PHP_EOL,
    FILE_APPEND | LOCK_EX
) !== false);

// 2) Instant UTF-8 email delivery
$lines = array(
    'Нова заявка з сайту Dražice OKCE 50-200 (' . $SITE_LABEL . ')',
    'Дата/час: ' . $record['timestamp'],
    'Тема: ' . $subject,
    "Ім'я: " . $name,
    'Телефон: ' . $phone,
    "Спосіб зв'язку: " . $channel,
);
if ($offer !== '') {
    $lines[] = 'Оплата / опція: ' . $offer;
}
if ($delivery !== '') {
    $lines[] = 'Доставка: ' . $delivery;
}
if ($message !== '') {
    $lines[] = '';
    $lines[] = 'Деталі звернення:';
    $lines[] = $message;
}
$bodyText = implode("\r\n", $lines);

$encodedSubject = '=?UTF-8?B?' . base64_encode('[' . $SITE_LABEL . '] ' . $subject) . '?=';
$headers = implode("\r\n", array(
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'From: Drazice OKCE Bogemia <' . $FROM_EMAIL . '>',
    'Reply-To: ' . $FROM_EMAIL,
));

$mailOk = false;
foreach ($RECIPIENT_EMAILS as $to) {
    if (filter_var($to, FILTER_VALIDATE_EMAIL)) {
        if (@mail($to, $encodedSubject, $bodyText, $headers, '-f' . $FROM_EMAIL)) {
            $mailOk = true;
        }
    }
}

// 3) Optional direct Bitrix24 CRM integration (disabled while Make.com handles Bitrix24)
$bitrixOk = null;
if ($BITRIX24_WEBHOOK_URL !== '' && function_exists('curl_init')) {
    $bxFields = array(
        'TITLE'        => '[Dražice OKCE] ' . $subject . ' — ' . $name,
        'NAME'         => $name,
        'PHONE'        => array(array('VALUE' => $phone, 'VALUE_TYPE' => 'WORK')),
        'SOURCE_ID'    => 'WEB',
        'COMMENTS'     => $bodyText,
        'UTM_SOURCE'   => okce_clean(isset($utm['utm_source']) ? $utm['utm_source'] : '', 120),
        'UTM_MEDIUM'   => okce_clean(isset($utm['utm_medium']) ? $utm['utm_medium'] : '', 120),
        'UTM_CAMPAIGN' => okce_clean(isset($utm['utm_campaign']) ? $utm['utm_campaign'] : '', 120),
        'UTM_CONTENT'  => okce_clean(isset($utm['utm_content']) ? $utm['utm_content'] : '', 120),
        'UTM_TERM'     => okce_clean(isset($utm['utm_term']) ? $utm['utm_term'] : '', 120),
    );
    $ch = curl_init($BITRIX24_WEBHOOK_URL);
    if ($ch !== false) {
        curl_setopt_array($ch, array(
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => array('Content-Type: application/json'),
            CURLOPT_POSTFIELDS     => json_encode(array('fields' => $bxFields), $jsonFlags),
        ));
        $bxResp = curl_exec($ch);
        $bxCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $bitrixOk = ($bxResp !== false && $bxCode >= 200 && $bxCode < 300);
    }
}

http_response_code(200);
echo json_encode(array(
    'success' => true,
    'logged'  => $logWritten,
    'mail'    => $mailOk,
    'bitrix'  => $bitrixOk,
));
