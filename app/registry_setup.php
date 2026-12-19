<?php
/**
 * registry_setup.php — автосоздание реестра договоров в Битрикс24.
 *
 * При установке приложение:
 *   1. ищет свой список по коду contracts_registry;
 *   2. если списка нет — создаёт его (lists.add) и поля (lists.field.add);
 *   3. записывает ID списка и коды полей в storage/config.registry.php.
 *
 * При повторной установке список ищется сначала по сохранённому ID,
 * затем по коду; недостающие поля досоздаются. Если списка нет — он
 * создаётся заново.
 */

declare(strict_types=1);

if (!defined('B24_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!defined('B24_REGISTRY_LIST_CODE')) {
    define('B24_REGISTRY_LIST_CODE', 'contracts_registry');
}
if (!defined('B24_REGISTRY_LIST_NAME')) {
    define('B24_REGISTRY_LIST_NAME', 'Реестр договоров');
}

/**
 * Описание полей реестра: ключ → параметры lists.field.add.
 */
function b24_registry_schema(): array
{
    return [
        'company_crm'  => ['NAME' => 'Компания CRM',   'TYPE' => 'S:ECrm',      'CODE' => 'COMPANY_CRM', 'SORT' => 100],
        'number'       => ['NAME' => 'Номер согласования','TYPE' => 'S',        'CODE' => 'NUMBER',      'SORT' => 105],
        'company_text' => ['NAME' => 'Компания (текст)','TYPE' => 'S',          'CODE' => 'COMPANY_TEXT','SORT' => 110],
        'initiator'    => ['NAME' => 'Кто запустил',    'TYPE' => 'S:employee',  'CODE' => 'INITIATOR',   'SORT' => 200],
        'responsible'  => ['NAME' => 'Исполнитель',     'TYPE' => 'S:employee',  'CODE' => 'RESPONSIBLE', 'SORT' => 300],
        'auditors'     => ['NAME' => 'Наблюдатели',     'TYPE' => 'S',           'CODE' => 'AUDITORS',    'SORT' => 400],
        'created'      => ['NAME' => 'Когда',           'TYPE' => 'S:DateTime',  'CODE' => 'CREATED',     'SORT' => 500],
        'status'       => ['NAME' => 'Статус',          'TYPE' => 'S',           'CODE' => 'STATUS',      'SORT' => 600],
        'task'         => ['NAME' => 'Задача',          'TYPE' => 'S',           'CODE' => 'TASK',        'SORT' => 700],
        'approver'     => ['NAME' => 'Проверяющие',     'TYPE' => 'S',           'CODE' => 'APPROVER',    'SORT' => 800],
        'scan'         => ['NAME' => 'Скан договора',   'TYPE' => 'S',           'CODE' => 'SCAN',        'SORT' => 900],
        'document_type' => ['NAME' => 'Тип документа',  'TYPE' => 'S',           'CODE' => 'DOCUMENT_TYPE','SORT' => 120],
        'contract_json' => ['NAME' => 'Служебные данные','TYPE' => 'S',          'CODE' => 'CONTRACT_JSON','SORT' => 950],
        'scan_final'   => ['NAME' => 'Подписанная версия (файл)', 'TYPE' => 'S:DiskFile', 'CODE' => 'SCAN_FINAL', 'SORT' => 910],
        'contract_file'=> ['NAME' => 'Версия на подписание (файл)', 'TYPE' => 'S:DiskFile', 'CODE' => 'CONTRACT_FILE', 'SORT' => 915],
        'draft_files'  => ['NAME' => 'Черновик договора','TYPE' => 'S:DiskFile', 'CODE' => 'DRAFT_FILES', 'SORT' => 920, 'MULTIPLE' => 'Y'],
    ];
}

function b24_registry_config_path(): string
{
    return b24_storage_dir() . '/config.registry.php';
}

/**
 * Контекст для REST-вызовов из install.php.
 */
function b24_registry_ctx_from_auth(array $auth, string $domain, int $protocol = 1): array
{
    $endpoint = (string)($auth['client_endpoint'] ?? '');
    if ($endpoint === '') {
        $endpoint = b24_endpoint($domain, $protocol);
    }

    return [
        'domain'        => $domain,
        'protocol'      => $protocol,
        'endpoint'      => rtrim($endpoint, '/') . '/',
        'member_id'     => (string)($auth['member_id'] ?? ''),
        'user_id'       => 0,
        'user_name'     => '',
        'access_token'  => (string)($auth['access_token'] ?? ''),
        'refresh_token' => (string)($auth['refresh_token'] ?? ''),
        'expires_at'    => time() + max(60, (int)($auth['expires_in'] ?? 3600)),
        'key'           => '',
    ];
}

/**
 * Ищет список по коду. Возвращает ID или 0.
 */
function b24_registry_find_by_code(array &$ctx, string $code): int
{
    $res = b24_call($ctx, 'lists.get', [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_CODE'    => $code,
        'start'          => 0,
    ]);

    if (isset($res['error'])) {
        b24_log('lists.get (по коду): ошибка', [
            'error' => (string)$res['error'],
            'desc'  => b24_clean($res['error_description'] ?? ''),
        ]);
        return 0;
    }

    foreach ((array)($res['result'] ?? []) as $list) {
        if (!is_array($list)) {
            continue;
        }
        if (strcasecmp((string)($list['CODE'] ?? ''), $code) === 0) {
            return (int)($list['ID'] ?? 0);
        }
    }

    return 0;
}

function b24_registry_exists(array &$ctx, int $iblockId): bool
{
    if ($iblockId <= 0) {
        return false;
    }

    $res = b24_call($ctx, 'lists.get', [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_ID'      => $iblockId,
        'start'          => 0,
    ]);

    if (isset($res['error'])) {
        return false;
    }

    $result = $res['result'] ?? [];
    return is_array($result) && count($result) > 0;
}

/**
 * Коды полей списка: CODE → PROPERTY_xxx.
 */
function b24_registry_field_ids(array &$ctx, int $iblockId): array
{
    $res = b24_call($ctx, 'lists.field.get', [
        'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
        'IBLOCK_ID'      => $iblockId,
    ]);

    if (isset($res['error'])) {
        b24_log('lists.field.get: ошибка', ['error' => (string)$res['error']]);
        return [];
    }

    $map = [];
    foreach ((array)($res['result'] ?? []) as $fieldId => $field) {
        if (!is_array($field)) {
            continue;
        }
        $code = (string)($field['CODE'] ?? '');
        $id = (string)($field['FIELD_ID'] ?? (is_string($fieldId) ? $fieldId : ''));
        if ($code !== '' && $id !== '') {
            $map[$code] = $id;
        }
    }

    return $map;
}

/**
 * Создаёт недостающие поля и возвращает карту «ключ реестра → PROPERTY_xxx».
 */
function b24_registry_ensure_fields(array &$ctx, int $iblockId, array &$errors): array
{
    $existing = b24_registry_field_ids($ctx, $iblockId);
    $schema = b24_registry_schema();

    foreach ($schema as $key => $def) {
        $code = (string)$def['CODE'];
        if (isset($existing[$code])) {
            continue;
        }

        $res = b24_call($ctx, 'lists.field.add', [
            'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
            'IBLOCK_ID'      => $iblockId,
            'FIELDS'         => [
                'NAME'        => (string)$def['NAME'],
                'TYPE'        => (string)$def['TYPE'],
                'CODE'        => $code,
                'SORT'        => (int)$def['SORT'],
                'MULTIPLE'    => (string)($def['MULTIPLE'] ?? 'N'),
                'IS_REQUIRED' => 'N',
            ],
        ]);

        if (isset($res['error'])) {
            $errors[] = $def['NAME'] . ': ' . b24_error_hint($res);
            b24_log('lists.field.add: ошибка', [
                'code'  => $code,
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
        }
    }

    $fresh = b24_registry_field_ids($ctx, $iblockId);
    $map = [];
    foreach ($schema as $key => $def) {
        $fieldId = (string)($fresh[(string)$def['CODE']] ?? '');
        $map[$key] = $fieldId;
    }

    return $map;
}

/**
 * Записывает storage/config.registry.php.
 */
function b24_registry_write_config(int $iblockId, array $fieldMap, string $domain, int $protocol = 1): bool
{
    $fields = ['name' => 'NAME'];
    foreach (b24_registry_schema() as $key => $def) {
        $fields[$key] = (string)($fieldMap[$key] ?? '');
    }

    $url = (string)B24_REGISTRY_URL;
    if ($url === '' && (string)B24_REGISTRY_URL_TEMPLATE !== '' && $domain !== '') {
        $url = str_replace(
            ['{domain}', '{id}'],
            [$domain, (string)$iblockId],
            (string)B24_REGISTRY_URL_TEMPLATE
        );
    }

    $formats = (array)B24_REGISTRY_FIELD_FORMAT;

    $php = "<?php\n"
        . "/*\n"
        . " * Автоматически создано приложением «Согласование договоров» " . date('d.m.Y H:i') . ".\n"
        . " * Реестр создан в Битрикс24; ID списка и коды полей записаны сюда.\n"
        . " *\n"
        . " * Если удалить этот файл, приложение вернётся к значениям B24_REGISTRY_*\n"
        . " * из config.php и создаст реестр заново при следующей установке.\n"
        . " */\n"
        . "define('B24_REGISTRY_IBLOCK_ID', " . (int)$iblockId . ");\n"
        . ($url !== '' ? "define('B24_REGISTRY_URL', " . var_export($url, true) . ");\n" : '')
        . "define('B24_REGISTRY_FIELDS', " . var_export($fields, true) . ");\n"
        . "define('B24_REGISTRY_FIELD_FORMAT', " . var_export($formats, true) . ");\n";

    $path = b24_registry_config_path();
    $tmp = $path . '.tmp';

    if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
        b24_log('registry: не удалось записать config.registry.php');
        return false;
    }
    @chmod($tmp, 0600);

    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        b24_log('registry: не удалось переименовать config.registry.php');
        return false;
    }

    return true;
}

/**
 * Гарантирует наличие реестра: находит, создаёт, досоздаёт поля,
 * сохраняет конфиг.
 *
 * @return array{ok:bool, iblock_id:int, created:bool, fields:array, written:bool, errors:array, url:string}
 */
function b24_registry_ensure(array &$ctx): array
{
    $errors = [];
    $created = false;
    $iblockId = 0;

    // 1. По уже сохранённому ID.
    $savedId = (int)B24_REGISTRY_IBLOCK_ID;
    if ($savedId > 0 && b24_registry_exists($ctx, $savedId)) {
        $iblockId = $savedId;
    }

    // 2. По коду (например, список создали вручную или ID потерялся).
    if ($iblockId === 0) {
        $iblockId = b24_registry_find_by_code($ctx, (string)B24_REGISTRY_LIST_CODE);
    }

    // 3. Создаём.
    if ($iblockId === 0) {
        // Доступ к списку — только администраторам и тем, кому разрешено
        // видеть все договоры. Инициаторы реестр не видят: строки пишет
        // сервисный токен, полученный при установке.
        $settingsForRights = b24_settings();
        $rights = [];
        foreach (b24_ids(B24_ADMIN_IDS) as $adminId) {
            $rights['U' . $adminId] = 'W';
        }
        foreach (b24_ids(B24_VIEW_ALL_IDS) as $viewAllId) {
            $rights['U' . $viewAllId] = 'R';
        }
        foreach (b24_ids($settingsForRights['view_all'] ?? []) as $viewAllId) {
            $rights['U' . $viewAllId] = 'R';
        }

        $res = b24_call($ctx, 'lists.add', [
            'IBLOCK_TYPE_ID' => (string)B24_REGISTRY_IBLOCK_TYPE,
            'IBLOCK_CODE'    => (string)B24_REGISTRY_LIST_CODE,
            'FIELDS'         => [
                'NAME'        => (string)B24_REGISTRY_LIST_NAME,
                'DESCRIPTION' => 'Реестр договоров на согласовании: кто запустил, на кого, статус, ссылка на задачу, скан.',
                'SORT'        => 500,
            ],
            'MESSAGES'       => [
                'ELEMENTS_NAME' => 'Договоры',
                'ELEMENT_NAME'  => 'Договор',
                'ELEMENT_ADD'   => 'Добавить договор',
                'ELEMENT_EDIT'  => 'Изменить договор',
                'ELEMENT_DELETE'=> 'Удалить договор',
            ],
            'RIGHTS'         => $rights,
        ]);

        if (isset($res['error'])) {
            b24_log('lists.add: ошибка', [
                'error' => (string)$res['error'],
                'desc'  => b24_clean($res['error_description'] ?? ''),
            ]);
            return [
                'ok'        => false,
                'iblock_id' => 0,
                'created'   => false,
                'fields'    => [],
                'written'   => false,
                'errors'    => [b24_error_hint($res)],
                'url'       => '',
            ];
        }

        $iblockId = (int)($res['result'] ?? 0);
        $created = true;
    }

    if ($iblockId <= 0) {
        return [
            'ok'        => false,
            'iblock_id' => 0,
            'created'   => false,
            'fields'    => [],
            'written'   => false,
            'errors'    => ['Битрикс24 не вернул ID списка.'],
            'url'       => '',
        ];
    }

    $fieldMap = b24_registry_ensure_fields($ctx, $iblockId, $errors);
    $written = b24_registry_write_config($iblockId, $fieldMap, (string)($ctx['domain'] ?? ''), (int)($ctx['protocol'] ?? 1));

    b24_log('registry: проверен', [
        'iblock'  => $iblockId,
        'created' => $created ? 1 : 0,
        'fields'  => count(array_filter($fieldMap)),
        'written' => $written ? 1 : 0,
    ]);

    $url = (string)B24_REGISTRY_URL;
    if ($url === '' && (string)B24_REGISTRY_URL_TEMPLATE !== '' && (string)($ctx['domain'] ?? '') !== '') {
        $url = str_replace(
            ['{domain}', '{id}'],
            [(string)$ctx['domain'], (string)$iblockId],
            (string)B24_REGISTRY_URL_TEMPLATE
        );
    }

    return [
        'ok'        => $written,
        'iblock_id' => $iblockId,
        'created'   => $created,
        'fields'    => $fieldMap,
        'written'   => $written,
        'errors'    => $errors,
        'url'       => $url,
    ];
}
