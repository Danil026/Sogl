<?php
/**
 * actions.php — AJAX-обработчики приложения.
 *
 * Каждый запрос несёт page_token — случайный ключ страницы, по которому
 * сервер находит токены открывшего сотрудника. Токены в браузер не попадают.
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

function b24_action_page_ctx(): array
{
    $token = (string)($_POST['page_token'] ?? '');
    $ctx = b24_page_ctx($token);
    if ($ctx === null) {
        b24_json(['error' => 'Сессия приложения истекла. Закройте и снова откройте приложение из Битрикс24.'], 401);
    }
    return $ctx;
}

/* ==================================================================
 * Подсказки компаний для автодополнения
 * ================================================================== */

function b24_action_companies(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $query = trim((string)($_POST['q'] ?? ''));

    if (strtolower(trim((string)B24_COMPANY_SOURCE)) === 'manual') {
        b24_json(['items' => [], 'source' => 'manual']);
    }

    $result = b24_user_mutate($token, function (array &$ctx) use ($query) {
        return ['items' => b24_companies($ctx, $query, 20)];
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }

    b24_json([
        'items'  => $result['items'],
        'source' => strtolower(trim((string)B24_COMPANY_SOURCE)),
    ]);
}

/* ==================================================================
 * Создание договора
 * ================================================================== */

function b24_action_create_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');

    $input = [
        'company'     => (string)($_POST['company'] ?? ''),
        'company_id'  => (int)($_POST['company_id'] ?? 0),
        'document_type' => (string)($_POST['document_type'] ?? ''),
        'task_title'  => (string)($_POST['task_title'] ?? ''),
        'no_company'  => !empty($_POST['no_company']),
        'description' => (string)($_POST['description'] ?? ''),
        'approvers'   => (string)($_POST['approvers'] ?? ''),
        'executors'   => (string)($_POST['executors'] ?? ''),
        'auditors'    => (string)($_POST['auditors'] ?? ''),
        'deadline'    => (string)($_POST['deadline'] ?? ''),
        'deadline_time' => (string)($_POST['deadline_time'] ?? '16:50'),
        'deadline_iso' => (string)($_POST['deadline_iso'] ?? ''),
        'allow_change_deadline' => (string)($_POST['allow_change_deadline'] ?? '1'),
        'urgent'      => (string)($_POST['urgent'] ?? '0'),
        'no_draft_files' => !empty($_POST['no_draft_files']),
    ];

    $draftFiles = b24_normalize_uploaded_files($_FILES['draft_files'] ?? null);

    $result = b24_user_mutate($token, function (array &$ctx) use ($input, $draftFiles) {
        $usersById = [];
        foreach (b24_all_users($ctx, true) as $user) {
            $usersById[(int)($user['ID'] ?? 0)] = $user;
        }
        return b24_contract_create($ctx, $input, $usersById, $draftFiles);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json([
        'success'  => true,
        'contract' => $result['contract'],
        'warning'  => $result['warning'] ?? '',
    ]);
}

/* ==================================================================
 * Шаг 2: скан договора
 * ================================================================== */

function b24_action_confirm_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $contractId = (string)($_POST['contract_id'] ?? '');
    $file = $_FILES['scan'] ?? null;
    $phase = (string)($_POST['phase'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) use ($contractId, $file, $phase) {
        return b24_contract_confirm($ctx, $contractId, $file, $phase);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json([
        'success'  => true,
        'contract' => $result['contract'],
        'warning'  => $result['warning'] ?? '',
    ]);
}

/* ==================================================================
 * Шаг 3: подтверждение / возврат
 * ================================================================== */

function b24_action_approve_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $contractId = (string)($_POST['contract_id'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) use ($contractId) {
        return b24_contract_approve($ctx, $contractId);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json([
        'success'  => true,
        'contract' => $result['contract'],
        'warning'  => (string)($result['warning'] ?? ''),
        'finished' => !empty($result['finished']),
        'awaiting_signature' => !empty($result['awaiting_signature']),
    ]);
}

function b24_action_reject_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $contractId = (string)($_POST['contract_id'] ?? '');
    $reason = (string)($_POST['reason'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) use ($contractId, $reason) {
        return b24_contract_reject($ctx, $contractId, $reason);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json(['success' => true, 'contract' => $result['contract']]);
}

function b24_action_archive_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $contractId = (string)($_POST['contract_id'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) use ($contractId) {
        return b24_contract_archive($ctx, $contractId);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json(['success' => true, 'contract' => $result['contract']]);
}

function b24_action_restore_contract(): void
{
    $token = (string)($_POST['page_token'] ?? '');
    $contractId = (string)($_POST['contract_id'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) use ($contractId) {
        return b24_contract_restore($ctx, $contractId);
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['error'])) {
        b24_json(['error' => $result['error']], 422);
    }

    b24_json(['success' => true, 'contract' => $result['contract']]);
}

/* ==================================================================
 * Обновление таблицы договоров
 * ================================================================== */

function b24_action_contract_details(): void
{
    $ctx = b24_action_page_ctx();
    $contractId = (string)($_POST['contract_id'] ?? '');
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        b24_json(['error' => 'Договор не найден.'], 404);
    }
    $viewerId = (int)$ctx['user_id'];
    $isAdmin = b24_is_admin($viewerId);
    $viewAll = b24_can_view_all($viewerId);
    if (!b24_contract_visible($contract, $viewerId, $viewAll)) {
        b24_json(['error' => 'Нет доступа к этому договору.'], 403);
    }
    $number = (int)($contract['number'] ?? 0);
    $usersById = [];
    foreach (b24_all_users($ctx, true) as $user) {
        $usersById[(int)($user['ID'] ?? 0)] = $user;
    }
    b24_json([
        'success' => true,
        'title'   => 'Согласование' . ($number > 0 ? ' №' . $number : ''),
        'html'    => b24_contract_details_html($contract, $viewerId, $isAdmin, $usersById),
    ]);
}

function b24_action_contracts(): void
{
    $ctx = b24_action_page_ctx();
    $viewerId = (int)$ctx['user_id'];
    $isAdmin = b24_is_admin($viewerId);
    $viewAll = b24_can_view_all($viewerId);

    b24_contracts_sync_registry($ctx);

    $contracts = b24_contracts_visible_list(b24_contracts_all(), $viewerId, $viewAll);

    $pending = 0;
    $rework = 0;
    foreach ($contracts as $contract) {
        if (b24_contract_can_approve($contract, $viewerId)) {
            $pending++;
        }
        if ((string)($contract['status'] ?? '') === 'rejected') {
            $rework++;
        }
    }

    b24_json([
        'html'    => b24_contract_rows_html($contracts, $viewerId, $isAdmin),
        'pending' => $pending,
        'rework'  => $rework,
        'total'   => count($contracts),
    ]);
}

/* ==================================================================
 * Настройки (только администраторы)
 * ================================================================== */

function b24_action_save_settings(): void
{
    $ctx = b24_action_page_ctx();

    if (!b24_is_admin((int)$ctx['user_id'])) {
        b24_json(['error' => 'Настройки доступны только администраторам приложения.'], 403);
    }

    $maps = json_decode((string)($_POST['maps'] ?? '[]'), true);
    $approvers = [];
    if (is_array($maps)) {
        foreach ($maps as $row) {
            if (!is_array($row)) {
                continue;
            }
            $initiator = (int)($row['initiator'] ?? 0);
            $approver = (int)($row['approver'] ?? 0);
            $stage = (int)($row['stage'] ?? 1);
            if ($stage < 1 || $stage > 3) {
                $stage = 1;
            }
            if ($initiator > 0 && $approver > 0) {
                $approvers[(string)$initiator][] = ['id' => $approver, 'stage' => $stage];
            }
        }
    }

    $defaultApprovers = b24_normalize_approvers((string)($_POST['default_approvers'] ?? ''));
    if (!$defaultApprovers && isset($_POST['approver'])) {
        $defaultApprovers = b24_normalize_approvers([['id' => (int)$_POST['approver'], 'stage' => 1]]);
    }

    $documentTypes = json_decode((string)($_POST['document_types'] ?? '[]'), true);
    if (!is_array($documentTypes)) {
        $documentTypes = [];
    }

    $saved = b24_save_settings([
        'default_auditors'  => b24_ids((string)($_POST['auditors'] ?? '')),
        'default_accomplices' => b24_ids((string)($_POST['default_accomplices'] ?? '')),
        'default_approver'  => (int)($_POST['approver'] ?? 0),
        'default_approvers' => $defaultApprovers,
        'approvers'         => $approvers,
        'view_all'          => b24_ids((string)($_POST['view_all'] ?? '')),
        'scan_uploaders'    => b24_ids((string)($_POST['scan_uploaders'] ?? '')),
        'approve_as_admin'  => b24_ids((string)($_POST['approve_as_admin'] ?? '')),
        'approvers_as_auditors' => !empty($_POST['approvers_as_auditors']),
        'draft_max_files'   => (int)($_POST['draft_max_files'] ?? 5),
        'draft_max_mb'      => (int)($_POST['draft_max_mb'] ?? 10),
        'draft_extensions'  => (string)($_POST['draft_extensions'] ?? ''),
        'document_types'    => $documentTypes,
        'description_template_enabled' => !empty($_POST['description_template_enabled']),
        'description_template' => (string)($_POST['description_template'] ?? ''),
        'default_executor_self' => array_key_exists('default_executor_self', $_POST)
            ? !empty($_POST['default_executor_self'])
            : true,
        'default_executor_id' => (int)($_POST['default_executor_id'] ?? 0),
        'show_expand_button' => array_key_exists('show_expand_button', $_POST)
            ? !empty($_POST['show_expand_button'])
            : true,
        'app_url' => trim((string)($_POST['app_url'] ?? '')),
    ]);

    if (!$saved) {
        b24_json(['error' => 'Не удалось сохранить настройки. Проверьте права на папку storage.'], 500);
    }

    b24_json(['success' => true]);
}

/* ==================================================================
 * Реестр: создать / проверить список в Битрикс24
 * ================================================================== */

function b24_action_setup_registry(): void
{
    $token = (string)($_POST['page_token'] ?? '');

    $result = b24_user_mutate($token, function (array &$ctx) {
        if (!b24_is_admin((int)$ctx['user_id'])) {
            return ['error' => 'Только администратор приложения может создать реестр.', 'code' => 'FORBIDDEN'];
        }
        $result = b24_registry_ensure($ctx);
        $scanFolderId = b24_scan_ensure_folder($ctx);
        $tempScanFolderId = b24_scan_ensure_temp_folder($ctx, false, $scanFolderId);
        $result['scan_folder'] = $scanFolderId;
        $result['scan_temp_folder'] = $tempScanFolderId;
        return $result;
    });

    if ($result === null) {
        b24_json(['error' => 'Сессия приложения истекла. Переоткройте приложение.'], 401);
    }
    if (isset($result['code']) && $result['code'] === 'FORBIDDEN') {
        b24_json(['error' => $result['error']], 403);
    }
    if (empty($result['ok'])) {
        $errors = (array)($result['errors'] ?? []);
        b24_json(['error' => $errors ? implode('; ', $errors) : 'Не удалось создать реестр.'], 422);
    }

    b24_json([
        'success'   => true,
        'iblock_id' => (int)($result['iblock_id'] ?? 0),
        'created'   => !empty($result['created']),
        'url'       => (string)($result['url'] ?? ''),
    ]);
}
