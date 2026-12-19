<?php
/**
 * index.php — приложение «Согласование договоров».
 *
 * Логика:
 *   1. сотрудник создаёт согласование: компания, исполнители, наблюдатели;
 *   2. приложение создаёт задачу в Битрикс24 и строку реестра в списке;
 *   3. обсуждение идёт в задаче;
 *   4. инициатор возвращается в приложение, нажимает «Согласовано»
 *      и прикладывает скан договора;
 *   5. проверяющий (назначается в настройках) нажимает «Всё верно» —
 *      договор согласован, задача закрывается.
 */

declare(strict_types=1);

ob_start();

define('B24_APP', true);
require_once __DIR__ . '/b24.php';
require_once __DIR__ . '/contracts.php';
require_once __DIR__ . '/registry_setup.php';
require_once __DIR__ . '/actions.php';

/* ==================================================================
 * AJAX
 * ================================================================== */

$requestMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_POST['action'] ?? '');

if ($requestMethod === 'POST' && $action !== '') {
    switch ($action) {
        case 'companies':
            b24_action_companies();
            break;
        case 'create_contract':
            b24_action_create_contract();
            break;
        case 'confirm_contract':
            b24_action_confirm_contract();
            break;
        case 'approve_contract':
            b24_action_approve_contract();
            break;
        case 'reject_contract':
            b24_action_reject_contract();
            break;
        case 'archive_contract':
            b24_action_archive_contract();
            break;
        case 'restore_contract':
            b24_action_restore_contract();
            break;
        case 'contract_details':
            b24_action_contract_details();
            break;
        case 'contracts':
            b24_action_contracts();
            break;
        case 'save_settings':
            b24_action_save_settings();
            break;
        case 'setup_registry':
            b24_action_setup_registry();
            break;
    }
    b24_json(['error' => 'Неизвестное действие'], 400);
}

/* ==================================================================
 * Открытие приложения
 * ================================================================== */

$frame = b24_frame_auth();
if ($frame === null) {
    b24_page_outside();
    exit;
}

$portal = b24_portal();
if ($portal !== null && !b24_application_token_ok($portal, $frame)) {
    b24_log('open: отклонён запрос с чужим APPLICATION_TOKEN');
    b24_page_error(403, 'Запрос пришёл не от Битрикс24', 'Постоянный токен приложения не совпадает с сохранённым.');
    exit;
}

$portal = b24_ensure_portal($frame, $portal);

$boot = b24_bootstrap_user($frame);
if (isset($boot['error'])) {
    $error = $boot['error'];
    b24_log('open: не удалось получить сотрудника', [
        'error' => (string)($error['error'] ?? ''),
        'desc'  => b24_clean($error['error_description'] ?? ''),
    ]);
    b24_page_error(
        502,
        'Не удалось подключиться к Битрикс24',
        b24_error_hint($error),
        [
            'Код ошибки: ' . (string)($error['error'] ?? 'неизвестен'),
            'Портал: ' . $portal['domain'],
            'Проверьте права приложения: task, user, crm, lists, disk.',
        ]
    );
    exit;
}

$ctx = $boot['ctx'];

if (!is_file(b24_user_file((string)$ctx['key']))) {
    b24_page_error(
        500,
        'Нет прав на запись',
        'Приложение не может сохранить токены сотрудника в папку storage.',
        [
            'Проверьте права на папку: ' . b24_storage_dir(),
            'Можно вынести хранилище за пределы сайта: B24_STORAGE_DIR в config.php.',
        ]
    );
    exit;
}

$users = b24_all_users($ctx);
b24_save_user($ctx);

$usersById = [];
foreach ($users as $user) {
    $usersById[(int)($user['ID'] ?? 0)] = $user;
}
$me = (int)$ctx['user_id'];
$selfName = (string)$ctx['user_name'];
$isAdmin = b24_is_admin($me);
$settings = b24_settings();
$formApproverText = b24_contract_approvers_text(['approvers' => b24_approvers_for($me)]);
$viewAll = b24_can_view_all($me, $settings);
$domain = (string)$ctx['domain'];
$expiresAt = (int)$ctx['expires_at'];
$pageToken = b24_page_token_create((string)$ctx['key']);

$companySource = strtolower(trim((string)B24_COMPANY_SOURCE));
if (!in_array($companySource, ['crm', 'lists', 'manual'], true)) {
    $companySource = 'manual';
}

b24_contracts_sync_registry($ctx);

$contracts = b24_contracts_visible_list(b24_contracts_all(), $me, $viewAll);
$nextContractNumber = b24_contract_next_number();

$pendingApprovals = 0;
$reworkCount = 0;
foreach ($contracts as $contract) {
    if (b24_contract_can_approve($contract, $me)) {
        $pendingApprovals++;
    }
    if ((string)($contract['status'] ?? '') === 'rejected') {
        $reworkCount++;
    }
}

$defaultFilter = $viewAll ? 'active' : ($pendingApprovals > 0 ? 'mine-approval' : 'mine-active');
$initialTab = (string)($_GET['tab'] ?? '') === 'contracts' ? 'contracts' : 'new';
$allowedFilters = [
    'all', 'mine', 'active', 'review', 'rework', 'done', 'archive',
    'mine-all', 'mine-active', 'mine-approval', 'mine-rework', 'mine-done', 'mine-archive',
];
$requestedFilter = (string)($_GET['filter'] ?? '');
if (in_array($requestedFilter, $allowedFilters, true)) {
    $defaultFilter = $requestedFilter;
}
$openContractId = (string)($_GET['open'] ?? '');

$rowsHtml = b24_contract_rows_html($contracts, $me, $isAdmin);

/* Предзаполнение наблюдателей из настроек. */
$auditorPreselect = [];
foreach (b24_ids($settings['default_auditors'] ?? []) as $auditorId) {
    if (isset($usersById[$auditorId])) {
        $auditorPreselect[] = ['id' => $auditorId, 'name' => b24_user_name($usersById[$auditorId])];
    }
}

$accomplicePreselect = [];
foreach (b24_ids($settings['default_accomplices'] ?? []) as $accompliceId) {
    if (isset($usersById[$accompliceId])) {
        $accomplicePreselect[] = ['id' => $accompliceId, 'name' => b24_user_name($usersById[$accompliceId])];
    }
}

$formExecutorId = array_key_exists('default_executor_self', $settings)
    ? (!empty($settings['default_executor_self']) ? $me : (int)($settings['default_executor_id'] ?? 0))
    : $me;
if ($formExecutorId > 0 && !isset($usersById[$formExecutorId])) {
    $formExecutorId = 0;
}

$executorPreselect = [];

$viewAllPreselect = [];
foreach (b24_ids($settings['view_all'] ?? []) as $viewAllId) {
    if (isset($usersById[$viewAllId])) {
        $viewAllPreselect[] = ['id' => $viewAllId, 'name' => b24_user_name($usersById[$viewAllId])];
    }
}

$scanUploaderPreselect = [];
foreach (b24_ids($settings['scan_uploaders'] ?? []) as $scanUploaderId) {
    if (isset($usersById[$scanUploaderId])) {
        $scanUploaderPreselect[] = ['id' => $scanUploaderId, 'name' => b24_user_name($usersById[$scanUploaderId])];
    }
}

$approveAdminPreselect = [];
foreach (b24_ids($settings['approve_as_admin'] ?? []) as $approveAdminId) {
    if (isset($usersById[$approveAdminId])) {
        $approveAdminPreselect[] = ['id' => $approveAdminId, 'name' => b24_user_name($usersById[$approveAdminId])];
    }
}

$draftMaxFiles = (int)($settings['draft_max_files'] ?? B24_DRAFT_MAX_FILES);
$draftMaxMb = (int)($settings['draft_max_mb'] ?? B24_DRAFT_MAX_MB);
$draftExtensionsText = implode(', ', b24_parse_extensions($settings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS));
$draftDefaultExtensionsText = implode(', ', b24_parse_extensions(B24_DRAFT_EXTENSIONS));
$descriptionTemplateEnabled = !empty($settings['description_template_enabled']);
$descriptionTemplate = (string)($settings['description_template'] ?? B24_DESCRIPTION_TEMPLATE_DEFAULT);
$showExpandButton = array_key_exists('show_expand_button', $settings)
    ? !empty($settings['show_expand_button'])
    : true;
$appUrlSetting = (string)($settings['app_url'] ?? B24_APP_URL);
$defaultExecutorSelf = array_key_exists('default_executor_self', $settings)
    ? !empty($settings['default_executor_self'])
    : true;
$defaultExecutorId = (int)($settings['default_executor_id'] ?? 0);
if ($defaultExecutorSelf) {
    $defaultExecutorId = $me;
}

/* Крайний срок: дата по умолчанию пустая и обязательна, время — 16:50. */
$defaultDeadlineTime = '16:50';
$defaultDeadlineDate = '';

/**
 * Опции для select «сотрудник».
 */
function b24_select_users(array $users, int $selectedId = 0, bool $withEmpty = false): string
{
    $html = $withEmpty ? '<option value="">— выберите —</option>' : '';
    foreach ($users as $user) {
        $id = (int)($user['ID'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $name = b24_user_name($user);
        $position = trim((string)($user['WORK_POSITION'] ?? ''));
        $label = $name . ($position !== '' ? ' — ' . $position : '');
        $html .= '<option value="' . $id . '"' . ($id === $selectedId ? ' selected' : '') . '>'
            . b24_h($label) . '</option>';
    }
    return $html;
}

/**
 * Компактный выбор сотрудников: поле с выбранными + выпадающий список.
 *
 * @param array $options firstRole, locked, placeholder
 */
function b24_people_picker(string $name, array $users, array $preselect, array $options = []): string
{
    $config = [
        'name'      => $name,
        'preselect' => array_values($preselect),
    ];
    if (!empty($options['firstRole'])) {
        $config['firstRole'] = (string)$options['firstRole'];
    }
    if (!empty($options['locked'])) {
        $config['locked'] = true;
    }

    $locked = !empty($options['locked']);
    $placeholder = (string)($options['placeholder'] ?? 'Выберите сотрудников');

    $html = '<div class="people' . ($locked ? ' is-locked' : '') . '" data-people="'
        . b24_h(json_encode($config, JSON_UNESCAPED_UNICODE)) . '">';

    $html .= '<div class="people__control" data-control tabindex="0" role="button" aria-haspopup="listbox">'
        . '<span class="people__chips" data-chips></span>'
        . '<span class="people__placeholder" data-placeholder>' . b24_h($placeholder) . '</span>'
        . '<span class="people__caret">▾</span>'
        . '</div>';

    $html .= '<div class="people__dropdown" data-dropdown>'
        . '<input type="search" class="people__search" placeholder="Найти сотрудника…" data-search>'
        . '<div class="people__list" data-list>';

    foreach ($users as $user) {
        $id = (int)($user['ID'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $html .= '<label class="people__item" data-id="' . $id . '" data-name="' . b24_h(b24_user_name($user)) . '">'
            . '<input type="checkbox" value="' . $id . '">'
            . '<span>' . b24_h(b24_user_name($user)) . '</span>'
            . '<span class="pos">' . b24_h((string)($user['WORK_POSITION'] ?? '')) . '</span>'
            . '</label>';
    }

    $html .= '</div>'
        . '<div class="people__footer"><button type="button" class="btn-small btn-ghost" data-done>Готово</button></div>'
        . '</div></div>';

    return $html;
}


$mapRows = '';
foreach ((array)$settings['approvers'] as $initiatorId => $assignedApprovers) {
    $initiatorId = (int)$initiatorId;
    foreach (b24_normalize_approvers($assignedApprovers) as $assigned) {
        $approverId = (int)$assigned['id'];
        $stage = (int)$assigned['stage'];

        $mapRows .= '<div class="map-row">'
            . '<select data-map-initiator>' . b24_select_users($users, $initiatorId) . '</select>'
            . '<span class="map-arrow">→</span>'
            . '<select data-map-approver>' . b24_select_users($users, $approverId) . '</select>'
            . '<select class="stage" data-map-stage>';
        for ($stageOption = 1; $stageOption <= 3; $stageOption++) {
            $mapRows .= '<option value="' . $stageOption . '"'
                . ($stageOption === $stage ? ' selected' : '') . '>Стадия ' . $stageOption . '</option>';
        }
        $mapRows .= '</select>'
            . '<button type="button" class="map-remove" data-map-remove title="Удалить">×</button>'
            . '</div>';
    }
}

$initials = '';
$parts = preg_split('~\s+~u', $selfName) ?: [];
foreach ($parts as $part) {
    if ($part !== '') {
        $initials .= function_exists('mb_substr') ? mb_substr($part, 0, 1) : substr($part, 0, 1);
    }
    if ((function_exists('mb_strlen') ? mb_strlen($initials) : strlen($initials)) >= 2) {
        break;
    }
}
$initials = function_exists('mb_strtoupper') ? mb_strtoupper($initials) : strtoupper($initials);

header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Согласование договоров</title>
    <script src="https://api.bitrix24.tech/api/v1/"></script>
    <script>
        if (typeof window.BX24 === 'undefined') {
            var b24Fallback = document.createElement('script');
            b24Fallback.src = 'https://api.bitrix24.com/api/v1/';
            document.head.appendChild(b24Fallback);
        }
    </script>
    <style>
        *{box-sizing:border-box}
        body{margin:0;padding:18px;background:#f4f6f8;color:#1a1a1a;
            font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:15px;line-height:1.45}
        .wrap{max-width:none;width:100%;margin:0}
        .expand-btn{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:0;border-radius:999px;
            background:#2e5bff;color:#fff;font-size:.8rem;font-weight:600;cursor:pointer;
            box-shadow:0 4px 14px rgba(46,91,255,.28)}
        .expand-btn:hover{background:#2448d8}
        .topbar-right{display:flex;flex-direction:column;align-items:flex-end;gap:8px}
        .topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;
            margin-bottom:14px;flex-wrap:wrap}
        h1{font-size:1.3rem;margin:0 0 2px}
        h2{font-size:1.02rem;margin:0 0 10px}
        .muted{color:#6b7280}
        .small{font-size:.82rem}
        .user{display:flex;align-items:center;gap:10px;background:#fff;border-radius:999px;
            padding:5px 14px 5px 5px;box-shadow:0 1px 6px rgba(0,0,0,.06)}
        .avatar{width:32px;height:32px;border-radius:50%;background:#2e5bff;color:#fff;display:flex;
            align-items:center;justify-content:center;font-weight:600;font-size:.78rem}
        .user__name{font-weight:600;font-size:.88rem}
        .tabs{display:flex;gap:6px;margin-bottom:14px;flex-wrap:wrap}
        .tab{background:none;border:1px solid #dfe3ec;border-radius:999px;padding:7px 16px;
            font-size:.88rem;cursor:pointer;color:#4b5563;display:flex;align-items:center;gap:7px}
        .tab:hover{border-color:#b9c6ff}
        .tab.is-active{background:#2e5bff;border-color:#2e5bff;color:#fff}
        .tab .count{background:rgba(255,255,255,.25);border-radius:999px;padding:0 7px;font-size:.75rem}
        .tab .count--rework{background:#ffd8bf;color:#8a3b00}
        .card{background:#fff;border-radius:12px;padding:20px 22px;box-shadow:0 2px 12px rgba(0,0,0,.06);
            margin-bottom:16px}
        .panel{display:none}
        .panel.is-active{display:block}
        .field{margin-bottom:16px}
        .field > label{display:block;font-weight:500;margin-bottom:6px;font-size:.9rem}
        .field .help{color:#8b93a1;font-size:.78rem;margin-top:5px}
        .field.is-invalid > label,
        .field.is-invalid .field-head > label:first-child{color:#c02626}
        .field.is-invalid input[type=text],
        .field.is-invalid input[type=date],
        .field.is-invalid input[type=time],
        .field.is-invalid select,
        .field.is-invalid textarea,
        .field.is-invalid .people__control{border-color:#d64040;box-shadow:0 0 0 2px rgba(214,64,64,.12)}
        .row2{display:grid;grid-template-columns:1fr 1fr;gap:16px}
        @media (max-width:760px){.row2{grid-template-columns:1fr}}
        input[type=text],input[type=date],input[type=time],input[type=search],select,textarea{
            width:100%;padding:10px 12px;border:1px solid #ccd0d9;border-radius:8px;font-size:.94rem;
            font-family:inherit;background:#fff}
        .field textarea{resize:vertical;min-height:152px}
        .template-vars{margin:6px 0 0;padding:10px 12px;background:#f7f8fb;border:1px solid #e4e7ef;
            border-radius:8px;font-size:.8rem;line-height:1.55;color:#4b5563;white-space:pre;overflow-x:auto}
        .date-row{display:flex;gap:8px;align-items:center}
        .date-row input[type=date]{flex:1 1 auto}
        .date-row input[type=time]{flex:0 0 120px}
        input:disabled{background:#f3f4f7;color:#9aa1ad}
        .btn{background:#2e5bff;color:#fff;border:0;padding:11px 24px;font-size:.95rem;border-radius:8px;cursor:pointer}
        .btn:hover{background:#1e46d9}
        .btn:disabled{background:#99a8cc;cursor:not-allowed}
        .btn-small{background:#2e5bff;color:#fff;border:0;padding:6px 12px;font-size:.8rem;border-radius:7px;cursor:pointer}
        .btn-small:hover{background:#1e46d9}
        .btn-small.btn-ok{background:#1f9d4d}
        .btn-small.btn-ok:hover{background:#178040}
        .btn-small.btn-ghost{background:#eef1f6;color:#374151}
        .btn-small.btn-ghost:hover{background:#e3e7ef}
        .btn-small.btn-danger{background:#d92d20;color:#fff}
        .btn-small.btn-danger:hover{background:#b42318}
        .btn-ghost{background:#eef1f6;color:#2e5bff;border:0;padding:9px 18px;border-radius:8px;cursor:pointer;font-size:.9rem}
        .link{color:#2e5bff;text-decoration:none;font-size:.85rem}
        .link:hover{text-decoration:underline}
        .msg{display:none;padding:11px 14px;border-radius:8px;margin-top:12px;font-size:.88rem}
        .msg.ok{display:block;background:#e6f7e6;color:#1d6b1d;border:1px solid #b8e0b8}
        .msg.err{display:block;background:#fde8e8;color:#a12626;border:1px solid #f5b8b8}
        .msg.warn{display:block;background:#fff4d6;color:#8a6100;border:1px solid #f0dca0}
        /* компании */
        .combo{position:relative}
        .combo__list{position:absolute;z-index:30;left:0;right:0;top:calc(100% + 4px);background:#fff;
            border:1px solid #dfe3ec;border-radius:10px;box-shadow:0 8px 24px rgba(16,24,40,.12);
            max-height:260px;overflow:auto;display:none}
        .combo__list.is-open{display:block}
        .combo__item{padding:9px 12px;cursor:pointer;font-size:.9rem}
        .combo__item:hover{background:#f5f8ff}
        .combo__empty{padding:9px 12px;color:#8b93a1;font-size:.86rem}
        .company-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
        .company-row .combo{flex:1 1 320px}
        .checkbox{display:inline-flex;align-items:center;gap:8px;font-size:.86rem;color:#374151;cursor:pointer}
        /* people picker: поле с выбранными + выпадающий список */
        .field-head{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:6px}
        .field-head > label:first-child{font-weight:500;font-size:.9rem}
        .people{position:relative}
        .people__control{display:flex;align-items:center;gap:6px;flex-wrap:wrap;width:100%;min-height:44px;
            padding:8px 34px 8px 10px;border:1px solid #ccd0d9;border-radius:8px;background:#fff;
            cursor:pointer;text-align:left;position:relative}
        .people__control:hover{border-color:#b9c6ff}
        .people.is-open .people__control{border-color:#2e5bff}
        .people.is-locked .people__control{background:#f7f8fa;cursor:default;border-color:#e2e6ee}
        .people__chips{display:flex;gap:6px;flex-wrap:wrap}
        .chip{display:inline-flex;align-items:center;gap:6px;background:#e8ecff;color:#26356e;
            border-radius:999px;padding:4px 8px;font-size:.8rem;max-width:100%}
        .chip--first{background:#2e5bff;color:#fff}
        .chip__name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .chip__role{font-size:.7rem;opacity:.85}
        .chip button{background:none;border:0;cursor:pointer;color:inherit;font-size:1rem;line-height:1;
            padding:0 2px;opacity:.8}
        .chip button:hover{opacity:1}
        .people__placeholder{color:#9aa1ad;font-size:.9rem}
        .people__caret{position:absolute;right:12px;top:50%;transform:translateY(-50%);color:#8b93a1;font-size:.8rem}
        .people__dropdown{position:absolute;z-index:50;left:0;right:0;top:calc(100% + 6px);background:#fff;
            border:1px solid #dfe3ec;border-radius:10px;box-shadow:0 14px 34px rgba(16,24,40,.18);
            padding:10px;display:none}
        .people.is-open .people__dropdown{display:block}
        .people__search{margin-bottom:8px}
        .people__list{max-height:240px;overflow:auto;border-top:1px solid #eef0f4}
        .people__item{display:flex;gap:9px;align-items:center;padding:7px 4px;cursor:pointer;
            border-bottom:1px solid #f1f3f7;font-size:.88rem}
        .people__item:hover{background:#f5f8ff}
        .people__item input{width:16px;height:16px;flex:0 0 16px}
        .people__item .pos{color:#8b93a1;font-size:.78rem;margin-left:auto;text-align:right}
        .people__footer{display:flex;justify-content:flex-end;padding-top:8px}
        .people__hint{color:#8b93a1;font-size:.76rem;margin-top:6px}
        /* таблица */
        .table-tools{display:flex;justify-content:space-between;align-items:center;gap:12px;
            flex-wrap:wrap;margin-bottom:10px}
        .filters{display:flex;gap:6px;flex-wrap:wrap}
        .filter{background:#fff;border:1px solid #dfe3ec;border-radius:999px;padding:6px 13px;
            font-size:.82rem;cursor:pointer;color:#4b5563}
        .filter.is-active{background:#eef1ff;border-color:#b9c6ff;color:#2e3f9e;font-weight:600}
        .filter-badge{display:inline-block;min-width:18px;padding:0 5px;margin-left:4px;border-radius:999px;
            background:#eef1ff;color:#2e3f9e;font-size:.72rem;font-weight:600;line-height:18px}
        .list-controls{display:flex;align-items:center;justify-content:space-between;gap:12px;
            flex-wrap:wrap;margin:8px 0 10px}
        .page-size{display:flex;align-items:center;gap:6px;font-size:.82rem;color:#4b5563}
        .page-size select{padding:6px 8px;font-size:.82rem}
        .search-box{display:flex;gap:6px;flex:1 1 320px;justify-content:flex-end}
        .search-box select{flex:0 0 160px;padding:6px 8px;font-size:.82rem}
        .search-box input{flex:1 1 220px;padding:6px 10px;font-size:.82rem}
        .pager{display:flex;align-items:center;justify-content:center;gap:10px;padding:12px 0 2px;
            font-size:.82rem;color:#4b5563}
        .pager button{padding:5px 10px;border:1px solid #dfe3ec;background:#fff;border-radius:6px;cursor:pointer}
        .pager button:disabled{opacity:.45;cursor:default}
        table{width:100%;border-collapse:collapse;font-size:.85rem}
        th,td{text-align:left;padding:9px 8px;border-bottom:1px solid #eef0f4;vertical-align:top}
        th{font-weight:600;color:#4b5563;font-size:.73rem;text-transform:uppercase;letter-spacing:.35px}
        th.sortable{cursor:pointer;user-select:none;white-space:nowrap}
        th.sortable:hover{color:#2e3f9e}
        .sort-ico{display:inline-block;margin-left:4px;font-size:.7rem;color:#9aa1ad}
        th.is-asc .sort-ico::after{content:'▲'}
        th.is-desc .sort-ico::after{content:'▼'}
        .row-menu{position:relative;display:inline-block}
        .row-menu__toggle{border:1px solid #dfe3ec;background:#fff;border-radius:6px;cursor:pointer;
            padding:3px 9px;font-size:1rem;line-height:1;color:#4b5563}
        .row-menu__toggle:hover{background:#f4f6fb}
        .row-menu__list{display:none;position:absolute;right:0;top:calc(100% + 4px);z-index:20;
            background:#fff;border:1px solid #dfe3ec;border-radius:8px;box-shadow:0 8px 24px rgba(20,30,60,.12);
            min-width:190px;padding:4px}
        .row-menu.is-open .row-menu__list{display:block}
        .row-menu__item{display:block;width:100%;text-align:left;border:0;background:transparent;
            padding:8px 10px;border-radius:6px;cursor:pointer;font-size:.84rem;color:#374151}
        .row-menu__item:hover{background:#f4f6fb}
        .empty{text-align:center;color:#9aa1ad;padding:26px 0;font-style:italic}
        .status{display:inline-block;padding:3px 10px;border-radius:999px;font-size:.76rem;font-weight:600;
            white-space:nowrap}
        .status--wait{background:#eef1f6;color:#4b5563}
        .status--review{background:#fff4d6;color:#8a6100}
        .status--ok{background:#e6f7e6;color:#1d6b1d}
        .status--bad{background:#fde8e8;color:#a12626}
        .row-actions{display:flex;flex-direction:column;gap:5px;align-items:flex-start}
        .btn-confirm{margin-top:6px;box-shadow:0 0 0 3px rgba(217,45,32,.12)}
        .btn-small.btn-confirm{background:#d92d20;color:#fff}
        .btn-small.btn-confirm:hover{background:#b42318}
        .banner{display:flex;align-items:center;gap:12px;flex-wrap:wrap;background:#e6f7e6;
            border:1px solid #b8e0b8;color:#1d6b1d;border-radius:10px;padding:11px 14px;
            margin:0 0 16px;font-size:.9rem}
        .banner[hidden]{display:none}
        .banner__link{color:#1d6b1d;font-weight:600}
        .banner__close{margin-left:auto;background:none;border:0;color:inherit;font-size:1.2rem;
            line-height:1;cursor:pointer}
        .row-link{color:#2e5bff;text-decoration:none;font-size:.83rem}
        .row-link:hover{text-decoration:underline}
        .nowrap{white-space:nowrap}
        /* модалка */
        .modal{position:fixed;inset:0;background:rgba(16,24,40,.45);display:none;align-items:center;
            justify-content:center;z-index:100;padding:16px}
        .modal.is-open{display:flex}
        .modal__box{background:#fff;border-radius:14px;padding:22px 24px;max-width:460px;width:100%;
            box-shadow:0 20px 50px rgba(16,24,40,.25)}
        .modal__box h3{margin:0 0 6px;font-size:1.05rem}
        .modal__box--details{max-width:1100px;width:96vw}
        .details-list{display:flex;flex-direction:column;gap:8px;max-height:68vh;overflow:auto;padding-right:4px}
        .detail-row{display:grid;grid-template-columns:180px 1fr;gap:12px;font-size:.86rem}
        .detail-label{color:#6b7280}
        .detail-value{overflow-wrap:anywhere}
        .detail-history-title{margin:14px 0 6px;font-size:.9rem}
        .detail-history{font-size:.8rem;color:#4b5563;max-height:150px;overflow:auto}
        .detail-actions{margin-top:14px}
        .modal__actions{display:flex;justify-content:flex-end;gap:8px;margin-top:16px}
        /* настройки */
        .map-row{display:flex;gap:8px;align-items:center;margin-bottom:8px;flex-wrap:wrap}
        .map-row select{flex:1 1 200px;padding:8px 10px;font-size:.85rem}
        .map-row select.stage{flex:0 0 130px}
        .doc-type-row{display:flex;gap:8px;align-items:center;margin-bottom:8px;flex-wrap:wrap}
        .doc-type-row input[type=text]{flex:1 1 180px;padding:8px 10px;font-size:.85rem}
        .doc-type-row input[data-doc-type-key]{flex:0 0 150px}
        .approver-row{display:flex;gap:8px;align-items:center;margin-bottom:8px;flex-wrap:wrap}
        .approver-row select{flex:1 1 220px;padding:8px 10px;font-size:.86rem}
        .approver-row select.stage{flex:0 0 140px}
        .approver-remove{background:#fde8e8;color:#a12626;border:0;width:30px;height:30px;border-radius:8px;
            cursor:pointer;font-size:1rem}
        .map-arrow{color:#8b93a1}
        .map-remove{background:#fde8e8;color:#a12626;border:0;width:30px;height:30px;border-radius:8px;
            cursor:pointer;font-size:1rem}
        .kv{display:grid;grid-template-columns:180px 1fr;gap:6px 14px;font-size:.86rem}
        .kv dt{color:#6b7280}
        .kv dd{margin:0}
        .toast{position:fixed;left:50%;bottom:18px;transform:translateX(-50%);background:#111827;color:#fff;
            padding:10px 18px;border-radius:10px;font-size:.86rem;z-index:200;display:none;max-width:90vw}
        .toast.is-open{display:block}
        .foot{color:#8b93a1;font-size:.76rem;text-align:center;padding:4px 0 14px}
    </style>
</head>
<body>
<div class="wrap">

    <div class="topbar">
        <div>
            <h1>Согласование договоров</h1>
            <div class="muted small">Договор проходит обсуждение в задаче, затем скан и проверка</div>
        </div>
        <div class="topbar-right">
            <?php if ($showExpandButton): ?>
                <button type="button" class="expand-btn" id="expandFrame" title="Развернуть приложение на всю ширину">
                    ⛶ На весь экран
                </button>
            <?php endif; ?>
            <div class="user">
                <div class="avatar"><?= b24_h($initials !== '' ? $initials : 'B24') ?></div>
                <div>
                    <div class="user__name"><?= b24_h($selfName) ?><?= $isAdmin ? ' · админ' : '' ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="tabs">
        <button type="button" class="tab<?= $initialTab === 'new' ? ' is-active' : '' ?>" data-tab="new">Новое согласование</button>
        <button type="button" class="tab<?= $initialTab === 'contracts' ? ' is-active' : '' ?>" data-tab="contracts">
            Договоры
            <?php if ($pendingApprovals > 0): ?>
                <span class="count" id="pendingBadge"><?= (int)$pendingApprovals ?></span>
            <?php else: ?>
                <span class="count" id="pendingBadge" hidden>0</span>
            <?php endif; ?>
            <?php if ($reworkCount > 0): ?>
                <span class="count count--rework" id="reworkTabBadge" title="На доработке"><?= (int)$reworkCount ?></span>
            <?php else: ?>
                <span class="count count--rework" id="reworkTabBadge" hidden>0</span>
            <?php endif; ?>
        </button>
        <?php if ($isAdmin): ?>
            <button type="button" class="tab" data-tab="settings">Настройки</button>
        <?php endif; ?>
    </div>

    <!-- ================= Новое согласование ================= -->
    <div class="panel<?= $initialTab === 'new' ? ' is-active' : '' ?>" id="panel-new">
        <div class="card">
            <h2>Запустить согласование</h2>

            <div class="field">
                <label for="company">Название компании *</label>
                <div class="company-row">
                    <div class="combo">
                        <input type="text" id="company" placeholder="Выберите компанию из списка" autocomplete="off">
                        <div class="combo__list" id="companyList"></div>
                    </div>
                    <label class="checkbox" title="Компании нет в списке — введите название вручную">
                        <input type="checkbox" id="noCompany"> Нет в списке
                    </label>
                </div>
                <div class="help">
                    Нажмите на поле — откроется полный список компаний. Если компании нет в списке,
                    отметьте «Нет в списке» и введите название вручную.
                    <?php if ($companySource === 'manual'): ?>
                        Список компаний не подключён — доступен ручной ввод.
                    <?php endif; ?>
                </div>
            </div>

            <div class="field">
                <label for="documentType">Тип документа *</label>
                <select id="documentType">
                    <option value="">— выберите —</option>
                    <?php foreach (b24_document_types($settings) as $typeKey => $typeLabel): ?>
                        <option value="<?= b24_h($typeKey) ?>"><?= b24_h($typeLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <div class="field-head">
                    <label for="taskTitle">Название задачи</label>
                    <label class="checkbox" title="Поставьте галочку, чтобы переименовать задачу">
                        <input type="checkbox" id="editTaskTitle"> изменить название задачи
                    </label>
                </div>
                <input type="text" id="taskTitle" readonly>
                <div class="help">Так задача будет называться в Битрикс24. Без галочки название собирается автоматически.</div>
            </div>

            <div class="field">
                <label for="description">Описание задачи *</label>
                <textarea id="description" maxlength="5000"
                          placeholder="Что нужно проверить в договоре: условия, сроки, штрафы, порядок оплаты…"></textarea>
            </div>

            <div class="field">
                <label for="draftFiles">Черновик договора *</label>
                <input type="file" id="draftFiles" multiple
                       accept="<?= b24_h(implode(',', array_map(static function (string $ext): string {
                           return '.' . $ext;
                       }, b24_parse_extensions($settings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS)))) ?>">
                <div class="help">
                    До <?= (int)$draftMaxFiles ?> файлов, каждый до <?= (int)$draftMaxMb ?> МБ.
                    Форматы: <?= b24_h($draftExtensionsText) ?>.
                </div>
                <label class="checkbox" style="margin-top:8px">
                    <input type="checkbox" id="noDraftFiles">
                    Нет файла для вложения
                </label>
            </div>

            <div class="field">
                <label for="executor">Исполнитель *</label>
                <select id="executor">
                    <?= b24_select_users($users, $formExecutorId, true) ?>
                </select>
                <div class="help">Исполнитель обязателен. По умолчанию подставляется инициатор или сотрудник из настроек.</div>
            </div>

            <div class="field">
                <div class="field-head"><label>Соисполнители</label></div>
                <?= b24_people_picker('accomplices', $users, $accomplicePreselect, [
                    'placeholder' => 'Добавить соисполнителей',
                ]) ?>
                <div class="people__hint">Необязательно — соисполнителей может не быть.</div>
            </div>

            <div class="field">
                <div class="field-head">
                    <label>Наблюдатели</label>
                    <label class="checkbox" title="Поставьте галочку, чтобы изменить список наблюдателей">
                        <input type="checkbox" id="editAuditors"> изменить наблюдателей
                    </label>
                </div>
                <?= b24_people_picker('auditors', $users, $auditorPreselect, [
                    'locked'      => true,
                    'placeholder' => 'Наблюдатели по умолчанию',
                ]) ?>
                <div class="people__hint">
                    По умолчанию подставляются наблюдатели из настроек. Чтобы поменять список,
                    поставьте галочку «изменить наблюдателей».
                </div>
            </div>

            <div class="row2">
                <div class="field">
                    <label for="deadline">Крайний срок *</label>
                    <div class="date-row">
                        <input type="date" id="deadline" value="<?= b24_h($defaultDeadlineDate) ?>" required>
                        <input type="time" id="deadlineTime" value="<?= b24_h($defaultDeadlineTime) ?>">
                    </div>
                    <label class="checkbox" style="margin-top:8px">
                        <input type="checkbox" id="allowChangeDeadline" checked> разрешать менять срок исполнения
                    </label>
                </div>
                <div class="field">
                    <label>Срочность</label>
                    <label class="checkbox">
                        <input type="checkbox" id="urgentTask"> срочная задача
                    </label>
                    <div class="help">Без галочки — стандартная срочность Битрикс24.</div>
                </div>
            </div>

            <button type="button" class="btn" id="createBtn">Создать задачу и согласование</button>
            <div id="createMsg" class="msg"></div>
        </div>
    </div>

    <!-- ================= Договоры ================= -->
    <div class="panel<?= $initialTab === 'contracts' ? ' is-active' : '' ?>" id="panel-contracts">
        <div class="banner" id="sentBanner" hidden>
            <span>Отправлено на согласование</span>
            <a class="banner__link" id="sentBannerLink" href="#" target="_blank" rel="noopener">открыть задачу</a>
            <button type="button" class="banner__close" id="sentBannerClose" title="Скрыть">×</button>
        </div>
        <div class="card">
            <div class="table-tools">
                <div class="filters">
                    <?php if ($viewAll): ?>
                        <button type="button" class="filter" data-filter="all">Все</button>
                        <button type="button" class="filter" data-filter="mine">Мои</button>
                        <button type="button" class="filter is-active" data-filter="active">В работе</button>
                        <button type="button" class="filter" data-filter="review">На проверке</button>
                        <button type="button" class="filter" data-filter="rework">На доработке
                            <span class="filter-badge" id="reworkBadge"><?= (int)$reworkCount ?></span>
                        </button>
                        <button type="button" class="filter" data-filter="done">Согласовано</button>
                        <button type="button" class="filter" data-filter="archive">Архив</button>
                    <?php else: ?>
                        <button type="button" class="filter<?= $defaultFilter === 'mine-all' ? ' is-active' : '' ?>" data-filter="mine-all">Мои все</button>
                        <button type="button" class="filter<?= $defaultFilter === 'mine-active' ? ' is-active' : '' ?>" data-filter="mine-active">Мои в работе</button>
                        <button type="button" class="filter<?= $defaultFilter === 'mine-approval' ? ' is-active' : '' ?>" data-filter="mine-approval">На согласовании</button>
                        <button type="button" class="filter" data-filter="mine-rework">Мои доработки
                            <span class="filter-badge" id="reworkBadge"><?= (int)$reworkCount ?></span>
                        </button>
                        <button type="button" class="filter<?= $defaultFilter === 'mine-done' ? ' is-active' : '' ?>" data-filter="mine-done">Мои согласованы</button>
                        <button type="button" class="filter<?= $defaultFilter === 'mine-archive' ? ' is-active' : '' ?>" data-filter="mine-archive">Мои архив</button>
                    <?php endif; ?>
                </div>
            </div>

            <div class="list-controls">
                <label class="page-size">Показывать
                    <select id="pageSize">
                        <option value="20">20</option>
                        <option value="50" selected>50</option>
                        <option value="100">100</option>
                        <option value="200">200</option>
                    </select>
                </label>
                <div class="search-box">
                    <select id="searchField">
                        <option value="company">Компания</option>
                        <option value="initiator">Инициатор</option>
                        <option value="responsible">Исполнитель</option>
                        <option value="approvers">Проверяющие</option>
                        <option value="auditors">Наблюдатели</option>
                        <option value="status">Статус</option>
                        <option value="task">Задача</option>
                    </select>
                    <input type="search" id="searchText" placeholder="Текст для поиска">
                </div>
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th class="sortable" data-sort="company">Компания<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="initiator">Инициатор<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="responsible">Исполнитель<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="approvers">Проверяющие<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="auditors">Наблюдатели<span class="sort-ico"></span></th>
                        <th class="sortable is-desc" data-sort="created">Создан<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="status">Статус<span class="sort-ico"></span></th>
                        <th class="sortable" data-sort="task">Задача<span class="sort-ico"></span></th>
                        <th>Действия</th>
                        <th>Документ</th>
                        <th>Доп. действия</th>
                    </tr>
                    </thead>
                    <tbody id="contractsBody"><?= $rowsHtml ?></tbody>
                </table>
            </div>
            <div class="pager" id="pager"></div>
        </div>
    </div>

    <!-- ================= Настройки ================= -->
    <?php if ($isAdmin): ?>
        <div class="panel" id="panel-settings">
            <div class="card">
                <h2>Доступ ко всем договорам</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Кто, кроме администраторов, видит все вкладки договоров. Остальные сотрудники
                    видят только свои договоры: «Мои все», «Мои в работе», «Мои согласованы».
                </p>
                <?= b24_people_picker('view-all', $users, $viewAllPreselect, [
                    'placeholder' => 'Только администраторы',
                ]) ?>
            </div>

            <div class="card">
                <h2>Кто может прикладывать скан</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Если инициатор уволился или недоступен, скан может приложить любой сотрудник
                    из этого списка. Они также видят все договоры.
                </p>
                <?= b24_people_picker('scan-uploaders', $users, $scanUploaderPreselect, [
                    'placeholder' => 'Только инициатор и администраторы',
                ]) ?>
            </div>

            <div class="card">
                <h2>Кто может согласовывать как администратор</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Эти сотрудники могут нажать «Согласовать» на любом договоре вне своей стадии.
                    Администраторы приложения сами по себе такого права не имеют.
                </p>
                <?= b24_people_picker('approve-as-admin', $users, $approveAdminPreselect, [
                    'placeholder' => 'Никто — только проверяющие по стадиям',
                ]) ?>
            </div>

            <div class="card">
                <h2>Интерфейс</h2>
                <label class="checkbox">
                    <input type="checkbox" id="showExpandButton" <?= $showExpandButton ? 'checked' : '' ?>>
                    Показывать кнопку «На весь экран»
                </label>
                <div class="help">Кнопка находится в правом верхнем углу над именем пользователя.</div>
                <div class="field" style="margin-top:12px">
                    <label for="appUrl">Ссылка на приложение</label>
                    <input type="text" id="appUrl" value="<?= b24_h($appUrlSetting) ?>"
                           placeholder="https://портал/путь-к-приложению">
                    <div class="help">Используется в уведомлениях — ссылка «приложении».</div>
                </div>
            </div>

            <div class="card">
                <h2>Описание задачи по шаблону</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Если включено, описание задачи сразу заполняется шаблоном.
                    Инициатор может отредактировать текст перед отправкой.
                </p>
                <label class="checkbox">
                    <input type="checkbox" id="descriptionTemplateEnabled" <?= $descriptionTemplateEnabled ? 'checked' : '' ?>>
                    Формировать описание по шаблону
                </label>
                <div class="field" style="margin-top:10px">
                    <label for="descriptionTemplate">Шаблон</label>
                    <textarea id="descriptionTemplate" rows="5"><?= b24_h($descriptionTemplate) ?></textarea>
                    <div class="help">
                        Переменные для подстановки:
                    </div>
                    <pre class="template-vars">{{Инициатор}}       {{initiator}}
{{Компания}}        {{company}}
{{ТипДокумента}}    {{type}}
{{КрайнийСрок}}     {{deadline}}
{{Исполнитель}}     {{responsible}}
{{Проверяющие}}     {{approvers}}
{{Наблюдатели}}     {{auditors}}
{{Дата}}            {{date}}</pre>
                    <button type="button" class="btn-ghost" id="resetDescriptionTemplate" style="margin-top:8px">
                        Вернуть шаблон по умолчанию
                    </button>
                </div>
            </div>

            <div class="card">
                <h2>Черновики договора</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Сколько файлов можно приложить, их максимальный размер и разрешённые форматы.
                </p>
                <div class="row2">
                    <div class="field">
                        <label for="draftMaxFiles">Максимум файлов</label>
                        <input type="number" id="draftMaxFiles" min="1" max="20" value="<?= (int)$draftMaxFiles ?>">
                    </div>
                    <div class="field">
                        <label for="draftMaxMb">Максимум, МБ</label>
                        <input type="number" id="draftMaxMb" min="1" max="100" value="<?= (int)$draftMaxMb ?>">
                    </div>
                </div>
                <div class="field">
                    <label for="draftExtensions">Разрешённые форматы</label>
                    <input type="text" id="draftExtensions" value="<?= b24_h($draftExtensionsText) ?>">
                    <div class="help">Через запятую, без точек: txt, doc, pdf, zip.</div>
                    <button type="button" class="btn-ghost" id="resetDraftFormats" style="margin-top:8px">
                        Вернуть форматы по умолчанию
                    </button>
                </div>
            </div>

            <div class="card">
                <h2>Типы документов</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Список для поля «Тип документа». Ключ — латиницей, без пробелов.
                </p>
                <div id="documentTypeRows">
                    <?php foreach (b24_document_types($settings) as $typeKey => $typeLabel): ?>
                        <div class="doc-type-row">
                            <input type="text" data-doc-type-key value="<?= b24_h($typeKey) ?>" placeholder="contract">
                            <input type="text" data-doc-type-label value="<?= b24_h($typeLabel) ?>" placeholder="Договор">
                            <button type="button" class="map-remove" data-doc-type-remove title="Удалить">×</button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn-ghost" id="addDocumentType">+ Добавить тип</button>
                <button type="button" class="btn-ghost" id="resetDocumentTypes">Вернуть по умолчанию</button>
                <template id="documentTypeTemplate">
                    <div class="doc-type-row">
                        <input type="text" data-doc-type-key value="" placeholder="contract">
                        <input type="text" data-doc-type-label value="" placeholder="Договор">
                        <button type="button" class="map-remove" data-doc-type-remove title="Удалить">×</button>
                    </div>
                </template>
            </div>

            <div class="card">
                <h2>Исполнитель по умолчанию</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Кто подставляется в поле «Исполнитель» при создании договора.
                    Если выбрано «инициатор» — им становится сотрудник, который запускает договор.
                </p>
                <label class="checkbox">
                    <input type="checkbox" id="defaultExecutorSelf" <?= $defaultExecutorSelf ? 'checked' : '' ?>>
                    Исполнитель — инициатор
                </label>
                <div class="field" style="margin-top:10px">
                    <label for="defaultExecutor">Другой исполнитель</label>
                    <select id="defaultExecutor" <?= $defaultExecutorSelf ? 'disabled' : '' ?>>
                        <?= b24_select_users($users, $defaultExecutorId, true) ?>
                    </select>
                    <div class="help">Если галочка «инициатор» снята, выберите сотрудника.</div>
                </div>
            </div>

            <div class="card">
                <h2>Соисполнители по умолчанию</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Этот список подставляется в новое согласование. Соисполнители необязательны —
                    список может быть пустым.
                </p>
                <?= b24_people_picker('default-accomplices', $users, $accomplicePreselect, [
                    'placeholder' => 'Выберите соисполнителей',
                ]) ?>
            </div>

            <div class="card">
                <h2>Наблюдатели по умолчанию</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Этот список подставляется в новое согласование. Менять его может только администратор.
                </p>
                <?= b24_people_picker('default-auditors', $users, $auditorPreselect, [
                    'placeholder' => 'Выберите наблюдателей',
                ]) ?>
            </div>

            <div class="card">
                <h2>Проверяющие по умолчанию</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Кто согласовывает, если для сотрудника не назначен персональный проверяющий.
                    Можно указать несколько проверяющих и стадии 1–3.
                </p>
                <div id="defaultApproverRows">
                    <?php foreach ((array)$settings['default_approvers'] as $defaultRow): ?>
                        <div class="approver-row default-approver-row">
                            <select data-default-approver-id><?= b24_select_users($users, (int)$defaultRow['id']) ?></select>
                            <select class="stage" data-default-approver-stage>
                                <?php for ($stage = 1; $stage <= 3; $stage++): ?>
                                    <option value="<?= $stage ?>"<?= (int)$defaultRow['stage'] === $stage ? ' selected' : '' ?>>
                                        Стадия <?= $stage ?>
                                    </option>
                                <?php endfor; ?>
                            </select>
                            <button type="button" class="approver-remove" data-default-approver-remove title="Удалить">×</button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="btn-ghost" id="addDefaultApprover" style="margin-top:4px">+ Добавить проверяющего</button>
                <template id="defaultApproverTemplate">
                    <div class="approver-row default-approver-row">
                        <select data-default-approver-id><?= b24_select_users($users, 0, true) ?></select>
                        <select class="stage" data-default-approver-stage>
                            <option value="1">Стадия 1</option>
                            <option value="2">Стадия 2</option>
                            <option value="3">Стадия 3</option>
                        </select>
                        <button type="button" class="approver-remove" data-default-approver-remove title="Удалить">×</button>
                    </div>
                </template>

                <label class="checkbox" style="margin-top:12px">
                    <input type="checkbox" id="approversAsAuditors"
                        <?= !empty($settings['approvers_as_auditors']) ? 'checked' : '' ?>>
                    добавлять проверяющих наблюдателями в задачу
                </label>
                <div class="help">
                    Проверяющий увидит задачу, даже если он не администратор. Задачу закроет
                    приложение после последней стадии.
                </div>
            </div>

            <div class="card">
                <h2>Проверяющий для сотрудника</h2>
                <p class="muted small" style="margin:0 0 10px">
                    Можно назначить несколько проверяющих со стадиями для одного инициатора.
                    Например: Иван → Олег (стадия 1) → Анна (стадия 2). Это приоритетнее
                    списка по умолчанию.
                </p>
                <div id="mapRows"><?= $mapRows ?></div>
                <button type="button" class="btn-ghost" id="addMapRow" style="margin-top:6px">+ Добавить</button>
                <template id="mapTemplate">
                    <div class="map-row">
                        <select data-map-initiator><?= b24_select_users($users, 0, true) ?></select>
                        <span class="map-arrow">→</span>
                        <select data-map-approver><?= b24_select_users($users, 0, true) ?></select>
                        <select class="stage" data-map-stage>
                            <option value="1">Стадия 1</option>
                            <option value="2">Стадия 2</option>
                            <option value="3">Стадия 3</option>
                        </select>
                        <button type="button" class="map-remove" data-map-remove title="Удалить">×</button>
                    </div>
                </template>
            </div>

            <div class="card">
                <h2>Подключение к Битрикс24</h2>
                <dl class="kv">
                    <dt>Администраторы</dt>
                    <dd><?= b24_h(implode(', ', b24_ids(B24_ADMIN_IDS))) ?></dd>
                    <dt>Источник компаний</dt>
                    <dd>
                        <?= b24_h([
                            'crm'    => 'CRM → Компании',
                            'lists'  => 'Список Битрикс24 #' . (int)B24_COMPANIES_IBLOCK_ID,
                            'manual' => 'Ручной ввод',
                        ][$companySource] ?? $companySource) ?>
                    </dd>
                    <dt>Реестр договоров</dt>
                    <dd>
                        <?php if (b24_registry_enabled()): ?>
                            список #<?= (int)B24_REGISTRY_IBLOCK_ID ?>
                        <?php else: ?>
                            не настроен (B24_REGISTRY_IBLOCK_ID = 0) — договоры хранятся только в приложении
                        <?php endif; ?>
                    </dd>
                    <dt>Скан договора</dt>
                    <dd>до <?= (int)B24_SCAN_MAX_MB ?> МБ, загружается на Диск и прикрепляется к задаче</dd>
                </dl>

                <div style="margin-top:14px">
                    <button type="button" class="btn-ghost" id="setupRegistry">Создать / проверить реестр</button>
                    <div id="registryMsg" class="msg"></div>
                </div>

                <div style="margin-top:14px">
                    <button type="button" class="btn" id="saveSettings">Сохранить настройки</button>
                    <div id="settingsMsg" class="msg"></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="foot">
        Вы <?= b24_h($selfName) ?> (ID <?= $me ?>) ·
        токен до <span id="tokenExp" data-ts="<?= $expiresAt ?>">—</span>
        <?php if (!$isAdmin): ?>
            · настройки доступны администраторам приложения
        <?php endif; ?>
        · версия <?= b24_h(B24_APP_VERSION) ?>
        <?php if ($isAdmin): ?>
            · <a href="diagnose.php?page_token=<?= b24_h($pageToken) ?>" target="_blank" rel="noopener">диагностика</a>
        <?php endif; ?>
    </div>
</div>

<div class="modal" id="contractModal">
    <div class="modal__box modal__box--details">
        <h3 id="contractModalTitle">Согласование</h3>
        <div id="contractModalBody"></div>
        <div class="modal__actions">
            <button type="button" class="btn-small btn-ghost" id="contractModalClose">Закрыть</button>
        </div>
    </div>
</div>

<div class="modal" id="scanModal">
    <div class="modal__box">
        <h3 id="scanModalTitle">Прикрепить версию на подписание</h3>
        <p class="muted small" style="margin:0 0 12px" id="scanModalHint">
            DOC, DOCX, RTF, ODT, PDF, XLS, XLSX, TXT до <?= (int)B24_VERSION_MAX_MB ?> МБ.
            Файл попадёт в задачу с сообщением «Версия на подписание».
        </p>
        <input type="file" id="scanFile" accept=".doc,.docx,.rtf,.odt,.pdf,.xls,.xlsx,.txt">
        <div class="modal__actions">
            <button type="button" class="btn-small btn-ghost" id="scanCancel">Отмена</button>
            <button type="button" class="btn-small btn-danger" id="scanSubmit">Отправить на проверку</button>
        </div>
        <div id="scanMsg" class="msg"></div>
    </div>
</div>

<div class="toast" id="toast"></div>

<script>
(function () {
    'use strict';

    var APP = {
        pageToken: <?= json_encode($pageToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        isAdmin: <?= $isAdmin ? 'true' : 'false' ?>,
        viewAll: <?= $viewAll ? 'true' : 'false' ?>,
        me: <?= (int)$me ?>,
        titleTemplate: <?= json_encode(B24_TASK_TITLE_TEMPLATE, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        documentTypes: <?= json_encode(b24_document_types($settings), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        initiatorName: <?= json_encode($selfName, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        companySource: <?= json_encode($companySource, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        draftExtensions: <?= json_encode(b24_parse_extensions($settings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        draftMaxFiles: <?= (int)$draftMaxFiles ?>,
        draftMaxMb: <?= (int)$draftMaxMb ?>,
        scanMaxMb: <?= (int)B24_SCAN_MAX_MB ?>,
        scanExtensions: <?= json_encode(b24_parse_extensions(B24_SCAN_EXTENSIONS), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        versionMaxMb: <?= (int)B24_VERSION_MAX_MB ?>,
        versionExtensions: <?= json_encode(b24_parse_extensions(B24_VERSION_EXTENSIONS), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
        draftDefaultExtensions: <?= json_encode($draftDefaultExtensionsText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        defaultDocumentTypes: <?= json_encode(b24_normalize_document_types(B24_DOCUMENT_TYPES), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        defaultDescriptionTemplate: <?= json_encode(B24_DESCRIPTION_TEMPLATE_DEFAULT, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        descriptionTemplateEnabled: <?= $descriptionTemplateEnabled ? 'true' : 'false' ?>,
        descriptionTemplate: <?= json_encode($descriptionTemplate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        users: <?= json_encode((object)array_combine(array_map('strval', array_keys($usersById)), array_map('b24_user_name', array_values($usersById))), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        approversText: <?= json_encode($formApproverText, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>,
        formExecutorId: <?= (int)$formExecutorId ?>,
        nextContractNumber: <?= (int)$nextContractNumber ?>,
        openContractId: <?= json_encode($openContractId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>
    };

    var expandFrameBtn = document.getElementById('expandFrame');
    if (expandFrameBtn) {
        expandFrameBtn.addEventListener('click', function () {
            if (window.BX24 && typeof window.BX24.init === 'function'
                && typeof window.BX24.fitWindow === 'function') {
                try {
                    window.BX24.init(function () {
                        window.BX24.fitWindow();
                    });
                    return;
                } catch (e) {
                    // fallback ниже
                }
            }
            var root = document.documentElement;
            if (root.requestFullscreen) {
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    root.requestFullscreen();
                }
            }
        });
    }

    if (window.BX24 && typeof window.BX24.init === 'function'
        && typeof window.BX24.fitWindow === 'function') {
        try {
            window.BX24.init(function () {
                window.BX24.fitWindow();
            });
        } catch (e) {
            // вне фрейма Битрикс24
        }
    }

    var toastTimer = null;
    var confirmId = null;
    var confirmReplace = false;
    var confirmResubmit = false;
    var confirmSigned = false;

    function esc(value) {
        return String(value === null || value === undefined ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function pad(n) {
        return n < 10 ? '0' + n : String(n);
    }

    function toast(text, isError) {
        var el = document.getElementById('toast');
        el.textContent = text;
        el.style.background = isError ? '#a12626' : '#111827';
        el.classList.add('is-open');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            el.classList.remove('is-open');
        }, 4000);
    }

    function showMsg(id, text, kind) {
        var el = document.getElementById(id);
        el.className = 'msg ' + (kind || 'ok');
        el.textContent = text;
        el.style.display = 'block';
    }

    function hideMsg(id) {
        var el = document.getElementById(id);
        el.style.display = 'none';
        el.textContent = '';
    }

    function isoDeadline(dateValue, timeValue) {
        var parts = dateValue.split('-');
        if (parts.length !== 3) {
            return '';
        }
        var time = String(timeValue || '16:50').split(':');
        var hours = Number(time[0]);
        var minutes = Number(time[1]);
        if (isNaN(hours)) {
            hours = 16;
        }
        if (isNaN(minutes)) {
            minutes = 50;
        }
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]), hours, minutes, 0);
        var offset = -date.getTimezoneOffset();
        var sign = offset >= 0 ? '+' : '-';
        var abs = Math.abs(offset);
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
            + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds())
            + sign + pad(Math.floor(abs / 60)) + ':' + pad(abs % 60);
    }

    function openTask(path, link) {
        if (window.BX24 && typeof window.BX24.openPath === 'function' && path) {
            try {
                window.BX24.openPath(path);
                return;
            } catch (e) { /* откроем ссылкой */ }
        }
        if (link) {
            window.open(link, '_blank');
        }
    }

    document.addEventListener('click', function (event) {
        var link = event.target.closest ? event.target.closest('a[data-task-path]') : null;
        if (!link) {
            return;
        }
        event.preventDefault();
        openTask(link.getAttribute('data-task-path'), link.getAttribute('href'));
    });

    /* ---------------- вкладки ---------------- */

    var tabs = document.querySelectorAll('.tab');
    var panels = document.querySelectorAll('.panel');

    function activateTab(name) {
        tabs.forEach(function (tab) {
            tab.classList.toggle('is-active', tab.getAttribute('data-tab') === name);
        });
        panels.forEach(function (panel) {
            panel.classList.toggle('is-active', panel.id === 'panel-' + name);
        });
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            activateTab(tab.getAttribute('data-tab'));
        });
    });

    /* ---------------- выбор сотрудников ---------------- */

    function createPeople(root) {
        var config = {};
        try {
            config = JSON.parse(root.getAttribute('data-people') || '{}');
        } catch (e) { config = {}; }

        var control = root.querySelector('[data-control]');
        var chips = root.querySelector('[data-chips]');
        var placeholder = root.querySelector('[data-placeholder]');
        var dropdown = root.querySelector('[data-dropdown]');
        var search = root.querySelector('[data-search]');
        var list = root.querySelector('[data-list]');
        var done = root.querySelector('[data-done]');
        var items = Array.prototype.slice.call(list.querySelectorAll('.people__item'));
        var selected = [];
        var selectedIds = {};
        var locked = !!config.locked;
        var defaults = (config.preselect || []).slice();

        function isOpen() {
            return root.classList.contains('is-open');
        }

        function open() {
            if (locked) {
                return;
            }
            root.classList.add('is-open');
            filter('');
            if (search) {
                search.value = '';
                setTimeout(function () { search.focus(); }, 0);
            }
        }

        function close() {
            root.classList.remove('is-open');
        }

        function toggle() {
            if (isOpen()) {
                close();
            } else {
                open();
            }
        }

        function byId(id) {
            for (var i = 0; i < items.length; i++) {
                if (items[i].getAttribute('data-id') === String(id)) {
                    return {
                        id: String(id),
                        name: items[i].getAttribute('data-name')
                    };
                }
            }
            return {id: String(id), name: 'Сотрудник №' + id};
        }

        function add(id, name) {
            id = String(id);
            if (selectedIds[id]) {
                return;
            }
            selectedIds[id] = true;
            selected.push({id: id, name: name || byId(id).name});
            render();
        }

        function remove(id) {
            id = String(id);
            delete selectedIds[id];
            selected = selected.filter(function (person) {
                return person.id !== id;
            });
            render();
        }

        function moveFirst(id) {
            id = String(id);
            var item = null;
            selected = selected.filter(function (person) {
                if (person.id === id) {
                    item = person;
                    return false;
                }
                return true;
            });
            if (item) {
                selected.unshift(item);
            }
            render();
        }

        function render() {
            chips.innerHTML = '';

            selected.forEach(function (person, index) {
                var chip = document.createElement('span');
                chip.className = 'chip' + (index === 0 && config.firstRole ? ' chip--first' : '');
                chip.setAttribute('data-chip-id', person.id);

                var name = document.createElement('span');
                name.className = 'chip__name';
                name.textContent = person.name;
                chip.appendChild(name);

                if (!locked) {
                    if (index === 0 && config.firstRole) {
                        var role = document.createElement('span');
                        role.className = 'chip__role';
                        role.textContent = config.firstRole;
                        chip.appendChild(role);
                    } else if (index > 0 && config.firstRole) {
                        var star = document.createElement('button');
                        star.type = 'button';
                        star.title = 'Сделать ответственным';
                        star.textContent = '↑';
                        star.addEventListener('click', function (event) {
                            event.stopPropagation();
                            moveFirst(person.id);
                        });
                        chip.appendChild(star);
                    }

                    var removeBtn = document.createElement('button');
                    removeBtn.type = 'button';
                    removeBtn.title = 'Убрать';
                    removeBtn.textContent = '×';
                    removeBtn.addEventListener('click', function (event) {
                        event.stopPropagation();
                        remove(person.id);
                    });
                    chip.appendChild(removeBtn);
                }

                chips.appendChild(chip);
            });

            if (placeholder) {
                placeholder.style.display = selected.length ? 'none' : '';
            }

            items.forEach(function (item) {
                var checkbox = item.querySelector('input[type=checkbox]');
                checkbox.checked = !!selectedIds[item.getAttribute('data-id')];
            });

            root.dispatchEvent(new CustomEvent('people-change', {detail: getIds()}));
        }

        function getIds() {
            return selected.map(function (person) {
                return person.id;
            });
        }

        function filter(value) {
            var needle = value.trim().toLowerCase();
            items.forEach(function (item) {
                var name = item.getAttribute('data-name').toLowerCase();
                item.style.display = needle === '' || name.indexOf(needle) !== -1 ? '' : 'none';
            });
        }

        function setLocked(value) {
            locked = !!value;
            root.classList.toggle('is-locked', locked);
            control.setAttribute('aria-disabled', locked ? 'true' : 'false');
            if (locked) {
                close();
            }
            render();
        }

        function reset() {
            selected = [];
            selectedIds = {};
            defaults.forEach(function (person) {
                var id = String(person.id);
                if (!selectedIds[id]) {
                    selectedIds[id] = true;
                    selected.push({id: id, name: person.name || byId(id).name});
                }
            });
            render();
        }

        items.forEach(function (item) {
            var checkbox = item.querySelector('input[type=checkbox]');
            checkbox.addEventListener('change', function () {
                if (locked) {
                    checkbox.checked = !checkbox.checked;
                    return;
                }
                if (checkbox.checked) {
                    add(item.getAttribute('data-id'), item.getAttribute('data-name'));
                } else {
                    remove(item.getAttribute('data-id'));
                }
            });
        });

        control.addEventListener('click', function (event) {
            if (locked) {
                return;
            }
            if (event.target.closest && event.target.closest('.chip')) {
                return;
            }
            toggle();
        });

        control.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                toggle();
            }
            if (event.key === 'Escape') {
                close();
            }
        });

        document.addEventListener('click', function (event) {
            if (!root.contains(event.target)) {
                close();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                close();
            }
        });

        if (done) {
            done.addEventListener('click', function (event) {
                event.stopPropagation();
                close();
            });
        }

        if (search) {
            search.addEventListener('input', function () {
                filter(search.value);
            });
        }

        setLocked(locked);
        reset();

        return {
            root: root,
            getIds: getIds,
            refresh: render,
            setLocked: setLocked,
            reset: reset,
            open: open,
            isLocked: function () { return locked; }
        };
    }

    var pickers = {};
    document.querySelectorAll('.people').forEach(function (root) {
        var config = {};
        try {
            config = JSON.parse(root.getAttribute('data-people') || '{}');
        } catch (e) { config = {}; }
        pickers[config.name || 'default'] = createPeople(root);
    });

    // Наблюдатели по умолчанию заблокированы: чтобы изменить список,
    // нужно поставить галочку «изменить наблюдателей».
    var editAuditors = document.getElementById('editAuditors');
    if (editAuditors && pickers.auditors) {
        editAuditors.addEventListener('change', function () {
            if (editAuditors.checked) {
                pickers.auditors.setLocked(false);
                pickers.auditors.open();
            } else {
                pickers.auditors.setLocked(true);
                pickers.auditors.reset();
            }
        });
    }

    /* ---------------- проверяющие по умолчанию (админка) ---------------- */

    var defaultApproverRows = document.getElementById('defaultApproverRows');
    var addDefaultApprover = document.getElementById('addDefaultApprover');

    if (addDefaultApprover && defaultApproverRows) {
        addDefaultApprover.addEventListener('click', function () {
            var template = document.getElementById('defaultApproverTemplate');
            defaultApproverRows.appendChild(template.content.cloneNode(true));
        });
    }

    document.addEventListener('click', function (event) {
        var remove = event.target.closest ? event.target.closest('[data-default-approver-remove]') : null;
        if (remove && remove.parentNode) {
            remove.parentNode.parentNode.removeChild(remove.parentNode);
        }
    });

    /* ---------------- компании ---------------- */

    var companyInput = document.getElementById('company');
    var companyList = document.getElementById('companyList');
    var noCompany = document.getElementById('noCompany');
    var companyId = 0;
    var companyTimer = null;

    function closeCompanyList() {
        companyList.classList.remove('is-open');
        companyList.innerHTML = '';
    }

    function renderCompanies(items) {
        companyList.innerHTML = '';
        if (!items || !items.length) {
            var empty = document.createElement('div');
            empty.className = 'combo__empty';
            empty.textContent = 'Ничего не найдено — можно ввести название вручную.';
            companyList.appendChild(empty);
        } else {
            items.forEach(function (item) {
                var row = document.createElement('div');
                row.className = 'combo__item';
                row.textContent = item.title;
                row.addEventListener('click', function () {
                    companyInput.value = item.title;
                    companyId = Number(item.id) || 0;
                    closeCompanyList();
                    updateTaskTitle();
                    scheduleDescriptionTemplate();
                });
                companyList.appendChild(row);
            });
        }
        companyList.classList.add('is-open');
    }

    var companyLoading = false;

    function fetchCompanies(query) {
        if (APP.companySource === 'manual' || noCompany.checked || companyLoading) {
            if (APP.companySource === 'manual' || noCompany.checked) {
                closeCompanyList();
            }
            return;
        }
        companyLoading = true;

        var body = new FormData();
        body.append('action', 'companies');
        body.append('page_token', APP.pageToken);
        body.append('q', query);

        fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                try {
                    var data = JSON.parse(text);
                    renderCompanies(data.items || []);
                } catch (e) { closeCompanyList(); }
            })
            .catch(function () { closeCompanyList(); })
            .finally(function () { companyLoading = false; });
    }

    function searchCompanies() {
        fetchCompanies(companyInput.value.trim());
    }

    if (companyInput) {
        companyInput.addEventListener('input', function () {
            companyId = 0;
            clearTimeout(companyTimer);
            companyTimer = setTimeout(searchCompanies, 250);
        });
        companyInput.addEventListener('focus', function () {
            if (noCompany.checked || APP.companySource === 'manual') {
                return;
            }
            if (!companyList.classList.contains('is-open')) {
                fetchCompanies('');
            }
        });
        companyInput.addEventListener('click', function () {
            if (noCompany.checked || APP.companySource === 'manual') {
                return;
            }
            if (!companyList.classList.contains('is-open')) {
                fetchCompanies('');
            }
        });
        companyInput.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeCompanyList();
            }
        });
        document.addEventListener('click', function (event) {
            if (!companyInput.contains(event.target) && !companyList.contains(event.target)) {
                closeCompanyList();
            }
        });
    }

    if (noCompany) {
        noCompany.addEventListener('change', function () {
            companyId = 0;
            closeCompanyList();

            if (noCompany.checked) {
                // Не блокируем поле: компанию можно ввести вручную,
                // а пустое значение = «действительно нет компании».
                companyInput.disabled = false;
                companyInput.placeholder = 'Введите название компании';
                companyInput.focus();
            } else {
                companyInput.placeholder = 'Выберите компанию из списка';
            }
            updateTaskTitle();
            scheduleDescriptionTemplate();
        });
    }

    /* ---------------- название задачи ---------------- */

    var taskTitleInput = document.getElementById('taskTitle');
    var editTaskTitle = document.getElementById('editTaskTitle');
    var documentTypeSelect = document.getElementById('documentType');

    function buildTaskTitle() {
        var typeKey = documentTypeSelect ? documentTypeSelect.value : '';
        if (!typeKey) {
            return '';
        }
        var typeLabel = (APP.documentTypes && APP.documentTypes[typeKey]) || '';
        var company = companyInput ? companyInput.value.trim() : '';
        if (typeLabel === '' || company === '') {
            return '';
        }
        var now = new Date();
        var dateText = pad(now.getDate()) + '.' + pad(now.getMonth() + 1) + '.' + now.getFullYear();

        return String(APP.titleTemplate || '{type} — {company}')
            .replace(/\{number\}/g, APP.nextContractNumber ? String(APP.nextContractNumber) : '')
            .replace(/\{type\}/g, typeLabel)
            .replace(/\{company\}/g, company)
            .replace(/\{initiator\}/g, APP.initiatorName || '')
            .replace(/\{date\}/g, dateText);
    }

    function updateTaskTitle() {
        if (!taskTitleInput || (editTaskTitle && editTaskTitle.checked)) {
            return;
        }
        var title = buildTaskTitle();
        taskTitleInput.value = title;
        taskTitleInput.placeholder = title === '' ? 'Заполните компанию и тип документа' : '';
    }

    var descriptionInput = document.getElementById('description');
    var descriptionAuto = '';
    var descriptionEdited = false;
    var descriptionTimer = null;

    function descriptionNames(ids) {
        var names = [];
        (ids || []).forEach(function (id) {
            var name = APP.users && APP.users[String(id)] ? APP.users[String(id)] : '';
            if (name) {
                names.push(name);
            }
        });
        return names.join(', ');
    }

    function buildDescriptionTemplate() {
        var now = new Date();
        var dateText = pad(now.getDate()) + '.' + pad(now.getMonth() + 1) + '.' + now.getFullYear();
        var company = companyInput ? companyInput.value.trim() : '';
        var typeKey = documentTypeSelect ? documentTypeSelect.value : '';
        var typeLabel = (APP.documentTypes && APP.documentTypes[typeKey]) || '';
        var deadline = document.getElementById('deadline');
        var executorSelectForTemplate = document.getElementById('executor');
        var executorIdForTemplate = executorSelectForTemplate
            ? Number(executorSelectForTemplate.value) || 0
            : 0;
        var auditors = pickers.auditors ? pickers.auditors.getIds() : [];
        var vars = {
            'инициатор': APP.initiatorName || '',
            'initiator': APP.initiatorName || '',
            'компания': company,
            'company': company,
            'типдокумента': typeLabel,
            'тип': typeLabel,
            'type': typeLabel,
            'крайнийсрок': deadline ? deadline.value : '',
            'deadline': deadline ? deadline.value : '',
            'исполнитель': descriptionNames(executorIdForTemplate ? [executorIdForTemplate] : []),
            'responsible': descriptionNames(executorIdForTemplate ? [executorIdForTemplate] : []),
            'проверяющие': APP.approversText || '',
            'approvers': APP.approversText || '',
            'наблюдатели': descriptionNames(auditors),
            'auditors': descriptionNames(auditors),
            'дата': dateText,
            'date': dateText
        };
        var text = String(APP.descriptionTemplate || '');
        return text.replace(/\{\{\s*([^{}]+?)\s*\}\}/g, function (match, key) {
            var normalized = String(key).trim().toLowerCase();
            return Object.prototype.hasOwnProperty.call(vars, normalized) ? vars[normalized] : match;
        });
    }

    function updateDescriptionTemplate(force) {
        if (!APP.descriptionTemplateEnabled || !descriptionInput) {
            return;
        }
        if (!force && descriptionEdited) {
            return;
        }
        descriptionAuto = buildDescriptionTemplate();
        descriptionInput.value = descriptionAuto;
    }

    function scheduleDescriptionTemplate() {
        if (!APP.descriptionTemplateEnabled) {
            return;
        }
        if (descriptionTimer) {
            window.clearTimeout(descriptionTimer);
        }
        descriptionTimer = window.setTimeout(function () {
            updateDescriptionTemplate(false);
        }, 0);
    }

    if (editTaskTitle) {
        editTaskTitle.addEventListener('change', function () {
            taskTitleInput.readOnly = !editTaskTitle.checked;
            if (editTaskTitle.checked) {
                taskTitleInput.focus();
                taskTitleInput.select();
            } else {
                updateTaskTitle();
            }
        });
    }

    if (documentTypeSelect) {
        documentTypeSelect.addEventListener('change', updateTaskTitle);
    }
    if (companyInput) {
        companyInput.addEventListener('input', updateTaskTitle);
        companyInput.addEventListener('input', scheduleDescriptionTemplate);
    }
    if (descriptionInput) {
        descriptionInput.addEventListener('input', function () {
            descriptionEdited = true;
        });
    }
    if (documentTypeSelect) {
        documentTypeSelect.addEventListener('change', scheduleDescriptionTemplate);
    }
    var deadlineTemplateInput = document.getElementById('deadline');
    if (deadlineTemplateInput) {
        deadlineTemplateInput.addEventListener('change', scheduleDescriptionTemplate);
    }
    var executorTemplateSelect = document.getElementById('executor');
    if (executorTemplateSelect) {
        executorTemplateSelect.addEventListener('change', scheduleDescriptionTemplate);
    }
    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('.people')) {
            scheduleDescriptionTemplate();
        }
    });
    updateDescriptionTemplate(true);

    /* ---------------- создание ---------------- */

    var createBtn = document.getElementById('createBtn');

    var noDraftFilesInit = document.getElementById('noDraftFiles');
    var draftFilesInit = document.getElementById('draftFiles');
    if (noDraftFilesInit && draftFilesInit) {
        noDraftFilesInit.addEventListener('change', function () {
            draftFilesInit.disabled = noDraftFilesInit.checked;
            if (noDraftFilesInit.checked) {
                draftFilesInit.value = '';
            }
        });
    }

    function fieldContainer(el) {
        return el && el.closest ? el.closest('.field') : null;
    }

    function markFieldInvalid(el, invalid) {
        var field = fieldContainer(el);
        if (field) {
            field.classList.toggle('is-invalid', !!invalid);
        }
    }

    function clearInvalidFields() {
        document.querySelectorAll('.field.is-invalid').forEach(function (field) {
            field.classList.remove('is-invalid');
        });
    }

    document.addEventListener('input', function (event) {
        var field = fieldContainer(event.target);
        if (field) {
            field.classList.remove('is-invalid');
        }
    });
    document.addEventListener('change', function (event) {
        var field = fieldContainer(event.target);
        if (field) {
            field.classList.remove('is-invalid');
        }
    });
    document.addEventListener('click', function (event) {
        var people = event.target.closest ? event.target.closest('.people') : null;
        var field = people ? fieldContainer(people) : null;
        if (field) {
            field.classList.remove('is-invalid');
        }
    });

    if (createBtn) {
        createBtn.addEventListener('click', function () {
            hideMsg('createMsg');

            var executorSelect = document.getElementById('executor');
            var executorId = executorSelect ? Number(executorSelect.value) || 0 : 0;
            var accomplices = pickers.accomplices ? pickers.accomplices.getIds() : [];
            var auditors = pickers.auditors ? pickers.auditors.getIds() : [];
            var company = companyInput.value.trim();
            var documentType = document.getElementById('documentType').value;
            var description = document.getElementById('description').value.trim();

            var deadlineInput = document.getElementById('deadline');
            var descriptionInput = document.getElementById('description');

            clearInvalidFields();
            var firstInvalid = null;
            function requireField(el, ok) {
                if (!ok) {
                    markFieldInvalid(el, true);
                    if (!firstInvalid) {
                        firstInvalid = el;
                    }
                }
            }

            requireField(companyInput, company !== '');
            requireField(document.getElementById('documentType'), documentType !== '');
            requireField(descriptionInput, description !== '');
            requireField(executorSelect, executorId > 0);
            requireField(deadlineInput, deadlineInput.value !== '');

            var taskTitle = editTaskTitle && editTaskTitle.checked
                ? taskTitleInput.value.trim()
                : '';
            if (editTaskTitle && editTaskTitle.checked) {
                requireField(taskTitleInput, taskTitle !== '');
            }

            if (firstInvalid) {
                showMsg('createMsg', 'Заполните обязательные поля, выделенные красным.', 'err');
                if (firstInvalid.focus) {
                    firstInvalid.focus();
                }
                return;
            }

            var draftInput = document.getElementById('draftFiles');
            var noDraftCheckbox = document.getElementById('noDraftFiles');
            var draftFiles = draftInput && draftInput.files
                ? Array.prototype.slice.call(draftInput.files)
                : [];
            if (noDraftCheckbox && noDraftCheckbox.checked) {
                draftFiles = [];
            }
            if (draftFiles.length === 0 && !(noDraftCheckbox && noDraftCheckbox.checked)) {
                markFieldInvalid(draftInput, true);
                showMsg('createMsg', 'Приложите черновик договора или отметьте «Нет файла для вложения».', 'err');
                if (draftInput) {
                    draftInput.focus();
                }
                return;
            }
            if (draftFiles.length > APP.draftMaxFiles) {
                showMsg('createMsg', 'Можно приложить не больше ' + APP.draftMaxFiles + ' файлов черновика.', 'err');
                return;
            }
            for (var d = 0; d < draftFiles.length; d++) {
                var draftExt = (draftFiles[d].name.split('.').pop() || '').toLowerCase();
                if (APP.draftExtensions.indexOf(draftExt) === -1) {
                    showMsg('createMsg', 'Формат файла «' + draftFiles[d].name + '» не разрешён. Можно документы и ZIP.', 'err');
                    return;
                }
                if (draftFiles[d].size > APP.draftMaxMb * 1024 * 1024) {
                    showMsg('createMsg', 'Файл «' + draftFiles[d].name + '» больше ' + APP.draftMaxMb + ' МБ.', 'err');
                    return;
                }
            }

            if (!window.confirm('Отправить задачу на согласование?')) {
                return;
            }

            var body = new FormData();
            body.append('action', 'create_contract');
            body.append('page_token', APP.pageToken);
            body.append('company', company);
            body.append('company_id', companyId ? String(companyId) : '');
            body.append('document_type', documentType);
            body.append('task_title', taskTitle);
            body.append('description', description);

            for (var i = 0; i < draftFiles.length; i++) {
                body.append('draft_files[]', draftFiles[i]);
            }
            body.append('no_draft_files', noDraftCheckbox && noDraftCheckbox.checked ? '1' : '0');
            body.append('executor', executorId > 0 ? String(executorId) : '');
            body.append('accomplices', accomplices.join(','));
            body.append('executors', [executorId].concat(accomplices).filter(Boolean).join(','));
            body.append('auditors', auditors.join(','));
            body.append('deadline', document.getElementById('deadline').value);
            body.append('deadline_time', document.getElementById('deadlineTime').value || '16:50');
            body.append('deadline_iso', isoDeadline(
                document.getElementById('deadline').value,
                document.getElementById('deadlineTime').value
            ));
            body.append('allow_change_deadline', document.getElementById('allowChangeDeadline').checked ? '1' : '0');
            body.append('urgent', document.getElementById('urgentTask').checked ? '1' : '0');

            createBtn.disabled = true;
            createBtn.textContent = 'Создаём…';

            fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
                .then(function (response) { return response.text(); })
                .then(function (text) {
                    var data;
                    try {
                        data = JSON.parse(text);
                    } catch (e) {
                        throw new Error('Сервер вернул не JSON. Включите B24_DEBUG и посмотрите storage/logs/app.log.');
                    }
                    if (data.error) {
                        throw new Error(data.error);
                    }

                    var contract = data.contract || {};
                    APP.nextContractNumber = Number(contract.number || APP.nextContractNumber || 0) + 1;
                    showMsg('createMsg', 'Согласование создано, задача №' + contract.task_id
                        + '. Ссылка: ' + (contract.task_link || ''), 'ok');

                    companyInput.value = '';
                    companyId = 0;
                    noCompany.checked = false;
                    companyInput.disabled = false;
                    companyInput.placeholder = 'Выберите компанию из списка';
                    document.getElementById('documentType').value = '';
                    if (editTaskTitle) {
                        editTaskTitle.checked = false;
                        taskTitleInput.readOnly = true;
                    }
                    updateTaskTitle();
                    document.getElementById('description').value = '';
                    descriptionAuto = '';
                    descriptionEdited = false;
                    updateDescriptionTemplate(true);
                    document.getElementById('deadline').value = '';
                    var draftReset = document.getElementById('draftFiles');
                    if (draftReset) {
                        draftReset.value = '';
                        draftReset.disabled = false;
                    }
                    var noDraftReset = document.getElementById('noDraftFiles');
                    if (noDraftReset) {
                        noDraftReset.checked = false;
                    }
                    document.getElementById('urgentTask').checked = false;
                    var executorReset = document.getElementById('executor');
                    if (executorReset) {
                        executorReset.value = APP.formExecutorId ? String(APP.formExecutorId) : '';
                    }
                    if (pickers.accomplices) {
                        pickers.accomplices.reset();
                    }
                    if (pickers.auditors) {
                        if (editAuditors) {
                            editAuditors.checked = false;
                        }
                        pickers.auditors.setLocked(true);
                        pickers.auditors.reset();
                    }

                    showSentBanner(contract);
                    activateTab('contracts');
                    setFilter(APP.viewAll ? 'active' : 'mine-active');
                    refreshContracts().then(function () {
                        toast('Отправлено на согласование');
                    });
                })
                .catch(function (error) {
                    showMsg('createMsg', 'Ошибка: ' + error.message, 'err');
                })
                .finally(function () {
                    createBtn.disabled = false;
                    createBtn.textContent = 'Создать задачу и согласование';
                });
        });
    }

    /* ---------------- таблица договоров ---------------- */

    var contractsBody = document.getElementById('contractsBody');
    var currentFilter = <?= json_encode($defaultFilter) ?>;

    function setFilter(name) {
        currentFilter = name;
        currentPage = 1;
        document.querySelectorAll('.filter').forEach(function (button) {
            button.classList.toggle('is-active', button.getAttribute('data-filter') === name);
        });
        applyFilter();
    }

    var sentBanner = document.getElementById('sentBanner');
    var sentBannerLink = document.getElementById('sentBannerLink');
    var sentBannerClose = document.getElementById('sentBannerClose');

    if (sentBannerClose) {
        sentBannerClose.addEventListener('click', function () {
            if (sentBanner) {
                sentBanner.hidden = true;
            }
        });
    }

    function showSentBanner(contract) {
        if (!sentBanner) {
            return;
        }
        if (sentBannerLink) {
            sentBannerLink.href = contract.task_link || '#';
            sentBannerLink.textContent = contract.task_id
                ? 'задача №' + contract.task_id
                : 'открыть задачу';
        }
        sentBanner.hidden = false;
    }

    var sortState = {key: 'created', dir: -1};
    var sortColumns = {company: 0, initiator: 1, responsible: 2, approvers: 3, auditors: 4, created: 5, status: 6, task: 7};

    function sortContractsBy(key, dir) {
        if (!contractsBody || sortColumns[key] === undefined) {
            return;
        }
        var col = sortColumns[key];
        var rows = Array.prototype.slice.call(contractsBody.querySelectorAll('tr[data-id]'));

        rows.sort(function (a, b) {
            if (key === 'created') {
                var at = Date.parse(a.getAttribute('data-created') || '') || 0;
                var bt = Date.parse(b.getAttribute('data-created') || '') || 0;
                return (at - bt) * dir;
            }

            var aCell = a.children[col];
            var bCell = b.children[col];
            var aText = aCell ? aCell.textContent.trim() : '';
            var bText = bCell ? bCell.textContent.trim() : '';

            if (key === 'task') {
                var aNum = parseInt(aText.replace(/\D+/g, ''), 10) || 0;
                var bNum = parseInt(bText.replace(/\D+/g, ''), 10) || 0;
                if (aNum !== bNum) {
                    return (aNum - bNum) * dir;
                }
            }

            return aText.localeCompare(bText, 'ru', {numeric: true, sensitivity: 'base'}) * dir;
        });

        rows.forEach(function (row) {
            contractsBody.appendChild(row);
        });

        document.querySelectorAll('#panel-contracts th.sortable').forEach(function (th) {
            var active = th.getAttribute('data-sort') === key;
            th.classList.toggle('is-asc', active && dir === 1);
            th.classList.toggle('is-desc', active && dir === -1);
        });
    }

    document.querySelectorAll('#panel-contracts th.sortable').forEach(function (th) {
        th.addEventListener('click', function () {
            var key = th.getAttribute('data-sort');
            var dir = sortState.key === key ? -sortState.dir : (key === 'created' ? -1 : 1);
            sortState = {key: key, dir: dir};
            currentPage = 1;
            sortContractsBy(key, dir);
        });
    });

    var currentPage = 1;
    var pageSize = 50;
    var searchField = 'company';
    var searchText = '';
    var pager = document.getElementById('pager');

    sortContractsBy('created', -1);
    try {
        applyFilter();
    } catch (error) {
        if (window.console) {
            console.error('Не удалось отрисовать список договоров', error);
        }
    }

    function applyFilter() {
        if (!contractsBody) {
            return;
        }
        var rows = contractsBody.querySelectorAll('tr[data-id]');
        var visibleRows = [];

        pageSize = Number(pageSize) || 50;
        currentPage = Number(currentPage) || 1;
        searchField = searchField || 'company';
        var query = (searchText || '').trim().toLowerCase();

        var mineOnly = currentFilter.indexOf('mine') === 0;
        var baseFilter = mineOnly ? currentFilter.replace('mine-', '') : currentFilter;
        var searchIndexes = {company: 0, initiator: 1, responsible: 2, approvers: 3, auditors: 4, created: 5, status: 6, task: 7};
        var searchIndex = searchIndexes[searchField];

        rows.forEach(function (row) {
            var status = row.getAttribute('data-status');
            var mine = row.getAttribute('data-mine') === '1';
            var initiated = row.getAttribute('data-initiated') === '1';
            var canApprove = row.getAttribute('data-can-approve') === '1';
            var show = true;

            if (baseFilter === 'active') {
                show = status !== 'approved' && status !== 'archived';
            } else if (baseFilter === 'review') {
                show = status === 'on_review';
            } else if (baseFilter === 'approval') {
                show = status === 'on_review' && canApprove;
            } else if (baseFilter === 'rework') {
                show = status === 'rejected';
            } else if (baseFilter === 'done') {
                show = status === 'approved';
            } else if (baseFilter === 'archive') {
                show = status === 'archived';
            }

            if (mineOnly) {
                if (baseFilter === 'approval') {
                    show = show && canApprove;
                } else if (baseFilter === 'done') {
                    show = show && initiated;
                } else if (!mine) {
                    show = false;
                }
            }

            if (show && query !== '') {
                var cell = row.children[searchIndex];
                var haystack = cell ? (cell.textContent || '') : (row.textContent || '');
                show = haystack.toLowerCase().indexOf(query) !== -1;
            }

            row.style.display = 'none';
            if (show) {
                visibleRows.push(row);
            }
        });

        var total = visibleRows.length;
        var pages = Math.max(1, Math.ceil(total / pageSize));
        if (currentPage > pages) {
            currentPage = pages;
        }
        var start = (currentPage - 1) * pageSize;
        var end = Math.min(start + pageSize, total);
        for (var i = start; i < end; i++) {
            visibleRows[i].style.display = '';
        }

        var emptyRow = contractsBody.querySelector('.empty');
        if (emptyRow) {
            emptyRow.parentNode.style.display = total ? 'none' : '';
        }

        if (pager) {
            if (total <= pageSize) {
                pager.innerHTML = total
                    ? '<span>Показано ' + total + ' из ' + total + '</span>'
                    : '';
            } else {
                pager.innerHTML = '<button type="button" data-page="prev"' + (currentPage <= 1 ? ' disabled' : '') + '>←</button>'
                    + '<span>Страница ' + currentPage + ' из ' + pages + ' · показано ' + (start + 1) + '–' + end + ' из ' + total + '</span>'
                    + '<button type="button" data-page="next"' + (currentPage >= pages ? ' disabled' : '') + '>→</button>';
            }
        }
    }

    if (pager) {
        pager.addEventListener('click', function (event) {
            var button = event.target.closest ? event.target.closest('[data-page]') : null;
            if (!button || button.disabled) {
                return;
            }
            currentPage += button.getAttribute('data-page') === 'next' ? 1 : -1;
            applyFilter();
        });
    }

    var pageSizeSelect = document.getElementById('pageSize');
    if (pageSizeSelect) {
        pageSize = Number(pageSizeSelect.value) || 50;
        pageSizeSelect.addEventListener('change', function () {
            pageSize = Number(pageSizeSelect.value) || 50;
            currentPage = 1;
            applyFilter();
        });
    }

    var searchFieldSelect = document.getElementById('searchField');
    var searchTextInput = document.getElementById('searchText');
    if (searchFieldSelect) {
        searchField = searchFieldSelect.value || 'company';
        searchFieldSelect.addEventListener('change', function () {
            searchField = searchFieldSelect.value;
            currentPage = 1;
            applyFilter();
        });
    }
    if (searchTextInput) {
        searchTextInput.addEventListener('input', function () {
            searchText = searchTextInput.value.trim();
            currentPage = 1;
            applyFilter();
        });
    }

    document.querySelectorAll('.filter').forEach(function (button) {
        button.addEventListener('click', function () {
            setFilter(button.getAttribute('data-filter'));
        });
    });

    function refreshContracts() {
        var body = new FormData();
        body.append('action', 'contracts');
        body.append('page_token', APP.pageToken);

        return fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                var data;
                try {
                    data = JSON.parse(text);
                } catch (e) { return; }

                if (data.html !== undefined) {
                    contractsBody.innerHTML = data.html;
                    sortContractsBy(sortState.key, sortState.dir);
                    applyFilter();
                }
                var badge = document.getElementById('pendingBadge');
                if (badge) {
                    badge.textContent = data.pending || 0;
                    badge.hidden = !data.pending;
                }
                var reworkBadge = document.getElementById('reworkBadge');
                if (reworkBadge) {
                    reworkBadge.textContent = data.rework || 0;
                }
                var reworkTabBadge = document.getElementById('reworkTabBadge');
                if (reworkTabBadge) {
                    reworkTabBadge.textContent = data.rework || 0;
                    reworkTabBadge.hidden = !data.rework;
                }
                applyFilter();
            });
    }

    /* ---------------- подтверждение / возврат ---------------- */

    var contractModal = document.getElementById('contractModal');

    function closeContractModal() {
        if (contractModal) {
            contractModal.classList.remove('is-open');
        }
    }

    function openContractDetails(id) {
        if (!contractModal || !id) {
            return;
        }
        var body = new FormData();
        body.append('action', 'contract_details');
        body.append('page_token', APP.pageToken);
        body.append('contract_id', id);
        fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                var data;
                try { data = JSON.parse(text); } catch (e) { throw new Error('Сервер вернул не JSON.'); }
                if (data.error) {
                    throw new Error(data.error);
                }
                document.getElementById('contractModalTitle').textContent = data.title || 'Согласование';
                document.getElementById('contractModalBody').innerHTML = data.html || '';
                contractModal.classList.add('is-open');
            })
            .catch(function (error) {
                toast(error.message, true);
            });
    }

    if (contractModal) {
        var contractModalClose = document.getElementById('contractModalClose');
        if (contractModalClose) {
            contractModalClose.addEventListener('click', closeContractModal);
        }
        contractModal.addEventListener('click', function (event) {
            if (event.target === contractModal) {
                closeContractModal();
            }
        });
    }

    document.addEventListener('click', function (event) {
        var toggle = event.target.closest ? event.target.closest('.row-menu__toggle') : null;
        if (toggle) {
            event.preventDefault();
            var menu = toggle.closest('.row-menu');
            document.querySelectorAll('.row-menu.is-open').forEach(function (open) {
                if (open !== menu) {
                    open.classList.remove('is-open');
                }
            });
            if (menu) {
                menu.classList.toggle('is-open');
            }
            return;
        }
        if (!event.target.closest || !event.target.closest('.row-menu')) {
            document.querySelectorAll('.row-menu.is-open').forEach(function (open) {
                open.classList.remove('is-open');
            });
        }
    });

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-action]') : null;
        if (!button) {
            return;
        }

        var action = button.getAttribute('data-action');
        var id = button.getAttribute('data-id');

        if (action === 'details') {
            openContractDetails(id);
            return;
        }
        closeContractModal();

        if (action === 'confirm' || action === 'resubmit' || action === 'signed' || action === 'resubmit_signed') {
            confirmId = id;
            confirmReplace = false;
            confirmResubmit = action === 'resubmit' || action === 'resubmit_signed';
            confirmSigned = action === 'signed' || action === 'resubmit_signed';
            var versionList = (APP.versionExtensions || []).join(', ').toUpperCase();
            var accept = confirmSigned
                ? '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png'
                : (APP.versionExtensions || []).map(function (ext) { return '.' + ext; }).join(',');
            document.getElementById('scanFile').setAttribute('accept', accept);
            document.getElementById('scanModalTitle').textContent = confirmSigned
                ? (confirmResubmit ? 'Заменить подписанную версию' : 'Прикрепить подписанную версию')
                : (confirmResubmit ? 'Заменить версию на подписание' : 'Прикрепить версию на подписание');
            document.getElementById('scanModalHint').textContent = confirmSigned
                ? (confirmResubmit
                    ? 'Можно оставить текущую подписанную версию или выбрать новый файл. После отправки проверка начнётся с первой стадии.'
                    : 'PDF, JPG или PNG до ' + APP.scanMaxMb + ' МБ. Файл попадёт в задачу с сообщением «Подписанная версия».')
                : (confirmResubmit
                    ? 'Можно оставить текущую версию или выбрать новый файл. После отправки проверка начнётся с первой стадии.'
                    : versionList + ' до ' + APP.versionMaxMb + ' МБ. Файл попадёт в задачу с сообщением «Версия на подписание».');
            document.getElementById('scanSubmit').textContent = confirmResubmit
                ? 'Отправить повторно'
                : 'Отправить на проверку';
            document.getElementById('scanFile').value = '';
            hideMsg('scanMsg');
            document.getElementById('scanModal').classList.add('is-open');
            return;
        }

        if (action === 'approve') {
            if (!window.confirm('Согласовать?')) {
                return;
            }
            postAction('approve_contract', {contract_id: id})
                .then(function (data) {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    if (data.warning) {
                        toast(data.warning, true);
                    } else if (data.awaiting_signature) {
                        toast('Версия согласована. Инициатору нужно приложить подписанную версию');
                    } else if (data.finished) {
                        toast('Договор согласован, задача закрыта');
                    } else {
                        toast('Стадия согласована');
                    }
                    refreshContracts();
                })
                .catch(function (error) {
                    toast(error.message, true);
                });
            return;
        }

        if (action === 'reject') {
            var reason = window.prompt('Причина возврата (обязательно):', '');
            if (reason === null) {
                return;
            }
            reason = reason.trim();
            if (reason === '') {
                toast('Укажите причину возврата', true);
                return;
            }
            postAction('reject_contract', {contract_id: id, reason: reason})
                .then(function (data) {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    toast('Договор возвращён на доработку');
                    refreshContracts();
                })
                .catch(function (error) {
                    toast(error.message, true);
                });
        }

        if (action === 'archive') {
            if (!window.confirm('Отправить договор в архив?')) {
                return;
            }
            postAction('archive_contract', {contract_id: id})
                .then(function (data) {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    toast('Договор отправлен в архив');
                    refreshContracts();
                })
                .catch(function (error) {
                    toast(error.message, true);
                });
        }

        if (action === 'restore') {
            if (!window.confirm('Вернуть договор из архива?')) {
                return;
            }
            postAction('restore_contract', {contract_id: id})
                .then(function (data) {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    toast('Договор возвращён из архива');
                    refreshContracts();
                })
                .catch(function (error) {
                    toast(error.message, true);
                });
        }
    });

    function postAction(action, fields) {
        var body = new FormData();
        body.append('action', action);
        body.append('page_token', APP.pageToken);
        Object.keys(fields).forEach(function (key) {
            body.append(key, fields[key]);
        });

        return fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    throw new Error('Сервер вернул не JSON. Включите B24_DEBUG.');
                }
            });
    }

    /* ---------------- модалка скана ---------------- */

    var scanModal = document.getElementById('scanModal');

    document.getElementById('scanCancel').addEventListener('click', function () {
        scanModal.classList.remove('is-open');
    });

    scanModal.addEventListener('click', function (event) {
        if (event.target === scanModal) {
            scanModal.classList.remove('is-open');
        }
    });

    document.getElementById('scanSubmit').addEventListener('click', function () {
        var fileInput = document.getElementById('scanFile');
        var scanFile = fileInput.files && fileInput.files.length ? fileInput.files[0] : null;
        if (!scanFile && !confirmResubmit) {
            showMsg('scanMsg', confirmSigned ? 'Выберите файл подписанной версии.' : 'Выберите файл версии на подписание.', 'err');
            return;
        }
        if (scanFile) {
            var scanExt = (scanFile.name.split('.').pop() || '').toLowerCase();
            var allowedExt = confirmSigned ? APP.scanExtensions : APP.versionExtensions;
            var maxMb = confirmSigned ? APP.scanMaxMb : APP.versionMaxMb;
            if (allowedExt.indexOf(scanExt) === -1) {
                showMsg('scanMsg', confirmSigned
                    ? 'Формат подписанной версии не разрешён. Можно PDF, JPG или PNG.'
                    : 'Формат версии не разрешён.', 'err');
                return;
            }
            if (scanFile.size > maxMb * 1024 * 1024) {
                showMsg('scanMsg', 'Файл больше ' + maxMb + ' МБ.', 'err');
                return;
            }
        }
        if (!confirmId) {
            return;
        }
        var confirmText = confirmSigned
            ? (confirmResubmit
                ? (scanFile ? 'Заменить подписанную версию и отправить повторно?' : 'Отправить подписанную версию повторно без замены?')
                : 'Приложить подписанную версию и отправить на проверку?')
            : (confirmResubmit
                ? (scanFile ? 'Заменить версию на подписание и отправить повторно?' : 'Отправить версию повторно без замены?')
                : 'Приложить версию на подписание и отправить на проверку?');
        if (!window.confirm(confirmText)) {
            return;
        }

        var submit = document.getElementById('scanSubmit');
        submit.disabled = true;
        submit.textContent = 'Загружаем…';

        var body = new FormData();
        body.append('action', 'confirm_contract');
        body.append('page_token', APP.pageToken);
        body.append('contract_id', confirmId);
        body.append('phase', confirmSigned ? 'signed' : 'version');
        if (scanFile) {
            body.append('scan', scanFile);
        }

        fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
            .then(function (response) { return response.text(); })
            .then(function (text) {
                var data;
                try {
                    data = JSON.parse(text);
                } catch (e) {
                    throw new Error('Сервер вернул не JSON. Включите B24_DEBUG.');
                }
                if (data.error) {
                    throw new Error(data.error);
                }

                scanModal.classList.remove('is-open');
                if (data.warning) {
                    toast(data.warning, true);
                } else if (confirmResubmit) {
                    toast(confirmSigned
                        ? (scanFile ? 'Подписанная версия заменена, договор снова на проверке' : 'Подписанная версия отправлена повторно')
                        : (scanFile ? 'Версия заменена, договор снова на проверке' : 'Версия отправлена повторно'));
                } else {
                    toast(confirmSigned
                        ? 'Подписанная версия приложена, договор у проверяющего'
                        : 'Версия на подписание приложена, договор у проверяющего');
                }
                confirmResubmit = false;
                confirmSigned = false;
                refreshContracts();
            })
            .catch(function (error) {
                showMsg('scanMsg', 'Ошибка: ' + error.message, 'err');
            })
            .finally(function () {
                submit.disabled = false;
                submit.textContent = 'Отправить на проверку';
            });
    });

    /* ---------------- настройки ---------------- */

    var setupRegistry = document.getElementById('setupRegistry');
    if (setupRegistry) {
        setupRegistry.addEventListener('click', function () {
            hideMsg('registryMsg');
            setupRegistry.disabled = true;
            setupRegistry.textContent = 'Проверяем…';

            postAction('setup_registry', {})
                .then(function (data) {
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    showMsg('registryMsg', 'Реестр #' + data.iblock_id
                        + (data.created ? ' создан' : ' найден')
                        + '. Обновите приложение, чтобы обновить ссылку на реестр.', 'ok');
                    toast('Реестр готов');
                })
                .catch(function (error) {
                    showMsg('registryMsg', 'Ошибка: ' + error.message, 'err');
                })
                .finally(function () {
                    setupRegistry.disabled = false;
                    setupRegistry.textContent = 'Создать / проверить реестр';
                });
        });
    }

    var saveSettings = document.getElementById('saveSettings');
    if (saveSettings) {
        var documentTypeRows = document.getElementById('documentTypeRows');
        var addDocumentType = document.getElementById('addDocumentType');
        var resetDocumentTypes = document.getElementById('resetDocumentTypes');

        if (addDocumentType && documentTypeRows) {
            addDocumentType.addEventListener('click', function () {
                var template = document.getElementById('documentTypeTemplate');
                documentTypeRows.appendChild(template.content.cloneNode(true));
            });
        }
        if (resetDocumentTypes && documentTypeRows) {
            resetDocumentTypes.addEventListener('click', function () {
                if (!window.confirm('Вернуть типы документов по умолчанию?')) {
                    return;
                }
                documentTypeRows.innerHTML = '';
                var template = document.getElementById('documentTypeTemplate');
                Object.keys(APP.defaultDocumentTypes || {}).forEach(function (key) {
                    var fragment = template.content.cloneNode(true);
                    var row = fragment.querySelector('.doc-type-row');
                    row.querySelector('[data-doc-type-key]').value = key;
                    row.querySelector('[data-doc-type-label]').value = APP.defaultDocumentTypes[key];
                    documentTypeRows.appendChild(fragment);
                });
            });
        }
        document.addEventListener('click', function (event) {
            var remove = event.target.closest ? event.target.closest('[data-doc-type-remove]') : null;
            if (remove && remove.parentNode) {
                remove.parentNode.parentNode.removeChild(remove.parentNode);
            }
        });

        var defaultExecutorSelf = document.getElementById('defaultExecutorSelf');
        var defaultExecutorSelect = document.getElementById('defaultExecutor');
        if (defaultExecutorSelf && defaultExecutorSelect) {
            defaultExecutorSelf.addEventListener('change', function () {
                defaultExecutorSelect.disabled = defaultExecutorSelf.checked;
            });
        }

        var resetDescriptionTemplate = document.getElementById('resetDescriptionTemplate');
        if (resetDescriptionTemplate) {
            resetDescriptionTemplate.addEventListener('click', function () {
                if (!window.confirm('Вернуть шаблон описания по умолчанию?')) {
                    return;
                }
                document.getElementById('descriptionTemplate').value = APP.defaultDescriptionTemplate;
            });
        }

        var resetDraftFormats = document.getElementById('resetDraftFormats');
        if (resetDraftFormats) {            resetDraftFormats.addEventListener('click', function () {
                if (!window.confirm('Вернуть форматы черновиков по умолчанию?')) {
                    return;
                }
                document.getElementById('draftExtensions').value = APP.draftDefaultExtensions;
            });
        }
        var addMapRow = document.getElementById('addMapRow');
        if (addMapRow) {
            addMapRow.addEventListener('click', function () {
                var template = document.getElementById('mapTemplate');
                document.getElementById('mapRows').appendChild(template.content.cloneNode(true));
            });
        }

        document.addEventListener('click', function (event) {
            var remove = event.target.closest ? event.target.closest('[data-map-remove]') : null;
            if (remove) {
                remove.parentNode.parentNode.removeChild(remove.parentNode);
            }
        });

        saveSettings.addEventListener('click', function () {
            hideMsg('settingsMsg');

            var auditors = pickers['default-auditors'] ? pickers['default-auditors'].getIds() : [];
            var defaultAccomplices = pickers['default-accomplices']
                ? pickers['default-accomplices'].getIds()
                : [];
            var viewAll = pickers['view-all'] ? pickers['view-all'].getIds() : [];
            var scanUploaders = pickers['scan-uploaders'] ? pickers['scan-uploaders'].getIds() : [];
            var approveAdmins = pickers['approve-as-admin'] ? pickers['approve-as-admin'].getIds() : [];

            var defaultApprovers = [];
            document.querySelectorAll('#defaultApproverRows .default-approver-row').forEach(function (row) {
                var approverId = Number(row.querySelector('[data-default-approver-id]').value);
                var stage = Number(row.querySelector('[data-default-approver-stage]').value);
                if (approverId > 0) {
                    defaultApprovers.push({id: approverId, stage: stage});
                }
            });

            var maps = [];
            document.querySelectorAll('#mapRows .map-row').forEach(function (row) {
                var initiator = row.querySelector('[data-map-initiator]').value;
                var mapped = row.querySelector('[data-map-approver]').value;
                var stage = row.querySelector('[data-map-stage]').value;
                if (initiator && mapped) {
                    maps.push({initiator: initiator, approver: mapped, stage: stage});
                }
            });

            var documentTypes = [];
            document.querySelectorAll('#documentTypeRows .doc-type-row').forEach(function (row) {
                var typeKey = row.querySelector('[data-doc-type-key]').value.trim();
                var typeLabel = row.querySelector('[data-doc-type-label]').value.trim();
                if (typeKey !== '' && typeLabel !== '') {
                    documentTypes.push({key: typeKey, label: typeLabel});
                }
            });

            var body = new FormData();
            body.append('action', 'save_settings');
            body.append('page_token', APP.pageToken);
            body.append('auditors', auditors.join(','));
            body.append('default_accomplices', defaultAccomplices.join(','));
            body.append('view_all', viewAll.join(','));
            body.append('scan_uploaders', scanUploaders.join(','));
            body.append('approve_as_admin', approveAdmins.join(','));
            body.append('draft_max_files', document.getElementById('draftMaxFiles').value || '5');
            body.append('draft_max_mb', document.getElementById('draftMaxMb').value || '10');
            body.append('draft_extensions', document.getElementById('draftExtensions').value || '');
            body.append('document_types', JSON.stringify(documentTypes));
            body.append('description_template_enabled',
                document.getElementById('descriptionTemplateEnabled').checked ? '1' : '0');
            body.append('description_template', document.getElementById('descriptionTemplate').value);
            body.append('show_expand_button',
                document.getElementById('showExpandButton').checked ? '1' : '0');
            body.append('app_url', document.getElementById('appUrl').value || '');
            body.append('default_executor_self',
                document.getElementById('defaultExecutorSelf').checked ? '1' : '0');
            body.append('default_executor_id', document.getElementById('defaultExecutor').value || '0');
            body.append('approvers_as_auditors', document.getElementById('approversAsAuditors').checked ? '1' : '0');
            body.append('default_approvers', JSON.stringify(defaultApprovers));
            body.append('maps', JSON.stringify(maps));

            saveSettings.disabled = true;
            saveSettings.textContent = 'Сохраняем…';

            fetch('', {method: 'POST', body: body, credentials: 'same-origin'})
                .then(function (response) { return response.text(); })
                .then(function (text) {
                    var data;
                    try {
                        data = JSON.parse(text);
                    } catch (e) {
                        throw new Error('Сервер вернул не JSON.');
                    }
                    if (data.error) {
                        throw new Error(data.error);
                    }
                    showMsg('settingsMsg', 'Настройки сохранены.', 'ok');
                })
                .catch(function (error) {
                    showMsg('settingsMsg', 'Ошибка: ' + error.message, 'err');
                })
                .finally(function () {
                    saveSettings.disabled = false;
                    saveSettings.textContent = 'Сохранить настройки';
                });
        });
    }

    /* ---------------- стартовые значения ---------------- */

    (function () {
        var deadline = document.getElementById('deadline');
        var deadlineTime = document.getElementById('deadlineTime');
        if (!deadline) {
            return;
        }

        if (deadlineTime && !deadlineTime.value) {
            deadlineTime.value = '16:50';
        }
    })();

    (function () {
        var el = document.getElementById('tokenExp');
        if (!el) {
            return;
        }
        var ts = Number(el.getAttribute('data-ts'));
        if (!ts) {
            return;
        }
        el.textContent = new Date(ts * 1000).toLocaleTimeString('ru-RU', {hour: '2-digit', minute: '2-digit'});
    })();

    if (APP.openContractId) {
        window.setTimeout(function () {
            openContractDetails(APP.openContractId);
        }, 50);
    }

    updateTaskTitle();
    applyFilter();
})();
</script>
</body>
</html>
