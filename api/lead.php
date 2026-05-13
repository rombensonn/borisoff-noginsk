<?php

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

$configPath = __DIR__ . '/config.php';
$examplePath = __DIR__ . '/config.example.php';
$config = is_file($configPath) ? require $configPath : require $examplePath;

function json_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function request_ip(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_REAL_IP'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];

    foreach ($candidates as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }

    return '0.0.0.0';
}

function post_value(string $key): string
{
    $value = $_POST[$key] ?? '';
    if (is_array($value)) {
        return '';
    }

    return (string) $value;
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
}

function reject_html(string $value): bool
{
    return preg_match('/<[^>]*>|[<>]/u', $value) === 1;
}

function clean_text(string $value, int $maxLength): string
{
    $value = trim($value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $value) ?? '';
    $value = preg_replace('/[ \t]+/u', ' ', $value) ?? '';

    if (text_length($value) > $maxLength) {
        $value = function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    return $value;
}

function normalize_phone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (str_starts_with($digits, '8')) {
        $digits = '7' . substr($digits, 1);
    }
    if (str_starts_with($digits, '9')) {
        $digits = '7' . $digits;
    }

    return substr($digits, 0, 11);
}

function format_phone(string $digits): string
{
    if (!preg_match('/^7(\d{3})(\d{3})(\d{2})(\d{2})$/', $digits, $matches)) {
        return $digits;
    }

    return sprintf('+7 (%s) %s-%s-%s', $matches[1], $matches[2], $matches[3], $matches[4]);
}

function storage_path(array $config, string $file): string
{
    $base = rtrim((string) ($config['STORAGE_PATH'] ?? dirname(__DIR__) . '/storage'), '/\\');
    if (!is_dir($base) && !mkdir($base, 0755, true) && !is_dir($base)) {
        throw new RuntimeException('Storage directory is not writable.');
    }

    return $base . DIRECTORY_SEPARATOR . $file;
}

function check_rate_limit(array $config, string $ip): void
{
    $seconds = (int) ($config['RATE_LIMIT_SECONDS'] ?? 60);
    $file = storage_path($config, 'rate_' . hash('sha256', $ip) . '.txt');

    if (is_file($file)) {
        $last = (int) trim((string) file_get_contents($file));
        if ($last > 0 && (time() - $last) < $seconds) {
            json_response(429, [
                'success' => false,
                'message' => 'Заявка уже отправлена. Попробуйте позже или позвоните по телефону.',
            ]);
        }
    }
}

function touch_rate_limit(array $config, string $ip): void
{
    $file = storage_path($config, 'rate_' . hash('sha256', $ip) . '.txt');
    file_put_contents($file, (string) time(), LOCK_EX);
}

function append_lead(array $config, array $lead): void
{
    $file = storage_path($config, 'leads.jsonl');
    $json = json_encode($lead, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($file, $json . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Lead storage write failed.');
    }
}

function build_utm(array $lead): string
{
    $parts = [];
    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
        if (!empty($lead[$key])) {
            $parts[] = $key . '=' . $lead[$key];
        }
    }

    return $parts ? implode('; ', $parts) : 'не указаны';
}

function lead_message(array $lead): string
{
    return implode(PHP_EOL, [
        'Новая заявка с сайта Борисофф',
        'Имя: ' . $lead['name'],
        'Телефон: ' . $lead['phone'],
        'Авто: ' . trim($lead['car_brand'] . ' ' . $lead['car_model'] . ' ' . $lead['car_year']),
        'Задача: ' . $lead['service_type'],
        'Описание: ' . $lead['message'],
        'Способ связи: ' . $lead['contact_method'],
        'Страница: ' . $lead['page_url'],
        'UTM: ' . build_utm($lead),
        'Согласия: да, согласие ' . $lead['consent_version'] . ', политика ' . $lead['policy_version'],
        'IP: ' . $lead['ip'],
        'User-Agent: ' . $lead['user_agent'],
        'Дата: ' . $lead['timestamp'],
    ]);
}

function send_email(array $config, array $lead): bool
{
    $to = (string) ($config['ADMIN_EMAIL'] ?? '');
    $from = (string) ($config['FROM_EMAIL'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $rawSubject = 'Новая заявка с сайта Борисофф';
    $subject = '=?UTF-8?B?' . base64_encode($rawSubject) . '?=';
    $message = lead_message($lead);
    $fromName = '=?UTF-8?B?' . base64_encode((string) ($config['SITE_NAME'] ?? 'Borisoff')) . '?=';
    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'From: ' . $fromName . ' <' . $from . '>',
        'Reply-To: ' . $from,
        'X-Mailer: PHP/' . PHP_VERSION,
    ];

    return mail($to, $subject, $message, implode("\r\n", $headers));
}

function send_telegram(array $config, array $lead): bool
{
    if (empty($config['TELEGRAM_ENABLED'])) {
        return false;
    }

    $token = trim((string) ($config['TELEGRAM_BOT_TOKEN'] ?? ''));
    $chatId = trim((string) ($config['TELEGRAM_CHAT_ID'] ?? ''));
    if ($token === '' || $chatId === '') {
        return false;
    }

    if (!preg_match('/^[0-9A-Za-z:_-]+$/', $token)) {
        return false;
    }

    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
    $payload = [
        'chat_id' => $chatId,
        'text' => lead_message($lead),
        'disable_web_page_preview' => true,
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_POSTFIELDS => $payload,
        ]);
        curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) >= 200 && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) < 300;
        curl_close($ch);
        return $ok;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content' => http_build_query($payload),
            'timeout' => 5,
        ],
    ]);

    return file_get_contents($url, false, $context) !== false;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(405, ['success' => false, 'message' => 'Метод не поддерживается.']);
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (!str_contains($contentType, 'multipart/form-data') && !str_contains($contentType, 'application/x-www-form-urlencoded')) {
    json_response(415, ['success' => false, 'message' => 'Неверный формат запроса.']);
}

$csrf = post_value('csrf_token');
if ($csrf === '' || empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $csrf)) {
    json_response(403, ['success' => false, 'message' => 'Сессия формы устарела. Обновите страницу и отправьте заявку еще раз.']);
}

if (trim(post_value('website')) !== '' || trim(post_value('company')) !== '') {
    json_response(200, ['success' => true, 'message' => 'Заявка отправлена.']);
}

$ip = request_ip();
try {
    check_rate_limit($config, $ip);
} catch (Throwable $exception) {
    error_log('[borisoff lead] rate-limit error: ' . $exception->getMessage());
    json_response(500, ['success' => false, 'message' => 'Не удалось обработать заявку. Позвоните по телефону.']);
}

$rawFields = [
    'name' => post_value('name'),
    'phone' => post_value('phone'),
    'car_brand' => post_value('car_brand'),
    'car_model' => post_value('car_model'),
    'car_year' => post_value('car_year'),
    'service_type' => post_value('service_type'),
    'message' => post_value('message'),
    'contact_method' => post_value('contact_method'),
    'page_url' => post_value('page_url'),
    'utm_source' => post_value('utm_source'),
    'utm_medium' => post_value('utm_medium'),
    'utm_campaign' => post_value('utm_campaign'),
    'utm_content' => post_value('utm_content'),
    'utm_term' => post_value('utm_term'),
];

foreach ($rawFields as $field => $value) {
    if (reject_html($value)) {
        json_response(422, [
            'success' => false,
            'message' => 'HTML-теги в форме не принимаются.',
            'field' => $field,
        ]);
    }
}

$lead = [
    'name' => clean_text($rawFields['name'], 80),
    'phone_raw' => clean_text($rawFields['phone'], 30),
    'car_brand' => clean_text($rawFields['car_brand'], 50),
    'car_model' => clean_text($rawFields['car_model'], 80),
    'car_year' => clean_text($rawFields['car_year'], 4),
    'service_type' => clean_text($rawFields['service_type'], 120),
    'message' => clean_text($rawFields['message'], 1200),
    'contact_method' => clean_text($rawFields['contact_method'], 20),
    'page_url' => filter_var($rawFields['page_url'], FILTER_VALIDATE_URL) ? $rawFields['page_url'] : '',
    'utm_source' => clean_text($rawFields['utm_source'], 120),
    'utm_medium' => clean_text($rawFields['utm_medium'], 120),
    'utm_campaign' => clean_text($rawFields['utm_campaign'], 120),
    'utm_content' => clean_text($rawFields['utm_content'], 120),
    'utm_term' => clean_text($rawFields['utm_term'], 120),
    'consent_version' => (string) ($config['CONSENT_VERSION'] ?? '1.0'),
    'policy_version' => (string) ($config['POLICY_VERSION'] ?? '1.0'),
    'ip' => $ip,
    'user_agent' => clean_text((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 300),
    'timestamp' => gmdate('c'),
];

$phoneDigits = normalize_phone($lead['phone_raw']);
$lead['phone'] = format_phone($phoneDigits);

$errors = [];
if ($lead['name'] === '' || text_length($lead['name']) < 2 || !preg_match('/^[\p{L}\s.\'-]{2,80}$/u', $lead['name'])) {
    $errors['name'] = 'Укажите имя.';
}

if (!preg_match('/^7\d{10}$/', $phoneDigits)) {
    $errors['phone'] = 'Укажите российский телефон в формате +7.';
}

if ($lead['message'] === '' || text_length($lead['message']) < 3) {
    $errors['message'] = 'Опишите задачу или симптом.';
}

if ($lead['car_year'] !== '') {
    $year = (int) $lead['car_year'];
    $maxYear = (int) date('Y') + 1;
    if ($year < 1980 || $year > $maxYear) {
        $errors['car_year'] = 'Проверьте год автомобиля.';
    }
}

if (!in_array($lead['contact_method'], ['call', 'whatsapp', 'telegram'], true)) {
    $errors['contact_method'] = 'Выберите способ связи.';
}

if (post_value('consent_personal_data') !== '1' || post_value('consent_policy') !== '1') {
    $errors['consents'] = 'Нужно отметить оба согласия.';
}

if ($errors) {
    json_response(422, [
        'success' => false,
        'message' => 'Проверьте поля формы.',
        'errors' => $errors,
    ]);
}

try {
    append_lead($config, $lead);
    touch_rate_limit($config, $ip);
} catch (Throwable $exception) {
    error_log('[borisoff lead] storage error: ' . $exception->getMessage());
    json_response(500, ['success' => false, 'message' => 'Не удалось сохранить заявку. Позвоните по телефону.']);
}

if (!send_email($config, $lead)) {
    error_log('[borisoff lead] email notification failed');
}

if (!send_telegram($config, $lead) && !empty($config['TELEGRAM_ENABLED'])) {
    error_log('[borisoff lead] telegram notification failed');
}

json_response(200, [
    'success' => true,
    'message' => 'Заявка отправлена. Мастер свяжется с вами, чтобы уточнить автомобиль и задачу.',
]);
