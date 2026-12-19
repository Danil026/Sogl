<?php
/**
 * contracts.php — договоры, статусы, реестр в Битрикс24 и скан.
 *
 * Жизненный цикл договора:
 *
 *   discussion  «Обсуждение»   — задача создана, идёт обсуждение в задаче;
 *   on_review   «На проверке»  — инициатор нажал «Согласовано» и приложил скан;
 *   approved    «Согласовано»  — проверяющий нажал «Всё верно», задача закрыта;
 *   rejected    «Возвращено»   — проверяющий вернул договор на доработку.
 *
 * Строка реестра создаётся в универсальном списке Битрикс24 при запуске
 * согласования и обновляется при каждой смене статуса (если реестр настроен).
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/* ==================================================================
 * Статусы
 * ================================================================== */

function b24_status_label(string $status): string
{
    $map = [
        'discussion' => 'Обсуждение',
        'on_review'  => 'На проверке',
        'awaiting_signature' => 'Ожидает подписания',
        'approved'   => 'Согласовано',
        'rejected'   => 'Возвращено',
        'archived'   => 'Архив',
    ];
    return $map[$status] ?? $status;
}

function b24_status_class(string $status): string
{
    $map = [
        'discussion' => 'wait',
        'on_review'  => 'review',
        'awaiting_signature' => 'wait',
        'approved'   => 'ok',
        'rejected'   => 'bad',
        'archived'   => 'wait',
    ];
    return $map[$status] ?? 'wait';
}

/* ==================================================================
 * Проверяющие и стадии
 * ================================================================== */

/**
 * Приводит входные данные проверяющих к списку [id, stage].
 * Общая логика — b24_normalize_approvers() в b24.php.
 */
function b24_contract_normalize_approvers($raw): array
{
    return b24_normalize_approvers($raw);
}

/**
 * Проверяющие договора с именами и стадиями.
 */
function b24_contract_approvers(array $contract): array
{
    $list = [];

    if (isset($contract['approvers']) && is_array($contract['approvers'])) {
        foreach ($contract['approvers'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int)($row['id'] ?? 0);
            $stage = (int)($row['stage'] ?? 1);
            if ($id <= 0) {
                continue;
            }
            if ($stage < 1 || $stage > 3) {
                $stage = 1;
            }
            $list[$id] = [
                'id'    => $id,
                'stage' => $stage,
                'name'  => (string)($row['name'] ?? ('Сотрудник №' . $id)),
            ];
        }
    }

    if (!$list && (int)($contract['approver_id'] ?? 0) > 0) {
        $id = (int)$contract['approver_id'];
        $list[$id] = [
            'id'    => $id,
            'stage' => 1,
            'name'  => (string)($contract['approver_name'] ?? ('Сотрудник №' . $id)),
        ];
    }

    $list = array_values($list);
    usort($list, static function (array $a, array $b): int {
        return $a['stage'] <=> $b['stage'] ?: $a['id'] <=> $b['id'];
    });

    return $list;
}

/**
 * @return int[] уникальные стадии по возрастанию
 */
function b24_contract_next_number(): int
{
    $max = 0;
    foreach (b24_contracts_all() as $contract) {
        $number = (int)($contract['number'] ?? 0);
        if ($number > $max) {
            $max = $number;
        }
    }
    return $max + 1;
}

function b24_contract_stages(array $contract): array
{
    $stages = [];
    foreach (b24_contract_approvers($contract) as $approver) {
        $stages[(int)$approver['stage']] = (int)$approver['stage'];
    }
    $stages = array_values($stages);
    sort($stages);
    return $stages;
}

function b24_contract_phase(array $contract): string
{
    $phase = (string)($contract['file_phase'] ?? '');
    if ($phase === 'version' || $phase === 'signed') {
        return $phase;
    }
    return '';
}

function b24_contract_version_allowed(string $fileName): bool
{
    $ext = strtolower((string)pathinfo($fileName, PATHINFO_EXTENSION));
    $allowed = array_map('strval', b24_parse_extensions(B24_VERSION_EXTENSIONS));
    return $ext !== '' && in_array($ext, $allowed, true);
}

function b24_contract_app_url(string $filter = 'mine-approval'): string
{
    $settings = b24_settings();
    $appUrl = trim((string)($settings['app_url'] ?? B24_APP_URL));
    if ($appUrl === '') {
        return '';
    }
    return $appUrl . (strpos($appUrl, '?') === false ? '?' : '&')
        . 'tab=contracts&filter=' . rawurlencode($filter);
}

function b24_contract_current_stage(array $contract): int
{
    $stages = b24_contract_stages($contract);
    if (!$stages) {
        return 0;
    }
    $current = (int)($contract['approval_stage'] ?? 0);
    if (in_array($current, $stages, true)) {
        return $current;
    }
    return (int)$stages[0];
}

function b24_contract_stage_user_ids(array $contract): array
{
    $stage = b24_contract_current_stage($contract);
    $ids = [];
    foreach (b24_contract_approvers($contract) as $approver) {
        if ((int)($approver['stage'] ?? 0) === $stage) {
            $ids[] = (int)($approver['id'] ?? 0);
        }
    }
    return array_values(array_unique(array_filter($ids)));
}

function b24_contract_task_url(array $contract): string
{
    $link = trim((string)($contract['task_link'] ?? ''));
    if ($link !== '') {
        return $link;
    }
    $path = trim((string)($contract['task_path'] ?? ''));
    if ($path !== '') {
        $domain = b24_ctx_domain([]);
        if ($domain !== '') {
            return 'https://' . $domain . $path;
        }
    }
    return '';
}

function b24_crm_company_url(int $companyId): string
{
    if ($companyId <= 0) {
        return '';
    }
    $portal = b24_portal();
    $endpoint = is_array($portal) ? (string)($portal['client_endpoint'] ?? '') : '';
    $scheme = stripos($endpoint, 'http://') === 0 ? 'http' : 'https';
    $domain = b24_ctx_domain([]);
    if ($domain === '') {
        return '';
    }
    return $scheme . '://' . $domain . '/crm/company/details/' . $companyId . '/';
}

function b24_contract_notification_links(array $contract): string
{
    $settings = b24_settings();
    $appUrl = trim((string)($settings['app_url'] ?? B24_APP_URL));
    if ($appUrl !== '') {
        $appUrl .= (strpos($appUrl, '?') === false ? '?' : '&')
            . 'tab=contracts&filter=mine-approval';
    }
    $taskUrl = b24_contract_task_url($contract);
    $taskId = (int)($contract['task_id'] ?? 0);

    $appLine = $appUrl !== ''
        ? 'Подтвердить действие необходимо в [url=' . $appUrl . ']приложении[/url].'
        : 'Подтвердить действие необходимо в приложении.';
    $taskLine = ($taskUrl !== '' && $taskId > 0)
        ? 'В [url=' . $taskUrl . ']задаче №' . $taskId . '[/url] можно ознакомиться с историей согласований.'
        : 'В задаче можно ознакомиться с историей согласований.';

    return $appLine . "\n" . $taskLine;
}

function b24_contract_notify_scan(array &$ctx, array $contract): void
{
    $ids = b24_contract_stage_user_ids($contract);
    if (!$ids) {
        return;
    }
    $company = (string)($contract['company'] ?? '') ?: 'договор';
    $initiator = (string)($contract['initiator_name'] ?? 'Инициатор');
    $number = (int)($contract['number'] ?? 0);
    $phase = b24_contract_phase($contract);
    if ($phase === 'version') {
        $subject = $initiator . ' приложил версию на подписание договора «' . $company . '»';
    } elseif ($phase === 'signed') {
        $subject = $initiator . ' приложил подписанную версию договора «' . $company . '»';
    } else {
        $subject = $initiator . ' приложил скан договора «' . $company . '»';
    }
    $message = $subject
        . ($number > 0 ? ' (согласование №' . $number . ')' : '') . '.'
        . "\nТребуется проверка.\n\n"
        . b24_contract_notification_links($contract);
    foreach ($ids as $userId) {
        b24_notify_user($ctx, $userId, $message);
    }
}

function b24_contract_notify_rejected(array &$ctx, array $contract): void
{
    $initiatorId = (int)($contract['initiator_id'] ?? 0);
    if ($initiatorId <= 0) {
        return;
    }
    $company = (string)($contract['company'] ?? '') ?: 'договор';
    $number = (int)($contract['number'] ?? 0);
    $reason = trim((string)($contract['reject_reason'] ?? ''));
    $actor = trim((string)($ctx['user_name'] ?? ''));
    if ($actor === '') {
        $actor = 'Проверяющий';
    }
    $phase = b24_contract_phase($contract);
    if ($phase === 'version') {
        $object = 'версию на подписание договора';
    } elseif ($phase === 'signed') {
        $object = 'подписанную версию договора';
    } else {
        $object = 'договор';
    }
    $message = $actor . ' вернул ' . $object . ' «' . $company . '»'
        . ($number > 0 ? ' (согласование №' . $number . ')' : '')
        . ' на доработку.'
        . ($reason !== '' ? "\nПричина: " . $reason . '.' : '')
        . "\n\n"
        . b24_contract_notification_links($contract);
    b24_notify_user($ctx, $initiatorId, $message);
}

function b24_contract_notify_version_approved(array &$ctx, array $contract): void
{
    $initiatorId = (int)($contract['initiator_id'] ?? 0);
    if ($initiatorId <= 0) {
        return;
    }
    $company = (string)($contract['company'] ?? '') ?: 'договор';
    $number = (int)($contract['number'] ?? 0);
    $taskId = (int)($contract['task_id'] ?? 0);
    $taskUrl = b24_contract_task_url($contract);
    $appUrl = b24_contract_app_url('mine-active');
    $message = 'Версия договора «' . $company . '»'
        . ($number > 0 ? ' (согласование №' . $number . ')' : '')
        . ' согласована. Приложите подписанную версию'
        . ($appUrl !== '' ? ' в [url=' . $appUrl . ']приложении[/url]' : ' в приложении') . '.'
        . (($taskUrl !== '' && $taskId > 0)
            ? "\nВ [url=" . $taskUrl . ']задаче №' . $taskId . '[/url] можно ознакомиться с историей согласований.'
            : '');
    b24_notify_user($ctx, $initiatorId, $message);
}

function b24_contract_notify_closed(array &$ctx, array $contract): void
{
    $initiatorId = (int)($contract['initiator_id'] ?? 0);
    if ($initiatorId <= 0) {
        return;
    }
    $company = (string)($contract['company'] ?? '') ?: 'договор';
    $number = (int)($contract['number'] ?? 0);
    $taskId = (int)($contract['task_id'] ?? 0);
    $taskUrl = b24_contract_task_url($contract);
    $message = 'Договор «' . $company . '»'
        . ($number > 0 ? ' (согласование №' . $number . ')' : '')
        . ' согласован.'
        . ($taskId > 0 ? ' Задача №' . $taskId . ' закрыта.' : '')
        . "\n\n"
        . (($taskUrl !== '' && $taskId > 0)
            ? 'В [url=' . $taskUrl . ']задаче №' . $taskId . '[/url] можно ознакомиться с историей согласований.'
            : 'Историю согласований можно посмотреть в задаче.');
    b24_notify_user($ctx, $initiatorId, $message);
}

function b24_contract_approvers_text(array $contract): string
{
    $parts = [];
    foreach (b24_contract_approvers($contract) as $approver) {
        $parts[] = $approver['name'] . ' (стадия ' . (int)$approver['stage'] . ')';
    }
    return implode(', ', $parts);
}

/**
 * Кто может подтвердить договор на текущей стадии.
 */
function b24_contract_can_approve(array $contract, int $viewerId): bool
{
    if ((string)($contract['status'] ?? '') !== 'on_review') {
        return false;
    }
    $stage = b24_contract_current_stage($contract);
    if ($stage <= 0) {
        return false;
    }
    if (b24_can_approve_as_admin($viewerId)) {
        return true;
    }
    foreach (b24_contract_approvers($contract) as $approver) {
        if ((int)$approver['stage'] === $stage && (int)$approver['id'] === $viewerId) {
            return true;
        }
    }
    return false;
}

/* ==================================================================
 * Хранилище договоров
 * ================================================================== */

function b24_contracts_file(): string
{
    return b24_storage_dir('contracts') . '/contracts.json';
}

/**
 * Битрикс24 возвращает значения свойств списка как строку, массив
 * или объект {"id": "значение"}. Приводим к строке.
 */
function b24_registry_value($value): string
{
    if (is_scalar($value)) {
        return trim((string)$value);
    }
    if (is_array($value)) {
        $parts = [];
        foreach ($value as $item) {
            $part = b24_registry_value($item);
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        return implode(', ', array_values(array_unique($parts)));
    }
    return '';
}

/**
 * Договор из строки реестра. Все рабочие поля (стадии, история, срок)
 * лежат в служебном поле CONTRACT_JSON — реестр является единственным
 * хранилищем, локального contracts.json больше нет.
 */
function b24_contract_from_element(array $element): ?array
{
    $elementId = (int)($element['ID'] ?? 0);
    if ($elementId <= 0) {
        return null;
    }

    $fields = is_array($element['FIELDS'] ?? null) ? $element['FIELDS'] : $element;
    $contract = [];

    $jsonProperty = (string)(B24_REGISTRY_FIELDS['contract_json'] ?? '');
    if ($jsonProperty !== '' && isset($fields[$jsonProperty])) {
        $json = b24_registry_value($fields[$jsonProperty]);
        if ($json !== '') {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $contract = $decoded;
            }
        }
    }

    $read = static function (string $key) use ($fields): string {
        $property = (string)(B24_REGISTRY_FIELDS[$key] ?? '');
        if ($property === '') {
            return '';
        }
        return b24_registry_value($fields[$property] ?? '');
    };

    if (!$contract) {
        $statusMap = [
            'Обсуждение'  => 'discussion',
            'На проверке' => 'on_review',
            'Ожидает подписания' => 'awaiting_signature',
            'Согласовано' => 'approved',
            'Возвращено'  => 'rejected',
            'Архив'       => 'archived',
        ];
        $statusLabel = $read('status');
        $contract = [
            'id'            => (string)$elementId,
            'company'       => $read('company_text'),
            'company_id'    => 0,
            'document_type' => '',
            'status'        => $statusMap[$statusLabel] ?? 'discussion',
            'created_at'    => $read('created'),
            'scan_url'      => $read('scan'),
            'approvers'     => [],
            'approvals'     => [],
            'history'       => [],
        ];
        if (preg_match('~^CO_(\d+)$~', $read('company_crm'), $match)) {
            $contract['company_id'] = (int)$match[1];
        }
        $typeLabel = $read('document_type');
        if ($typeLabel !== '') {
            $typeKey = array_search($typeLabel, b24_document_types(), true);
            if ($typeKey !== false) {
                $contract['document_type'] = (string)$typeKey;
                $contract['document_type_label'] = $typeLabel;
            }
        }
        $taskLink = $read('task');
        if ($taskLink !== '') {
            $contract['task_link'] = $taskLink;
            if (preg_match('~/tasks/task/view/(\d+)/~', $taskLink, $match)) {
                $contract['task_id'] = (int)$match[1];
            }
        }
    }

    $contract['registry_element_id'] = $elementId;
    if (empty($contract['id'])) {
        $contract['id'] = (string)$elementId;
    }

    // Компания берётся из отдельных колонок реестра, а не только из JSON.
    $registryCompany = $read('company_text');
    if ($registryCompany !== '') {
        $contract['company'] = $registryCompany;
    }
    $registryCompanyId = b24_registry_crm_id($read('company_crm'));
    if ($registryCompanyId > 0) {
        $contract['company_id'] = $registryCompanyId;
    }

    return $contract;
}

/**
 * Однократный перенос старого локального файла в реестр.
 */
function b24_contracts_migrate_local(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $file = b24_contracts_file();
    if (!is_file($file) || !b24_registry_enabled()) {
        return;
    }

    $data = b24_read_json($file);
    $items = is_array($data['items'] ?? null) ? $data['items'] : [];
    if (!$items) {
        @unlink($file);
        return;
    }

    $ctx = [];
    $failed = 0;
    foreach ($items as $contract) {
        if (!is_array($contract) || (int)($contract['registry_element_id'] ?? 0) > 0) {
            continue;
        }
        $added = b24_registry_add($ctx, $contract);
        if ((int)($added['id'] ?? 0) > 0) {
            $contract['registry_element_id'] = (int)$added['id'];
            b24_registry_update($ctx, $contract);
        } else {
            $failed++;
        }
    }

    if ($failed === 0) {
        @rename($file, $file . '.migrated');
    }
}

/**
 * @return array<string, array>
 */
function b24_contracts_all(): array
{
    if (!b24_registry_enabled()) {
        return [];
    }

    b24_contracts_migrate_local();

    $ctx = [];
    $elements = b24_registry_fetch($ctx);
    if ($elements === null) {
        return [];
    }

    $items = [];
    foreach ($elements as $element) {
        $contract = b24_contract_from_element($element);
        if ($contract !== null) {
            $items[(string)$contract['id']] = $contract;
        }
    }
    return $items;
}

function b24_contract_get(string $id): ?array
{
    $items = b24_contracts_all();
    $contract = $items[$id] ?? null;
    return is_array($contract) ? $contract : null;
}

function b24_contract_save(array $contract): bool
{
    // Всё уже сохранено в реестре (b24_registry_add/update).
    return true;
}

/* ==================================================================
 * Реестр в универсальном списке Битрикс24
 * ================================================================== */

function b24_registry_enabled(): bool
{
    return (int)B24_REGISTRY_IBLOCK_ID > 0;
}

function b24_registry_url(string $domain, int $protocol = 1): string
{
    if ((string)B24_REGISTRY_URL !== '') {
        return (string)B24_REGISTRY_URL;
    }
    if ((string)B24_REGISTRY_URL_TEMPLATE !== '' && $domain !== '') {
        return str_replace(
            ['{domain}', '{id}'],
            [$domain, (string)(int)B24_REGISTRY_IBLOCK_ID],
            (string)B24_REGISTRY_URL_TEMPLATE
        );
    }
    return '';
}

/**
 * Значения полей элемента списка по данным договора.
 */
function b24_registry_crm_id($value): int
{
    $text = b24_registry_value($value);
    if (preg_match('~CO_(\d+)~i', $text, $match)) {
        return (int)$match[1];
    }
    if (preg_match('~(?:^|[,\s])(\d+)(?:$|[,\s])~', $text, $match)) {
        return (int)$match[1];
    }
    return 0;
}

function b24_registry_crm_value(int $companyId, string $mode = '')
{
    $mode = $mode !== '' ? $mode : (string)B24_REGISTRY_CRM_MODE;
    if ($mode === 'id') {
        return (string)$companyId;
    }
    if ($mode === 'prefix_array') {
        return ['CO_' . $companyId];
    }
    if ($mode === 'id_array') {
        return [(string)$companyId];
    }
    return 'CO_' . $companyId;
}

function b24_registry_write_crm_mode(string $mode): void
{
    $mode = in_array($mode, ['prefix', 'id', 'prefix_array', 'id_array'], true) ? $mode : 'prefix';
    $content = "<?php\n"
        . "// Создано автоматически: подходящий формат «Компания CRM».\n"
        . "if (!defined('B24_REGISTRY_CRM_MODE')) {\n"
        . "    define('B24_REGISTRY_CRM_MODE', " . var_export($mode, true) . ");\n"
        . "}\n";
    @file_put_contents(b24_storage_dir() . '/config.crm.php', $content, LOCK_EX);
}

function b24_registry_payload(array $contract): array
{
    $fields = [];
    $fields['NAME'] = 'Договор — ' . ((string)($contract['company'] ?? '') !== '' ? (string)$contract['company'] : 'без компании');

    $map = (array)B24_REGISTRY_FIELDS;
    $formats = (array)B24_REGISTRY_FIELD_FORMAT;

    foreach ($map as $key => $field) {
        if ($key === 'name' || (string)$field === '') {
            continue;
        }

        $format = (string)($formats[$key] ?? 'text');

        switch ($key) {
            case 'company_crm':
                $companyId = (int)($contract['company_id'] ?? 0);
                $value = ($companyId > 0 && strtolower(trim((string)B24_COMPANY_SOURCE)) === 'crm')
                    ? b24_registry_crm_value($companyId)
                    : '';
                break;

            case 'company_text':
            case 'company':
                $value = (string)($contract['company'] ?? '');
                break;

            case 'document_type':
                $value = (string)($contract['document_type_label'] ?? '');
                break;

            case 'number':
                $value = (int)($contract['number'] ?? 0) > 0 ? (string)(int)$contract['number'] : '';
                break;

            case 'contract_json':
                $value = json_encode($contract, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($value)) {
                    $value = '';
                }
                break;

            case 'initiator':
                $value = (int)($contract['initiator_id'] ?? 0);
                break;

            case 'responsible':
                $value = (int)($contract['responsible_id'] ?? 0);
                break;

            case 'auditors':
                $value = implode(', ', array_map('strval', (array)($contract['auditor_names'] ?? [])));
                break;

            case 'created':
                $timestamp = strtotime((string)($contract['created_at'] ?? ''));
                $value = $timestamp ? date('Y-m-d H:i:s', $timestamp) : date('Y-m-d H:i:s');
                break;

            case 'status':
                $value = b24_status_label((string)($contract['status'] ?? 'discussion'));
                break;

            case 'task':
                $value = (string)($contract['task_link'] ?? '');
                break;

            case 'approver':
                $value = b24_contract_approvers_text($contract);
                break;

            case 'scan':
                if ($format === 'disk') {
                    $value = (int)($contract['scan_file_id'] ?? 0) > 0
                        ? 'n' . (int)$contract['scan_file_id']
                        : '';
                } else {
                    $value = (string)($contract['scan_url'] ?? '');
                }
                break;

            case 'scan_final':
                $value = ((string)($contract['status'] ?? '') === 'approved'
                    && (int)($contract['final_file_id'] ?? 0) > 0)
                    ? 'n' . (int)$contract['final_file_id']
                    : '';
                break;

            case 'contract_file':
                $versionFileId = (int)($contract['version_file_id'] ?? 0);
                if ($versionFileId > 0) {
                    $value = 'n' . $versionFileId;
                } elseif ((string)($contract['status'] ?? '') === 'approved'
                    && (int)($contract['final_file_id'] ?? 0) > 0) {
                    $value = 'n' . (int)$contract['final_file_id'];
                } else {
                    $value = '';
                }
                break;

            case 'draft_files':
                $ids = array_merge(
                    (array)($contract['draft_file_ids'] ?? []),
                    (int)($contract['final_file_id'] ?? 0) > 0 ? [(int)$contract['final_file_id']] : []
                );
                $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
                $value = array_map(static function (int $id): string {
                    return 'n' . $id;
                }, $ids);
                break;

            default:
                $value = (string)($contract[$key] ?? '');
                break;
        }

        if ($value === '' || $value === 0 || $value === []) {
            continue;
        }

        if ($format === 'disk_files' && is_array($value)) {
            $fields[(string)$field] = array_values(array_map('strval', $value));
        } elseif ($format === 'users' && is_array($value)) {
            $fields[(string)$field] = array_map('strval', $value);
        } else {
            $fields[(string)$field] = (string)$value;
        }
    }

    return $fields;
}

/**
 * Вызов метода реестра. Если есть сервисный токен (получен при установке),
 * используем его — тогда сотрудникам не нужен доступ к списку.
 */
function b24_registry_call(array &$ctx, string $method, array $params): array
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
 * Забирает элементы реестра. null — если реестр недоступен (не трогаем
 * локальные записи, чтобы случайная ошибка не удалила договоры).
 *
 * @return array<int,array>|null
 */
function b24_registry_fetch(array &$ctx): ?array
{
    if (!b24_registry_enabled()) {
        return null;
    }

    $byId = [];
    $start = 0;
    $guard = 0;

    do {
        $params = [
            'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
            'IBLOCK_ID'      => (int)B24_REGISTRY_IBLOCK_ID,
        ];
        if ($start > 0) {
            $params['start'] = $start;
        }

        $res = b24_registry_call($ctx, 'lists.element.get', $params);
        if (isset($res['error'])) {
            b24_log('lists.element.get: ошибка', [
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
            return null;
        }

        $result = $res['result'] ?? null;
        if (is_array($result) && isset($result['elements']) && is_array($result['elements'])) {
            $result = $result['elements'];
        }
        if (!is_array($result)) {
            return $byId ?: null;
        }

        foreach ($result as $element) {
            if (!is_array($element)) {
                continue;
            }
            $elementId = (int)($element['ID'] ?? 0);
            if ($elementId > 0) {
                $byId[$elementId] = $element;
            }
        }

        $next = $res['next'] ?? null;
        $start = is_numeric($next) ? (int)$next : 0;
        $guard++;
    } while ($start > 0 && $guard < 100);

    b24_log('registry: прочитано строк', [
        'count'  => count($byId),
        'iblock' => (int)B24_REGISTRY_IBLOCK_ID,
    ]);

    return $byId;
}

/**
 * Что изменилось в строке реестра по сравнению с локальным договором.
 */
function b24_registry_patch_from_element(array $contract, array $element): array
{
    $fields = is_array($element['FIELDS'] ?? null) ? $element['FIELDS'] : $element;
    $read = static function (string $key) use ($fields): string {
        $property = (string)(B24_REGISTRY_FIELDS[$key] ?? '');
        if ($property === '') {
            return '';
        }
        return b24_registry_value($fields[$property] ?? '');
    };

    $patch = [];

    $companyText = $read('company_text');
    if ($companyText !== '' && $companyText !== (string)($contract['company'] ?? '')) {
        $patch['company'] = $companyText;
    }

    $companyCrm = $read('company_crm');
    $companyCrmId = b24_registry_crm_id($companyCrm);
    if ($companyCrmId > 0) {
        $patch['company_id'] = $companyCrmId;
    }

    $typeLabel = $read('document_type');
    if ($typeLabel !== '') {
        $typeKey = array_search($typeLabel, b24_document_types(), true);
        if ($typeKey !== false) {
            $patch['document_type'] = (string)$typeKey;
            $patch['document_type_label'] = $typeLabel;
        }
    }

    $statusMap = [
        'Обсуждение'  => 'discussion',
        'На проверке' => 'on_review',
        'Ожидает подписания' => 'awaiting_signature',
        'Согласовано' => 'approved',
        'Возвращено'  => 'rejected',
        'Архив'       => 'archived',
    ];
    $statusLabel = $read('status');
    if (isset($statusMap[$statusLabel]) && $statusMap[$statusLabel] !== (string)($contract['status'] ?? '')) {
        $patch['status'] = $statusMap[$statusLabel];
    }

    $taskLink = $read('task');
    if ($taskLink !== '') {
        if (preg_match('~/tasks/task/view/(\d+)/~', $taskLink, $match)) {
            $patch['task_id'] = (int)$match[1];
        }
        $patch['task_link'] = $taskLink;
        $taskPath = parse_url($taskLink, PHP_URL_PATH);
        if (is_string($taskPath) && $taskPath !== '') {
            $patch['task_path'] = $taskPath;
        }
    }

    $scanUrl = $read('scan');
    if ($scanUrl !== '') {
        $patch['scan_url'] = $scanUrl;
    }

    return $patch;
}

/**
 * Синхронизация с реестром: реестр — источник истины.
 * Если строку удалили в Битрикс24, локальная запись удаляется,
 * задача при этом не трогается.
 */
function b24_contracts_sync_registry(array &$ctx): void
{
    // Реестр — единственное хранилище, синхронизировать больше нечего.
}

function b24_registry_add(array &$ctx, array $contract): array
{
    if (!b24_registry_enabled()) {
        b24_log('registry: отключён', ['iblock' => 0]);
        return ['id' => 0, 'error' => 'реестр отключён (B24_REGISTRY_IBLOCK_ID = 0)'];
    }

    $payload = b24_registry_payload($contract);
    $companyId = (int)($contract['company_id'] ?? 0);
    b24_log('registry: добавляю строку', [
        'version'      => (string)B24_APP_VERSION,
        'iblock'       => (int)B24_REGISTRY_IBLOCK_ID,
        'company'      => (string)($contract['company'] ?? ''),
        'company_id'   => (int)($contract['company_id'] ?? 0),
        'source'       => (string)B24_COMPANY_SOURCE,
        'company_crm'  => $payload['company_crm'] ?? '—',
        'fields'       => array_keys($payload),
    ]);

    $params = [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_ID'      => (int)B24_REGISTRY_IBLOCK_ID,
        'ELEMENT_CODE'   => 'contract_' . substr((string)$contract['id'], 0, 40),
        'FIELDS'         => $payload,
    ];
    $res = b24_registry_call($ctx, 'lists.element.add', $params);

    // Разные порталы ждут «Компания CRM» либо с префиксом CO_, либо числом.
    if (isset($res['error']) && (string)$res['error'] === 'ERROR_ELEMENT_FIELD_VALUE'
        && $companyId > 0 && (string)($params['FIELDS']['company_crm'] ?? '') !== '') {
        $desc = (string)($res['error_description'] ?? '');
        if (stripos($desc, 'Компания CRM') !== false || stripos($desc, 'company_crm') !== false) {
            $currentMode = (string)B24_REGISTRY_CRM_MODE !== '' ? (string)B24_REGISTRY_CRM_MODE : 'prefix';
            foreach (['prefix', 'id', 'prefix_array', 'id_array'] as $mode) {
                if ($mode === $currentMode) {
                    continue;
                }
                $params['FIELDS']['company_crm'] = b24_registry_crm_value($companyId, $mode);
                $try = b24_registry_call($ctx, 'lists.element.add', $params);
                if (!isset($try['error'])) {
                    $res = $try;
                    b24_registry_write_crm_mode($mode);
                    b24_log('registry: формат «Компания CRM»', ['mode' => $mode]);
                    break;
                }
            }
        }
    }

    if (isset($res['error'])) {
        $errorDesc = b24_clean($res['error_description'] ?? '');
        b24_log('lists.element.add: ошибка', [
            'error'       => (string)$res['error'],
            'desc'        => $errorDesc,
            'iblock'      => (int)B24_REGISTRY_IBLOCK_ID,
            'company_id'  => $companyId,
            'source'      => (string)B24_COMPANY_SOURCE,
            'company_crm' => $params['FIELDS']['company_crm'] ?? '—',
            'fields'      => array_keys($payload),
        ]);

        if (stripos($errorDesc, 'Компания CRM') !== false
            && !isset($params['FIELDS']['company_crm'])) {
            return ['id' => 0, 'error' => 'Поле «Компания CRM» обязательно в списке, '
                . 'но компания введена без привязки к CRM. Снимите у поля «Компания CRM» '
                . 'галочку «Обязательное» или выберите компанию из CRM.'];
        }

        return ['id' => 0, 'error' => b24_error_hint($res)];
    }

    $elementId = (int)($res['result'] ?? 0);
    if ($elementId <= 0) {
        b24_log('lists.element.add: пустой ID', ['result' => $res['result'] ?? null]);
        return ['id' => 0, 'error' => 'список не вернул ID элемента'];
    }

    b24_log('registry: строка добавлена', [
        'element' => $elementId,
        'iblock'  => (int)B24_REGISTRY_IBLOCK_ID,
        'company' => (string)($contract['company'] ?? ''),
    ]);
    return ['id' => $elementId, 'error' => ''];
}

function b24_registry_update(array &$ctx, array $contract): void
{
    $elementId = (int)($contract['registry_element_id'] ?? 0);
    if (!b24_registry_enabled() || $elementId <= 0) {
        return;
    }

    $payload = b24_registry_payload($contract);
    $companyId = (int)($contract['company_id'] ?? 0);
    $params = [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_ID'      => (int)B24_REGISTRY_IBLOCK_ID,
        'ELEMENT_ID'     => $elementId,
        'FIELDS'         => $payload,
    ];
    $res = b24_registry_call($ctx, 'lists.element.update', $params);

    if (isset($res['error']) && (string)$res['error'] === 'ERROR_ELEMENT_FIELD_VALUE'
        && $companyId > 0 && (string)($params['FIELDS']['company_crm'] ?? '') !== '') {
        $desc = (string)($res['error_description'] ?? '');
        if (stripos($desc, 'Компания CRM') !== false || stripos($desc, 'company_crm') !== false) {
            $currentMode = (string)B24_REGISTRY_CRM_MODE !== '' ? (string)B24_REGISTRY_CRM_MODE : 'prefix';
            foreach (['prefix', 'id', 'prefix_array', 'id_array'] as $mode) {
                if ($mode === $currentMode) {
                    continue;
                }
                $params['FIELDS']['company_crm'] = b24_registry_crm_value($companyId, $mode);
                $try = b24_registry_call($ctx, 'lists.element.update', $params);
                if (!isset($try['error'])) {
                    $res = $try;
                    b24_registry_write_crm_mode($mode);
                    b24_log('registry: формат «Компания CRM»', ['mode' => $mode]);
                    break;
                }
            }
        }
    }

    if (isset($res['error'])) {
        b24_log('lists.element.update: ошибка', [
            'error'       => (string)$res['error'],
            'desc'        => b24_clean($res['error_description'] ?? ''),
            'element'     => $elementId,
            'company_crm' => $params['FIELDS']['company_crm'] ?? '',
        ]);
    } else {
        b24_log('registry: строка обновлена', [
            'element' => $elementId,
            'status'  => (string)($contract['status'] ?? ''),
        ]);
    }
}

function b24_registry_delete(array &$ctx, int $elementId): void
{
    if (!b24_registry_enabled() || $elementId <= 0) {
        return;
    }
    $res = b24_registry_call($ctx, 'lists.element.delete', [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_ID'      => (int)B24_REGISTRY_IBLOCK_ID,
        'ELEMENT_ID'     => $elementId,
    ]);
    if (isset($res['error'])) {
        b24_log('lists.element.delete: ошибка', [
            'error'   => (string)$res['error'],
            'desc'    => b24_clean($res['error_description'] ?? ''),
            'element' => $elementId,
        ]);
    } else {
        b24_log('registry: строка удалена', ['element' => $elementId]);
    }
}

/* ==================================================================
 * Создание договора
 * ================================================================== */

/**
 * @param array $input company, no_company, company_id, executors, auditors, deadline, deadline_iso
 *
 * @return array{contract?:array, error?:string}
 */
function b24_contract_create(array &$ctx, array $input, array $usersById, array $draftFiles = []): array
{
    $company = trim((string)($input['company'] ?? ''));
    $companyId = (int)($input['company_id'] ?? 0);
    $noCompany = false;
    $documentType = trim((string)($input['document_type'] ?? ''));
    $hasExecutorField = array_key_exists('executor', $input);
    $executorId = $hasExecutorField ? (int)($input['executor'] ?? 0) : 0;
    $accomplices = b24_ids($input['accomplices'] ?? []);
    if (!$hasExecutorField) {
        $executorsLegacy = b24_ids($input['executors'] ?? []);
        if ($executorsLegacy) {
            $executorId = (int)array_shift($executorsLegacy);
            if (!$accomplices) {
                $accomplices = $executorsLegacy;
            }
        }
    }
    $auditors = b24_ids($input['auditors'] ?? []);
    $deadline = trim((string)($input['deadline'] ?? ''));
    $deadlineTime = trim((string)($input['deadline_time'] ?? '16:50'));
    $deadlineIso = trim((string)($input['deadline_iso'] ?? ''));

    if (!preg_match('~^\d{2}:\d{2}$~', $deadlineTime)) {
        $deadlineTime = '16:50';
    }
    $userDescription = trim((string)($input['description'] ?? ''));
    $allowChangeDeadline = array_key_exists('allow_change_deadline', $input)
        ? !empty($input['allow_change_deadline'])
        : true;
    $urgent = !empty($input['urgent']);

    if (function_exists('mb_substr')) {
        $userDescription = mb_substr($userDescription, 0, 5000);
    } else {
        $userDescription = substr($userDescription, 0, 5000);
    }

    if ($company === '') {
        return ['error' => 'Укажите название компании.'];
    }

    $documentTypes = b24_document_types();
    if ($documentType === '' || !isset($documentTypes[$documentType])) {
        return ['error' => 'Выберите тип документа.'];
    }
    $documentTypeLabel = (string)$documentTypes[$documentType];

    if ($executorId <= 0) {
        return ['error' => 'Выберите исполнителя.'];
    }
    $accomplices = array_values(array_diff($accomplices, [$executorId]));
    if (!b24_registry_enabled()) {
        return ['error' => 'Реестр договоров не настроен (B24_REGISTRY_IBLOCK_ID = 0). Создайте список в настройках.'];
    }
    if ($deadline === '') {
        return ['error' => 'Укажите крайний срок.'];
    }
    if (!preg_match('~^\d{4}-\d{2}-\d{2}$~', $deadline)) {
        return ['error' => 'Крайний срок указан в неверном формате.'];
    }

    $draftFiles = array_values(array_filter($draftFiles, static function ($file): bool {
        return is_array($file) && (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    }));
    if (!empty($input['no_draft_files'])) {
        $draftFiles = [];
    } elseif (!$draftFiles) {
        return ['error' => 'Приложите черновик договора или отметьте «Нет файла для вложения».'];
    }
    $draftSettings = b24_settings();
    $draftMaxFiles = (int)($draftSettings['draft_max_files'] ?? B24_DRAFT_MAX_FILES);
    $draftMaxMb = (int)($draftSettings['draft_max_mb'] ?? B24_DRAFT_MAX_MB);
    $draftAllowed = b24_parse_extensions($draftSettings['draft_extensions'] ?? B24_DRAFT_EXTENSIONS);

    if (count($draftFiles) > $draftMaxFiles) {
        return ['error' => 'Можно приложить не больше ' . $draftMaxFiles . ' файлов черновика.'];
    }
    foreach ($draftFiles as $draftFile) {
        $draftName = (string)($draftFile['name'] ?? '');
        if (!b24_draft_allowed($draftName, $draftAllowed)) {
            return ['error' => 'Формат файла «' . $draftName . '» не разрешён. '
                . 'Можно прикладывать документы и ZIP.'];
        }
        if ((int)($draftFile['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            return ['error' => 'Файл «' . $draftName . '» не загрузился.'];
        }
        if ((int)($draftFile['size'] ?? 0) <= 0) {
            return ['error' => 'Файл «' . $draftName . '» пустой.'];
        }
        if ((int)$draftFile['size'] > $draftMaxMb * 1024 * 1024) {
            return ['error' => 'Файл «' . $draftName . '» больше ' . $draftMaxMb . ' МБ.'];
        }
    }

    $initiatorId = (int)$ctx['user_id'];
    $responsibleId = $executorId;

    // Проверяющие со стадиями. Если не переданы — берём проверяющего
    // по умолчанию (из настроек/конфига) на стадию 1.
    $approvers = b24_contract_normalize_approvers($input['approvers'] ?? []);
    if (!$approvers) {
        $approvers = b24_approvers_for($initiatorId);
    }
    if (!$approvers) {
        return ['error' => 'Выберите проверяющего.'];
    }

    // Уволенных сотрудников нельзя ставить ни исполнителем, ни наблюдателем,
    // ни проверяющим: иначе Битрикс24 отклонит создание задачи.
    $isActive = static function (int $id) use ($usersById): bool {
        return $id > 0 && isset($usersById[$id]);
    };
    foreach (array_merge([$executorId], $accomplices) as $executorIdItem) {
        if (!$isActive((int)$executorIdItem)) {
            return ['error' => 'Сотрудник №' . (int)$executorIdItem . ' уволен или недоступен. Выберите другого исполнителя.'];
        }
    }
    $auditors = array_values(array_filter($auditors, $isActive));
    $accomplices = array_values(array_filter($accomplices, $isActive));
    $approvers = array_values(array_filter($approvers, static function (array $approver) use ($isActive): bool {
        return $isActive((int)$approver['id']);
    }));
    if (!$approvers) {
        return ['error' => 'Все проверяющие уволены или недоступны. Назначьте активного проверяющего в настройках.'];
    }

    if (!preg_match('~^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$~', $deadlineIso)) {
        $timestamp = $deadline !== '' ? strtotime($deadline . ' ' . $deadlineTime) : false;
        $deadlineIso = $timestamp ? date('c', $timestamp) : '';
    }

    $titleCompany = $noCompany ? 'без компании' : $company;
    $contractNumber = b24_contract_next_number();
    $customTitle = trim((string)($input['task_title'] ?? ''));
    if ($customTitle !== '') {
        $title = $customTitle;
    } else {
        $title = strtr((string)B24_TASK_TITLE_TEMPLATE, [
            '{number}'    => (string)$contractNumber,
            '{type}'      => $documentTypeLabel,
            '{company}'   => $titleCompany,
            '{initiator}' => (string)$ctx['user_name'],
            '{date}'      => date('d.m.Y'),
        ]);
    }
    $title = trim((string)preg_replace('~\s+~u', ' ', $title));
    if ($title === '') {
        $title = $documentTypeLabel . ' — ' . $titleCompany;
    }
    if (function_exists('mb_substr')) {
        $title = mb_substr($title, 0, 255);
    } else {
        $title = substr($title, 0, 255);
    }

    $nameOf = static function (int $id) use ($usersById): string {
        if (isset($usersById[$id])) {
            return b24_user_name($usersById[$id]);
        }
        return 'Сотрудник №' . $id;
    };

    $responsibleName = $nameOf($responsibleId);
    $accompliceNames = array_map($nameOf, $accomplices);
    $auditorNames = array_map($nameOf, $auditors);

    foreach ($approvers as $index => $approver) {
        $approvers[$index]['name'] = $nameOf((int)$approver['id']);
    }
    $approverIds = array_map(static function (array $approver): int {
        return (int)$approver['id'];
    }, $approvers);
    $approverNames = array_map(static function (array $approver): string {
        return (string)$approver['name'];
    }, $approvers);

    if ($userDescription === '' && !empty($draftSettings['description_template_enabled'])) {
        $templateVars = [
            'инициатор' => (string)($ctx['user_name'] ?? ''),
            'initiator' => (string)($ctx['user_name'] ?? ''),
            'компания' => $company,
            'company' => $company,
            'типдокумента' => $documentTypeLabel,
            'тип' => $documentTypeLabel,
            'type' => $documentTypeLabel,
            'крайнийсрок' => $deadline,
            'deadline' => $deadline,
            'исполнитель' => $responsibleName,
            'responsible' => $responsibleName,
            'проверяющие' => implode(', ', $approverNames),
            'approvers' => implode(', ', $approverNames),
            'наблюдатели' => implode(', ', $auditorNames),
            'auditors' => implode(', ', $auditorNames),
            'дата' => date('d.m.Y'),
            'date' => date('d.m.Y'),
        ];
        $userDescription = b24_render_description_template(
            (string)($draftSettings['description_template'] ?? B24_DESCRIPTION_TEMPLATE_DEFAULT),
            $templateVars
        );
    }
    if ($userDescription === '') {
        return ['error' => 'Заполните описание задачи.'];
    }

    $stages = [];
    foreach ($approvers as $approver) {
        $stages[(int)$approver['stage']] = (int)$approver['stage'];
    }
    $stages = array_values($stages);
    sort($stages);
    $firstStage = $stages ? (int)$stages[0] : 1;
    $approverText = b24_contract_approvers_text(['approvers' => $approvers]);

    $description = '';
    if ($userDescription !== '') {
        $description .= $userDescription . "\n\n";
    }
    $description .= 'Компания: ' . $titleCompany . "\n"
        . 'Тип документа: ' . $documentTypeLabel . "\n"
        . 'Инициатор: ' . (string)$ctx['user_name'] . "\n";
    $description .= "\nПорядок согласования: Согласовать договор в задаче, затем инициатор "
        . 'в приложении прикладывает скан и нажимает «Согласовать», проверяющий подтверждает, '
        . 'и после этого задача закрывается.';

    // Проверяющий должен видеть задачу. По настройке добавляем его
    // наблюдателем (AUDITORS) — этого достаточно, чтобы открыть задачу.
    $approversAsAuditors = (bool)(b24_settings()['approvers_as_auditors'] ?? true);
    $taskAccomplices = array_values(array_unique(array_merge(
        $accomplices,
        $approversAsAuditors ? [] : $approverIds
    )));
    $taskAccomplices = array_values(array_diff($taskAccomplices, [$responsibleId, $initiatorId]));

    $taskAuditors = $auditors;
    if ($approversAsAuditors) {
        $taskAuditors = array_merge($taskAuditors, $approverIds);
    }
    $taskAuditors = array_values(array_unique(array_diff(
        $taskAuditors,
        [$responsibleId, $initiatorId],
        $taskAccomplices
    )));

    $fields = [
        'TITLE'                 => $title,
        'DESCRIPTION'           => $description,
        'RESPONSIBLE_ID'        => $responsibleId,
        'ALLOW_CHANGE_DEADLINE' => $allowChangeDeadline ? 'Y' : 'N',
        'PRIORITY'              => $urgent ? '2' : '1',
    ];
    if ($taskAccomplices) {
        $fields['ACCOMPLICES'] = $taskAccomplices;
    }
    if ($taskAuditors) {
        $fields['AUDITORS'] = $taskAuditors;
    }
    if ((string)B24_TASK_TAG !== '') {
        $fields['TAGS'] = [(string)B24_TASK_TAG];
    }
    if ($deadlineIso !== '') {
        $fields['DEADLINE'] = $deadlineIso;
    }

    $contract = [
        'id'                  => bin2hex(random_bytes(6)),
        'number'              => $contractNumber,
        'task_id'             => 0,
        'title'               => $title,
        'task_path'           => '',
        'task_link'           => '',
        'company'             => $noCompany ? '' : $company,
        'company_id'          => $companyId,
        'document_type'       => $documentType,
        'document_type_label' => $documentTypeLabel,
        'no_company'          => $noCompany,
        'description'         => $userDescription,
        'allow_change_deadline' => $allowChangeDeadline,
        'urgent'              => $urgent,
        'priority'            => $urgent ? 2 : 1,
        'initiator_id'        => $initiatorId,
        'initiator_name'      => (string)$ctx['user_name'],
        'responsible_id'      => $responsibleId,
        'responsible_name'    => $responsibleName,
        'accomplice_ids'      => $accomplices,
        'accomplice_names'    => $accompliceNames,
        'auditor_ids'         => $auditors,
        'auditor_names'       => $auditorNames,
        'approvers'           => $approvers,
        'approver_ids'        => $approverIds,
        'approver_names'      => $approverNames,
        'approval_stage'      => $firstStage,
        'approvals'           => [],
        'approver_id'         => $approverIds ? (int)$approverIds[0] : 0,
        'approver_name'       => $approverText,
        'deadline'            => $deadline,
        'deadline_time'       => $deadlineTime,
        'status'              => 'discussion',
        'created_at'          => date('c'),
        'updated_at'          => date('c'),
        'scan_file_id'        => 0,
        'scan_url'            => '',
        'scan_name'           => '',
        'scan_at'             => '',
        'draft_file_ids'      => [],
        'draft_file_names'    => [],
        'final_file_id'       => 0,
        'approved_at'         => '',
        'approved_by'         => 0,
        'reject_reason'       => '',
        'registry_element_id' => 0,
        'history'             => [
            ['at' => date('c'), 'by' => $initiatorId, 'action' => 'created', 'note' => ''],
        ],
    ];

    $registryResult = b24_registry_add($ctx, $contract);
    $elementId = (int)($registryResult['id'] ?? 0);

    if ($elementId <= 0) {
        b24_log('contract: реестр не записан, задача не создавалась', [
            'error' => (string)($registryResult['error'] ?? ''),
        ]);
        return ['error' => 'Не удалось записать договор в реестр: '
            . (string)($registryResult['error'] ?? 'неизвестная ошибка')
            . '. Задача не создавалась, подробности в storage/logs/app.log.'];
    }

    $contract['registry_element_id'] = $elementId;

    $taskResult = b24_call($ctx, 'tasks.task.add', ['fields' => $fields]);
    if (isset($taskResult['error'])) {
        b24_log('tasks.task.add: ошибка', [
            'error'       => (string)$taskResult['error'],
            'desc'        => b24_clean($taskResult['error_description'] ?? ''),
            'initiator'   => $initiatorId,
            'responsible' => $responsibleId,
            'accomplices' => $taskAccomplices,
            'auditors'    => $taskAuditors,
        ]);
        // Строка уже создана — убираем, чтобы не было записи без задачи.
        b24_registry_delete($ctx, $elementId);
        return ['error' => b24_error_hint($taskResult)];
    }

    $taskId = (string)($taskResult['result']['task']['id'] ?? '');
    if ($taskId === '') {
        b24_registry_delete($ctx, $elementId);
        return ['error' => 'Битрикс24 не вернул ID задачи.'];
    }

    $domain = b24_ctx_domain($ctx);
    $scheme = ((int)($ctx['protocol'] ?? 1)) === 0 ? 'http' : 'https';
    $taskPath = b24_task_path($initiatorId, $taskId);

    $contract['task_id'] = (int)$taskId;
    $contract['task_path'] = $taskPath;
    $contract['task_link'] = $scheme . '://' . $domain . $taskPath;

    $shareIds = array_merge(
        [$initiatorId, $responsibleId],
        $accomplices,
        $auditors,
        $approverIds,
        b24_ids(b24_settings()['approve_as_admin'] ?? []),
        b24_ids(b24_settings()['scan_uploaders'] ?? [])
    );
    if ((int)B24_SCAN_TEMP_FOLDER_ID > 0) {
        b24_share_folder_with_users($ctx, (int)B24_SCAN_TEMP_FOLDER_ID, $shareIds);
    }
    if ((int)B24_SCAN_FOLDER_ID > 0) {
        b24_share_folder_with_users($ctx, (int)B24_SCAN_FOLDER_ID, $shareIds);
    }

    $draftWarnings = b24_upload_draft_files($ctx, (int)$taskId, $draftFiles, $contract);
    b24_registry_update($ctx, $contract);

    b24_log('tasks.task.add: создана', [
        'task'        => $taskId,
        'initiator'   => $initiatorId,
        'responsible' => $responsibleId,
        'accomplices' => $taskAccomplices,
        'auditors'    => $taskAuditors,
    ]);

    b24_log('contract: создан', [
        'id'     => $contract['id'],
        'task'   => $taskId,
        'user'   => $initiatorId,
        'company' => $titleCompany,
        'registry' => $contract['registry_element_id'],
    ]);

    return $draftWarnings
        ? ['contract' => $contract, 'warning' => implode(' ', $draftWarnings)]
        : ['contract' => $contract];
}

/* ==================================================================
 * Шаг 2: инициатор прикладывает скан
 * ================================================================== */

/**
 * @param array $file элемент $_FILES['scan']
 *
 * @return array{contract?:array, error?:string, warning?:string}
 */
function b24_contract_confirm(array &$ctx, string $contractId, $file, string $phase = ''): array
{
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        return ['error' => 'Договор не найден.'];
    }

    $viewerId = (int)$ctx['user_id'];

    if ((int)$contract['initiator_id'] !== $viewerId
        && !b24_can_upload_scan($viewerId)) {
        return ['error' => 'Приложить файл может инициатор или сотрудник из списка «Кто может прикладывать скан».'];
    }
    $status = (string)$contract['status'];
    if (!in_array($status, ['discussion', 'rejected', 'awaiting_signature'], true)) {
        return ['error' => 'Файл уже приложен или договор завершён.'];
    }

    $phase = trim($phase);
    if (!in_array($phase, ['version', 'signed'], true)) {
        $phase = '';
    }
    $contractPhase = b24_contract_phase($contract);
    $isLegacy = false;
    if ($phase === '') {
        if ($contractPhase !== '') {
            $phase = $contractPhase;
        } elseif ($status === 'awaiting_signature') {
            $phase = 'signed';
        } else {
            // Старый сценарий: одно приложение скана и сразу финал.
            $phase = 'signed';
            $isLegacy = true;
        }
    }

    if ($status === 'awaiting_signature' && $phase === 'version') {
        return ['error' => 'Версия уже согласована, приложите подписанную версию.'];
    }
    if ($phase === 'signed' && !$isLegacy && $status === 'discussion'
        && (int)($contract['version_file_id'] ?? 0) <= 0) {
        return ['error' => 'Сначала приложите версию на подписание.'];
    }

    $isVersion = $phase === 'version';
    $existingFileId = $isVersion
        ? (int)($contract['version_file_id'] ?? 0)
        : (int)($contract['scan_file_id'] ?? 0);
    $fileError = is_array($file) && isset($file['error'])
        ? (int)$file['error']
        : UPLOAD_ERR_NO_FILE;
    $reuseScan = $fileError === UPLOAD_ERR_NO_FILE
        && $status === 'rejected'
        && $existingFileId > 0;

    if ($reuseScan) {
        $contract['status'] = 'on_review';
        if (!$isLegacy) {
            $contract['file_phase'] = $phase;
        }
        $contract['updated_at'] = date('c');
        $contract['reject_reason'] = '';
        $contract['approvals'] = [];
        $stages = b24_contract_stages($contract);
        $contract['approval_stage'] = $stages ? (int)$stages[0] : 1;
        $contract['history'][] = [
            'at'     => date('c'),
            'by'     => $viewerId,
            'action' => $isVersion ? 'version_resubmitted' : ($isLegacy ? 'resubmitted' : 'signed_resubmitted'),
            'note'   => $isVersion ? 'Версия оставлена без замены' : 'Файл оставлен без замены',
        ];

        b24_registry_update($ctx, $contract);
        b24_contract_save($contract);
        b24_log('contract: отправлен повторно без замены файла', [
            'id' => $contract['id'],
            'phase' => $isLegacy ? 'legacy' : $phase,
        ]);
        b24_contract_notify_scan($ctx, $contract);

        return ['contract' => $contract, 'warning' => null];
    }

    if ($fileError === UPLOAD_ERR_NO_FILE) {
        return ['error' => $isVersion
            ? 'Выберите файл версии на подписание.'
            : 'Выберите файл подписанной версии.'];
    }
    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        $reason = (int)$file['error'] === UPLOAD_ERR_INI_SIZE || (int)$file['error'] === UPLOAD_ERR_FORM_SIZE
            ? 'файл слишком большой'
            : 'ошибка загрузки';
        return ['error' => 'Не удалось загрузить файл: ' . $reason . '.'];
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        return ['error' => 'Файл пустой.'];
    }
    $maxMb = $isVersion ? (int)B24_VERSION_MAX_MB : (int)B24_SCAN_MAX_MB;
    if ($size > $maxMb * 1024 * 1024) {
        return ['error' => 'Файл больше ' . $maxMb . ' МБ.'];
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return ['error' => 'Файл не загружен.'];
    }

    $fileName = trim((string)($file['name'] ?? ($isVersion ? 'version' : 'scan')));
    $fileName = preg_replace('~[\\\\/]+~', '_', $fileName);
    if ($fileName === '') {
        $fileName = $isVersion ? 'version' : 'scan';
    }
    if ($isVersion) {
        if (!b24_contract_version_allowed($fileName)) {
            return ['error' => 'Формат версии не разрешён. Можно DOC, DOCX, RTF, ODT, PDF, XLS, XLSX, TXT.'];
        }
    } elseif (!b24_scan_allowed($fileName)) {
        return ['error' => 'Формат подписанной версии не разрешён. Можно PDF, JPG или PNG.'];
    }

    $upload = b24_upload_scan($ctx, $tmpPath, $fileName);
    if (!empty($upload['error'])) {
        return ['error' => $upload['error']];
    }

    if ($isLegacy) {
        $contract['scan_file_id'] = (int)$upload['file'];
        $contract['scan_url'] = (string)$upload['url'];
        $contract['scan_name'] = $fileName;
        $contract['scan_at'] = date('c');
        $historyAction = 'confirmed';
    } elseif ($isVersion) {
        $contract['version_file_id'] = (int)$upload['file'];
        $contract['version_url'] = (string)$upload['url'];
        $contract['version_name'] = $fileName;
        $contract['version_at'] = date('c');
        $contract['file_phase'] = 'version';
        $historyAction = 'version_submitted';
    } else {
        $contract['scan_file_id'] = (int)$upload['file'];
        $contract['scan_url'] = (string)$upload['url'];
        $contract['scan_name'] = $fileName;
        $contract['scan_at'] = date('c');
        $contract['file_phase'] = 'signed';
        $historyAction = 'signed_submitted';
    }

    $contract['status'] = 'on_review';
    $contract['updated_at'] = date('c');
    $contract['reject_reason'] = '';
    $contract['approvals'] = [];
    $stages = b24_contract_stages($contract);
    $contract['approval_stage'] = $stages ? (int)$stages[0] : 1;
    $contract['history'][] = [
        'at'     => date('c'),
        'by'     => $viewerId,
        'action' => $historyAction,
        'note'   => $fileName,
    ];

    if (!$isLegacy) {
        b24_post_final_message(
            $ctx,
            (int)$contract['task_id'],
            $isVersion ? 'Версия на подписание' : 'Подписанная версия',
            (int)$upload['file']
        );
    }

    b24_registry_update($ctx, $contract);
    b24_contract_save($contract);

    b24_log('contract: файл приложен', [
        'id'    => $contract['id'],
        'file'  => $upload['file'],
        'phase' => $isLegacy ? 'legacy' : $phase,
        'by'    => $viewerId,
    ]);
    b24_contract_notify_scan($ctx, $contract);

    return ['contract' => $contract, 'warning' => null];
}

/* ==================================================================
 * Шаг 3: проверяющий подтверждает или возвращает
 * ================================================================== */

function b24_contract_approve(array &$ctx, string $contractId): array
{
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        return ['error' => 'Договор не найден.'];
    }

    $viewerId = (int)$ctx['user_id'];
    if (!b24_contract_can_approve($contract, $viewerId)) {
        return ['error' => 'Подтвердить договор может только проверяющий текущей стадии.'];
    }

    $stages = b24_contract_stages($contract);
    $currentStage = b24_contract_current_stage($contract);

    $approvals = isset($contract['approvals']) && is_array($contract['approvals'])
        ? $contract['approvals']
        : [];
    $approvals[] = ['stage' => $currentStage, 'by' => $viewerId, 'at' => date('c')];
    $contract['approvals'] = $approvals;
    $contract['updated_at'] = date('c');

    $nextStage = 0;
    foreach ($stages as $stage) {
        if ((int)$stage > $currentStage) {
            $nextStage = (int)$stage;
            break;
        }
    }

    if ($nextStage > 0) {
        $contract['status'] = 'on_review';
        $contract['approval_stage'] = $nextStage;
        $contract['history'][] = [
            'at'     => date('c'),
            'by'     => $viewerId,
            'action' => 'stage_approved',
            'note'   => 'Стадия ' . $currentStage,
        ];

        b24_registry_update($ctx, $contract);
        b24_contract_save($contract);

        b24_log('contract: стадия подтверждена', [
            'id'     => $contract['id'],
            'stage'  => $currentStage,
            'next'   => $nextStage,
            'by'     => $viewerId,
        ]);

        return ['contract' => $contract, 'finished' => false];
    }

    // Первый этап: версия на подписание согласована. Задача остаётся
    // открытой, инициатор должен приложить подписанную версию.
    if (b24_contract_phase($contract) === 'version') {
        $contract['status'] = 'awaiting_signature';
        $contract['file_phase'] = 'signed';
        $contract['version_approved_at'] = date('c');
        $contract['version_approved_by'] = $viewerId;
        $contract['approvals'] = [];
        $stages = b24_contract_stages($contract);
        $contract['approval_stage'] = $stages ? (int)$stages[0] : 1;
        $contract['updated_at'] = date('c');
        $contract['history'][] = [
            'at'     => date('c'),
            'by'     => $viewerId,
            'action' => 'version_approved',
            'note'   => 'Версия на подписание',
        ];

        b24_registry_update($ctx, $contract);
        b24_contract_save($contract);
        b24_log('contract: версия на подписание согласована', [
            'id' => $contract['id'],
            'by' => $viewerId,
        ]);
        b24_contract_notify_version_approved($ctx, $contract);

        return ['contract' => $contract, 'finished' => false, 'awaiting_signature' => true];
    }

    // Копируем итоговый договор в конечную папку с суффиксом «_согласован»
    // и добавляем его к черновикам задачи и реестра.
    if ((int)B24_SCAN_FOLDER_ID > 0 && (int)($contract['scan_file_id'] ?? 0) > 0) {
        $finalFileId = b24_copy_final_contract(
            $ctx,
            (int)$contract['scan_file_id'],
            (string)($contract['scan_name'] ?? 'dogovor'),
            (int)B24_SCAN_FOLDER_ID
        );
        if ($finalFileId > 0) {
            $contract['final_file_id'] = $finalFileId;
            $contract['draft_file_ids'][] = $finalFileId;
            $contract['draft_file_names'][] = b24_final_file_name((string)($contract['scan_name'] ?? 'dogovor'));
            $attachWarning = b24_attach_scan($ctx, (int)$contract['task_id'], $finalFileId);
            if ($attachWarning !== null) {
                b24_log('final file attach: ошибка', ['error' => $attachWarning, 'file' => $finalFileId]);
            }
        }
    }

    // Исходный скан остаётся во временной папке: к задаче прикрепляется
    // только итоговая копия с «_согласован», поэтому переносить оригинал
    // в конечную папку не нужно (иначе возможна коллизия имён).

    b24_post_final_message(
        $ctx,
        (int)$contract['task_id'],
        (string)B24_TASK_RESULT_TEXT,
        (int)($contract['final_file_id'] ?? 0)
    );
    b24_complete_task($ctx, (int)$contract['task_id']);

    $contract['status'] = 'approved';
    $contract['approved_at'] = date('c');
    $contract['approved_by'] = $viewerId;
    $contract['history'][] = [
        'at'     => date('c'),
        'by'     => $viewerId,
        'action' => 'approved',
        'note'   => '',
    ];

    b24_registry_update($ctx, $contract);
    b24_contract_save($contract);

    b24_log('contract: подтверждён полностью', ['id' => $contract['id'], 'by' => $viewerId]);
    b24_contract_notify_closed($ctx, $contract);
    if ((int)($contract['company_id'] ?? 0) > 0) {
        $approvedAt = strtotime((string)($contract['approved_at'] ?? 'now')) ?: time();
        $crmFiles = [];
        if ((int)($contract['version_file_id'] ?? 0) > 0) {
            $crmFiles[] = [
                'id'   => (int)$contract['version_file_id'],
                'name' => (string)($contract['version_name'] ?? 'version.docx'),
            ];
        }
        if ((int)($contract['final_file_id'] ?? 0) > 0) {
            $crmFiles[] = [
                'id'   => (int)$contract['final_file_id'],
                'name' => b24_final_file_name((string)($contract['scan_name'] ?? 'dogovor.pdf')),
            ];
        }
        b24_add_crm_company_comment(
            $ctx,
            (int)$contract['company_id'],
            'Договор согласован, файл во вложении (дата согласования: '
                . date('d.m.Y', $approvedAt) . ').',
            $crmFiles
        );
    }

    return ['contract' => $contract, 'finished' => true];
}

function b24_contract_reject(array &$ctx, string $contractId, string $reason): array
{
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        return ['error' => 'Договор не найден.'];
    }

    $viewerId = (int)$ctx['user_id'];
    if (!b24_contract_can_approve($contract, $viewerId)) {
        return ['error' => 'Вернуть договор может только назначенный проверяющий.'];
    }

    $reason = trim($reason);
    if ($reason === '') {
        return ['error' => 'Укажите причину возврата.'];
    }
    if (function_exists('mb_substr')) {
        $reason = mb_substr($reason, 0, 500);
    } else {
        $reason = substr($reason, 0, 500);
    }

    $contract['status'] = 'rejected';
    $contract['reject_reason'] = $reason;
    $contract['updated_at'] = date('c');
    $contract['history'][] = [
        'at'     => date('c'),
        'by'     => $viewerId,
        'action' => 'rejected',
        'note'   => $reason,
    ];

    b24_registry_update($ctx, $contract);
    b24_contract_save($contract);

    b24_log('contract: возвращён', ['id' => $contract['id'], 'by' => $viewerId]);
    b24_contract_notify_rejected($ctx, $contract);

    return ['contract' => $contract];
}

function b24_contract_archive(array &$ctx, string $contractId): array
{
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        return ['error' => 'Договор не найден.'];
    }

    $viewerId = (int)$ctx['user_id'];
    $isAdmin = b24_is_admin($viewerId);
    if (!b24_contract_can_archive($contract, $viewerId, $isAdmin)) {
        return ['error' => 'Отправить договор в архив может инициатор, администратор или сотрудник из списка «Кто может прикладывать скан».'];
    }

    $previousStatus = (string)($contract['status'] ?? 'discussion');
    $contract['archived_from_status'] = $previousStatus;
    $contract['status'] = 'archived';
    $contract['archived_at'] = date('c');
    $contract['archived_by'] = $viewerId;
    $contract['updated_at'] = date('c');
    $contract['history'][] = [
        'at'     => date('c'),
        'by'     => $viewerId,
        'action' => 'archived',
        'note'   => '',
    ];

    if ($previousStatus !== 'approved') {
        b24_complete_task($ctx, (int)($contract['task_id'] ?? 0));
    }

    b24_registry_update($ctx, $contract);
    b24_contract_save($contract);

    b24_log('contract: отправлен в архив', ['id' => $contract['id'], 'by' => $viewerId]);

    return ['contract' => $contract];
}

function b24_contract_restore(array &$ctx, string $contractId): array
{
    $contract = b24_contract_get($contractId);
    if ($contract === null) {
        return ['error' => 'Договор не найден.'];
    }

    $viewerId = (int)$ctx['user_id'];
    if (!b24_is_admin($viewerId)) {
        return ['error' => 'Вернуть из архива может только администратор.'];
    }
    if ((string)($contract['status'] ?? '') !== 'archived') {
        return ['error' => 'Договор не находится в архиве.'];
    }

    $restoreStatus = (string)($contract['archived_from_status'] ?? 'discussion');
    if (!in_array($restoreStatus, ['discussion', 'on_review', 'awaiting_signature', 'rejected'], true)) {
        $restoreStatus = 'discussion';
    }

    $contract['status'] = $restoreStatus;
    $contract['archived_at'] = '';
    $contract['archived_by'] = 0;
    $contract['updated_at'] = date('c');
    $contract['history'][] = [
        'at'     => date('c'),
        'by'     => $viewerId,
        'action' => 'restored',
        'note'   => $restoreStatus,
    ];

    b24_renew_task($ctx, (int)($contract['task_id'] ?? 0));
    b24_registry_update($ctx, $contract);
    b24_contract_save($contract);

    b24_log('contract: возвращён из архива', ['id' => $contract['id'], 'by' => $viewerId]);

    return ['contract' => $contract];
}

/* ==================================================================
 * Доступ и вывод списка
 * ================================================================== */

function b24_contract_visible(array $contract, int $viewerId, bool $viewAll): bool
{
    if ($viewAll || b24_can_upload_scan($viewerId)) {
        return true;
    }
    if ((int)$contract['initiator_id'] === $viewerId
        || (int)$contract['responsible_id'] === $viewerId) {
        return true;
    }
    foreach (b24_contract_approvers($contract) as $approver) {
        if ((int)$approver['id'] === $viewerId) {
            return true;
        }
    }
    return in_array($viewerId, b24_ids($contract['accomplice_ids'] ?? []), true)
        || in_array($viewerId, b24_ids($contract['auditor_ids'] ?? []), true);
}

function b24_contract_involved(array $contract, int $viewerId): bool
{
    if ((int)$contract['initiator_id'] === $viewerId
        || (int)$contract['responsible_id'] === $viewerId) {
        return true;
    }
    foreach (b24_contract_approvers($contract) as $approver) {
        if ((int)$approver['id'] === $viewerId) {
            return true;
        }
    }
    return in_array($viewerId, b24_ids($contract['accomplice_ids'] ?? []), true)
        || in_array($viewerId, b24_ids($contract['auditor_ids'] ?? []), true);
}

function b24_contract_can_confirm(array $contract, int $viewerId, bool $isAdmin): bool
{
    if (!in_array((string)$contract['status'], ['discussion', 'rejected', 'awaiting_signature'], true)) {
        return false;
    }
    return (int)$contract['initiator_id'] === $viewerId
        || b24_can_upload_scan($viewerId);
}

function b24_contract_can_archive(array $contract, int $viewerId, bool $isAdmin): bool
{
    if (!in_array((string)($contract['status'] ?? ''), ['discussion', 'rejected', 'on_review', 'awaiting_signature'], true)) {
        return false;
    }
    return $isAdmin
        || (int)($contract['initiator_id'] ?? 0) === $viewerId
        || b24_can_upload_scan($viewerId);
}

/**
 * @return array<int, array>
 */
function b24_contracts_visible_list(array $contracts, int $viewerId, bool $viewAll): array
{
    $list = [];
    foreach ($contracts as $contract) {
        if (is_array($contract) && b24_contract_visible($contract, $viewerId, $viewAll)) {
            $list[] = $contract;
        }
    }

    usort($list, static function (array $a, array $b): int {
        return strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? ''));
    });

    return $list;
}

function b24_contract_rows_html(array $contracts, int $viewerId, bool $isAdmin): string
{
    if (!$contracts) {
        return '<tr><td colspan="11" class="empty">Пока нет договоров</td></tr>';
    }

    $html = '';
    foreach ($contracts as $contract) {
        $html .= b24_contract_row_html($contract, $viewerId, $isAdmin);
    }
    return $html;
}

function b24_contract_details_html(array $contract, int $viewerId, bool $isAdmin, array $usersById = []): string
{
    $id = (string)($contract['id'] ?? '');
    $status = (string)($contract['status'] ?? 'discussion');
    $company = !empty($contract['no_company']) || (string)($contract['company'] ?? '') === ''
        ? 'Без компании'
        : (string)$contract['company'];
    $companyUrl = b24_crm_company_url((int)($contract['company_id'] ?? 0));
    $number = (int)($contract['number'] ?? 0);
    $taskId = (int)($contract['task_id'] ?? 0);
    $taskLink = (string)($contract['task_link'] ?? '');
    $scanUrl = (string)($contract['scan_url'] ?? '');
    $scanName = (string)($contract['scan_name'] ?? '');
    $versionUrl = (string)($contract['version_url'] ?? '');
    $versionName = (string)($contract['version_name'] ?? '');
    $phase = b24_contract_phase($contract);
    $draftNames = array_values(array_filter(array_map('strval', (array)($contract['draft_file_names'] ?? []))));
    $finalName = (int)($contract['final_file_id'] ?? 0) > 0 && $draftNames
        ? (string)end($draftNames)
        : '';
    $approverText = b24_contract_approvers_text($contract);
    $history = array_values((array)($contract['history'] ?? []));
    $history = array_slice($history, -12);

    $files = [];
    if ($scanUrl !== '') {
        $files[] = '<a href="' . b24_h($scanUrl) . '" target="_blank" rel="noopener">'
            . b24_h($scanName !== '' ? $scanName : 'скан') . '</a>';
    }
    if ($finalName !== '') {
        $files[] = b24_h($finalName) . ' (в задаче)';
    }
    if (!$files && $draftNames) {
        $files[] = b24_h(implode(', ', $draftNames));
    }
    if (!$files) {
        $files[] = '—';
    }

    $versionLink = '—';
    if ($versionUrl !== '') {
        $versionLink = '<a href="' . b24_h($versionUrl) . '" target="_blank" rel="noopener">'
            . b24_h($versionName !== '' ? $versionName : 'версия') . '</a>';
    } elseif ($versionName !== '') {
        $versionLink = b24_h($versionName);
    }
    $signedLink = '—';
    if ($scanUrl !== '') {
        $signedLink = '<a href="' . b24_h($scanUrl) . '" target="_blank" rel="noopener">'
            . b24_h($scanName !== '' ? $scanName : 'подписанная версия') . '</a>';
    } elseif ($finalName !== '') {
        $signedLink = b24_h($finalName) . ' (в задаче)';
    }

    $rows = [
        'Номер согласования' => $number > 0 ? '№' . $number : '—',
        'Статус' => '<span class="status status--' . b24_h(b24_status_class($status)) . '">'
            . b24_h(b24_status_label($status)) . '</span>',
        'Компания' => $companyUrl !== ''
            ? '<a href="' . b24_h($companyUrl) . '" target="_blank" rel="noopener">' . b24_h($company) . '</a>'
            : b24_h($company),
        'Тип документа' => b24_h((string)($contract['document_type_label'] ?? '—')),
        'Инициатор' => b24_h((string)($contract['initiator_name'] ?? '—')),
        'Исполнитель' => b24_h((string)($contract['responsible_name'] ?? '—')),
        'Соисполнители' => b24_h(!empty($contract['accomplice_names'])
            ? implode(', ', (array)$contract['accomplice_names']) : '—'),
        'Наблюдатели' => b24_h(!empty($contract['auditor_names'])
            ? implode(', ', (array)$contract['auditor_names']) : '—'),
        'Проверяющие' => b24_h($approverText !== '' ? $approverText : '—'),
        'Крайний срок' => b24_h((string)($contract['deadline'] ?? '—')
            . (!empty($contract['deadline_time']) ? ' ' . $contract['deadline_time'] : '')),
        'Задача' => $taskLink !== ''
            ? '<a href="' . b24_h($taskLink) . '" target="_blank" rel="noopener">Задача №'
                . $taskId . '</a>'
            : '—',
        'Вложения' => implode('<br>', $files),
        'Версия на подписание' => $versionLink,
        'Подписанная версия' => $signedLink,
    ];
    if ($status === 'rejected' && (string)($contract['reject_reason'] ?? '') !== '') {
        $rows['Причина возврата'] = b24_h((string)$contract['reject_reason']);
    }

    $html = '<div class="details-list">';
    foreach ($rows as $label => $value) {
        $html .= '<div class="detail-row"><span class="detail-label">' . b24_h($label)
            . '</span><span class="detail-value">' . $value . '</span></div>';
    }
    $html .= '</div>';

    if ($history) {
        $historyLabels = [
            'created'       => 'создал договор',
            'version_submitted' => 'приложил версию на подписание',
            'signed_submitted'  => 'приложил подписанную версию',
            'version_resubmitted' => 'повторно отправил версию на подписание',
            'signed_resubmitted'  => 'повторно отправил подписанную версию',
            'version_approved' => 'согласовал версию на подписание',
            'confirmed'     => 'приложил скан',
            'resubmitted'   => 'отправил повторно',
            'stage_approved' => 'согласовал стадию',
            'approved'      => 'согласовал договор',
            'rejected'      => 'вернул на доработку',
            'archived'      => 'отправил в архив',
            'restored'      => 'вернул из архива',
        ];
        $html .= '<h4 class="detail-history-title">История</h4><div class="detail-history">';
        foreach ($history as $item) {
            $at = (string)($item['at'] ?? '');
            $action = (string)($item['action'] ?? '');
            $note = (string)($item['note'] ?? '');
            $by = (int)($item['by'] ?? 0);
            $actor = isset($usersById[$by])
                ? b24_user_name($usersById[$by])
                : ($by > 0 ? 'Сотрудник №' . $by : '');
            $label = $historyLabels[$action] ?? $action;
            $html .= '<div><span class="muted">' . b24_h($at) . '</span> — '
                . b24_h($actor) . ($actor !== '' ? ' ' : '') . b24_h($label)
                . ($note !== '' ? ': ' . b24_h($note) : '') . '</div>';
        }
        $html .= '</div>';
    }

    $detailActions = [];
    if (b24_contract_can_confirm($contract, $viewerId, $isAdmin)) {
        $resubmit = $status === 'rejected';
        $signedPhase = $phase === 'signed' || $status === 'awaiting_signature';
        if ($signedPhase) {
            $label = $resubmit ? 'Заменить подписанную версию' : 'Прикрепить подписанную версию';
            $action = $resubmit ? 'resubmit_signed' : 'signed';
        } else {
            $label = $resubmit ? 'Заменить версию на подписание' : 'Прикрепить версию на подписание';
            $action = $resubmit ? 'resubmit' : 'confirm';
        }
        $detailActions[] = '<button type="button" class="btn-small btn-danger" data-action="'
            . $action . '" data-id="' . b24_h($id) . '">'
            . $label . '</button>';
    }
    if (b24_contract_can_approve($contract, $viewerId)) {
        $detailActions[] = '<button type="button" class="btn-small btn-ok" data-action="approve" data-id="'
            . b24_h($id) . '">Согласовать</button>';
        $detailActions[] = '<button type="button" class="btn-small btn-ghost" data-action="reject" data-id="'
            . b24_h($id) . '">Вернуть</button>';
    }
    if ($detailActions) {
        $html .= '<div class="row-actions detail-actions">' . implode('', $detailActions) . '</div>';
    }

    return $html;
}

function b24_contract_row_html(array $contract, int $viewerId, bool $isAdmin): string
{
    $id = (string)($contract['id'] ?? '');
    $status = (string)($contract['status'] ?? 'discussion');
    $company = !empty($contract['no_company']) || (string)($contract['company'] ?? '') === ''
        ? 'Без компании'
        : (string)$contract['company'];
    $companyUrl = b24_crm_company_url((int)($contract['company_id'] ?? 0));

    $auditors = implode(', ', array_map('strval', (array)($contract['auditor_names'] ?? [])));
    if ($auditors === '') {
        $auditors = '—';
    }

    $created = (string)($contract['created_at'] ?? '');
    $createdTs = strtotime($created);
    $createdText = $createdTs ? date('d.m.Y H:i', $createdTs) : '—';

    $taskPath = (string)($contract['task_path'] ?? '');
    $taskId = (string)($contract['task_id'] ?? '');
    $taskLink = (string)($contract['task_link'] ?? '');

    $scanUrl = (string)($contract['scan_url'] ?? '');
    $scanName = (string)($contract['scan_name'] ?? '');

    $stages = b24_contract_stages($contract);
    $currentStage = b24_contract_current_stage($contract);
    $approverText = b24_contract_approvers_text($contract);

    $stageText = '';
    if ($status === 'on_review' && count($stages) > 1 && $currentStage > 0) {
        $stageText = 'Стадия ' . $currentStage . ' из ' . count($stages);
    }

    $titleParts = [];
    if ($approverText !== '') {
        $titleParts[] = 'Проверяющие: ' . $approverText;
    }
    if ($status === 'rejected' && (string)($contract['reject_reason'] ?? '') !== '') {
        $titleParts[] = 'Причина: ' . (string)$contract['reject_reason'];
    }
    $statusTitle = $titleParts ? ' title="' . b24_h(implode('. ', $titleParts)) . '"' : '';

    $actions = [];
    $isInitiator = (int)($contract['initiator_id'] ?? 0) === $viewerId;
    $phase = b24_contract_phase($contract);
    if ($status === 'approved') {
        $actions[] = '<button type="button" class="btn-small btn-ghost" data-action="details" data-id="'
            . b24_h($id) . '">Согласовано, посмотреть историю</button>';
    } elseif ($isInitiator && b24_contract_can_confirm($contract, $viewerId, $isAdmin)) {
        $signedPhase = $phase === 'signed' || $status === 'awaiting_signature';
        if ($signedPhase) {
            $action = $status === 'rejected' ? 'resubmit_signed' : 'signed';
            $label = $status === 'rejected' ? 'Заменить подписанную версию' : 'Прикрепить подписанную версию';
        } else {
            $action = $status === 'rejected' ? 'resubmit' : 'confirm';
            $label = $status === 'rejected' ? 'Заменить версию на подписание' : 'Прикрепить версию на подписание';
        }
        $actions[] = '<button type="button" class="btn-small btn-danger" data-action="' . $action
            . '" data-id="' . b24_h($id) . '">' . $label . '</button>';
    } else {
        $actions[] = '<button type="button" class="btn-small btn-danger" data-action="details" data-id="'
            . b24_h($id) . '">Перейти к согласованию</button>';
    }

    $extraActions = [];
    if (b24_contract_can_archive($contract, $viewerId, $isAdmin)) {
        $extraActions[] = '<button type="button" class="row-menu__item" data-action="archive" data-id="'
            . b24_h($id) . '">Отправить в архив</button>';
    }
    if ($status === 'archived' && $isAdmin) {
        $extraActions[] = '<button type="button" class="row-menu__item" data-action="restore" data-id="'
            . b24_h($id) . '">Вернуть из архива</button>';
    }
    $extraHtml = '—';
    if ($extraActions) {
        $extraHtml = '<div class="row-menu">'
            . '<button type="button" class="row-menu__toggle" title="Доп. действия">⋮</button>'
            . '<div class="row-menu__list">' . implode('', $extraActions) . '</div>'
            . '</div>';
    }

    $documentCell = $scanUrl !== ''
        ? '<a class="row-link" href="' . b24_h($scanUrl) . '" target="_blank" rel="noopener">'
            . b24_h($scanName !== '' ? $scanName : 'скан') . '</a>'
        : '—';

    $taskCell = $taskId !== ''
        ? '<a class="row-link" href="' . b24_h($taskLink) . '" target="_blank" rel="noopener" '
            . 'data-task-path="' . b24_h($taskPath) . '">№' . b24_h($taskId) . '</a>'
        : '—';

    $actionsHtml = $actions ? '<div class="row-actions">' . implode('', $actions) . '</div>' : '—';

    $isMine = b24_contract_involved($contract, $viewerId) ? '1' : '0';
    $isInitiated = (int)($contract['initiator_id'] ?? 0) === $viewerId ? '1' : '0';
    $canApprove = b24_contract_can_approve($contract, $viewerId) ? '1' : '0';

    return '<tr data-id="' . b24_h($id) . '" data-status="' . b24_h($status) . '" data-mine="' . $isMine . '"'
        . ' data-initiated="' . $isInitiated . '" data-can-approve="' . $canApprove . '"'
        . ' data-created="' . b24_h((string)($contract['created_at'] ?? '')) . '">'
        . '<td>'
        . ((int)($contract['number'] ?? 0) > 0
            ? '<div class="muted small">Согласование №' . (int)$contract['number'] . '</div>'
            : '')
        . ($companyUrl !== ''
            ? '<a class="row-link" href="' . b24_h($companyUrl) . '" target="_blank" rel="noopener"><strong>'
                . b24_h($company) . '</strong></a>'
            : '<strong>' . b24_h($company) . '</strong>')
        . (!empty($contract['document_type_label'])
            ? '<div class="muted small">' . b24_h((string)$contract['document_type_label']) . '</div>'
            : '')
        . (!empty($contract['company_id']) ? '<div class="muted small">ID компании: ' . (int)$contract['company_id'] . '</div>' : '')
        . '</td>'
        . '<td>' . b24_h((string)($contract['initiator_name'] ?? '')) . '</td>'
        . '<td>' . b24_h((string)($contract['responsible_name'] ?? ''))
        . (!empty($contract['accomplice_names']) ? '<div class="muted small">+' . b24_h(implode(', ', (array)$contract['accomplice_names'])) . '</div>' : '')
        . '</td>'
        . '<td>' . b24_h($approverText !== '' ? $approverText : '—') . '</td>'
        . '<td>' . b24_h($auditors) . '</td>'
        . '<td class="nowrap">' . b24_h($createdText) . '</td>'
        . '<td><span class="status status--' . b24_h(b24_status_class($status)) . '"' . $statusTitle . '>'
        . b24_h(b24_status_label($status)) . '</span>'
        . ($stageText !== '' ? '<div class="muted small">' . b24_h($stageText) . '</div>' : '')
        . ($status === 'rejected' && (string)($contract['reject_reason'] ?? '') !== ''
            ? '<div class="muted small">Причина: ' . b24_h((string)$contract['reject_reason']) . '</div>'
            : '')
        . '</td>'
        . '<td>' . $taskCell . '</td>'
        . '<td>' . $actionsHtml . '</td>'
        . '<td>' . $documentCell . '</td>'
        . '<td>' . $extraHtml . '</td>'
        . '</tr>';
}
