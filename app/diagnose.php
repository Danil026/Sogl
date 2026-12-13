<?php
/**
 * diagnose.php — самопроверка сервера и привязки приложения.
 *
 * Страница ничего не меняет и не показывает токены (только маски).
 * После настройки приложения файл можно удалить.
 */

declare(strict_types=1);

define('B24_APP', true);
require_once __DIR__ . '/b24.php';
require_once __DIR__ . '/contracts.php';

/* Диагностика — только администраторам приложения. */
$diagPageToken = (string)($_GET['page_token'] ?? '');
$diagUserId = 0;
if ($diagPageToken !== '') {
    $diagCtx = b24_page_ctx($diagPageToken);
    $diagUserId = (int)($diagCtx['user_id'] ?? 0);
} else {
    $diagFrame = b24_frame_auth();
    if ($diagFrame !== null) {
        $diagBoot = b24_bootstrap_user($diagFrame);
        $diagUserId = (int)($diagBoot['ctx']['user_id'] ?? 0);
    }
}
if ($diagUserId <= 0 || !b24_is_admin($diagUserId)) {
    b24_page_error(403, 'Диагностика доступна только администратору', 'Откройте приложение из Битрикс24 под администратором приложения.');
    exit;
}

$checks = [];
$fatal = false;

function b24_diag_add(array &$checks, string $title, bool $ok, string $details): void
{
    $checks[] = ['title' => $title, 'ok' => $ok, 'details' => $details];
}

/* ---------- Среда ---------- */

$phpOk = version_compare(PHP_VERSION, '7.4', '>=');
b24_diag_add($checks, 'Версия PHP', $phpOk, PHP_VERSION . ($phpOk ? '' : ' — нужна 7.4 или новее'));
$fatal = $fatal || !$phpOk;

$curlOk = function_exists('curl_init');
b24_diag_add($checks, 'Расширение cURL', $curlOk, $curlOk ? 'доступно' : 'НЕ найдено — без него приложение не работает');
$fatal = $fatal || !$curlOk;

$opensslOk = extension_loaded('openssl');
b24_diag_add($checks, 'Расширение OpenSSL', $opensslOk, $opensslOk ? 'доступно' : 'НЕ найдено — не будет работать HTTPS');

$jsonOk = function_exists('json_encode');
b24_diag_add($checks, 'Расширение JSON', $jsonOk, $jsonOk ? 'доступно' : 'НЕ найдено');

$mbOk = function_exists('mb_substr');
b24_diag_add($checks, 'Расширение mbstring', $mbOk, $mbOk ? 'доступно' : 'нет (не критично, обрежется по байтам)');

/* ---------- Хранилище ---------- */

$storage = b24_storage_dir();
$storageOk = is_dir($storage) && is_writable($storage);
b24_diag_add($checks, 'Папка хранения', $storageOk, $storage . ($storageOk ? '' : ' — нет прав на запись'));
$fatal = $fatal || !$storageOk;

$logDir = b24_storage_dir('logs');
$logOk = is_dir($logDir) && is_writable($logDir);
b24_diag_add($checks, 'Папка логов', $logOk, $logDir);

$htaccessOk = is_file($storage . '/.htaccess');
b24_diag_add(
    $checks,
    'Доступ к storage закрыт',
    $htaccessOk,
    $htaccessOk ? 'есть storage/.htaccess' : 'нет файла .htaccess (на Nginx нужен отдельный запрет в конфиге)'
);

/* ---------- Настройки ---------- */

$clientId = (string)B24_CLIENT_ID;
$secret = (string)B24_CLIENT_SECRET;
$clientOk = $clientId !== '' && strpos($clientId, 'ВАШ_') === false;
$secretOk = $secret !== '' && strpos($secret, 'ВАШ_') === false;
b24_diag_add(
    $checks,
    'client_id / client_secret',
    $clientOk && $secretOk,
    'client_id: ' . ($clientOk ? 'заполнен' : 'НЕ заполнен') . ', client_secret: ' . ($secretOk ? 'заполнен' : 'НЕ заполнен')
        . '. Нужны только для продления токена; без них приложение работает, пока открыта страница.'
);

b24_diag_add($checks, 'Режим отладки', true, B24_DEBUG ? 'B24_DEBUG = true' : 'B24_DEBUG = false');

$adminIds = b24_ids(B24_ADMIN_IDS);
b24_diag_add(
    $checks,
    'Администраторы приложения',
    (bool)$adminIds,
    $adminIds ? implode(', ', $adminIds) : 'не заданы — вкладка «Настройки» никому не видна (B24_ADMIN_IDS)'
);

$companySource = strtolower(trim((string)B24_COMPANY_SOURCE));
$companyLabel = [
    'crm'    => 'CRM → Компании (crm.company.list)',
    'lists'  => 'список Битрикс24 #' . (int)B24_COMPANIES_IBLOCK_ID,
    'manual' => 'ручной ввод',
][$companySource] ?? $companySource;
b24_diag_add($checks, 'Источник компаний', true, $companyLabel);

b24_diag_add(
    $checks,
    'Реестр договоров',
    true,
    b24_registry_enabled()
        ? 'список #' . (int)B24_REGISTRY_IBLOCK_ID
        : 'не настроен (B24_REGISTRY_IBLOCK_ID = 0) — договоры хранятся только в приложении'
);

$settings = b24_settings();
b24_diag_add(
    $checks,
    'Наблюдатели по умолчанию',
    true,
    $settings['default_auditors'] ? implode(', ', b24_ids($settings['default_auditors'])) : 'не заданы'
);
b24_diag_add(
    $checks,
    'Проверяющий по умолчанию',
    (int)$settings['default_approver'] > 0,
    (int)$settings['default_approver'] > 0
        ? 'ID ' . (int)$settings['default_approver']
        : 'не задан — будет выбран первый администратор'
);
b24_diag_add(
    $checks,
    'Персональные проверяющие',
    true,
    count((array)$settings['approvers']) . ' назначени(й)'
);

$allContracts = b24_contracts_all();
$byStatus = ['discussion' => 0, 'on_review' => 0, 'approved' => 0, 'rejected' => 0];
foreach ($allContracts as $contract) {
    $status = (string)($contract['status'] ?? 'discussion');
    if (isset($byStatus[$status])) {
        $byStatus[$status]++;
    }
}
b24_diag_add(
    $checks,
    'Договоры в приложении',
    true,
    'всего ' . count($allContracts)
        . ': обсуждение ' . $byStatus['discussion']
        . ', на проверке ' . $byStatus['on_review']
        . ', согласовано ' . $byStatus['approved']
        . ', возвращено ' . $byStatus['rejected']
);

/* ---------- Привязка к порталу ---------- */

$portal = b24_portal();
$portalOk = $portal !== null && !empty($portal['domain']);
b24_diag_add(
    $checks,
    'Привязка к Битрикс24',
    $portalOk,
    $portalOk
        ? 'домен: ' . $portal['domain'] . ', member_id: ' . (($portal['member_id'] ?? '') !== '' ? (string)$portal['member_id'] : '—')
        : 'ещё не привязано: приложение ни разу не открывали (или install.php не отработал)'
);

if ($portalOk && !empty($portal['application_token'])) {
    $token = (string)$portal['application_token'];
    b24_diag_add(
        $checks,
        'APPLICATION_TOKEN приложения',
        true,
        'сохранён: ' . substr($token, 0, 4) . '…' . substr($token, -4)
            . ', установлено: ' . (string)($portal['installed_at'] ?? '—')
    );
}

/* ---------- Сохранённые сотрудники ---------- */

$userFiles = glob(b24_storage_dir('users') . '/*.json');
$userFiles = is_array($userFiles) ? $userFiles : [];
$userRows = [];
$fresh = 0;
foreach ($userFiles as $file) {
    $data = b24_read_json($file);
    if (!is_array($data)) {
        continue;
    }
    $expiresAt = (int)($data['expires_at'] ?? 0);
    if ($expiresAt > time()) {
        $fresh++;
    }
    $userRows[] = [
        'id'      => (int)($data['user_id'] ?? 0),
        'name'    => (string)($data['user_name'] ?? ''),
        'domain'  => (string)($data['domain'] ?? ''),
        'expires' => $expiresAt,
        'endpoint'=> (string)($data['endpoint'] ?? ''),
        'scope'   => (string)($data['scope'] ?? ''),
    ];
}
usort($userRows, function (array $a, array $b): int {
    return $b['expires'] <=> $a['expires'];
});

$requiredScopes = ['task', 'tasks', 'disk', 'lists', 'user', 'im'];
$scopeText = '';
foreach ($userRows as $scopeRow) {
    if ((string)($scopeRow['scope'] ?? '') !== '') {
        $scopeText = (string)$scopeRow['scope'];
        break;
    }
}
if ($scopeText === '' && $userRows) {
    foreach ($userFiles as $scopeFile) {
        $scopeCtx = b24_read_json($scopeFile);
        if (!is_array($scopeCtx) || empty($scopeCtx['access_token'])) {
            continue;
        }
        $appInfo = b24_call($scopeCtx, 'app.info', []);
        $rawScope = $appInfo['result']['SCOPE']
            ?? $appInfo['result']['scope']
            ?? $appInfo['result']['SCOPE_LIST']
            ?? '';
        if (is_array($rawScope)) {
            $rawScope = implode(',', $rawScope);
        }
        if ((string)$rawScope !== '') {
            $scopeText = (string)$rawScope;
            break;
        }
    }
}
if ($scopeText === '') {
    b24_diag_add(
        $checks,
        'Права приложения',
        false,
        'Сохранённый scope пустой — откройте приложение из Битрикс24 заново, чтобы приложение сохранило выданные права.'
    );
} else {
    $grantedScopes = array_values(array_filter(array_map(
        static function (string $scope): string {
            return strtolower(trim($scope));
        },
        preg_split('~[,\s]+~', $scopeText) ?: []
    )));
    $missingScopes = array_values(array_diff($requiredScopes, $grantedScopes));
    b24_diag_add(
        $checks,
        'Права приложения',
        !$missingScopes,
        'Выданы: ' . implode(', ', $grantedScopes)
        . ($missingScopes ? ' · не хватает: ' . implode(', ', $missingScopes) : ' · все обязательные права есть')
    );
}

b24_diag_add(
    $checks,
    'Сохранённые сотрудники',
    true,
    count($userRows) . ' шт., с действующим токеном: ' . $fresh
);

/* ---------- Живая проверка портала (необязательно) ---------- */

$pingResult = null;
if (isset($_GET['ping']) && $userRows) {
    $latest = $userRows[0];
    $ctx = null;
    foreach ($userFiles as $file) {
        $data = b24_read_json($file);
        if (is_array($data) && (int)($data['user_id'] ?? 0) === $latest['id']) {
            $ctx = $data;
            break;
        }
    }
    if ($ctx !== null) {
        $ping = b24_call($ctx, 'profile', []);
        b24_save_user($ctx);
        $pingResult = isset($ping['error'])
            ? 'ошибка: ' . b24_error_hint($ping)
            : 'успешно, сотрудник: ' . b24_clean(($ping['result']['NAME'] ?? '') . ' ' . ($ping['result']['LAST_NAME'] ?? ''));
        b24_log('diagnose: проверка портала', ['result' => $pingResult]);
    }
}

/* ---------- Логи ---------- */

$logLines = [];
$logFile = $logDir . '/app.log';
if (is_file($logFile)) {
    $raw = (string)@file_get_contents($logFile);
    $all = preg_split('~\R~', trim($raw)) ?: [];
    $logLines = array_slice($all, -100);
}

b24_page_head('Диагностика приложения');
?>
<style>
    .item{display:flex;gap:12px;padding:11px 0;border-bottom:1px solid #eef0f4;align-items:flex-start}
    .item:last-child{border-bottom:0}
    .dot{width:10px;height:10px;border-radius:50%;margin-top:6px;flex:0 0 10px}
    .dot.ok{background:#2fa84f}
    .dot.bad{background:#d64040}
    .item__title{font-weight:600;font-size:.92rem}
    .item__details{color:#6b7280;font-size:.82rem;word-break:break-word}
    table.simple{width:100%;border-collapse:collapse;font-size:.85rem}
    table.simple th,table.simple td{text-align:left;padding:7px 8px;border-bottom:1px solid #eef0f4}
    .top{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px}
</style>
<div class="card">
    <div class="top">
        <div>
            <h1 style="margin:0">Диагностика приложения</h1>
            <div class="muted small">Согласование договоров · Битрикс24</div>
        </div>
        <div>
            <?php if ($portalOk): ?>
                <span class="badge ok">привязано</span>
            <?php else: ?>
                <span class="badge warn">не привязано</span>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($fatal): ?>
        <div class="hint">
            <strong>Есть критические проблемы.</strong> Пока они не устранены, приложение не сможет работать.
        </div>
    <?php endif; ?>

    <?php foreach ($checks as $check): ?>
        <div class="item">
            <span class="dot <?= $check['ok'] ? 'ok' : 'bad' ?>"></span>
            <div>
                <div class="item__title"><?= b24_h($check['title']) ?></div>
                <div class="item__details"><?= b24_h($check['details']) ?></div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card">
    <h2>Проверка связи с порталом</h2>
    <p class="muted small" style="margin:0 0 10px">
        Запрос выполняется от имени последнего открывавшего приложение сотрудника. Токены не выводятся.
    </p>
    <?php if ($pingResult !== null): ?>
        <p><strong><?= b24_h($pingResult) ?></strong></p>
    <?php endif; ?>
    <?php if ($userRows): ?>
        <p><a class="mono" href="?ping=1">Запустить проверку</a></p>
    <?php else: ?>
        <p class="muted">Сначала откройте приложение из Битрикс24 — тогда появится токен сотрудника.</p>
    <?php endif; ?>
</div>

<?php if ($userRows): ?>
    <div class="card">
        <h2>Сотрудники с сохранёнными токенами</h2>
        <p class="muted small" style="margin:0 0 8px">
            Для каждого сотрудника токены хранятся отдельно. Это и есть причина, по которой приложение
            работает у любого пользователя, а не только у установившего.
        </p>
        <table class="simple">
            <tr><th>ID</th><th>Сотрудник</th><th>Права</th><th>Действует до</th><th>Endpoint</th></tr>
            <?php foreach ($userRows as $row): ?>
                <tr>
                    <td><?= (int)$row['id'] ?></td>
                    <td><?= b24_h($row['name'] !== '' ? $row['name'] : '—') ?></td>
                    <td class="small"><?= b24_h($row['scope'] !== '' ? $row['scope'] : '— (переоткройте приложение)') ?></td>
                    <td><?= $row['expires'] > 0 ? b24_h(date('d.m.Y H:i', $row['expires'])) : '—' ?></td>
                    <td class="small"><?= b24_h($row['endpoint'] !== '' ? $row['endpoint'] : '—') ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
    </div>
<?php endif; ?>

<div class="card">
    <h2>Журнал (последние 25 строк)</h2>
    <?php if ($logLines): ?>
        <pre><?= b24_h(implode("\n", $logLines)) ?></pre>
    <?php else: ?>
        <p class="muted">Журнал пуст. Если приложение уже открывали, значит папка логов недоступна для записи.</p>
    <?php endif; ?>
</div>

<div class="card">
    <h2>Что делать дальше</h2>
    <ul style="margin:0 0 0 18px;padding:0">
        <li>Если «Привязка к Битрикс24» — «не привязано»: откройте приложение из левого меню Битрикс24 или нажмите «Переустановить».</li>
        <li>Если есть ошибки cURL/OpenSSL — включите расширения в панели хостинга.</li>
        <li>Если в журнале <code>insufficient_scope</code> — добавьте права <code>tasks</code>,
            <code>task</code>, <code>im</code>, <code>disk</code>, <code>user</code> и переустановите приложение.</li>
        <li>Файл <code>diagnose.php</code> после настройки можно удалить.</li>
    </ul>
</div>
<?php
b24_page_foot();
