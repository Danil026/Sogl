<?php
/**
 * config.php — настройки приложения «Согласование договоров» (Битрикс24).
 *
 * Файл лежит на сервере и НЕ должен отдаваться в браузер: в .htaccess
 * рядом закрыт доступ к config.php, b24.php и contracts.php.
 *
 * Что здесь настраивается:
 *   1. client_id / client_secret приложения (для продления токена);
 *   2. список администраторов приложения (они видят все договоры и настройки);
 *   3. наблюдатели по умолчанию (их можно менять в админке приложения);
 *   4. проверяющий по умолчанию (в админке можно назначить проверяющего
 *      персонально каждому сотруднику);
 *   5. источник названий компаний: CRM, свой список Битрикс24 или ручной ввод;
 *   6. реестр договоров — универсальный список Битрикс24 (lists.*);
 *   7. ссылки на список компаний и список договоров.
 *
 * Константы можно переопределить переменными окружения — удобно для тестов
 * и демо, но в бою проще вписать значения прямо здесь.
 */

declare(strict_types=1);

/* ------------------------------------------------------------------
 * 1. Код и секретный ключ приложения
 * ------------------------------------------------------------------
 * Берутся в Битрикс24: Разработчикам → Интеграции → ваше приложение.
 * Нужны только для продления токена (refresh_token).
 */
if (!defined('B24_CLIENT_ID')) {
    define('B24_CLIENT_ID', 'local.ВАШ_CLIENT_ID');
}
if (!defined('B24_CLIENT_SECRET')) {
    define('B24_CLIENT_SECRET', 'ВАШ_CLIENT_SECRET');
}

/* ------------------------------------------------------------------
 * 2. Где хранить данные приложения
 * ------------------------------------------------------------------
 * По умолчанию — папка storage рядом со скриптами (закрыта .htaccess).
 * Лучше вынести за пределы сайта:
 *   define('B24_STORAGE_DIR', dirname(__DIR__) . '/b24-storage');
 */
if (!defined('B24_STORAGE_DIR')) {
    $b24StorageFromEnv = getenv('B24_STORAGE_DIR');
    define('B24_STORAGE_DIR', $b24StorageFromEnv ? $b24StorageFromEnv : __DIR__ . '/storage');
}

/* ------------------------------------------------------------------
 * Автоматически созданный реестр
 * ------------------------------------------------------------------
 * install.php при установке создаёт универсальный список в Битрикс24
 * и записывает его ID и коды полей в storage/config.registry.php.
 * Файл подключается до значений по умолчанию, поэтому созданный
 * реестр имеет приоритет над константами ниже.
 *
 * Чтобы перейти на свой список вручную — удалите этот файл и заполните
 * B24_REGISTRY_* ниже.
 */
$b24GeneratedRegistryConfig = rtrim((string)B24_STORAGE_DIR, "/\\") . '/config.registry.php';
if (is_file($b24GeneratedRegistryConfig)) {
    require $b24GeneratedRegistryConfig;
}

$b24GeneratedScanConfig = rtrim((string)B24_STORAGE_DIR, "/\\") . '/config.scan.php';
if (is_file($b24GeneratedScanConfig)) {
    require $b24GeneratedScanConfig;
}

$b24GeneratedPortalConfig = rtrim((string)B24_STORAGE_DIR, "/\\") . '/config.portal.php';
if (is_file($b24GeneratedPortalConfig)) {
    require $b24GeneratedPortalConfig;
}

$b24GeneratedCrmConfig = rtrim((string)B24_STORAGE_DIR, "/\\") . '/config.crm.php';
if (is_file($b24GeneratedCrmConfig)) {
    require $b24GeneratedCrmConfig;
}

/* ------------------------------------------------------------------
 * 3. Администраторы приложения
 * ------------------------------------------------------------------
 * ID сотрудников Битрикс24, которым доступна вкладка «Настройки»,
 * все договоры и кнопка «Всё верно» (даже если проверяющий не назначен).
 *
 * Узнать ID: откройте приложение — ID показан в подвале страницы,
 * либо в Битрикс24: Сотрудники → карточка сотрудника.
 *
 * Пример: [1, 15, 27]
 */
if (!defined('B24_ADMIN_IDS')) {
    $b24AdminEnv = getenv('B24_ADMIN_IDS');
    define(
        'B24_ADMIN_IDS',
        $b24AdminEnv !== false && trim($b24AdminEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24AdminEnv))))
            : [22]
    );
}

/* ------------------------------------------------------------------
 * 4. Наблюдатели по умолчанию
 * ------------------------------------------------------------------
 * Подставляются в форму при открытии приложения. Администратор может
 * изменить этот список прямо в приложении (вкладка «Настройки»).
 * Значение из конфига используется, пока настройки не сохранены в админке.
 *
 * Пример: [5, 12]
 */
if (!defined('B24_DEFAULT_AUDITOR_IDS')) {
    $b24AuditorEnv = getenv('B24_DEFAULT_AUDITOR_IDS');
    define(
        'B24_DEFAULT_AUDITOR_IDS',
        $b24AuditorEnv !== false && trim($b24AuditorEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24AuditorEnv))))
            : []
    );
}
if (!defined('B24_DEFAULT_ACCOMPLICE_IDS')) {
    $b24AccompliceEnv = getenv('B24_DEFAULT_ACCOMPLICE_IDS');
    define(
        'B24_DEFAULT_ACCOMPLICE_IDS',
        $b24AccompliceEnv !== false && trim($b24AccompliceEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24AccompliceEnv))))
            : []
    );
}

/* ------------------------------------------------------------------
 * 5. Проверяющий по умолчанию
 * ------------------------------------------------------------------
 * Кто нажимает «Всё верно» на втором шаге, если для сотрудника не задан
 * персональный проверяющий в админке. 0 — брать первого администратора
 * из B24_ADMIN_IDS.
 */
if (!defined('B24_DEFAULT_APPROVER_ID')) {
    $b24ApproverEnv = getenv('B24_DEFAULT_APPROVER_ID');
    define('B24_DEFAULT_APPROVER_ID', $b24ApproverEnv !== false ? (int)$b24ApproverEnv : 0);
}
if (!defined('B24_DEFAULT_EXECUTOR_SELF')) {
    define('B24_DEFAULT_EXECUTOR_SELF', true);
}
if (!defined('B24_DEFAULT_EXECUTOR_ID')) {
    define('B24_DEFAULT_EXECUTOR_ID', 0);
}

/* Добавлять проверяющих наблюдателями в задачу (чтобы видели её без админ-прав). */
if (!defined('B24_APPROVERS_AS_AUDITORS')) {
    $b24ApproversAsAuditorsEnv = getenv('B24_APPROVERS_AS_AUDITORS');
    define(
        'B24_APPROVERS_AS_AUDITORS',
        $b24ApproversAsAuditorsEnv !== false ? (bool)(int)$b24ApproversAsAuditorsEnv : true
    );
}

/* ------------------------------------------------------------------
 * 5.1. Кто видит все договоры
 * ------------------------------------------------------------------
 * Кроме администраторов приложения, полный доступ к вкладкам договоров
 * можно выдать отдельным сотрудникам. Список можно менять в админке
 * приложения (вкладка «Настройки»).
 *
 * Пример: [5, 12]
 */
if (!defined('B24_VIEW_ALL_IDS')) {
    $b24ViewAllEnv = getenv('B24_VIEW_ALL_IDS');
    define(
        'B24_VIEW_ALL_IDS',
        $b24ViewAllEnv !== false && trim($b24ViewAllEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24ViewAllEnv))))
            : []
    );
}

/* Кто может согласовывать договоры как администратор (вне стадий).
 * Администраторы приложения сами по себе такого права больше не имеют. */
if (!defined('B24_APPROVE_AS_ADMIN_IDS')) {
    $b24ApproveAdminEnv = getenv('B24_APPROVE_AS_ADMIN_IDS');
    define(
        'B24_APPROVE_AS_ADMIN_IDS',
        $b24ApproveAdminEnv !== false && trim($b24ApproveAdminEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24ApproveAdminEnv))))
            : []
    );
}

/* Кто может приложить скан вместо инициатора (например, если он уволился).
 * Список задаётся в админке; здесь — начальное значение. */
if (!defined('B24_SCAN_UPLOADER_IDS')) {
    $b24ScanUploaderEnv = getenv('B24_SCAN_UPLOADER_IDS');
    define(
        'B24_SCAN_UPLOADER_IDS',
        $b24ScanUploaderEnv !== false && trim($b24ScanUploaderEnv) !== ''
            ? array_values(array_filter(array_map('intval', explode(',', $b24ScanUploaderEnv))))
            : []
    );
}

/* ------------------------------------------------------------------
 * 5.2. Типы документов
 * ------------------------------------------------------------------
 * Список для поля «Тип документа» в форме создания.
 * Ключ сохраняется в договоре, значение показывается пользователю.
 */
if (!defined('B24_DOCUMENT_TYPES')) {
    define('B24_DOCUMENT_TYPES', [
        'contract' => 'Договор',
        'addendum' => 'Дополнительное соглашение',
        'other'    => 'Иное',
    ]);
}

/* ------------------------------------------------------------------
 * 5.3. Короткое название задачи
 * ------------------------------------------------------------------
 * В Битрикс24 у задачи одно поле названия — TITLE (это и есть короткое
 * имя, которое видно в списках). Полный текст уходит в DESCRIPTION.
 *
 * Шаблон названия: {type} — тип документа, {company} — компания,
 * {initiator} — инициатор, {date} — дата запуска.
 */
if (!defined('B24_TASK_TITLE_TEMPLATE')) {
    define('B24_TASK_TITLE_TEMPLATE', 'Согласование договора №{number} | {type} — {company} | {date}');
}

/* ------------------------------------------------------------------
 * 6. Источник названий компаний
 * ------------------------------------------------------------------
 * 'crm'    — CRM → Компании (crm.company.list), нужен скоуп crm;
 * 'lists'  — свой универсальный список Битрикс24 (lists.element.get),
 *            укажите B24_COMPANIES_IBLOCK_ID и B24_COMPANIES_FIELD;
 * 'manual' — только ручной ввод.
 *
 * В любом режиме в форме остаются чекбокс «Нет компании» и ручной ввод.
 */
if (!defined('B24_COMPANY_SOURCE')) {
    $b24CompanySourceEnv = getenv('B24_COMPANY_SOURCE');
    define('B24_COMPANY_SOURCE', $b24CompanySourceEnv ?: 'crm');
}
if (!defined('B24_COMPANIES_IBLOCK_ID')) {
    $b24CompaniesIblockEnv = getenv('B24_COMPANIES_IBLOCK_ID');
    define('B24_COMPANIES_IBLOCK_ID', $b24CompaniesIblockEnv !== false ? (int)$b24CompaniesIblockEnv : 0);
}
/* Тип инфоблока списка компаний: lists (обычный) или lists_socnet (в группе). */
if (!defined('B24_COMPANIES_IBLOCK_TYPE')) {
    define('B24_COMPANIES_IBLOCK_TYPE', 'lists');
}
/* Поле списка, из которого берётся название (для списков). */
if (!defined('B24_COMPANIES_FIELD')) {
    define('B24_COMPANIES_FIELD', 'NAME');
}

/* ------------------------------------------------------------------
 * 7. Реестр договоров (универсальный список Битрикс24)
 * ------------------------------------------------------------------
 * При запуске согласования в список автоматически добавляется строка,
 * при смене статуса — обновляется. Ссылка на список показывается в шапке.
 *
 * Как настроить:
 *   1. Битрикс24 → Списки → создайте список «Договоры» с колонками.
 *   2. ID списка видно в адресе: /company/lists/47/ → IBLOCK_ID = 47.
 *   3. ID свойств получите методом lists.field.get (или в настройках поля):
 *      ключ вида PROPERTY_101. Впишите их в B24_REGISTRY_FIELDS.
 *   4. B24_REGISTRY_IBLOCK_ID = 0 полностью отключает запись в реестр
 *      (данные всё равно хранятся в приложении).
 *
 * B24_REGISTRY_FIELD_FORMAT:
 *   user     — привязка к сотруднику (S:employee), передаётся ID;
 *   users    — множественная привязка к сотрудникам (массив ID);
 *   text     — строка;
 *   datetime — дата/время (Y-m-d H:i:s);
 *   url      — строка со ссылкой;
 *   disk     — файл на Диске (n<fileId>).
 */
if (!defined('B24_REGISTRY_IBLOCK_TYPE')) {
    define('B24_REGISTRY_IBLOCK_TYPE', 'lists');
}
if (!defined('B24_REGISTRY_IBLOCK_ID')) {
    $b24RegistryEnv = getenv('B24_REGISTRY_IBLOCK_ID');
    define('B24_REGISTRY_IBLOCK_ID', $b24RegistryEnv !== false ? (int)$b24RegistryEnv : 0);
}
if (!defined('B24_REGISTRY_URL')) {
    $b24RegistryUrlEnv = getenv('B24_REGISTRY_URL');
    define('B24_REGISTRY_URL', $b24RegistryUrlEnv ?: '');
}
if (!defined('B24_REGISTRY_URL_TEMPLATE')) {
    $b24RegistryUrlTemplateEnv = getenv('B24_REGISTRY_URL_TEMPLATE');
    define('B24_REGISTRY_URL_TEMPLATE', $b24RegistryUrlTemplateEnv ?: '');
}
if (!defined('B24_REGISTRY_FIELDS')) {
    $b24RegistryFieldsEnv = getenv('B24_REGISTRY_FIELDS');
    $b24RegistryFieldsData = $b24RegistryFieldsEnv ? json_decode($b24RegistryFieldsEnv, true) : null;
    define('B24_REGISTRY_FIELDS', is_array($b24RegistryFieldsData) ? $b24RegistryFieldsData : [
        'name'         => 'NAME',
        'number'       => '', // например PROPERTY_116 — номер согласования
        'company_crm'  => '', // например PROPERTY_101
        'company_text' => '', // например PROPERTY_102
        'document_type' => '', // например PROPERTY_111
        'contract_json' => '', // например PROPERTY_112 (служебные данные)
        'initiator'    => '', // например PROPERTY_103
        'responsible'  => '', // например PROPERTY_104
        'auditors'     => '', // например PROPERTY_105
        'created'      => '', // например PROPERTY_106
        'status'       => '', // например PROPERTY_107
        'task'         => '', // например PROPERTY_108
        'approver'     => '', // например PROPERTY_109
        'scan'         => '', // например PROPERTY_110
        'scan_final'   => '', // например PROPERTY_113
        'draft_files'  => '', // например PROPERTY_114
        'contract_file'=> '', // например PROPERTY_115 — подписанный договор файлом
    ]);
}
if (!defined('B24_REGISTRY_FIELD_FORMAT')) {
    define('B24_REGISTRY_FIELD_FORMAT', [
        'company_crm'  => 'crm',
        'company_text' => 'text',
        'document_type' => 'text',
        'number'       => 'text',
        'contract_json' => 'text',
        'initiator'    => 'user',
        'responsible'  => 'user',
        'auditors'     => 'text',
        'created'      => 'datetime',
        'status'       => 'text',
        'task'         => 'url',
        'approver'     => 'text',
        'scan'         => 'url',
        'scan_final'   => 'disk',
        'draft_files'  => 'disk_files',
        'contract_file'=> 'disk',
    ]);
}
/* Формат значения «Компания CRM»: prefix (CO_123) или id (123).
 * Пусто — подбирается автоматически при первой записи. */
if (!defined('B24_REGISTRY_CRM_MODE')) {
    $b24RegistryCrmModeEnv = getenv('B24_REGISTRY_CRM_MODE');
    define('B24_REGISTRY_CRM_MODE', $b24RegistryCrmModeEnv ? trim($b24RegistryCrmModeEnv) : '');
}

/* ------------------------------------------------------------------
 * 8. Прочее
 * ------------------------------------------------------------------ */
if (!defined('B24_SCAN_MAX_MB')) {
    define('B24_SCAN_MAX_MB', 10); // максимальный размер скана договора
}
if (!defined('B24_SCAN_EXTENSIONS')) {
    define('B24_SCAN_EXTENSIONS', ['pdf', 'jpg', 'jpeg', 'png']);
}
if (!defined('B24_VERSION_MAX_MB')) {
    define('B24_VERSION_MAX_MB', 20); // версия на подписание (Word и др.)
}
if (!defined('B24_VERSION_EXTENSIONS')) {
    define('B24_VERSION_EXTENSIONS', [
        'doc', 'docx', 'rtf', 'odt', 'pdf', 'xls', 'xlsx', 'txt',
    ]);
}
if (!defined('B24_TASK_TAG')) {
    define('B24_TASK_TAG', 'Согласование договора');
}
if (!defined('B24_TASK_RESULT_TEXT')) {
    define('B24_TASK_RESULT_TEXT', 'Договор согласован, файл во вложении.');
}
if (!defined('B24_DESCRIPTION_TEMPLATE_DEFAULT')) {
    define(
        'B24_DESCRIPTION_TEMPLATE_DEFAULT',
        "Добрый день, коллеги!\nПрошу согласовать, договор.\nФайл договора во вложении!"
    );
}
if (!defined('B24_SHOW_EXPAND_BUTTON')) {
    define('B24_SHOW_EXPAND_BUTTON', true);
}
if (!defined('B24_APP_URL')) {
    $b24AppUrlEnv = getenv('B24_APP_URL');
    define('B24_APP_URL', $b24AppUrlEnv !== false ? trim((string)$b24AppUrlEnv) : '');
}
if (!defined('B24_SCAN_FOLDER_ID')) {
    $b24ScanFolderEnv = getenv('B24_SCAN_FOLDER_ID');
    define('B24_SCAN_FOLDER_ID', $b24ScanFolderEnv !== false ? (int)$b24ScanFolderEnv : 0);
}
if (!defined('B24_SCAN_FOLDER_NAME')) {
    define('B24_SCAN_FOLDER_NAME', 'Сканы договоров');
}
if (!defined('B24_SCAN_TEMP_FOLDER_ID')) {
    $b24ScanTempFolderEnv = getenv('B24_SCAN_TEMP_FOLDER_ID');
    define('B24_SCAN_TEMP_FOLDER_ID', $b24ScanTempFolderEnv !== false ? (int)$b24ScanTempFolderEnv : 0);
}
if (!defined('B24_SCAN_TEMP_FOLDER_NAME')) {
    define('B24_SCAN_TEMP_FOLDER_NAME', 'Сканы (черновики)');
}

/* Черновики договора: не более 5 файлов, только документы и ZIP. */
if (!defined('B24_DRAFT_MAX_FILES')) {
    define('B24_DRAFT_MAX_FILES', 5);
}
if (!defined('B24_DRAFT_MAX_MB')) {
    define('B24_DRAFT_MAX_MB', 10);
}
if (!defined('B24_DRAFT_EXTENSIONS')) {
    define('B24_DRAFT_EXTENSIONS', [
        'txt', 'doc', 'docx', 'rtf', 'odt', 'pdf', 'xls', 'xlsx', 'csv', 'zip',
    ]);
}
if (!defined('B24_APP_VERSION')) {
    define('B24_APP_VERSION', '9.0');
}

/* ------------------------------------------------------------------
 * 3.0. Подключение к порталу
 * ------------------------------------------------------------------
 * Иногда Битрикс24 передаёт PROTOCOL=0 (http), хотя портал доступен
 * только по https — тогда соединение с портом 80 отклоняется.
 *
 * B24_PORTAL_SCHEME — принудительная схема: 'https' или 'http'.
 * B24_PORTAL_HOST   — адрес портала для REST, если он отличается от
 *                     домена, который передал Битрикс24 (например,
 *                     приложение и портал на одном сервере: 127.0.0.1).
 * B24_PORTAL_PORT   — нестандартный порт, например 8443 (0 — по схеме).
 * B24_SSL_VERIFY    — проверять SSL-сертификат (для IP/самоподписанного
 *                     можно временно выключить).
 */
if (!defined('B24_PORTAL_SCHEME')) {
    $b24PortalSchemeEnv = getenv('B24_PORTAL_SCHEME');
    define('B24_PORTAL_SCHEME', $b24PortalSchemeEnv ? strtolower(trim($b24PortalSchemeEnv)) : '');
}
if (!defined('B24_PORTAL_HOST')) {
    $b24PortalHostEnv = getenv('B24_PORTAL_HOST');
    define('B24_PORTAL_HOST', $b24PortalHostEnv ? trim($b24PortalHostEnv) : '');
}
if (!defined('B24_PORTAL_CONNECT_TO')) {
    $b24PortalConnectToEnv = getenv('B24_PORTAL_CONNECT_TO');
    define('B24_PORTAL_CONNECT_TO', $b24PortalConnectToEnv ? trim($b24PortalConnectToEnv) : '');
}
if (!defined('B24_PORTAL_PORT')) {
    $b24PortalPortEnv = getenv('B24_PORTAL_PORT');
    define('B24_PORTAL_PORT', $b24PortalPortEnv !== false ? (int)$b24PortalPortEnv : 0);
}
if (!defined('B24_SSL_VERIFY')) {
    $b24SslVerifyEnv = getenv('B24_SSL_VERIFY');
    define('B24_SSL_VERIFY', $b24SslVerifyEnv !== false ? (bool)(int)$b24SslVerifyEnv : true);
}
if (!defined('B24_USERS_CACHE_TTL')) {
    define('B24_USERS_CACHE_TTL', 600); // кеш списка сотрудников, секунд
}
if (!defined('B24_DEBUG')) {
    define('B24_DEBUG', false);
}
if (!defined('B24_VERIFY_INSTALL')) {
    define('B24_VERIFY_INSTALL', false);
}
