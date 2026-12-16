<?php
// ghl_middleware.php

header('Content-Type: application/json; charset=utf-8');

date_default_timezone_set('UTC');

// ========= CONFIG =========
const LOG_FILE          = __DIR__ . '/ghl_middleware.log';
const CAPISOFT_ENDPOINT = 'https://api-3.capisoftware.com.mx/eu/capi-b/public/api/services/social_media/catch';
const CAPISOFT_TOKEN    = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJSUzI1NiIsImp0aSI6IjQ2YzkxZWFjMmI3ZDc3MTFkNTU3OWY1MGM0MWE3OTNjMjAzOTMzMTQzMDBmNzc1ODMyNGU2YmIyMmRmYjBjMGQzMjBhZTkyNzllOTViODRhIn0.eyJhdWQiOiIzIiwianRpIjoiNDZjOTFlYWMyYjdkNzcxMWQ1NTc5ZjUwYzQxYTc5M2MyMDM5MzMxNDMwMGY3NzU4MzI0ZTZiYjIyZGZiMGMwZDMyMGFlOTI3OWU5NWI4NGEiLCJpYXQiOjE3NDkxNjc5NTYsIm5iZiI6MTc0OTE2Nzk1NiwiZXhwIjoxODkzNDU1OTU2LCJzdWIiOiIzMCIsInNjb3BlcyI6W119.efu0FNk1f5XAEYUFCeKOtRbrpi4gyX5xd_0zhwSu5eesHuAjgH-kKfD3Ef8qKh9kJJyOAsLKiFlmzGUXz0-2yXynvLijcuPfV0r9YXEDdNlB3l58-N4tIWyPr1gwrwNxrcSQBIH2gXNIpqFhEaUJxxS0qMnZIdgcVaeWdtVCOJTlq9sSOYNEp0N6wlqDRUk9xzRQ_dv1zvQZ1R3CMjwt-UAASEYZq518SMTcMFP_MhYisoHjFC22cODFSH5sxa89R680eTod0DQX28HKfDjy0c0erCrbzW0Ij5X0b1-UOE_qiojO0GxKcpyf7_HUWCXyoKVQQf6iW5f8cD7WYITYJcM_JjVUEbXn3s8gu-ktL8T1Ah303UCGxtKGjbWIwP68antOznWJcHIbMGJ9l_rbbHiY3NZD0ypiD9YGwsc_6Sl0aN-DPdU7q9W-PLqM8bHBORgPjlUt-jmfUlrfeRfZhtuFdpJxn5kOhIN3ClyoVztUYwX9EK_ad-mtf4qgkwaVDhAwoeWwpZU9AAAVUZv5xT9X5IEJZ5TbxlUFKWg9TlLPGMwIUAoalferbCNdWopoChE874KkHpPjvM0ONBN863HuBJlG7FePi7Nh-jlUWP4qefSWF8L8Id6GO9BeXUcpXbPHelpQR3oni1X_SHKTbeR_ShWSD168s1OkTy03qwY';

// ===== Project map: ID Proyecto CAPISoft => nombre legible =====
const PROJECT_MAP = [
    // Proyectos CDMX
    1  => 'JUÁREZ',
    2  => 'LIVERPOOL',
    5  => 'CHILPANCINGO',
    12 => 'VASCONCELOS',
    13 => 'HAMBURGO',
    19 => 'TABACALERA',
];

// Mapeo local por correo del owner (explícito o legacy) => responsable_id
$OWNER_EMAIL_TO_RESPONSABLE_ID = [
    // ASESORES CDMX
    'jarceo@estrategiaurbana.com.mx'    => 63,
    'rsantiago@estrategiaurbana.com.mx' => 65,
    'djalife@estrategiaurbana.com.mx'   => 141,
    'ssantos@estrategiaurbana.com.mx'   => 142,
    'dgonzalez@estrategiaurbana.com.mx' => 233,
    'jgomez@estrategiaurbana.com.mx'    => 250,
    'gherrera@estrategiaurbana.com.mx'  => 263,
];

// ========= HELPERS =========
function log_line(array $arr): void
{
    $line = json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    file_put_contents(LOG_FILE, $line . PHP_EOL, FILE_APPEND);
}

function safe_str($value): ?string
{
    if (is_array($value) || is_object($value)) {
        return null;
    }

    $value = trim((string) $value);

    return $value === '' ? null : $value;
}

/**
 * Normaliza nombres técnicos y etiquetas visibles de GHL.
 *
 * Ejemplos:
 * - "ID Proyecto CAPISoft"                   => id_proyecto_capisoft
 * - "Plataforma de Origen (utm_source)"     => plataforma_de_origen_utm_source
 * - "contact.presupuesto_aproximado"        => contact_presupuesto_aproximado
 */
function normalize_field_key($key): string
{
    $key = trim((string) $key);

    if (function_exists('iconv')) {
        $transliterated = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key);
        if ($transliterated !== false) {
            $key = $transliterated;
        }
    }

    $key = strtolower($key);
    $key = preg_replace('/[^a-z0-9]+/', '_', $key);

    return trim((string) $key, '_');
}

function is_list_array(array $value): bool
{
    if ($value === []) {
        return true;
    }

    return array_keys($value) === range(0, count($value) - 1);
}

/**
 * Obtiene un valor escalar desde las distintas formas que puede usar GHL.
 */
function scalarize_field_value($value)
{
    if ($value === null) {
        return null;
    }

    if (is_string($value) || is_int($value) || is_float($value)) {
        return $value;
    }

    if (is_bool($value)) {
        return $value ? '1' : '0';
    }

    if (is_object($value)) {
        $value = (array) $value;
    }

    if (! is_array($value)) {
        return null;
    }

    foreach (['value', 'fieldValue', 'field_value', 'selectedValue', 'selected_value'] as $valueKey) {
        if (array_key_exists($valueKey, $value)) {
            return scalarize_field_value($value[$valueKey]);
        }
    }

    if (is_list_array($value)) {
        $values = [];

        foreach ($value as $item) {
            $scalar = scalarize_field_value($item);
            if ($scalar !== null && trim((string) $scalar) !== '') {
                $values[] = trim((string) $scalar);
            }
        }

        if (count($values) === 1) {
            return $values[0];
        }

        if (count($values) > 1) {
            return implode(', ', $values);
        }
    }

    return null;
}

function field_value_present($value): bool
{
    $value = scalarize_field_value($value);

    return $value !== null && trim((string) $value) !== '';
}

/**
 * Agrega una entrada normalizada al índice de campos.
 */
function add_field_entry(array &$entries, string $source, $key, $value): void
{
    $scalar = scalarize_field_value($value);

    if ($scalar === null || trim((string) $scalar) === '') {
        return;
    }

    $entries[] = [
        'source'         => $source,
        'key'            => (string) $key,
        'normalized_key' => normalize_field_key($key),
        'value'          => $scalar,
    ];
}

/**
 * Construye un índice común para campos enviados como:
 * - claves directas del payload;
 * - claves dentro de contact;
 * - objetos asociativos customFields/custom_fields;
 * - listas [{name/key/fieldKey/label, value}].
 */
function collect_field_entries(array $payload): array
{
    $entries = [];

    foreach ($payload as $key => $value) {
        if (in_array($key, ['contact', 'customFields', 'custom_fields', 'user'], true)) {
            continue;
        }

        add_field_entry($entries, (string) $key, $key, $value);
    }

    if (isset($payload['contact']) && is_array($payload['contact'])) {
        foreach ($payload['contact'] as $key => $value) {
            if (in_array($key, ['customFields', 'custom_fields', 'attributionSource'], true)) {
                continue;
            }

            add_field_entry($entries, 'contact.' . $key, $key, $value);
        }
    }

    $containers = [
        'customFields'          => $payload['customFields'] ?? null,
        'custom_fields'         => $payload['custom_fields'] ?? null,
        'contact.customFields'  => $payload['contact']['customFields'] ?? null,
        'contact.custom_fields' => $payload['contact']['custom_fields'] ?? null,
    ];

    foreach ($containers as $containerSource => $fields) {
        if (! is_array($fields)) {
            continue;
        }

        // Objeto asociativo: {"presupuesto_aproximado": "..."}
        if (! is_list_array($fields)) {
            foreach ($fields as $fieldKey => $fieldValue) {
                add_field_entry(
                    $entries,
                    $containerSource . '.' . $fieldKey,
                    $fieldKey,
                    $fieldValue
                );
            }
        }

        // Lista: [{"name":"Presupuesto aproximado","value":"..."}]
        foreach ($fields as $index => $field) {
            if (is_object($field)) {
                $field = (array) $field;
            }

            if (! is_array($field)) {
                continue;
            }

            $descriptor = $field['key'] ?? $field['name'] ?? $field['fieldKey'] ?? $field['field_key'] ?? $field['label'] ?? null;

            if ($descriptor === null) {
                continue;
            }

            $rawValue = $field['value'] ?? $field['fieldValue'] ?? $field['field_value'] ?? $field['selectedValue'] ?? $field['selected_value'] ?? null;

            add_field_entry(
                $entries,
                $containerSource . '[' . $index . '].' . $descriptor,
                $descriptor,
                $rawValue
            );
        }
    }

    return $entries;
}

/**
 * Resuelve un campo semántico mediante una lista ordenada de aliases.
 * Los aliases actuales se colocan antes de los nombres legacy.
 *
 * @return array{value:mixed,source:?string,alias:?string}
 */
function resolve_field(array $entries, array $aliases): array
{
    foreach ($aliases as $alias) {
        $normalizedAlias = normalize_field_key($alias);

        foreach ($entries as $entry) {
            $candidateKeys = [$entry['normalized_key']];

            // Permite comparar contact.campo con el alias simple campo.
            if (strpos($entry['normalized_key'], 'contact_') === 0) {
                $candidateKeys[] = substr($entry['normalized_key'], strlen('contact_'));
            }

            if (
                in_array($normalizedAlias, $candidateKeys, true)
                && field_value_present($entry['value'])
            ) {
                return [
                    'value'  => $entry['value'],
                    'source' => $entry['source'],
                    'alias'  => $alias,
                ];
            }
        }
    }

    return [
        'value'  => null,
        'source' => null,
        'alias'  => null,
    ];
}

/**
 * Resuelve exclusivamente el owner explícito sin descartar estructuras inválidas.
 * Un valor ausente, null o vacío permite fallback; una estructura incorrecta no.
 * Se conserva la compatibilidad con los wrappers de valores ya soportados.
 */
function explicit_owner_value($raw): array
{
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return ['value' => null, 'invalid' => false];
    }

    if (is_string($raw)) {
        return ['value' => trim($raw), 'invalid' => false];
    }

    if (is_array($raw)) {
        foreach (['value', 'fieldValue', 'field_value', 'selectedValue', 'selected_value'] as $key) {
            if (array_key_exists($key, $raw)) {
                return explicit_owner_value($raw[$key]);
            }
        }

        // Compatibilidad con listas de un único valor; nunca con múltiples owners.
        if (is_list_array($raw) && count($raw) === 1) {
            return explicit_owner_value($raw[0]);
        }
    }

    return ['value' => null, 'invalid' => true];
}

/**
 * Busca owner_email en orden explícito de prioridad, sin alterar el parser general.
 * La primera fuente no vacía (válida o inválida) es autoritativa.
 */
function resolve_explicit_owner(array $payload): array
{
    $candidates = [];
    $contact = isset($payload['contact']) && is_array($payload['contact'])
        ? $payload['contact'] : [];

    // Campo raíz > datos personalizados del workflow > contacto > custom fields.
    $containers = [
        ''                     => $payload,
        'customData'           => $payload['customData'] ?? null,
        'custom_data'          => $payload['custom_data'] ?? null,
        'contact'              => $contact,
        'customFields'         => $payload['customFields'] ?? null,
        'custom_fields'        => $payload['custom_fields'] ?? null,
        'contact.customData'   => $contact['customData'] ?? null,
        'contact.custom_data'  => $contact['custom_data'] ?? null,
        'contact.customFields' => $contact['customFields'] ?? null,
        'contact.custom_fields'=> $contact['custom_fields'] ?? null,
    ];

    foreach ($containers as $source => $fields) {
        if (!is_array($fields)) {
            continue;
        }

        // La clave exacta tiene prioridad sobre variantes normalizadas.
        if (array_key_exists('owner_email', $fields)) {
            $candidates[] = [
                'source' => $source === '' ? 'owner_email' : $source . '.owner_email',
                'raw'    => $fields['owner_email'],
            ];
        }

        foreach ($fields as $key => $value) {
            if ($key === 'owner_email') {
                continue;
            }
            $normalized = normalize_field_key($key);
            if ($normalized === 'owner_email' || $normalized === 'contact_owner_email') {
                $candidates[] = [
                    'source' => $source === '' ? (string) $key : $source . '.' . $key,
                    'raw'    => $value,
                ];
            }
        }

        // Los contenedores personalizados también pueden ser listas de campos.
        if ($source === '' || $source === 'contact') {
            continue;
        }
        foreach ($fields as $index => $field) {
            if (!is_array($field)) {
                continue;
            }
            $descriptor = $field['key'] ?? $field['name'] ?? $field['fieldKey']
                ?? $field['field_key'] ?? $field['label'] ?? null;
            if (!is_string($descriptor) || !in_array(normalize_field_key($descriptor), ['owner_email', 'contact_owner_email'], true)) {
                continue;
            }
            // Conservar la presencia de un valor incluso si su estructura es inválida.
            $raw = $field['value'] ?? $field['fieldValue'] ?? $field['field_value']
                ?? $field['selectedValue'] ?? $field['selected_value'] ?? null;
            $candidates[] = [
                'source' => $source . '[' . $index . '].' . $descriptor,
                'raw'    => $raw,
            ];
        }
    }

    foreach ($candidates as $candidate) {
        $resolved = explicit_owner_value($candidate['raw']);
        if ($resolved['invalid'] || $resolved['value'] !== null) {
            return [
                'value'   => $resolved['value'],
                'source'  => $candidate['source'],
                'alias'   => 'owner_email',
                'invalid' => $resolved['invalid'],
            ];
        }
    }

    return ['value' => null, 'source' => null, 'alias' => null, 'invalid' => false];
}

function resolution_meta(array $resolved): array
{
    return [
        'source' => $resolved['source'] ?? null,
        'alias'  => $resolved['alias'] ?? null,
        'found'  => field_value_present($resolved['value'] ?? null),
    ];
}

function parse_project_id($value): ?int
{
    $value = scalarize_field_value($value);

    if ($value === null) {
        return null;
    }

    $value = trim((string) $value);

    if ($value === '') {
        return null;
    }

    if (ctype_digit($value)) {
        $projectId = (int) $value;
        return $projectId > 0 ? $projectId : null;
    }

    // También tolera valores como "5 - CHILPANCINGO".
    if (preg_match('/^\s*(\d+)\b/u', $value, $matches)) {
        $projectId = (int) $matches[1];
        return $projectId > 0 ? $projectId : null;
    }

    return null;
}

/**
 * Fallback controlado: convierte Proyecto relacionado a ID únicamente cuando
 * coincide de forma inequívoca con PROJECT_MAP.
 */
function project_id_from_related_name($value): ?int
{
    $value = safe_str($value);

    if ($value === null || is_numeric($value)) {
        return null;
    }

    $normalizedValue = normalize_field_key($value);

    if (strpos($normalizedValue, 'proyecto_') === 0) {
        $normalizedValue = substr($normalizedValue, strlen('proyecto_'));
    }

    foreach (PROJECT_MAP as $projectId => $projectName) {
        if ($normalizedValue === normalize_field_key($projectName)) {
            return (int) $projectId;
        }
    }

    return null;
}

function normalize_platform($value): string
{
    $s = strtolower(trim((string) $value));

    if ($s === 'fb' || $s === 'facebook') {
        return 'facebook';
    }

    if ($s === 'ig' || $s === 'insta' || $s === 'instagram') {
        return 'instagram';
    }

    if ($s === 'meta') {
        return 'facebook';
    }

    if ($s === 'google' || $s === 'googleads' || $s === 'google ads' || $s === 'gads') {
        return 'google';
    }

    if ($s === 'manual ghl' || $s === 'manual_ghl' || $s === 'ghl' || $s === 'manual') {
        return 'Manual GHL';
    }

    if ($s === 'web' || $s === 'landing') {
        return $s;
    }

    if ($s === '' || $s === 'unknown') {
        return 'unknown';
    }

    return $s;
}

function detect_platform_from_ghl(array $payload, ?string $fallback = null): string
{
    // 1) First-touch real de GHL.
    $src = $payload['contact']['attributionSource']['source'] ?? null;

    // 2) Campos controlados por workflow para altas manuales.
    if (! field_value_present($src)) {
        $src = $payload['capisoft_platform'] ?? null;
    }

    if (! field_value_present($src)) {
        $src = $payload['capisoft_manual_platform'] ?? null;
    }

    // 3) Campo explícito platform.
    if (! field_value_present($src)) {
        $src = $payload['platform'] ?? null;
    }

    // 4) Fuente del contacto.
    if (! field_value_present($src)) {
        $src = $payload['contact_source'] ?? null;
    }

    // 5) La UTM source resuelta es el fallback de negocio.
    if (! field_value_present($src)) {
        $src = $fallback;
    }

    return normalize_platform($src);
}

function capisoft_post(array $payload, string $token): array
{
    $ch = curl_init(CAPISOFT_ENDPOINT);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt(
        $ch,
        CURLOPT_POSTFIELDS,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );

    $headers = ['Content-Type: application/json'];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

    $respBody = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    return [$httpCode, $respBody, $curlErr];
}

function get_token(): string
{
    // 1) Variable de entorno.
    $token = getenv('CAPISOFT_TOKEN');
    if (is_string($token) && trim($token) !== '') {
        return trim($token);
    }

    // 2) Archivo local de configuración.
    $fallback = __DIR__ . '/capisoft_config.php';
    if (file_exists($fallback)) {
        $config = include $fallback;
        if (is_array($config) && ! empty($config['CAPISOFT_TOKEN'])) {
            return trim((string) $config['CAPISOFT_TOKEN']);
        }
    }

    // 3) Constante embebida, si fue reemplazada por un token real.
    if (CAPISOFT_TOKEN !== '' && CAPISOFT_TOKEN !== 'CAPISOFT_TOKEN') {
        return CAPISOFT_TOKEN;
    }

    return '';
}

// ========= MAIN =========
$raw     = file_get_contents('php://input');
$payload = json_decode($raw, true);

if (! is_array($payload)) {
    http_response_code(400);
    echo json_encode([
        'status'  => 'error',
        'message' => 'JSON inválido',
    ]);
    exit;
}

$fieldEntries = collect_field_entries($payload);

// ========= RESOLUCIÓN DE CAMPOS =========
// Identidad
$fullNameField = resolve_field($fieldEntries, [
    'full_name',
    'fullname',
    'fullName',
    'Nombre completo',
    'contact_name',
]);

$firstNameField = resolve_field($fieldEntries, [
    'first_name',
    'firstName',
    'Nombre',
]);

$lastNameField = resolve_field($fieldEntries, [
    'last_name',
    'lastName',
    'Apellido',
]);

$fullName = safe_str($fullNameField['value']);
if ($fullName === null) {
    $fullName = safe_str(
        trim(
            (string) ($firstNameField['value'] ?? '')
            . ' '
            . (string) ($lastNameField['value'] ?? '')
        )
    );

    if ($fullName !== null) {
        $fullNameField = [
            'value'  => $fullName,
            'source' => trim(
                (string) ($firstNameField['source'] ?? '')
                . '+'
                . (string) ($lastNameField['source'] ?? ''),
                '+'
            ),
            'alias'  => 'first_name + last_name',
        ];
    }
}

$emailField = resolve_field($fieldEntries, [
    'email',
    'Correo electrónico',
    'correo_electronico',
]);

$phoneField = resolve_field($fieldEntries, [
    'phone',
    'phone_number',
    'Teléfono',
    'telefono',
]);

$email = safe_str($emailField['value']);
$phone = safe_str($phoneField['value']);

// Proyecto
$projectIdField = resolve_field($fieldEntries, [
    // Nombre actual
    'id_proyecto_capisoft',
    'ID Proyecto CAPISoft',

    // Compatibilidad legacy
    'capisoft_id_project',
    'capisoft_project_id',
    'proyecto_id',
    'project_id',
]);

$projectRelatedField = resolve_field($fieldEntries, [
    // Nombre actual
    'proyecto_relacionado',
    'Proyecto relacionado',

    // Compatibilidad legacy
    'project_related',
    'related_project',
    'project_name',
]);

$projectId            = parse_project_id($projectIdField['value']);
$projectRelated       = safe_str($projectRelatedField['value']);
$projectIdFromRelated = project_id_from_related_name($projectRelated);

if ($projectId === null && $projectIdFromRelated !== null) {
    $projectId      = $projectIdFromRelated;
    $projectIdField = [
        'value'  => $projectIdFromRelated,
        'source' => ($projectRelatedField['source'] ?? 'proyecto_relacionado') . ' [fallback por nombre]',
        'alias'  => 'Proyecto relacionado -> PROJECT_MAP',
    ];
}

$projectName = ($projectId !== null && isset(PROJECT_MAP[$projectId]))
    ? PROJECT_MAP[$projectId]
    : null;

$projectConsistencyWarning = null;
if (
    $projectId !== null
    && $projectIdFromRelated !== null
    && $projectId !== $projectIdFromRelated
) {
    $projectConsistencyWarning = sprintf(
        'ID Proyecto CAPISoft=%d no coincide con Proyecto relacionado=%s (ID inferido=%d)',
        $projectId,
        (string) $projectRelated,
        $projectIdFromRelated
    );
}

// Perfil comercial
$clientBudgetField = resolve_field($fieldEntries, [
    // Nombre actual
    'presupuesto_aproximado',
    'Presupuesto aproximado',

    // Compatibilidad legacy
    'client_budget',
    'budget',
    'monto_de_inversion',
]);

$clientTypeField = resolve_field($fieldEntries, [
    // Nombre actual
    'tipo_de_cliente',
    'Tipo de cliente',

    // Compatibilidad legacy
    'client_type',
    'perfil_del_cliente',
    'perfil_cliente',
]);

$purchaseIntentField = resolve_field($fieldEntries, [
    // Nombre actual
    'intencion_de_compra',
    'Intención de compra',

    // Compatibilidad legacy
    'purchase_intention',
    'purchase_intent',
    'buying_intent',
    'motivo_de_compra',
]);

$contactMethodField = resolve_field($fieldEntries, [
    'contact_method',
    'medio_preferido_de_contacto',
    'Medio preferido de contacto',
    'primer_contacto',
]);

$clientBudget   = safe_str($clientBudgetField['value']);
$clientType     = safe_str($clientTypeField['value']);
$purchaseIntent = safe_str($purchaseIntentField['value']);
$contactMethod  = safe_str($contactMethodField['value']);

// Atribución: nombres actuales + compatibilidad con claves históricas.
$utmSourceField = resolve_field($fieldEntries, [
    // Nombre actual
    'plataforma_de_origen_utm_source',
    'Plataforma de Origen (utm_source)',
    'plataforma_de_origen',

    // Compatibilidad legacy / estándar
    'utm_source',
]);

$utmCampaignField = resolve_field($fieldEntries, [
    // Nombre actual
    'campana_de_origen_utm_campaign',
    'Campaña de Origen (utm_campaign)',
    'campana_de_origen',

    // Compatibilidad legacy / estándar
    'utm_campaign',
]);

$utmMediumField = resolve_field($fieldEntries, [
    // Nombre actual
    'conjunto_de_anuncios_de_origen_utm_medium',
    'Conjunto de Anuncios de Origen (utm_medium)',
    'conjunto_de_anuncios_de_origen',

    // Compatibilidad legacy / estándar
    'utm_medium',
    'utm_adset',
]);

$utmContentField = resolve_field($fieldEntries, [
    // Nombre actual
    'anuncio_de_origen_utm_content',
    'Anuncio de Origen (utm_content)',
    'anuncio_de_origen',

    // Compatibilidad legacy / estándar
    'utm_content',
    'utm_adname',
]);

$utmSource   = safe_str($utmSourceField['value']);
$utmCampaign = safe_str($utmCampaignField['value']);
$utmMedium   = safe_str($utmMediumField['value']);
$utmContent  = safe_str($utmContentField['value']);

// ========= OWNER / RESPONSABLE =========

// 1. Fuente prioritaria: contrato explícito del workflow.
$ownerEmailField = resolve_explicit_owner($payload);
$ownerExplicitInvalid = $ownerEmailField['invalid'];
$ownerEmail = safe_str($ownerEmailField['value']);

// Fuente estándar de GHL, disponible para retrocompatibilidad.
$standardOwnerEmail = safe_str(
    $payload['user']['email'] ?? null
);

// 2. Fallback: datos estándar de GHL.
if (!$ownerExplicitInvalid && $ownerEmail === null && $standardOwnerEmail !== null) {
    $ownerEmail = $standardOwnerEmail;

    $ownerEmailField = [
        'value'  => $ownerEmail,
        'source' => 'user.email',
        'alias'  => 'user.email',
    ];
}

// 3. Fallback: contratos legacy.
if (!$ownerExplicitInvalid && $ownerEmail === null) {
    $ownerEmailField = resolve_field($fieldEntries, [
        'user_email',
        'assigned_user_email',
    ]);

    $ownerEmail = safe_str($ownerEmailField['value']);
}

// 4. Normalización del correo.
if ($ownerEmail !== null) {
    $ownerEmail = strtolower($ownerEmail);
}

if ($standardOwnerEmail !== null) {
    $standardOwnerEmail = strtolower($standardOwnerEmail);
}

// 5. Reconciliación mediante diccionario local.
$responsableId = (
    $ownerEmail !== null &&
    isset($OWNER_EMAIL_TO_RESPONSABLE_ID[$ownerEmail])
)
    ? (int) $OWNER_EMAIL_TO_RESPONSABLE_ID[$ownerEmail]
    : null;

// Diagnóstico adicional sin cambiar el mensaje histórico de validación.
$ownerResolutionError = $ownerExplicitInvalid ? 'invalid_explicit_owner_structure' : null;

// 6. Detección de inconsistencias entre fuentes.
$ownerConsistencyWarning = null;

if (
    ($ownerEmailField['alias'] ?? null) === 'owner_email'
    && $ownerEmail !== null
    && $standardOwnerEmail !== null
    && $ownerEmail !== $standardOwnerEmail
) {
    $ownerConsistencyWarning = sprintf(
        'owner_email=%s no coincide con user.email=%s',
        $ownerEmail,
        $standardOwnerEmail
    );
}

// Plataforma final para CAPISoft.
$platform = detect_platform_from_ghl($payload, $utmSource ?: 'unknown');

$createTime = gmdate('Y-m-d H:i:s');

$fieldResolution = [
    'full_name'       => resolution_meta($fullNameField),
    'email'           => resolution_meta($emailField),
    'phone'           => resolution_meta($phoneField),
    'project_id'      => resolution_meta($projectIdField),
    'project_related' => resolution_meta($projectRelatedField),
    'client_budget'   => resolution_meta($clientBudgetField),
    'client_type'     => resolution_meta($clientTypeField),
    'purchase_intent' => resolution_meta($purchaseIntentField),
    'contact_method'  => resolution_meta($contactMethodField),
    'utm_source'      => resolution_meta($utmSourceField),
    'utm_campaign'    => resolution_meta($utmCampaignField),
    'utm_medium'      => resolution_meta($utmMediumField),
    'utm_content'     => resolution_meta($utmContentField),
    'owner_email'     => resolution_meta($ownerEmailField),
];

$missingOptionalFields = [];
foreach ([
    'project_related' => $projectRelated,
    'client_budget'   => $clientBudget,
    'client_type'     => $clientType,
    'purchase_intent' => $purchaseIntent,
    'contact_method'  => $contactMethod,
    'utm_source'      => $utmSource,
    'utm_campaign'    => $utmCampaign,
    'utm_medium'      => $utmMedium,
    'utm_content'     => $utmContent,
] as $fieldName => $fieldValue) {
    if (! field_value_present($fieldValue)) {
        $missingOptionalFields[] = $fieldName;
    }
}

// ========= LOG DE ENTRADA =========
log_line([
    'ts'                          => gmdate('c'),
    'type'                        => 'incoming',
    'ip'                          => $_SERVER['REMOTE_ADDR'] ?? null,
    'contact_id'                  => $payload['contact_id'] ?? ($payload['contact']['id'] ?? null),
    'owner_email'                 => $ownerEmail,
    'responsable_id'              => $responsableId,
    'project_id'                  => $projectId,
    'project_name'                => $projectName,
    'project_related'             => $projectRelated,
    'project_consistency_warning' => $projectConsistencyWarning,
    'owner_consistency_warning'   => $ownerConsistencyWarning,
    'owner_resolution_error'     => $ownerResolutionError,
    'contact_source'              => $payload['contact_source'] ?? null,
    'attrib_source'               => $payload['contact']['attributionSource']['source'] ?? null,
    'platform_final'              => $platform,
    'field_resolution'            => $fieldResolution,
    'missing_optional_fields'     => $missingOptionalFields,
]);

// ========= VALIDACIONES MÍNIMAS =========
$errors = [];

if ($fullName === null) {
    $errors[] = 'fullname missing';
}

if ($projectId === null) {
    $errors[] = 'proyecto_id missing';
} elseif ($projectName === null) {
    $errors[] = 'proyecto_id not supported in PROJECT_MAP';
}

if ($responsableId === null) {
    $errors[] = 'responsable_id missing (mapeo por user.email)';
}

if ($email === null && $phone === null) {
    $errors[] = 'necesitas email o phone';
}

if ($errors) {
    log_line([
        'ts'                          => gmdate('c'),
        'type'                        => 'validation_error',
        'errors'                      => $errors,
        'owner_email'                 => $ownerEmail,
        'responsable_id'              => $responsableId,
        'project_id'                  => $projectId,
        'project_name'                => $projectName,
        'project_related'             => $projectRelated,
        'project_consistency_warning' => $projectConsistencyWarning,
        'owner_consistency_warning'   => $ownerConsistencyWarning,
        'owner_resolution_error'     => $ownerResolutionError,
        'field_resolution'            => $fieldResolution,
        'missing_optional_fields'     => $missingOptionalFields,
    ]);

    http_response_code(422);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Validación falló',
        'errors'  => $errors,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ========= PAYLOAD CAPISOFT =========
$capisoftPayload = [
    'fullname'           => $fullName,
    'email'              => $email,
    'phone'              => $phone,
    'project'            => (int) $projectId,
    'responsable_id'     => (int) $responsableId,
    'create_time'        => $createTime,
    'platform'           => $platform,

    // Tracking
    'utm_source'         => $utmSource,
    'utm_medium'         => $utmMedium,
    'utm_campaign'       => $utmCampaign,
    'utm_content'        => $utmContent,

    // Perfil comercial
    'perfil_del_cliente' => $clientType,
    'primer_contacto'    => $contactMethod,
    'monto_de_inversion' => $clientBudget,
    'motivo_de_compra'   => $purchaseIntent,
];

// ========= ENVÍO A CAPISOFT =========
$token                           = get_token();
[$httpCode, $respBody, $curlErr] = capisoft_post($capisoftPayload, $token);

log_line([
    'ts'                          => gmdate('c'),
    'type'                        => 'capisoft_response',
    'project_id'                  => $projectId,
    'project_name'                => $projectName,
    'project_related'             => $projectRelated,
    'project_consistency_warning' => $projectConsistencyWarning,
    'owner_consistency_warning'   => $ownerConsistencyWarning,
    'owner_resolution_error'     => $ownerResolutionError,
    'httpCode'                    => $httpCode,
    'curlErr'                     => $curlErr ?: null,
    'respBody'                    => $respBody,
    'sent'                        => $capisoftPayload,
]);

// ========= RESPUESTA A GHL =========
if ($curlErr || $httpCode >= 400) {
    http_response_code(502);
    echo json_encode([
        'status'   => 'error',
        'message'  => 'CAPISoft error',
        'capisoft' => [
            'httpCode' => $httpCode,
            'curlErr'  => $curlErr ?: null,
            'body'     => $respBody,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'status'   => 'ok',
    'message'  => 'Webhook procesado',
    'project'  => [
        'id'      => $projectId,
        'name'    => $projectName,
        'related' => $projectRelated,
    ],
    'capisoft' => [
        'httpCode' => $httpCode,
        'curlErr'  => $curlErr ?: null,
        'body'     => $respBody,
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
