<?php
/**
 * install.php — страница / обработчик первоначальной установки приложения.
 *
 * Работает в двух режимах, потому что настройка приложения в Битрикс24
 * бывает двух видов:
 *
 *  1) «Приложение само завершает установку» ВЫКЛЮЧЕНО (по умолчанию).
 *     Битрикс24 присылает POST-запрос с event=ONAPPINSTALL и объектом auth
 *     (access_token, refresh_token, domain, application_token...).
 *     Скрипт сохраняет привязку к порталу и отвечает «OK».
 *
 *  2) «Приложение само завершает установку» ВКЛЮЧЕНО.
 *     Битрикс24 открывает этот адрес во фрейме и передаёт те же данные,
 *     что и странице приложения (DOMAIN в query, AUTH_ID в POST).
 *     Скрипт сохраняет привязку и вызывает BX24.installFinish().
 *
 * В обоих случаях скрипт НЕ хранит access/refresh токены установщика:
 * приложению с интерфейсом токены приходят при каждом открытии
 * (см. b24.php). Поэтому «Token mismatch» и «работает только у админа»
 * больше не возникают.
 */

declare(strict_types=1);

define('B24_APP', true);
require_once __DIR__ . '/b24.php';
require_once __DIR__ . '/registry_setup.php';

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (!is_array($error)) {
        return;
    }
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (in_array((int)($error['type'] ?? 0), $fatalTypes, true) && function_exists('b24_log')) {
        b24_log('install: FATAL', [
            'message' => (string)($error['message'] ?? ''),
            'file'    => (string)($error['file'] ?? ''),
            'line'    => (int)($error['line'] ?? 0),
        ]);
    }
});

b24_log('install: старт', [
    'method'    => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
    'has_event' => isset($_POST['event']) ? (string)$_POST['event'] : '',
    'has_auth'  => isset($_POST['auth']) || isset($_POST['AUTH_ID']) || isset($_GET['AUTH_ID']) ? 1 : 0,
]);

/* ==================================================================
 * Режим 1. Callback установки: event=ONAPPINSTALL
 * ================================================================== */

$event = strtoupper(trim((string)($_POST['event'] ?? '')));
$auth = isset($_POST['auth']) && is_array($_POST['auth']) ? $_POST['auth'] : [];

if ($event === 'ONAPPINSTALL') {
    $domain = b24_sanitize_domain((string)($auth['domain'] ?? ''));
    $appToken = (string)($auth['application_token'] ?? '');
    $memberId = (string)($auth['member_id'] ?? '');
    $protocol = b24_protocol_from_auth($auth, $domain);

    if ($domain === '' || empty($auth['access_token'])) {
        b24_log('install: в ONAPPINSTALL нет domain или access_token', ['keys' => array_keys($auth)]);
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Missing auth data';
        exit;
    }

    $portal = b24_portal();

    // Постоянный токен приложения не должен меняться. Если он не совпал —
    // запрос пришёл не от «нашего» Битрикс24 (адрес установки публичный).
    if ($portal !== null && !empty($portal['application_token']) && $appToken !== ''
        && !hash_equals((string)$portal['application_token'], $appToken)) {
        b24_log('install: APPLICATION_TOKEN не совпадает', ['domain' => $domain]);
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        exit;
    }

    // Необязательная проверка токена методом app.info (см. config.php).
    if (defined('B24_VERIFY_INSTALL') && B24_VERIFY_INSTALL) {
        $verify = b24_http(b24_endpoint($domain, $protocol) . 'app.info', ['auth' => (string)$auth['access_token']]);
        $code = is_array($verify['json']) ? (string)($verify['json']['result']['CODE'] ?? '') : '';
        if ($code === '' || $code !== (string)B24_CLIENT_ID) {
            b24_log('install: app.info не подтвердил приложение', ['code' => $code]);
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Forbidden';
            exit;
        }
    }

    $saved = b24_save_portal([
        'domain'            => $domain,
        'member_id'         => $memberId,
        'application_token' => $appToken,
        'client_endpoint'   => b24_endpoint($domain, $protocol),
        'installed_at'      => (string)($portal['installed_at'] ?? date('c')),
        'updated_at'        => date('c'),
    ]);

    if (!$saved) {
        b24_log('install: не удалось записать portal.json (права на storage?)');
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Cannot save install data';
        exit;
    }

    b24_log('install: ONAPPINSTALL обработан', ['domain' => $domain]);

    // Сервисный токен: им приложение пишет строки реестра, чтобы
    // сотрудникам не выдавать доступ к списку.
    b24_save_service_auth($auth, $domain, $protocol);

    // Создаём (или находим) реестр договоров и пишем его ID в конфиг.
    // Ошибка реестра не должна ломать установку приложения.
    $registryCtx = b24_registry_ctx_from_auth($auth, $domain, $protocol);
    $registry = b24_registry_ensure($registryCtx);
    b24_log('install: реестр', [
        'ok'      => !empty($registry['ok']) ? 1 : 0,
        'iblock'  => (int)($registry['iblock_id'] ?? 0),
        'created' => !empty($registry['created']) ? 1 : 0,
        'written' => !empty($registry['written']) ? 1 : 0,
        'errors'  => implode('; ', (array)($registry['errors'] ?? [])),
    ]);

    // Общая папка для сканов: все могут добавлять, удалять — нет.
    $scanFolderId = b24_scan_ensure_folder($registryCtx);
    $tempScanFolderId = b24_scan_ensure_temp_folder($registryCtx, false, $scanFolderId);
    b24_log('install: папка сканов', ['folder' => $scanFolderId, 'temp' => $tempScanFolderId]);

    // Ответ должен быть коротким и без HTML.
    b24_log('install: завершено', ['mode' => 'callback', 'domain' => $domain]);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'OK';
    exit;
}

/* ==================================================================
 * Режим 2. Страница открыта во фрейме (мастер установки)
 * ================================================================== */

$frame = b24_frame_auth();

if ($frame !== null) {
    $portal = b24_portal();

    if ($portal !== null && !b24_application_token_ok($portal, $frame)) {
        b24_log('install: отклонён запрос с чужим APPLICATION_TOKEN');
        b24_page_error(403, 'Запрос пришёл не от Битрикс24', 'Постоянный токен приложения не совпадает с сохранённым.');
        exit;
    }

    $portal = b24_ensure_portal($frame, $portal);

    b24_save_service_auth($frame, (string)$frame['domain'], (int)$frame['protocol']);

    $registryCtx = [
        'domain'        => $frame['domain'],
        'protocol'      => (int)$frame['protocol'],
        'endpoint'      => b24_endpoint($frame['domain'], (int)$frame['protocol']),
        'member_id'     => (string)$frame['member_id'],
        'user_id'       => 0,
        'user_name'     => '',
        'access_token'  => (string)$frame['access_token'],
        'refresh_token' => (string)$frame['refresh_token'],
        'expires_at'    => time() + (int)$frame['expires_in'],
        'key'           => '',
    ];
    $registry = b24_registry_ensure($registryCtx);
    $scanFolderId = b24_scan_ensure_folder($registryCtx);
    $tempScanFolderId = b24_scan_ensure_temp_folder($registryCtx, false, $scanFolderId);

    b24_log('install: завершено', [
        'mode' => 'frame', 'domain' => (string)$frame['domain'],
        'registry' => !empty($registry['ok']) ? 1 : 0,
        'scan' => $scanFolderId, 'temp' => $tempScanFolderId,
    ]);

    b24_page_head('Установка приложения');
    ?>
<div class="card">
    <h1>Установка приложения</h1>
    <p>Портал: <code><?= b24_h($portal['domain']) ?></code></p>
    <?php if (!empty($registry['ok'])): ?>
        <p class="muted small">
            Реестр договоров: список #<?= (int)$registry['iblock_id'] ?>
            (<?= !empty($registry['created']) ? 'создан' : 'найден' ?><?= !empty($registry['written']) ? ', ID сохранён в конфиг' : '' ?>).
        </p>
    <?php elseif (!empty($registry['errors'])): ?>
        <p class="muted small" style="color:#a12626">
            Реестр не создан: <?= b24_h(implode('; ', (array)$registry['errors'])) ?>
        </p>
    <?php endif; ?>
    <?php if ($scanFolderId > 0 && $tempScanFolderId > 0): ?>
        <p class="muted small">
            Сканы: промежуточная папка #<?= (int)$tempScanFolderId ?>,
            конечная «<?= b24_h(B24_SCAN_FOLDER_NAME) ?>» #<?= (int)$scanFolderId ?>.
        </p>
    <?php else: ?>
        <p class="muted small" style="color:#a12626">
            Папки для сканов не созданы. Проверьте права на Диск.
        </p>
    <?php endif; ?>
    <p id="status">Сообщаем Битрикс24, что установка завершена…</p>
    <p class="muted small" id="fallback" style="display:none">
        Если окно не закрылось само, нажмите кнопку ещё раз.
    </p>
    <button type="button" id="finish"
            style="background:#2e5bff;color:#fff;border:0;padding:11px 26px;border-radius:8px;font-size:1rem;cursor:pointer">
        Завершить установку
    </button>
</div>
<script src="https://api.bitrix24.tech/api/v1/"></script>
<script>
(function () {
    var statusEl = document.getElementById('status');
    var fallbackEl = document.getElementById('fallback');
    var button = document.getElementById('finish');

    function finish() {
        if (window.BX24 && typeof BX24.installFinish === 'function') {
            statusEl.textContent = 'Установка завершена, открываем приложение…';
            BX24.installFinish();
        } else {
            statusEl.textContent = 'Не загрузилась библиотека BX24. Перезагрузите страницу.';
            fallbackEl.style.display = '';
        }
    }

    button.addEventListener('click', finish);

    if (window.BX24 && typeof BX24.init === 'function') {
        BX24.init(function () {
            setTimeout(finish, 300);
        });
    } else {
        statusEl.textContent = 'Ожидание библиотеки Битрикс24…';
        setTimeout(function () {
            if (window.BX24 && typeof BX24.init === 'function') {
                BX24.init(function () { setTimeout(finish, 300); });
            } else {
                statusEl.textContent = 'Библиотека BX24 не загрузилась.';
                fallbackEl.style.display = '';
            }
        }, 1500);
    }
})();
</script>
    <?php
    b24_page_foot();
    exit;
}

/* ==================================================================
 * Режим 3. Любой другой запрос — просто 200 OK
 * (раньше здесь была ошибка «Not an install event», которая ломала
 *  открытие приложения, если обработчиком был указан install.php)
 * ================================================================== */

b24_log('install: запрос без event и без AUTH_ID — отвечаем OK', [
    'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
]);

header('Content-Type: text/html; charset=utf-8');
http_response_code(200);
b24_page_head('Установка приложения');
?>
<div class="card">
    <h1>Согласование договоров</h1>
    <p>Этот адрес используется Битрикс24 только для установки приложения.</p>
    <p class="muted small">
        Если вы попали сюда по прямой ссылке — откройте приложение из левого меню Битрикс24.
        Настройки приложения: «Путь для первоначальной установки» → <code>install.php</code>,
        «Путь вашего обработчика» → <code>index.php</code>.
    </p>
    <p class="muted small">Проверка сервера: <a href="diagnose.php">diagnose.php</a></p>
</div>
<?php
b24_page_foot();
