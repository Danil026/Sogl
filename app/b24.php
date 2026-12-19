<?php
/**
 * b24.php — общие функции приложения «Согласование договоров».
 *
 * Ключевая идея (и главное исправление по сравнению с прошлой версией):
 * приложение с интерфейсом получает токены КАЖДЫЙ РАЗ, когда сотрудник
 * открывает его во фрейме Битрикс24. Токены приходят в запросе открытия
 * (AUTH_ID, REFRESH_ID, DOMAIN), выданы конкретному сотруднику и ограничены
 * его правами. Поэтому:
 *
 *   - никакого общего auth.json «от имени установившего» больше нет;
 *   - токены сохраняются отдельно для каждого сотрудника;
 *   - REST-методы вызываются от имени того, кто открыл приложение.
 *
 * Именно поэтому приложение корректно работает у любого пользователя,
 * а не только у администратора, который его установил.
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/config.php';

if (defined('B24_DEBUG') && B24_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED);
    ini_set('display_errors', '0');
}

if (!defined('B24_TOKEN_ENDPOINT')) {
    define('B24_TOKEN_ENDPOINT', 'https://oauth.bitrix24.tech/oauth/token/');
}
if (!defined('B24_TOKEN_ENDPOINT_LEGACY')) {
    define('B24_TOKEN_ENDPOINT_LEGACY', 'https://oauth.bitrix.info/oauth/token/');
}
if (!defined('B24_PAGE_TTL')) {
    define('B24_PAGE_TTL', 172800); // 2 суток
}

/* ==================================================================
 * Экранирование и вывод
 * ================================================================== */

function b24_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function b24_json(array $data, int $status = 200): void
{
    // Убираем всё, что могло попасть в буфер (предупреждения, случайный вывод),
    // иначе AJAX получит невалидный JSON.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function b24_clean($text): string
{
    $text = (string)$text;
    $text = str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], ' ', $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('~\s+~u', ' ', $text);
    return trim((string)$text);
}

/* ==================================================================
 * Хранилище
 * ================================================================== */

function b24_storage_dir(string $sub = ''): string
{
    $base = rtrim((string)B24_STORAGE_DIR, "/\\");
    if ($base === '') {
        $base = __DIR__ . '/storage';
    }

    if (!is_dir($base)) {
        @mkdir($base, 0700, true);
    }

    $guard = $base . '/.htaccess';
    if (is_dir($base) && !is_file($guard)) {
        @file_put_contents(
            $guard,
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        );
    }

    if ($sub === '') {
        return $base;
    }

    $dir = $base . DIRECTORY_SEPARATOR . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function b24_read_json(string $file): ?array
{
    if (!is_file($file)) {
        return null;
    }
    $raw = @file_get_contents($file);
    if (!is_string($raw) || trim($raw) === '') {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function b24_write_json(string $file, array $data): bool
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
    if ($json === false) {
        return false;
    }
    $tmp = $file . '.tmp' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Чтение-изменение-запись JSON-файла под блокировкой.
 * Защищает от гонки, когда один и тот же сотрудник открыл приложение
 * в двух вкладках и обе обновляют токен.
 */
function b24_update_json(string $file, callable $mutator)
{
    $dir = dirname($file);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        b24_log('storage: не удалось открыть файл', ['file' => basename($file)]);
        return null;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return null;
    }

    $raw = stream_get_contents($fp);
    $data = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    $result = $mutator($data);

    ftruncate($fp, 0);
    rewind($fp);
    fwrite(
        $fp,
        (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
    );
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    @chmod($file, 0600);

    return $result;
}

/* ==================================================================
 * Логи
 * ================================================================== */

function b24_log(string $message, array $context = []): void
{
    $dir = b24_storage_dir('logs');
    $file = $dir . '/app.log';

    if (is_file($file) && @filesize($file) > 1048576) {
        @rename($file, $file . '.1');
    }

    $line = date('c') . ' ' . (string)($_SERVER['REMOTE_ADDR'] ?? '-') . ' ' . $message;
    if ($context) {
        $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
}

/* ==================================================================
 * HTTP-клиент
 * ================================================================== */

/**
 * @return array{ok:bool,status:int,json:?array,error:?string}
 */
function b24_http(string $url, ?array $jsonPayload = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'json' => null, 'error' => 'cURL не инициализируется'];
    }

    $headers = ['Accept: application/json', 'Expect:'];
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => (bool)B24_SSL_VERIFY,
        CURLOPT_SSL_VERIFYHOST => B24_SSL_VERIFY ? 2 : 0,
        CURLOPT_USERAGENT      => 'B24ContractApp/2.0',
        CURLOPT_ENCODING       => '',
    ];

    // Если портал на этом же сервере, снаружи он по публичному IP,
    // а изнутри — по 127.0.0.1. CONNECT_TO сохраняет заголовок Host
    // (важно при нескольких сайтах на одном сервере).
    $connectTo = (string)($GLOBALS['b24_connect_to'] ?? (defined('B24_PORTAL_CONNECT_TO') ? B24_PORTAL_CONNECT_TO : ''));
    if ($connectTo !== '') {
        $parts = explode(':', $connectTo);
        $targetHost = (string)($parts[0] ?? '');
        if ($targetHost !== ''
            && preg_match('~^https?://' . preg_quote($targetHost, '~') . '(?=[:/])~i', $url)) {
            $options[CURLOPT_CONNECT_TO] = [$connectTo];
        }
    }

    if ($jsonPayload !== null) {
        $body = json_encode($jsonPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'json' => null, 'error' => 'Не удалось собрать JSON запроса'];
        }
        $headers[] = 'Content-Type: application/json; charset=utf-8';
        $headers[] = 'Content-Length: ' . strlen($body);
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    $options[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $options);

    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $curlError = $errno ? curl_error($ch) : '';
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $errno !== 0) {
        return ['ok' => false, 'status' => 0, 'json' => null, 'error' => $curlError !== '' ? $curlError : 'cURL error ' . $errno];
    }

    $json = json_decode((string)$raw, true);
    if (!is_array($json)) {
        return [
            'ok'     => false,
            'status' => $status,
            'json'   => null,
            'error'  => 'Ответ не в формате JSON (HTTP ' . $status . ')',
        ];
    }

    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'json' => $json, 'error' => null];
}

function b24_http_get(string $url, int $timeout = 30): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'cURL не инициализируется'];
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_SSL_VERIFYPEER => (bool)B24_SSL_VERIFY,
        CURLOPT_SSL_VERIFYHOST => B24_SSL_VERIFY ? 2 : 0,
        CURLOPT_USERAGENT      => 'B24ContractApp/2.0',
        CURLOPT_ENCODING       => '',
        CURLOPT_HTTPHEADER     => ['Accept: */*', 'Expect:'],
    ];
    $connectTo = (string)($GLOBALS['b24_connect_to'] ?? (defined('B24_PORTAL_CONNECT_TO') ? B24_PORTAL_CONNECT_TO : ''));
    if ($connectTo !== '') {
        $parts = explode(':', $connectTo);
        $targetHost = (string)($parts[0] ?? '');
        if ($targetHost !== ''
            && preg_match('~^https?://' . preg_quote($targetHost, '~') . '(?=[:/])~i', $url)) {
            $options[CURLOPT_CONNECT_TO] = [$connectTo];
        }
    }
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $errno = curl_errno($ch);
    $error = $errno ? curl_error($ch) : '';
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $errno !== 0) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $error ?: 'cURL error ' . $errno];
    }
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string)$body, 'error' => null];
}

/* ==================================================================
 * Домен и endpoint
 * ================================================================== */

function b24_sanitize_domain(string $domain): string
{
    $domain = trim($domain);
    $domain = preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', $domain);
    $domain = preg_replace('~[/?#].*$~s', '', (string)$domain);
    $domain = trim((string)$domain, " \t\n\r\0\x0B.");

    if ($domain === '' || !preg_match('~^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$~', $domain)) {
        return '';
    }
    return strtolower($domain);
}

/**
 * Определяет http/https по client_endpoint из установки,
 * а если его нет — по PROTOCOL, который прислал Битрикс24.
 */
function b24_protocol_from_auth(array $auth, string $domain = ''): int
{
    $endpoint = (string)($auth['client_endpoint'] ?? '');
    if (stripos($endpoint, 'https://') === 0) {
        return 1;
    }
    if (stripos($endpoint, 'http://') === 0) {
        return 0;
    }

    $protocol = (int)($auth['PROTOCOL'] ?? $_POST['PROTOCOL'] ?? $_GET['PROTOCOL'] ?? 1);
    return $protocol === 0 ? 0 : 1;
}

function b24_ctx_domain(array $ctx): string
{
    $domain = trim((string)($ctx['domain'] ?? ''));
    if ($domain === '') {
        $portal = b24_portal();
        if (is_array($portal)) {
            $domain = trim((string)($portal['domain'] ?? ''));
        }
    }
    if ($domain === '') {
        $domain = trim((string)B24_PORTAL_HOST);
    }
    if ($domain === '') {
        $endpoint = (string)($ctx['endpoint'] ?? '');
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (is_string($host) && $host !== '') {
            $domain = $host;
            $port = parse_url($endpoint, PHP_URL_PORT);
            if ($port) {
                $domain .= ':' . $port;
            }
        }
    }

    return b24_sanitize_domain($domain);
}

function b24_endpoint(string $domain, int $protocol = 1): string
{    $scheme = (string)B24_PORTAL_SCHEME;
    if ($scheme !== 'http' && $scheme !== 'https') {
        $scheme = $protocol === 0 ? 'http' : 'https';
    }

    $host = trim((string)B24_PORTAL_HOST);
    if ($host === '') {
        $host = trim($domain);
    }
    $port = (int)B24_PORTAL_PORT;
    if ($port > 0 && !preg_match('~:\d+$~', $host)) {
        $host .= ':' . $port;
    }

    return $scheme . '://' . $host . '/rest/';
}

function b24_domain_from_referer(): string
{
    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($referer === '') {
        return '';
    }
    $host = parse_url($referer, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return '';
    }
    $port = parse_url($referer, PHP_URL_PORT);
    $domain = $port ? $host . ':' . $port : $host;
    return b24_sanitize_domain($domain);
}

/* ==================================================================
 * Данные запроса открытия приложения
 * ================================================================== */

/**
 * Разбирает запрос, которым Битрикс24 открыл страницу приложения.
 * DOMAIN, PROTOCOL, APP_SID приходят в query-строке, токены — в теле POST.
 *
 * @return array|null null, если это не запрос от Битрикс24
 */
function b24_frame_auth(): ?array
{
    $get = $_GET;
    $post = $_POST;

    $authId = trim((string)($post['AUTH_ID'] ?? $get['AUTH_ID'] ?? ''));
    if ($authId === '') {
        return null;
    }

    $domain = b24_sanitize_domain((string)($get['DOMAIN'] ?? $post['DOMAIN'] ?? ''));
    if ($domain === '') {
        $domain = b24_domain_from_referer();
    }
    if ($domain === '') {
        b24_log('open: в запросе нет DOMAIN, а Referer не помог');
        return null;
    }

    $protocol = (int)($get['PROTOCOL'] ?? $post['PROTOCOL'] ?? 1);

    return [
        'domain'            => $domain,
        'protocol'          => $protocol === 0 ? 0 : 1,
        'access_token'      => $authId,
        'refresh_token'     => (string)($post['REFRESH_ID'] ?? $get['REFRESH_ID'] ?? ''),
        'expires_in'        => max(60, (int)($post['AUTH_EXPIRES'] ?? $get['AUTH_EXPIRES'] ?? 3600)),
        'application_token' => (string)($post['APPLICATION_TOKEN'] ?? $get['APPLICATION_TOKEN'] ?? ''),
        'member_id'         => (string)($post['member_id'] ?? $get['member_id'] ?? ''),
        'scope'             => (string)(
            $post['APPLICATION_SCOPE']
            ?? $get['APPLICATION_SCOPE']
            ?? $post['SCOPE']
            ?? $get['SCOPE']
            ?? $post['AUTH_SCOPE']
            ?? $get['AUTH_SCOPE']
            ?? ''
        ),
        'language'          => (string)($get['LANG'] ?? $post['LANG'] ?? ''),
    ];
}

function b24_application_token_ok(?array $portal, array $frame): bool
{
    if ($portal === null || empty($portal['application_token'])) {
        return true; // приложение ещё не «привязано» к порталу
    }
    $incoming = (string)($frame['application_token'] ?? '');
    if ($incoming === '') {
        // Старые порталы могут не присылать APPLICATION_TOKEN — не блокируем,
        // но фиксируем это в логе.
        b24_log('open: APPLICATION_TOKEN отсутствует в запросе');
        return true;
    }
    return hash_equals((string)$portal['application_token'], $incoming);
}

/* ==================================================================
 * Портал (привязка приложения)
 * ================================================================== */

function b24_portal_file(): string
{
    return b24_storage_dir() . '/portal.json';
}

function b24_portal(): ?array
{
    $portal = b24_read_json(b24_portal_file());
    return is_array($portal) ? $portal : null;
}

function b24_save_portal(array $data): bool
{
    return b24_write_json(b24_portal_file(), $data);
}

function b24_ensure_portal(array $frame, ?array $portal): array
{
    if ($portal === null) {
        $portal = [
            'domain'            => $frame['domain'],
            'member_id'         => (string)($frame['member_id'] ?? ''),
            'application_token' => (string)($frame['application_token'] ?? ''),
            'installed_at'      => date('c'),
            'updated_at'        => date('c'),
        ];
        b24_save_portal($portal);
        b24_log('portal: привязан при первом открытии', ['domain' => $portal['domain']]);
        return $portal;
    }

    $changed = false;
    if (($portal['domain'] ?? '') !== $frame['domain']) {
        $portal['domain'] = $frame['domain'];
        $changed = true;
    }
    if (empty($portal['member_id']) && !empty($frame['member_id'])) {
        $portal['member_id'] = (string)$frame['member_id'];
        $changed = true;
    }
    if (empty($portal['application_token']) && !empty($frame['application_token'])) {
        $portal['application_token'] = (string)$frame['application_token'];
        $changed = true;
    }
    if ($changed) {
        $portal['updated_at'] = date('c');
        b24_save_portal($portal);
    }

    return $portal;
}

/* ==================================================================
 * Токены пользователей
 * ================================================================== */

function b24_user_key(string $domain, string $memberId, int $userId): string
{
    return substr(hash('sha256', strtolower($domain) . '|' . $memberId . '|' . $userId), 0, 32);
}

function b24_user_file(string $key): string
{
    return b24_storage_dir('users') . '/' . $key . '.json';
}

function b24_save_user(array $ctx): bool
{
    $key = (string)($ctx['key'] ?? '');
    if ($key === '') {
        return false;
    }
    return b24_write_json(b24_user_file($key), $ctx);
}

/* ---------- Сервисный токен для записи в реестр ----------
 * Реестр — отдельный список Битрикс24, и сотрудникам не нужно давать
 * к нему доступ. Строки пишутся токеном, полученным при установке
 * (администратор), а не токеном инициатора.
 */

function b24_service_auth_file(): string
{
    return b24_storage_dir() . '/service-auth.json';
}

function b24_save_service_auth(array $auth, string $domain, int $protocol = 1): bool
{
    $accessToken = (string)($auth['access_token'] ?? '');
    $refreshToken = (string)($auth['refresh_token'] ?? '');
    if ($accessToken === '' || $refreshToken === '') {
        return false;
    }

    $endpoint = (string)($auth['client_endpoint'] ?? '');
    if ($endpoint === '') {
        $endpoint = b24_endpoint($domain, $protocol);
    }

    $ctx = [
        'domain'        => $domain,
        'protocol'      => $protocol,
        'endpoint'      => rtrim($endpoint, '/') . '/',
        'member_id'     => (string)($auth['member_id'] ?? ''),
        'user_id'       => (int)($auth['user_id'] ?? 0),
        'access_token'  => $accessToken,
        'refresh_token' => $refreshToken,
        'expires_at'    => time() + max(60, (int)($auth['expires_in'] ?? 3600)),
        'key'           => 'service',
    ];

    return b24_write_json(b24_service_auth_file(), $ctx);
}

function b24_save_service_ctx(array $ctx): void
{
    b24_write_json(b24_service_auth_file(), $ctx);
}

function b24_service_ctx(): ?array
{
    $ctx = b24_read_json(b24_service_auth_file());
    if (!is_array($ctx) || empty($ctx['access_token'])) {
        return null;
    }
    if (empty($ctx['domain'])) {
        $ctx['domain'] = b24_ctx_domain($ctx);
    }
    if (empty($ctx['endpoint']) && !empty($ctx['domain'])) {
        $ctx['endpoint'] = b24_endpoint((string)$ctx['domain'], (int)($ctx['protocol'] ?? 1));
    }
    if (empty($ctx['endpoint'])) {
        return null;
    }

    if ((int)($ctx['expires_at'] ?? 0) < time() + 60) {
        $refreshed = b24_update_json(b24_service_auth_file(), static function (array &$data) {
            if ((int)($data['expires_at'] ?? 0) < time() + 60) {
                b24_refresh($data);
            }
            return $data;
        });
        if (is_array($refreshed) && !empty($refreshed['access_token'])) {
            $ctx = $refreshed;
        }
    }

    return $ctx;
}

function b24_service_call(array &$ctx, string $method, array $params): array
{
    $service = b24_service_ctx();
    if ($service !== null) {
        $result = b24_call($service, $method, $params);
        b24_save_service_ctx($service);
        return $result;
    }
    return b24_call($ctx, $method, $params);
}

/**
 * Сначала пробуем от имени сотрудника (у него есть право «Добавление»
 * в общей папке), при отказе — сервисным токеном установщика.
 */
function b24_user_or_service_call(array &$ctx, string $method, array $params, bool $api3 = false): array
{
    $result = b24_call($ctx, $method, $params, 0, $api3);
    if (!isset($result['error'])) {
        return $result;
    }
    // REST 3.0 вызываем только от имени пользователя: сервисный контекст
    // установщика может не иметь доступа к задаче и маскирует реальную ошибку.
    if ($api3) {
        return $result;
    }
    if ((string)$result['error'] === 'NO_TOKEN') {
        return $result;
    }

    $service = b24_service_ctx();
    if ($service === null) {
        return $result;
    }

    $fallback = b24_call($service, $method, $params, 0, $api3);
    b24_save_service_ctx($service);
    return $fallback;
}

/* ---------- Токен страницы (вместо cookie-сессии) ----------
 * Cookie в iframe блокируются частью браузеров (Safari, режимы
 * «без сторонних cookie»), поэтому токены не привязываем к сессии PHP.
 * Страница получает случайный page_token, по нему AJAX находит данные.
 */

function b24_pages_dir(): string
{
    return b24_storage_dir('pages');
}

function b24_pages_cleanup(): void
{
    $dir = b24_pages_dir();
    $files = glob($dir . '/*.json');
    if (!is_array($files)) {
        return;
    }
    $limit = time() - B24_PAGE_TTL;
    $processed = 0;
    foreach ($files as $file) {
        if (++$processed > 300) {
            break;
        }
        $mtime = @filemtime($file);
        if ($mtime !== false && $mtime < $limit) {
            @unlink($file);
        }
    }
}

function b24_page_token_create(string $userKey): string
{
    $token = bin2hex(random_bytes(24));
    b24_write_json(b24_pages_dir() . '/' . $token . '.json', ['user' => $userKey, 'created' => time()]);
    b24_pages_cleanup();
    return $token;
}

function b24_page_token_load(string $token): ?array
{
    if (!preg_match('~^[a-f0-9]{48}$~', $token)) {
        return null;
    }
    $page = b24_read_json(b24_pages_dir() . '/' . $token . '.json');
    if ($page === null || empty($page['user'])) {
        return null;
    }
    return $page;
}

/* ==================================================================
 * REST API
 * ================================================================== */

function b24_refresh(array &$ctx): bool
{
    $clientId = (string)B24_CLIENT_ID;
    $clientSecret = (string)B24_CLIENT_SECRET;

    if ($clientId === '' || $clientSecret === '' || strpos($clientId, 'ВАШ_') !== false || strpos($clientSecret, 'ВАШ_') !== false) {
        b24_log('refresh: client_id/client_secret не заполнены в config.php');
        return false;
    }
    if (empty($ctx['refresh_token'])) {
        b24_log('refresh: нет refresh_token');
        return false;
    }

    $query = http_build_query([
        'grant_type'    => 'refresh_token',
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'refresh_token' => (string)$ctx['refresh_token'],
    ]);

    foreach ([B24_TOKEN_ENDPOINT, B24_TOKEN_ENDPOINT_LEGACY] as $endpoint) {
        $res = b24_http($endpoint . '?' . $query, null, 20);
        $json = $res['json'];

        if (is_array($json) && !empty($json['access_token'])) {
            $ctx['access_token'] = (string)$json['access_token'];
            if (!empty($json['refresh_token'])) {
                $ctx['refresh_token'] = (string)$json['refresh_token'];
            }
            $ctx['expires_at'] = time() + max(60, (int)($json['expires_in'] ?? 3600));
            if (!empty($json['member_id'])) {
                $ctx['member_id'] = (string)$json['member_id'];
            }
            if (!empty($json['user_id'])) {
                $ctx['user_id'] = (int)$json['user_id'];
            }
            // ВАЖНО: поле domain в ответе сервера авторизации — это адрес
            // самого сервера (oauth.bitrix24.tech), а не портала.
            // Домен портала здесь не перезаписываем.
            b24_log('refresh: токен продлён');
            return true;
        }

        b24_log('refresh: ошибка', [
            'status' => $res['status'],
            'error'  => is_array($json) ? ($json['error'] ?? '') : '',
            'desc'   => is_array($json) ? b24_clean($json['error_description'] ?? '') : (string)$res['error'],
        ]);
    }

    return false;
}

/**
 * Вызов REST-метода от имени владельца токена.
 *
 * @param array $ctx  контекст (access_token, endpoint, refresh_token, ...)
 * @param string $method например tasks.task.add
 * @param array $params параметры метода
 *
 * @return array ответ Битрикс24 или ['error' => 'TRANSPORT', ...]
 */
/**
 * Если портал стоит на этом же сервере, снаружи он доступен по публичному IP,
 * а изнутри — по 127.0.0.1 (NAT loopback). Запоминаем CONNECT_TO:
 * URL и заголовок Host остаются публичными, а TCP идёт на локальный адрес.
 */
function b24_save_portal_config(string $connectTo): void
{
    $connectTo = trim($connectTo);
    if ($connectTo === '') {
        return;
    }

    $content = "<?php\n"
        . "// Создано автоматически: портал доступен с этого же сервера.\n"
        . "if (!defined('B24_PORTAL_CONNECT_TO')) {\n"
        . "    define('B24_PORTAL_CONNECT_TO', " . var_export($connectTo, true) . ");\n"
        . "}\n";
    @file_put_contents(b24_storage_dir() . '/config.portal.php', $content, LOCK_EX);
}

function b24_try_local_portal(array &$ctx, array $transport): bool
{
    if ((string)B24_PORTAL_HOST !== '') {
        return false;
    }

    $endpoint = (string)($ctx['endpoint'] ?? '');
    $host = parse_url($endpoint, PHP_URL_HOST);
    if (!is_string($host) || filter_var($host, FILTER_VALIDATE_IP) === false || $host === '127.0.0.1') {
        return false;
    }

    $error = strtolower((string)($transport['error'] ?? ''));
    if (strpos($error, 'refused') === false
        && strpos($error, 'failed to connect') === false
        && strpos($error, 'could not connect') === false) {
        return false;
    }

    $scheme = (string)(parse_url($endpoint, PHP_URL_SCHEME) ?: 'http');
    $port = (int)(parse_url($endpoint, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
    if ($port <= 0) {
        return false;
    }

    $connectTo = $host . ':' . $port . ':127.0.0.1:' . $port;
    $GLOBALS['b24_connect_to'] = $connectTo;

    $test = b24_http(rtrim($endpoint, '/') . '/profile', [
        'auth' => (string)($ctx['access_token'] ?? ''),
    ]);
    if (!is_array($test['json'])) {
        unset($GLOBALS['b24_connect_to']);
        return false;
    }

    b24_save_portal_config($connectTo);
    b24_log('portal: подключение через 127.0.0.1', ['connect_to' => $connectTo]);
    return true;
}

function b24_call(array &$ctx, string $method, array $params = [], int $attempt = 0, bool $api3 = false): array
{
    if ((string)B24_PORTAL_HOST !== '') {
        $ctx['endpoint'] = b24_endpoint(
            (string)($ctx['domain'] ?? ''),
            (int)($ctx['protocol'] ?? 1)
        );
    }

    $token = (string)($ctx['access_token'] ?? '');
    $endpoint = rtrim((string)($ctx['endpoint'] ?? ''), '/');
    if ($api3) {
        $domain = b24_ctx_domain($ctx);
        $apiUserId = (int)($ctx['user_id'] ?? 0);
        if ($domain === '' || $apiUserId <= 0 || $token === '') {
            return [
                'error'             => 'NO_TOKEN',
                'error_description' => 'Для REST 3.0 нужен домен, ID сотрудника и токен.',
            ];
        }
        $scheme = ((int)($ctx['protocol'] ?? 1)) === 0 ? 'http' : 'https';
        // Собираем от домена, без /rest/ из endpoint — иначе получается //api.
        $endpoint = $scheme . '://' . $domain . '/rest/api/'
            . $apiUserId . '/' . rawurlencode($token);
    } elseif ($endpoint === '') {
        $domain = b24_ctx_domain($ctx);
        if ($domain !== '') {
            $scheme = ((int)($ctx['protocol'] ?? 1)) === 0 ? 'http' : 'https';
            $endpoint = $scheme . '://' . $domain . '/rest';
        }
    }

    if ($endpoint === '' || $token === '') {
        return [
            'error'             => 'NO_TOKEN',
            'error_description' => 'В запросе нет токена доступа. Откройте приложение из Битрикс24.',
        ];
    }

    $payload = $params;
    $payload['auth'] = $token;

    $res = b24_http($endpoint . '/' . $method, $payload);
    if (!is_array($res['json'])) {
        if ($attempt === 0 && b24_try_local_portal($ctx, $res)) {
            return b24_call($ctx, $method, $params, 1, $api3);
        }
        return [
            'error'             => 'TRANSPORT',
            'error_description' => (string)($res['error'] ?? 'Нет ответа от Битрикс24'),
        ];
    }

    $json = $res['json'];
    if (isset($json['error']) && is_array($json['error'])) {
        $json['error_description'] = (string)($json['error']['message'] ?? '');
        $json['error'] = (string)($json['error']['code'] ?? 'ERROR');
    }
    if (!isset($json['error'])) {
        return $json;
    }

    $json['error_description'] = b24_clean($json['error_description'] ?? '');
    $code = (string)$json['error'];

    if ($attempt === 0 && in_array($code, ['expired_token', 'invalid_token'], true)) {
        if (b24_refresh($ctx)) {
            return b24_call($ctx, $method, $params, 1, $api3);
        }
    }

    return $json;
}

/* ==================================================================
 * Пользователи
 * ================================================================== */

/**
 * Определяет сотрудника, открывшего приложение.
 * Сначала user.current (скоуп user), при нехватке прав — profile
 * (работает с базовым набором прав).
 *
 * @return array{ctx?:array, error?:array}
 */
function b24_bootstrap_user(array $frame): array
{
    $ctx = [
        'domain'        => $frame['domain'],
        'protocol'      => (int)$frame['protocol'],
        'endpoint'      => b24_endpoint($frame['domain'], (int)$frame['protocol']),
        'member_id'     => (string)$frame['member_id'],
        'user_id'       => 0,
        'user_name'     => '',
        'user_position' => '',
        'access_token'  => (string)$frame['access_token'],
        'refresh_token' => (string)$frame['refresh_token'],
        'expires_at'    => time() + (int)$frame['expires_in'],
        'scope'         => (string)$frame['scope'],
        'key'           => '',
    ];

    $me = b24_call($ctx, 'user.current', []);
    $user = [];

    if (!isset($me['error'])) {
        $user = is_array($me['result'] ?? null) ? $me['result'] : [];
    } else {
        b24_log('user.current недоступен', ['error' => $me['error']]);

        $profile = b24_call($ctx, 'profile', []);
        if (isset($profile['error'])) {
            return ['error' => $profile, 'ctx' => $ctx];
        }
        $user = is_array($profile['result'] ?? null) ? $profile['result'] : [];
    }

    $userId = (int)($user['ID'] ?? 0);
    if ($userId <= 0) {
        return [
            'error' => [
                'error'             => 'NO_USER',
                'error_description' => 'Битрикс24 не вернул идентификатор сотрудника.',
            ],
            'ctx' => $ctx,
        ];
    }

    $ctx['user_id'] = $userId;
    $ctx['user_name'] = trim((string)($user['NAME'] ?? '') . ' ' . (string)($user['LAST_NAME'] ?? ''));
    if ($ctx['user_name'] === '') {
        $ctx['user_name'] = trim((string)($user['LAST_NAME'] ?? '') . ' ' . (string)($user['NAME'] ?? ''));
    }
    $ctx['user_position'] = (string)($user['WORK_POSITION'] ?? '');
    $ctx['key'] = b24_user_key($ctx['domain'], $ctx['member_id'], $userId);

    b24_save_user($ctx);

    return ['ctx' => $ctx];
}

/**
 * Список сотрудников для выбора исполнителя.
 * Если прав на user.get нет — возвращается пустой массив,
 * приложение продолжит работать с исполнителем «я».
 */
function b24_users(array &$ctx): array
{
    $res = b24_call($ctx, 'user.get', [
        'filter' => ['ACTIVE' => true],
        'select' => ['ID', 'NAME', 'LAST_NAME', 'WORK_POSITION'],
        'sort'   => 'LAST_NAME',
        'order'  => 'ASC',
        'start'  => 0,
    ]);

    if (isset($res['error'])) {
        b24_log('user.get недоступен', ['error' => $res['error']]);
        return [];
    }

    $users = $res['result'] ?? [];
    return is_array($users) ? $users : [];
}

/* ==================================================================
 * Подсказки по ошибкам
 * ================================================================== */

function b24_error_hint(array $res): string
{
    $code = (string)($res['error'] ?? '');
    $desc = b24_clean($res['error_description'] ?? '');

    switch ($code) {
        case 'TRANSPORT':
            return 'Нет связи с Битрикс24: ' . ($desc !== '' ? $desc : 'сервер приложения не смог выполнить запрос')
                . '. Проверьте, что с хостинга доступен портал и что включено расширение cURL.';

        case 'NO_TOKEN':
            return 'Приложение открыто без токена доступа. Откройте его из левого меню Битрикс24 (не по прямой ссылке).';

        case 'expired_token':
        case 'invalid_token':
            return 'Токен доступа истёк или отозван. Обновите страницу приложения (F5).';

        case 'insufficient_scope':
            return 'Приложению не хватает прав. Обратитесь к администратору приложения.';

        case 'no_install_app':
            return 'Приложение не установлено в этом Битрикс24. Обратитесь к администратору портала.';

        case 'ERROR_TASK_CREATE_ACCESS_DENIED':
        case 'ERROR_TASK_UPDATE_ACCESS_DENIED':
            return 'Битрикс24 запретил этому сотруднику создать задачу на выбранного исполнителя '
                . '(' . ($desc !== '' ? $desc : 'недостаточно прав') . '). '
                . 'Это портальное правило, а не ошибка приложения. '
                . 'Администратор включает его в «Задачи и проекты → Ещё → Права доступа»: '
                . 'в роли сотрудника нужны права «Постановка задач сотрудникам своего отдела», '
                . '«Постановка задач начальнику своего отдела», «Постановка задач сотрудникам других отделов» '
                . 'и «Постановка задач начальникам других отделов». '
                . 'Права нужны не только на исполнителя, но и на проверяющих/наблюдателей, '
                . 'которых приложение добавляет в задачу. '
                . 'Либо выберите исполнителем себя — но проверяющих всё равно нужно иметь право добавлять.';

        case 'ERROR_CORE':
            // Самый частый отказ: в Битрикс24 сотруднику запрещено ставить задачи
            // выбранному человеку. Текст портала: «Недостаточно прав для создания
            // задачи на этого исполнителя».
            if (preg_match('~недостаточно прав|нет прав|access denied~iu', $desc)) {
                return 'Битрикс24 запретил этому сотруднику ставить задачу выбранному исполнителю ('
                    . ($desc !== '' ? $desc : 'нет прав') . '). '
                    . 'Это портальное правило, а не ошибка приложения: '
                    . 'администратор включает его в «Задачи и проекты → Ещё → Права доступа» — '
                    . 'в роли сотрудника (обычно «Менеджер») нужны права «Постановка задач сотрудникам своего отдела», '
                    . '«Постановка задач начальнику своего отдела», «Постановка задач сотрудникам других отделов» '
                    . 'и «Постановка задач начальникам других отделов». '
                    . 'Пока прав нет — выберите себя или добавьте обоих в общий проект.';
            }
            return $desc !== '' ? $desc : 'Битрикс24 отклонил создание задачи.';

        case 'ACCESS_DENIED':
            return 'Битрикс24 запретил действие: '
                . ($desc !== '' ? $desc : 'недостаточно прав') . '. '
                . 'Для назначения задачи другому сотруднику нужны права на постановку задач '
                . '(«Задачи и проекты → Ещё → Права доступа»).';

        case 'PAYMENT_REQUIRED':
            return 'В Битрикс24 закончился пробный период или подписка — REST API недоступен.';

        default:
            return $desc !== '' ? $desc : ('Ошибка Битрикс24: ' . ($code !== '' ? $code : 'неизвестная'));
    }
}

/* ==================================================================
 * Общие HTML-страницы (ошибки, «откройте из Битрикс24»)
 * ================================================================== */

function b24_base_css(): string
{
    return <<<'CSS'
*{box-sizing:border-box}
body.page{margin:0;padding:24px;background:#f4f6f8;color:#1a1a1a;
  font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:15px;line-height:1.45}
.card{background:#fff;border-radius:12px;padding:24px 28px;box-shadow:0 2px 12px rgba(0,0,0,.06);max-width:760px;margin:0 auto 20px}
h1{font-size:1.35rem;margin:0 0 10px}
h2{font-size:1.1rem;margin:0 0 12px}
p{margin:0 0 12px}
.muted{color:#6b7280}
.small{font-size:.85rem}
code,.mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:.85rem;background:#f1f3f7;padding:1px 5px;border-radius:4px}
.badge{display:inline-block;padding:2px 9px;border-radius:999px;font-size:.78rem;font-weight:600}
.badge.err{background:#fde8e8;color:#a12626}
.badge.warn{background:#fff4d6;color:#8a6100}
.badge.ok{background:#e6f7e6;color:#1d6b1d}
.hint{border-left:3px solid #2e5bff;background:#f5f8ff;padding:12px 14px;border-radius:6px;margin:14px 0}
.hint ul{margin:8px 0 0 18px;padding:0}
.hint li{margin:4px 0}
pre{background:#f1f3f7;padding:10px 12px;border-radius:8px;overflow:auto;font-size:.8rem}
a{color:#2e5bff}
CSS;
}

function b24_page_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . b24_h($title) . '</title><style>' . b24_base_css() . '</style></head><body class="page">';
}

function b24_page_foot(): void
{
    echo '</body></html>';
}

function b24_page_error(int $status, string $title, string $text, array $details = []): void
{
    http_response_code($status);
    b24_page_head($title);
    echo '<div class="card">';
    echo '<h1>' . b24_h($title) . '</h1>';
    echo '<p>' . b24_h($text) . '</p>';
    if ($details) {
        echo '<div class="hint"><ul>';
        foreach ($details as $item) {
            echo '<li>' . b24_h((string)$item) . '</li>';
        }
        echo '</ul></div>';
    }
    echo '<p class="muted small">Если приложение открыто из Битрикс24, обновите страницу.</p>';
    echo '</div>';
    b24_page_foot();
}

function b24_page_outside(): void
{
    b24_page_head('Приложение Битрикс24');
    echo '<div class="card">';
    echo '<h1>Согласование договоров</h1>';
    echo '<p>Этот адрес — обработчик локального приложения Битрикс24. '
        . 'Страница работает только внутри Битрикс24: она получает токены сотрудника '
        . 'в момент открытия приложения.</p>';
    echo '<div class="hint"><ul>';
    echo '<li>Откройте приложение из левого меню Битрикс24 — оно откроется во фрейме.</li>';
    echo '<li>Если открыть адрес напрямую в браузере, токенов нет и создать задачу нельзя.</li>';
    echo '<li>Проверка сервера: <a href="diagnose.php">diagnose.php</a>.</li>';
    echo '</ul></div>';
    echo '</div>';
    b24_page_foot();
}

/* ==================================================================
 * Идентификаторы, админы, настройки
 * ================================================================== */

/**
 * Приводит список ID из массива или строки "1,2,3" к массиву int.
 *
 * @param mixed $value
 * @return int[]
 */
function b24_ids($value): array
{
    if (is_string($value)) {
        $value = preg_split('~[,\s]+~', trim($value)) ?: [];
    }
    if (!is_array($value)) {
        return [];
    }

    $ids = [];
    foreach ($value as $item) {
        $id = (int)$item;
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

function b24_is_admin(int $userId): bool
{
    return $userId > 0 && in_array($userId, b24_ids(B24_ADMIN_IDS), true);
}

/**
 * Приводит проверяющих к списку [id, stage].
 * Принимает JSON, массив или строку "2:1,4:2".
 */
function b24_normalize_approvers($raw): array
{
    if (is_string($raw)) {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $raw = $decoded;
        } elseif (is_numeric($decoded)) {
            $raw = [['id' => (int)$decoded, 'stage' => 1]];
        } else {
            $items = preg_split('~[,\s]+~', $raw) ?: [];
            $raw = [];
            foreach ($items as $item) {
                $parts = explode(':', $item);
                $raw[] = ['id' => (int)$parts[0], 'stage' => (int)($parts[1] ?? 1)];
            }
        }
    } elseif (is_int($raw) || is_float($raw)) {
        $raw = [['id' => (int)$raw, 'stage' => 1]];
    }
    if (!is_array($raw)) {
        return [];
    }

    $out = [];
    foreach ($raw as $row) {
        if (is_array($row)) {
            $id = (int)($row['id'] ?? 0);
            $stage = (int)($row['stage'] ?? 1);
        } else {
            $id = (int)$row;
            $stage = 1;
        }
        if ($id <= 0) {
            continue;
        }
        if ($stage < 1 || $stage > 3) {
            $stage = 1;
        }
        if (!isset($out[$id])) {
            $out[$id] = ['id' => $id, 'stage' => $stage];
        }
    }

    $out = array_values($out);
    usort($out, static function (array $a, array $b): int {
        return $a['stage'] <=> $b['stage'] ?: $a['id'] <=> $b['id'];
    });

    return $out;
}

/**
 * Видит ли сотрудник все договоры (админ или из списка «доступ ко всем»).
 */
function b24_can_view_all(int $userId, ?array $settings = null): bool
{
    if ($userId <= 0) {
        return false;
    }
    if (b24_is_admin($userId)) {
        return true;
    }
    $settings = $settings ?? b24_settings();
    return in_array($userId, b24_ids($settings['view_all'] ?? []), true);
}

/**
 * Может ли сотрудник приложить скан вместо инициатора.
 */
function b24_can_upload_scan(int $userId, ?array $settings = null): bool
{
    if ($userId <= 0) {
        return false;
    }
    static $cached = null;
    if ($settings === null) {
        if ($cached === null) {
            $cached = b24_settings();
        }
        $settings = $cached;
    }
    return in_array($userId, b24_ids($settings['scan_uploaders'] ?? []), true);
}

/**
 * Может ли сотрудник согласовывать вне своей стадии (как администратор).
 */
function b24_can_approve_as_admin(int $userId, ?array $settings = null): bool
{
    if ($userId <= 0) {
        return false;
    }
    static $cached = null;
    if ($settings === null) {
        if ($cached === null) {
            $cached = b24_settings();
        }
        $settings = $cached;
    }
    return in_array($userId, b24_ids($settings['approve_as_admin'] ?? []), true);
}

function b24_settings_file(): string
{
    return b24_storage_dir() . '/settings.json';
}

/**
 * Настройки приложения, заданные администратором в вкладке «Настройки».
 * Пока админ ничего не сохранял — берутся значения из config.php.
 */
function b24_settings(): array
{
    $configuredApprover = (int)B24_DEFAULT_APPROVER_ID;
    $defaults = [
        'default_auditors'  => b24_ids(B24_DEFAULT_AUDITOR_IDS),
        'default_accomplices' => b24_ids(B24_DEFAULT_ACCOMPLICE_IDS),
        'default_approver'  => $configuredApprover,
        'default_approvers' => $configuredApprover > 0 ? [['id' => $configuredApprover, 'stage' => 1]] : [],
        'default_executor_self' => (bool)B24_DEFAULT_EXECUTOR_SELF,
        'default_executor_id'   => (int)B24_DEFAULT_EXECUTOR_ID,
        'approvers'         => [],
        'view_all'          => b24_ids(B24_VIEW_ALL_IDS),
        'scan_uploaders'    => b24_ids(B24_SCAN_UPLOADER_IDS),
        'approve_as_admin'  => b24_ids(B24_APPROVE_AS_ADMIN_IDS),
        'approvers_as_auditors' => (bool)B24_APPROVERS_AS_AUDITORS,
        'draft_max_files'   => (int)B24_DRAFT_MAX_FILES,
        'draft_max_mb'      => (int)B24_DRAFT_MAX_MB,
        'draft_extensions'  => b24_parse_extensions(B24_DRAFT_EXTENSIONS),
        'document_types'    => b24_normalize_document_types(B24_DOCUMENT_TYPES),
        'description_template_enabled' => false,
        'description_template' => (string)B24_DESCRIPTION_TEMPLATE_DEFAULT,
        'show_expand_button' => (bool)B24_SHOW_EXPAND_BUTTON,
        'app_url' => (string)B24_APP_URL,
    ];

    $saved = b24_read_json(b24_settings_file());
    if (!is_array($saved)) {
        return $defaults;
    }

    $settings = $defaults;
    if (isset($saved['default_auditors'])) {
        $settings['default_auditors'] = b24_ids($saved['default_auditors']);
    }
    if (isset($saved['default_accomplices'])) {
        $settings['default_accomplices'] = b24_ids($saved['default_accomplices']);
    }
    if (isset($saved['default_approvers'])) {
        $settings['default_approvers'] = b24_normalize_approvers($saved['default_approvers']);
    } elseif (isset($saved['default_approver'])) {
        $savedApprover = (int)$saved['default_approver'];
        $settings['default_approvers'] = $savedApprover > 0
            ? [['id' => $savedApprover, 'stage' => 1]]
            : [];
    }
    $settings['default_approver'] = $settings['default_approvers']
        ? (int)$settings['default_approvers'][0]['id']
        : 0;
    if (isset($saved['default_executor_self'])) {
        $settings['default_executor_self'] = (bool)$saved['default_executor_self'];
    }
    if (isset($saved['default_executor_id'])) {
        $settings['default_executor_id'] = max(0, (int)$saved['default_executor_id']);
    }
    if (isset($saved['view_all'])) {
        $settings['view_all'] = b24_ids($saved['view_all']);
    }
    if (isset($saved['scan_uploaders'])) {
        $settings['scan_uploaders'] = b24_ids($saved['scan_uploaders']);
    }
    if (isset($saved['approve_as_admin'])) {
        $settings['approve_as_admin'] = b24_ids($saved['approve_as_admin']);
    }
    if (isset($saved['draft_max_files'])) {
        $settings['draft_max_files'] = max(1, min(20, (int)$saved['draft_max_files']));
    }
    if (isset($saved['draft_max_mb'])) {
        $settings['draft_max_mb'] = max(1, min(100, (int)$saved['draft_max_mb']));
    }
    if (isset($saved['draft_extensions'])) {
        $extensions = b24_parse_extensions($saved['draft_extensions']);
        if ($extensions) {
            $settings['draft_extensions'] = $extensions;
        }
    }
    if (isset($saved['document_types'])) {
        $settings['document_types'] = b24_normalize_document_types($saved['document_types']);
    }
    if (isset($saved['description_template_enabled'])) {
        $settings['description_template_enabled'] = (bool)$saved['description_template_enabled'];
    }
    if (isset($saved['description_template']) && trim((string)$saved['description_template']) !== '') {
        $settings['description_template'] = (string)$saved['description_template'];
    }
    if (isset($saved['show_expand_button'])) {
        $settings['show_expand_button'] = (bool)$saved['show_expand_button'];
    }
    if (isset($saved['app_url'])) {
        $settings['app_url'] = trim((string)$saved['app_url']);
    }
    if (isset($saved['approvers_as_auditors'])) {
        $settings['approvers_as_auditors'] = (bool)$saved['approvers_as_auditors'];
    }
    if (isset($saved['approvers']) && is_array($saved['approvers'])) {
        $map = [];
        foreach ($saved['approvers'] as $initiator => $approverValue) {
            $initiator = (int)$initiator;
            $list = b24_normalize_approvers($approverValue);
            if ($initiator > 0 && $list) {
                $map[(string)$initiator] = $list;
            }
        }
        $settings['approvers'] = $map;
    }

    return $settings;
}

function b24_save_settings(array $settings): bool
{
    $defaultApprovers = b24_normalize_approvers($settings['default_approvers'] ?? []);
    if (!$defaultApprovers && (int)($settings['default_approver'] ?? 0) > 0) {
        $defaultApprovers = [['id' => (int)$settings['default_approver'], 'stage' => 1]];
    }

    $normalized = [
        'default_auditors'  => b24_ids($settings['default_auditors'] ?? []),
        'default_accomplices' => b24_ids($settings['default_accomplices'] ?? []),
        'default_approver'  => $defaultApprovers ? (int)$defaultApprovers[0]['id'] : 0,
        'default_approvers' => $defaultApprovers,
        'approvers'         => [],
        'default_executor_self' => !empty($settings['default_executor_self']),
        'default_executor_id'   => max(0, (int)($settings['default_executor_id'] ?? 0)),
        'view_all'          => b24_ids($settings['view_all'] ?? []),
        'scan_uploaders'    => b24_ids($settings['scan_uploaders'] ?? []),
        'approve_as_admin'  => b24_ids($settings['approve_as_admin'] ?? []),
        'approvers_as_auditors' => !empty($settings['approvers_as_auditors']),
        'draft_max_files'   => max(1, min(20, (int)($settings['draft_max_files'] ?? B24_DRAFT_MAX_FILES))),
        'draft_max_mb'      => max(1, min(100, (int)($settings['draft_max_mb'] ?? B24_DRAFT_MAX_MB))),
        'draft_extensions'  => b24_parse_extensions($settings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS) ?: b24_parse_extensions(B24_DRAFT_EXTENSIONS),
        'document_types'    => b24_normalize_document_types($settings['document_types'] ?? B24_DOCUMENT_TYPES),
        'description_template_enabled' => !empty($settings['description_template_enabled']),
        'description_template' => trim((string)($settings['description_template'] ?? B24_DESCRIPTION_TEMPLATE_DEFAULT)) !== ''
            ? (string)$settings['description_template']
            : (string)B24_DESCRIPTION_TEMPLATE_DEFAULT,
        'show_expand_button' => array_key_exists('show_expand_button', $settings)
            ? !empty($settings['show_expand_button'])
            : true,
        'app_url' => trim((string)($settings['app_url'] ?? B24_APP_URL)),
    ];

    if (isset($settings['approvers']) && is_array($settings['approvers'])) {
        foreach ($settings['approvers'] as $initiator => $approverValue) {
            $initiator = (int)$initiator;
            $list = b24_normalize_approvers($approverValue);
            if ($initiator > 0 && $list) {
                $normalized['approvers'][(string)$initiator] = $list;
            }
        }
    }

    return b24_write_json(b24_settings_file(), $normalized);
}

/**
 * Проверяющие по умолчанию для сотрудника (со стадиями).
 * Приоритет: персональное назначение (стадия 1) → список по умолчанию → первый админ.
 *
 * @return array<int, array{id:int,stage:int}>
 */
function b24_approvers_for(int $initiatorId, ?array $settings = null): array
{
    $settings = $settings ?? b24_settings();
    $map = $settings['approvers'] ?? [];

    if (!empty($map[(string)$initiatorId])) {
        $list = b24_normalize_approvers($map[(string)$initiatorId]);
        if ($list) {
            return $list;
        }
    }

    $defaults = b24_normalize_approvers($settings['default_approvers'] ?? []);
    if ($defaults) {
        return $defaults;
    }

    if ((int)($settings['default_approver'] ?? 0) > 0) {
        return [['id' => (int)$settings['default_approver'], 'stage' => 1]];
    }

    $admins = b24_ids(B24_ADMIN_IDS);
    return $admins ? [['id' => (int)$admins[0], 'stage' => 1]] : [];
}

/**
 * Первый проверяющий по умолчанию (для старых мест кода).
 */
function b24_approver_for(int $initiatorId, ?array $settings = null): int
{
    $list = b24_approvers_for($initiatorId, $settings);
    return $list ? (int)$list[0]['id'] : 0;
}

/* ==================================================================
 * Сотрудники (с кешем) и компании
 * ================================================================== */

function b24_users_cache_file(array $ctx): string
{
    $key = substr(hash('sha256', strtolower((string)$ctx['domain']) . '|' . (string)$ctx['member_id']), 0, 12);
    return b24_storage_dir('cache') . '/users-' . $key . '.json';
}

/**
 * Все активные сотрудники портала. Обновляется не чаще B24_USERS_CACHE_TTL.
 *
 * @return array<int, array>
 */
function b24_all_users(array &$ctx, bool $force = false): array
{
    $file = b24_users_cache_file($ctx);
    $cache = b24_read_json($file);

    if (!$force && is_array($cache) && (int)($cache['ts'] ?? 0) + (int)B24_USERS_CACHE_TTL > time()) {
        $cached = $cache['users'] ?? null;
        if (is_array($cached) && $cached) {
            return $cached;
        }
    }

    $users = [];
    $start = 0;

    for ($page = 0; $page < 20; $page++) {
        $res = b24_call($ctx, 'user.get', [
            'filter' => ['ACTIVE' => true],
            'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'WORK_POSITION'],
            'sort'   => 'LAST_NAME',
            'order'  => 'ASC',
            'start'  => $start,
        ]);

        if (isset($res['error'])) {
            b24_log('user.get: ошибка', ['error' => (string)$res['error']]);
            break;
        }

        $batch = is_array($res['result'] ?? null) ? $res['result'] : [];
        if (!$batch) {
            break;
        }

        foreach ($batch as $item) {
            $id = (int)($item['ID'] ?? 0);
            if ($id > 0 && !isset($users[$id])) {
                $users[$id] = $item;
            }
        }

        if (empty($res['next'])) {
            break;
        }
        $start = (int)$res['next'];
    }

    $users = array_values($users);
    if ($users) {
        b24_write_json($file, ['ts' => time(), 'users' => $users]);
    }

    return $users;
}

function b24_user_name(array $user): string
{
    $name = trim((string)($user['LAST_NAME'] ?? '') . ' ' . (string)($user['NAME'] ?? ''));
    if ($name === '') {
        $name = 'Сотрудник №' . (int)($user['ID'] ?? 0);
    }
    return $name;
}

/**
 * Компании для автодополнения: CRM, свой список Битрикс24 или ничего.
 *
 * @return array<int, array{id:int,title:string}>
 */
function b24_companies(array &$ctx, string $query = '', int $limit = 25): array
{
    $source = strtolower(trim((string)B24_COMPANY_SOURCE));
    $query = trim($query);
    $out = [];

    if ($source === 'crm') {
        $params = [
            'filter' => [],
            'select' => ['ID', 'TITLE'],
            'order'  => ['TITLE' => 'ASC'],
            'start'  => 0,
        ];
        if ($query !== '') {
            $params['filter']['%TITLE'] = $query;
        }

        $res = b24_call($ctx, 'crm.company.list', $params);
        if (isset($res['error'])) {
            b24_log('crm.company.list: ошибка', [
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
            return [];
        }

        foreach ((array)($res['result'] ?? []) as $item) {
            $id = (int)($item['ID'] ?? 0);
            $title = trim((string)($item['TITLE'] ?? ''));
            if ($id > 0 && $title !== '') {
                $out[] = ['id' => $id, 'title' => $title];
            }
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    if ($source === 'lists' && (int)B24_COMPANIES_IBLOCK_ID > 0) {
        $res = b24_call($ctx, 'lists.element.get', [
            'IBLOCK_TYPE_ID' => (string)B24_COMPANIES_IBLOCK_TYPE,
            'IBLOCK_ID'      => (int)B24_COMPANIES_IBLOCK_ID,
            'start'          => 0,
        ]);
        if (isset($res['error'])) {
            b24_log('lists.element.get (компании): ошибка', ['error' => (string)$res['error']]);
            return [];
        }

        $elements = $res['result'] ?? [];
        if (!is_array($elements)) {
            return [];
        }

        $needle = function_exists('mb_strtolower') ? mb_strtolower($query) : strtolower($query);
        foreach ($elements as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (int)($item['ID'] ?? (is_int($key) ? $key : 0));
            $title = trim((string)($item['NAME'] ?? ''));
            if ($title === '' && (string)B24_COMPANIES_FIELD !== 'NAME') {
                $title = trim((string)($item['PROPERTIES'][(string)B24_COMPANIES_FIELD]['VALUE'] ?? ''));
            }
            if ($id <= 0 || $title === '') {
                continue;
            }
            $haystack = function_exists('mb_strtolower') ? mb_strtolower($title) : strtolower($title);
            if ($needle !== '' && strpos($haystack, $needle) === false) {
                continue;
            }
            $out[] = ['id' => $id, 'title' => $title];
            if (count($out) >= $limit) {
                break;
            }
        }
    }

    return $out;
}

function b24_task_path(int $userId, string $taskId): string
{
    return '/company/personal/user/' . $userId . '/tasks/task/view/' . rawurlencode($taskId) . '/';
}

/* ==================================================================
 * Диск и файлы к задаче
 * ================================================================== */

function b24_disk_cache_file(array $ctx): string
{
    $key = substr(hash('sha256', 'disk|' . strtolower((string)$ctx['domain']) . '|' . (string)$ctx['member_id']), 0, 12);
    return b24_storage_dir('cache') . '/disk-' . $key . '.json';
}

/* ---------- Общая папка для сканов ----------
 * Создаётся при установке на «Общем диске». Всем сотрудникам выдаётся
 * право «Добавление» (можно загрузить скан, но нельзя удалять папку/чужие файлы).
 */

function b24_scan_config_file(): string
{
    return b24_storage_dir() . '/config.scan.php';
}

function b24_scan_write_config(int $folderId, ?int $tempFolderId = null): void
{
    $folderId = max(0, $folderId);
    $tempFolderId = $tempFolderId === null ? (int)B24_SCAN_TEMP_FOLDER_ID : max(0, $tempFolderId);
    $content = "<?php\n"
        . "// Создано install.php. Не редактируйте вручную.\n"
        . "if (!defined('B24_SCAN_FOLDER_ID')) {\n"
        . "    define('B24_SCAN_FOLDER_ID', " . $folderId . ");\n"
        . "}\n"
        . "if (!defined('B24_SCAN_TEMP_FOLDER_ID')) {\n"
        . "    define('B24_SCAN_TEMP_FOLDER_ID', " . $tempFolderId . ");\n"
        . "}\n";
    @file_put_contents(b24_scan_config_file(), $content, LOCK_EX);
}

function b24_scan_folder_exists(array &$ctx, int $folderId): bool
{
    if ($folderId <= 0) {
        return false;
    }
    $res = b24_call($ctx, 'disk.folder.get', ['id' => $folderId]);
    return !isset($res['error']) && (int)($res['result']['ID'] ?? 0) > 0;
}

function b24_disk_add_task_id(array &$ctx): int
{
    $res = b24_call($ctx, 'disk.rights.getTasks', []);
    if (isset($res['error'])) {
        return 0;
    }
    foreach ((array)($res['result'] ?? []) as $task) {
        if ((string)($task['NAME'] ?? '') === 'disk_access_add') {
            return (int)($task['ID'] ?? 0);
        }
    }
    return 0;
}

/**
 * Находит или создаёт общую папку сканов. Возвращает ID папки или 0.
 */
function b24_scan_ensure_folder(array &$ctx, bool $force = false): int
{
    $folderId = (int)B24_SCAN_FOLDER_ID;
    if (!$force && $folderId > 0 && b24_scan_folder_exists($ctx, $folderId)) {
        return $folderId;
    }

    $res = b24_call($ctx, 'disk.storage.getlist', []);
    if (isset($res['error'])) {
        b24_log('disk.storage.getlist: ошибка', ['error' => (string)$res['error']]);
        return 0;
    }

    $storages = is_array($res['result'] ?? null) ? $res['result'] : [];
    $storageId = 0;
    $fallbackId = 0;
    foreach ($storages as $storage) {
        $id = (int)($storage['ID'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        if ($fallbackId === 0) {
            $fallbackId = $id;
        }
        $entityType = strtolower((string)($storage['ENTITY_TYPE'] ?? ''));
        $storageName = (string)($storage['NAME'] ?? '');
        if ($entityType === 'common'
            || strpos($storageName, 'Общ') !== false
            || stripos($storageName, 'common') !== false) {
            $storageId = $id;
            break;
        }
    }
    if ($storageId === 0) {
        $storageId = $fallbackId;
    }
    if ($storageId <= 0) {
        return 0;
    }

    // Папка уже могла быть создана ранее — ищем по имени в корне.
    $res = b24_call($ctx, 'disk.storage.getchildren', ['id' => $storageId]);
    if (!isset($res['error'])) {
        foreach ((array)($res['result'] ?? []) as $item) {
            if ((string)($item['NAME'] ?? '') === (string)B24_SCAN_FOLDER_NAME
                && (int)($item['ID'] ?? 0) > 0) {
                $foundId = (int)$item['ID'];
                b24_scan_write_config($foundId, (int)B24_SCAN_TEMP_FOLDER_ID);
                return $foundId;
            }
        }
    }

    $addTaskId = b24_disk_add_task_id($ctx);
    $rights = $addTaskId > 0
        ? [['ACCESS_CODE' => '*', 'TASK_ID' => $addTaskId]]
        : [];

    $res = b24_call($ctx, 'disk.storage.addFolder', [
        'id'      => $storageId,
        'data'    => ['NAME' => (string)B24_SCAN_FOLDER_NAME],
        'rights'  => $rights,
    ]);
    if (isset($res['error'])) {
        b24_log('disk.storage.addFolder: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return 0;
    }

    $folderId = (int)($res['result']['ID'] ?? 0);
    if ($folderId > 0) {
        b24_scan_write_config($folderId, (int)B24_SCAN_TEMP_FOLDER_ID);
    }
    return $folderId;
}

/**
 * Папка для промежуточных сканов (до финального согласования).
 */
function b24_scan_ensure_temp_folder(array &$ctx, bool $force = false, ?int $finalFolderId = null): int
{
    $finalFolderId = $finalFolderId ?? (int)B24_SCAN_FOLDER_ID;
    $folderId = (int)B24_SCAN_TEMP_FOLDER_ID;
    if (!$force && $folderId > 0 && b24_scan_folder_exists($ctx, $folderId)) {
        return $folderId;
    }

    $res = b24_call($ctx, 'disk.storage.getlist', []);
    if (isset($res['error'])) {
        return 0;
    }
    $storageId = 0;
    $fallbackId = 0;
    foreach ((array)($res['result'] ?? []) as $storage) {
        $id = (int)($storage['ID'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        if ($fallbackId === 0) {
            $fallbackId = $id;
        }
        if (strtolower((string)($storage['ENTITY_TYPE'] ?? '')) === 'common'
            || strpos((string)($storage['NAME'] ?? ''), 'Общ') !== false) {
            $storageId = $id;
            break;
        }
    }
    if ($storageId === 0) {
        $storageId = $fallbackId;
    }
    if ($storageId <= 0) {
        return 0;
    }

    $res = b24_call($ctx, 'disk.storage.getchildren', ['id' => $storageId]);
    if (!isset($res['error'])) {
        foreach ((array)($res['result'] ?? []) as $item) {
            if ((string)($item['NAME'] ?? '') === (string)B24_SCAN_TEMP_FOLDER_NAME
                && (int)($item['ID'] ?? 0) > 0) {
                $foundId = (int)$item['ID'];
                b24_scan_write_config((int)$finalFolderId, $foundId);
                return $foundId;
            }
        }
    }

    $addTaskId = b24_disk_add_task_id($ctx);
    $rights = $addTaskId > 0 ? [['ACCESS_CODE' => '*', 'TASK_ID' => $addTaskId]] : [];
    $res = b24_call($ctx, 'disk.storage.addFolder', [
        'id'     => $storageId,
        'data'   => ['NAME' => (string)B24_SCAN_TEMP_FOLDER_NAME],
        'rights' => $rights,
    ]);
    if (isset($res['error'])) {
        b24_log('disk.storage.addFolder: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return 0;
    }

    $folderId = (int)($res['result']['ID'] ?? 0);
    if ($folderId > 0) {
        b24_scan_write_config((int)$finalFolderId, $folderId);
    }
    return $folderId;
}

/**
 * ID хранилища на Диске сотрудника (для загрузки скана).
 */
function b24_disk_storage_id(array &$ctx): int
{
    $file = b24_disk_cache_file($ctx);
    $cache = b24_read_json($file);
    if (is_array($cache) && (int)($cache['id'] ?? 0) > 0) {
        return (int)$cache['id'];
    }

    $res = b24_call($ctx, 'disk.storage.getlist', []);
    if (isset($res['error'])) {
        b24_log('disk.storage.getlist: ошибка', ['error' => (string)$res['error']]);
        return 0;
    }

    $storages = $res['result'] ?? [];
    $storageId = 0;
    if (is_array($storages)) {
        foreach ($storages as $storage) {
            $id = (int)($storage['ID'] ?? 0);
            if ($id > 0) {
                $storageId = $id;
                break;
            }
        }
    }

    if ($storageId > 0) {
        b24_write_json($file, ['id' => $storageId, 'ts' => time()]);
    }

    return $storageId;
}

/**
 * Загружает скан договора на Диск.
 *
 * @return array{file:int,url:string,name:string,error?:string}
 */
/**
 * Приводит $_FILES['field'] к списку одиночных файлов.
 */
function b24_normalize_uploaded_files($files): array
{
    if (!is_array($files) || !isset($files['name'])) {
        return [];
    }

    if (!is_array($files['name'])) {
        return [(int)($files['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE ? [] : $files];
    }

    $result = [];
    foreach ($files['name'] as $index => $name) {
        $result[] = [
            'name'     => $name,
            'type'     => $files['type'][$index] ?? '',
            'tmp_name' => $files['tmp_name'][$index] ?? '',
            'error'    => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size'     => $files['size'][$index] ?? 0,
        ];
    }
    return $result;
}

function b24_normalize_document_types($raw): array
{
    $result = [];
    foreach ((array)$raw as $key => $value) {
        if (is_array($value)) {
            $typeKey = (string)($value['key'] ?? '');
            $label = (string)($value['label'] ?? '');
        } else {
            $typeKey = (string)$key;
            $label = (string)$value;
        }
        $typeKey = strtolower(trim($typeKey));
        $typeKey = preg_replace('~[^a-z0-9_]+~', '_', $typeKey);
        $typeKey = trim((string)$typeKey, '_');
        $label = trim($label);
        if ($typeKey === '' || $label === '') {
            continue;
        }
        $base = $typeKey;
        $suffix = 2;
        while (isset($result[$typeKey])) {
            $typeKey = $base . '_' . $suffix;
            $suffix++;
        }
        $result[$typeKey] = $label;
    }

    return $result ?: (array)B24_DOCUMENT_TYPES;
}

function b24_document_types(?array $settings = null): array
{
    if ($settings === null) {
        $settings = b24_settings();
    }
    return b24_normalize_document_types($settings['document_types'] ?? B24_DOCUMENT_TYPES);
}

function b24_draft_extension(string $name): string
{
    return strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
}

function b24_render_description_template(string $template, array $vars): string
{
    $normalize = static function (string $value): string {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    };
    $lookup = [];
    foreach ($vars as $key => $value) {
        $lookup[$normalize(trim((string)$key))] = (string)$value;
    }
    $result = preg_replace_callback('~\{\{\s*([^{}]+?)\s*\}\}~u', static function (array $m) use ($lookup, $normalize): string {
        $key = $normalize(trim((string)($m[1] ?? '')));
        return array_key_exists($key, $lookup) ? $lookup[$key] : (string)($m[0] ?? '');
    }, $template);
    return is_string($result) ? $result : $template;
}

function b24_parse_extensions($value): array
{
    $items = is_array($value) ? $value : preg_split('~[,\s;]+~', (string)$value);
    $result = [];
    foreach ((array)$items as $item) {
        $item = strtolower(ltrim(trim((string)$item), '.'));
        if ($item !== '' && preg_match('~^[a-z0-9]{1,10}$~', $item)) {
            $result[$item] = $item;
        }
    }
    return array_values($result);
}

function b24_draft_allowed(string $name, ?array $extensions = null): bool
{
    if ($extensions === null) {
        $extensions = (array)(b24_settings()['draft_extensions'] ?? B24_DRAFT_EXTENSIONS);
    }
    return in_array(b24_draft_extension($name), b24_parse_extensions($extensions), true);
}

function b24_scan_allowed(string $name): bool
{
    return in_array(b24_draft_extension($name), b24_parse_extensions(B24_SCAN_EXTENSIONS), true);
}

/**
 * Загружает черновики договора во временную папку и прикрепляет к задаче.
 */
function b24_upload_draft_files(array &$ctx, int $taskId, array $files, array &$contract): array
{
    $warnings = [];
    $count = 0;
    $settings = b24_settings();
    $maxFiles = (int)($settings['draft_max_files'] ?? B24_DRAFT_MAX_FILES);
    $maxMb = (int)($settings['draft_max_mb'] ?? B24_DRAFT_MAX_MB);
    $allowed = b24_parse_extensions($settings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS);

    foreach ($files as $file) {
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($count >= $maxFiles) {
            $warnings[] = 'Можно приложить не больше ' . $maxFiles . ' черновиков.';
            break;
        }
        if (!b24_draft_allowed((string)($file['name'] ?? ''), $allowed)) {
            $warnings[] = 'Формат файла «' . (string)($file['name'] ?? '') . '» не разрешён.';
            continue;
        }
        if ((int)$file['error'] !== UPLOAD_ERR_OK) {
            $warnings[] = 'Черновик «' . (string)($file['name'] ?? '') . '» не загружен.';
            continue;
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) {
            $warnings[] = 'Черновик «' . (string)($file['name'] ?? '') . '» пустой.';
            continue;
        }
        if ($size > $maxMb * 1024 * 1024) {
            $warnings[] = 'Черновик «' . (string)($file['name'] ?? '') . '» больше '
                . $maxMb . ' МБ.';
            continue;
        }

        $name = trim((string)($file['name'] ?? 'draft'));
        $name = preg_replace('~[\\\\/]+~', '_', $name);
        if ($name === '') {
            $name = 'draft';
        }

        $upload = b24_upload_scan($ctx, (string)($file['tmp_name'] ?? ''), $name);
        if (!empty($upload['error'])) {
            $warnings[] = 'Черновик «' . $name . '»: ' . $upload['error'];
            continue;
        }

        $attach = b24_attach_scan($ctx, $taskId, (int)$upload['file']);
        if ($attach !== null) {
            $warnings[] = 'Черновик «' . $name . '» загружен, но не прикрепился к задаче.';
        }

        $contract['draft_file_ids'][] = (int)$upload['file'];
        $contract['draft_file_names'][] = $name;
        $count++;
    }

    return $warnings;
}

function b24_upload_scan(array &$ctx, string $tmpPath, string $fileName): array
{    $folderId = (int)B24_SCAN_TEMP_FOLDER_ID;
    if ($folderId <= 0) {
        $folderId = (int)B24_SCAN_FOLDER_ID;
    }
    $storageId = $folderId > 0 ? 0 : b24_disk_storage_id($ctx);
    if ($folderId <= 0 && $storageId <= 0) {
        return ['file' => 0, 'url' => '', 'name' => '', 'error' => 'Нет доступа к Диску. Приложению нужен скоуп disk.'];
    }

    $content = @file_get_contents($tmpPath);
    if (!is_string($content) || $content === '') {
        return ['file' => 0, 'url' => '', 'name' => '', 'error' => 'Не удалось прочитать загруженный файл.'];
    }

    if ($folderId > 0) {
        $res = b24_user_or_service_call($ctx, 'disk.folder.uploadfile', [
            'id'                 => $folderId,
            'data'               => ['NAME' => $fileName],
            'fileContent'        => [$fileName, base64_encode($content)],
            'generateUniqueName' => true,
        ]);
        $method = 'disk.folder.uploadfile';
    } else {
        $res = b24_user_or_service_call($ctx, 'disk.storage.uploadFile', [
            'id'                 => $storageId,
            'data'               => ['NAME' => $fileName],
            'fileContent'        => [$fileName, base64_encode($content)],
            'generateUniqueName' => true,
        ]);
        $method = 'disk.storage.uploadFile';
    }

    if (isset($res['error'])) {
        b24_log($method . ': ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return ['file' => 0, 'url' => '', 'name' => '', 'error' => b24_error_hint($res)];
    }

    $fileId = (int)($res['result']['ID'] ?? 0);
    if ($fileId <= 0) {
        return ['file' => 0, 'url' => '', 'name' => '', 'error' => 'Диск не вернул ID файла.'];
    }

    return [
        'file' => $fileId,
        'url'  => (string)($res['result']['DOWNLOAD_URL'] ?? ''),
        'name' => $fileName,
    ];
}

/**
 * Переносит файл в конечную папку (после полного согласования).
 */
function b24_move_scan(array &$ctx, int $fileId, int $folderId): bool
{
    if ($fileId <= 0 || $folderId <= 0) {
        return false;
    }

    $res = b24_user_or_service_call($ctx, 'disk.file.moveTo', [
        'id'             => $fileId,
        'targetFolderId' => $folderId,
    ]);

    if (isset($res['error'])) {
        b24_log('disk.file.moveTo: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
            'file'  => $fileId,
            'folder'=> $folderId,
        ]);
        return false;
    }

    b24_log('registry: скан перенесён в конечную папку', [
        'file'   => $fileId,
        'folder' => $folderId,
    ]);
    return true;
}

function b24_final_file_name(string $name): string
{
    $name = trim($name);
    if ($name === '') {
        return 'dogovor_согласован';
    }
    $path = pathinfo($name);
    $base = (string)($path['filename'] ?? 'dogovor');
    $ext = (string)($path['extension'] ?? '');
    if (strpos($base, '_согласован') !== false) {
        return $name;
    }
    return $base . '_согласован' . ($ext !== '' ? '.' . $ext : '');
}

function b24_final_file_name_variant(string $name, int $attempt): string
{
    $base = b24_final_file_name($name);
    if ($attempt <= 1) {
        return $base;
    }
    $path = pathinfo($base);
    $fileName = (string)($path['filename'] ?? 'dogovor');
    $ext = (string)($path['extension'] ?? '');
    return $fileName . '_' . $attempt . ($ext !== '' ? '.' . $ext : '');
}

/**
 * Копирует итоговый скан в конечную папку под именем «..._согласован».
 *
 * Перед копированием переименовываем исходный файл: copyTo копирует имя,
 * а в конечной папке уже может быть файл с таким именем. При коллизии
 * пробуем «..._согласован_2», «..._согласован_3» и т.д.
 */
function b24_copy_final_contract(array &$ctx, int $sourceId, string $sourceName, int $folderId): int
{
    if ($sourceId <= 0 || $folderId <= 0) {
        return 0;
    }

    for ($attempt = 1; $attempt <= 20; $attempt++) {
        $newName = b24_final_file_name_variant($sourceName, $attempt);

        $renameSource = b24_user_or_service_call($ctx, 'disk.file.rename', [
            'id'      => $sourceId,
            'newName' => $newName,
        ]);
        $sourceRenamed = !isset($renameSource['error']);
        if (isset($renameSource['error'])) {
            b24_log('disk.file.rename (источник): ошибка', [
                'error' => (string)$renameSource['error'],
                'desc'  => b24_clean($renameSource['error_description'] ?? ''),
                'file'  => $sourceId,
                'name'  => $newName,
            ]);
        }

        $copy = b24_user_or_service_call($ctx, 'disk.file.copyTo', [
            'id'             => $sourceId,
            'targetFolderId' => $folderId,
        ]);
        if (isset($copy['error'])) {
            $errorCode = (string)$copy['error'];
            b24_log('disk.file.copyTo: ошибка', [
                'error' => $errorCode,
                'desc'  => b24_clean($copy['error_description'] ?? ''),
                'file'  => $sourceId,
                'name'  => $newName,
            ]);
            if ($errorCode === 'DISK_OBJ_22000' && $attempt < 20) {
                continue;
            }
            return 0;
        }

        $result = $copy['result'] ?? null;
        $newId = is_array($result)
            ? (int)($result['ID'] ?? $result['id'] ?? 0)
            : (int)$result;
        if ($newId <= 0) {
            b24_log('disk.file.copyTo: пустой ID', ['result' => $result]);
            return 0;
        }

        // Если исходный файл переименовать не удалось, пробуем переименовать копию.
        if (!$sourceRenamed) {
            $renameCopy = b24_user_or_service_call($ctx, 'disk.file.rename', [
                'id'      => $newId,
                'newName' => $newName,
            ]);
            if (isset($renameCopy['error'])) {
                b24_log('disk.file.rename: ошибка', [
                    'error' => (string)$renameCopy['error'],
                    'desc'  => b24_clean($renameCopy['error_description'] ?? ''),
                    'file'  => $newId,
                    'name'  => $newName,
                ]);
            }
        }

        b24_log('registry: итоговый договор добавлен', [
            'source' => $sourceId,
            'file'   => $newId,
            'name'   => $newName,
        ]);
        return $newId;
    }

    return 0;
}

/**
 * Персональное уведомление сотруднику в Битрикс24.
 */
function b24_notify_user(array &$ctx, int $userId, string $message): void
{
    if ($userId <= 0 || trim($message) === '') {
        return;
    }
    $res = b24_user_or_service_call($ctx, 'im.notify', [
        'USER_ID' => $userId,
        'TYPE'    => 'SYSTEM',
        'MESSAGE' => $message,
    ]);
    if (isset($res['error'])) {
        b24_log('im.notify: ошибка', [
            'user'  => $userId,
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
    }
}

function b24_download_disk_file(array &$ctx, int $fileId): ?string
{
    if ($fileId <= 0) {
        return null;
    }
    $meta = b24_user_or_service_call($ctx, 'disk.file.get', ['id' => $fileId]);
    if (isset($meta['error'])) {
        b24_log('disk.file.get: ошибка', [
            'file'  => $fileId,
            'error' => (string)$meta['error'],
            'desc'  => b24_clean($meta['error_description'] ?? ''),
        ]);
        return null;
    }
    $url = (string)($meta['result']['DOWNLOAD_URL'] ?? '');
    if ($url === '') {
        return null;
    }
    if (strpos($url, 'http://') !== 0 && strpos($url, 'https://') !== 0) {
        $portal = b24_portal();
        $endpoint = is_array($portal) ? (string)($portal['client_endpoint'] ?? '') : '';
        $scheme = stripos($endpoint, 'http://') === 0 ? 'http' : 'https';
        $domain = b24_ctx_domain($ctx);
        if ($domain === '') {
            return null;
        }
        $url = $scheme . '://' . $domain . ($url[0] === '/' ? '' : '/') . $url;
    }
    $download = b24_http_get($url);
    if (!$download['ok'] || $download['body'] === '') {
        b24_log('disk.file download: ошибка', [
            'file'   => $fileId,
            'status' => (int)$download['status'],
            'error'  => (string)($download['error'] ?? ''),
        ]);
        return null;
    }
    return (string)$download['body'];
}

function b24_add_crm_company_comment(array &$ctx, int $companyId, string $text, $files = [], string $fileName = ''): void
{
    if ($companyId <= 0 || trim($text) === '') {
        return;
    }
    if (!is_array($files)) {
        $files = (int)$files > 0
            ? [['id' => (int)$files, 'name' => $fileName]]
            : [];
    }
    $fields = [
        'ENTITY_TYPE' => 'COMPANY',
        'ENTITY_ID'   => $companyId,
        'COMMENT'     => $text,
    ];
    $attachments = [];
    foreach ($files as $file) {
        $id = is_array($file) ? (int)($file['id'] ?? 0) : (int)$file;
        $name = is_array($file) ? (string)($file['name'] ?? '') : '';
        if ($id <= 0) {
            continue;
        }
        $content = b24_download_disk_file($ctx, $id);
        if ($content !== null) {
            $attachments[] = [$name !== '' ? $name : ('file-' . $id . '.pdf'), base64_encode($content)];
        } else {
            // Старый формат ссылки на файл Диска, если скачать содержимое не удалось.
            $attachments[] = 'n' . $id;
        }
    }
    if ($attachments) {
        $fields['FILES'] = $attachments;
    }
    $res = b24_user_or_service_call($ctx, 'crm.timeline.comment.add', ['fields' => $fields]);
    if (isset($res['error'])) {
        b24_log('crm.timeline.comment.add: ошибка', [
            'company' => $companyId,
            'error'   => (string)$res['error'],
            'desc'    => b24_clean($res['error_description'] ?? ''),
        ]);
    }
}

/**
 * Итоговое сообщение в задачу: текст + подписанный файл.
 * Без результатов и без дублей: либо сообщение чата с файлом,
 * либо один комментарий.
 */
function b24_post_final_message(array &$ctx, int $taskId, string $text, int $fileId): void
{
    if ($taskId <= 0) {
        return;
    }

    $chatId = 0;
    if ($fileId > 0) {
        $taskInfo = b24_user_or_service_call($ctx, 'tasks.task.get', [
            'taskId' => $taskId,
            'select' => ['CHAT_ID'],
        ]);
        if (!isset($taskInfo['error'])) {
            $chatId = (int)(
                $taskInfo['result']['task']['chatId']
                ?? $taskInfo['result']['task']['CHAT_ID']
                ?? 0
            );
        }
    }

    if ($chatId > 0 && $fileId > 0) {
        $commit = b24_user_or_service_call($ctx, 'im.disk.file.commit', [
            'DIALOG_ID' => 'chat' . $chatId,
            'FILE_ID'   => $fileId,
            'MESSAGE'   => $text,
        ]);
        if (!isset($commit['error'])) {
            b24_log('итоговое сообщение с файлом отправлено в чат', [
                'task' => $taskId, 'file' => $fileId,
            ]);
            return;
        }
        b24_log('im.disk.file.commit: ошибка, пробуем комментарий', [
            'task'  => $taskId,
            'error' => (string)$commit['error'],
            'desc'  => b24_clean($commit['error_description'] ?? ''),
        ]);
    }

    $fields = [
        'POST_MESSAGE' => $text,
        'AUTHOR_ID'    => (int)($ctx['user_id'] ?? 0),
    ];
    if ($fileId > 0) {
        $fields['UF_FORUM_MESSAGE_DOC'] = [$fileId];
    }
    $comment = b24_user_or_service_call($ctx, 'task.commentitem.add', [
        'TASKID' => $taskId,
        'FIELDS' => $fields,
    ]);
    if (isset($comment['error'])) {
        b24_log('task.commentitem.add (итог): ошибка', [
            'task'  => $taskId,
            'error' => (string)$comment['error'],
            'desc'  => b24_clean($comment['error_description'] ?? ''),
        ]);
    } else {
        b24_log('итоговое сообщение добавлено комментарием', ['task' => $taskId]);
    }
}

/**
 * Прикрепляет файл с Диска к задаче.
 *
 * @return string|null текст ошибки или null
 */
/**
 * Даёт сотрудникам чтение папки со сканами, чтобы прикреплённый файл
 * открывался у проверяющих, а не только у инициатора.
 */
function b24_share_folder_with_users(array &$ctx, int $folderId, array $userIds): void
{
    if ($folderId <= 0) {
        return;
    }
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    foreach ($userIds as $userId) {
        if ($userId <= 0) {
            continue;
        }
        $res = b24_user_or_service_call($ctx, 'disk.folder.shareToUser', [
            'id'       => $folderId,
            'userId'   => $userId,
            'taskName' => 'disk_access_read',
        ]);
        if (isset($res['error'])) {
            // Часто это «доступ уже выдан» — не считаем критичной ошибкой.
            b24_log('disk.folder.shareToUser: предупреждение', [
                'folder' => $folderId,
                'user'   => $userId,
                'error'  => (string)$res['error'],
                'desc'   => b24_clean($res['error_description'] ?? ''),
            ]);
        }
    }
}

function b24_attach_scan(array &$ctx, int $taskId, int $fileId): ?string
{    $res = b24_user_or_service_call($ctx, 'tasks.task.files.attach', [
        'taskId' => $taskId,
        'fileId' => $fileId,
    ]);

    if (isset($res['error'])) {
        b24_log('tasks.task.files.attach: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return b24_error_hint($res);
    }

    return null;
}

function b24_complete_task(array &$ctx, int $taskId): void
{
    $res = b24_user_or_service_call($ctx, 'tasks.task.complete', ['taskId' => $taskId]);
    if (isset($res['error'])) {
        b24_log('tasks.task.complete: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
    }
}

function b24_delete_task(array &$ctx, int $taskId): void
{
    if ($taskId <= 0) {
        return;
    }
    $res = b24_call($ctx, 'tasks.task.delete', ['taskId' => $taskId]);
    if (isset($res['error'])) {
        b24_log('tasks.task.delete: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
    }
}

function b24_renew_task(array &$ctx, int $taskId): void
{
    if ($taskId <= 0) {
        return;
    }
    $res = b24_user_or_service_call($ctx, 'tasks.task.renew', ['taskId' => $taskId]);
    if (isset($res['error'])) {
        b24_log('tasks.task.renew: ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
    }
}


/* ==================================================================
 * Контекст сотрудника по токену страницы
 * ================================================================== */

function b24_page_ctx(string $pageToken): ?array
{
    $page = b24_page_token_load($pageToken);
    if ($page === null) {
        return null;
    }
    $data = b24_read_json(b24_user_file((string)$page['user']));
    return is_array($data) ? $data : null;
}

/**
 * Меняет контекст сотрудника под блокировкой (там же сохраняется
 * обновлённый при продлении токен).
 */
function b24_user_mutate(string $pageToken, callable $fn)
{
    $page = b24_page_token_load($pageToken);
    if ($page === null) {
        return null;
    }
    $file = b24_user_file((string)$page['user']);
    if (!is_file($file)) {
        return null;
    }

    return b24_update_json($file, function (array &$ctx) use ($fn) {
        return $fn($ctx);
    });
}
