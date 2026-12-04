<?php
declare(strict_types=1);

/**
 * Webhook independiente: GoHighLevel -> SendPulse / wa_bienvenida_nuevo_2b
 *
 * INSTALACIÓN:
 *   Colocar junto a bootstrap_env.php (p. ej. /ghl/v2/cronjobs/).
 *   NO modifica ni incluye sendpulse_outbound_v2.php.
 *
 * VARIABLES EN .env existente (al nivel que espera bootstrap_env.php):
 *   SP_API_KEY=...
 *   GHL_TOKEN=...
 *   SP_BIENVENIDA_2B_WEBHOOK_TOKEN=<token_aleatorio_largo>
 *   SP_BIENVENIDA_2B_LIVE_ENABLED=1
 *
 * GHL Custom Webhook:
 *   POST /ghl/v2/cronjobs/sendpulse_bienvenida_2b.php
 *   Header: X-Webhook-Token: <token_aleatorio_largo>
 *   Content-Type: application/json
 *   Body JSON: contact_id y customData.proyecto_relacionado
 *   phone, full_name, etc. son opcionales; se prefiere GHL como origen del contacto.
 *
 * COMPORTAMIENTO:
 *   - Lee el contacto real y su assignedTo desde GHL.
 *   - Crea / encuentra suscriptor SendPulse y asigna al operador correspondiente.
 *   - Envía la plantilla 2b (variable desarrollo) con 2 respuestas rápidas.
 *   - No tiene bifurcación por horarios, no envía OOO y no escribe storage/cron V2.
 *   - Cada POST válido puede generar un envío (evitar reintentos duplicados en GHL).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('America/Mexico_City');

const B2B_GHL_CONTACTS_ENDPOINT = 'https://services.leadconnectorhq.com/contacts/';
const B2B_GHL_LOCATION_ID = '2cOAVW7auz2agTWyCnxF';
const B2B_GHL_API_VERSION = '2021-07-28';

const B2B_SP_BOT_ID = '699c711bc687e92ca105ad00';
const B2B_SP_CONTACTS_ENDPOINT = 'https://api.sendpulse.com/whatsapp/contacts';
const B2B_SP_GET_BY_PHONE_ENDPOINT = 'https://api.sendpulse.com/whatsapp/contacts/getByPhone';
const B2B_SP_ASSIGN_OPERATOR_ENDPOINT = 'https://api.sendpulse.com/whatsapp/contacts/operators/assign';
const B2B_SP_SEND_TEMPLATE_ENDPOINT = 'https://api.sendpulse.com/whatsapp/contacts/sendTemplateByPhone';

const B2B_TEMPLATE_NAME = 'wa_bienvenida_nuevo_2b';
const B2B_TEMPLATE_LANG = 'es';
const B2B_CHAIN_SEND_INFO = '69dc1d59bedb6a32670db7c0';    // Botón 0: Enviar información
const B2B_CHAIN_REQUEST_CALL = '6af66c5b29aae7329f0c9b4f'; // Botón 1: Solicitar llamada

// Mapeo de usuarios GHL a operadores SendPulse, igual que en el webhook V2 vigente.
const B2B_GHL_TO_SP_OPERATOR = [
    'wiEh4slRyJ4kcTrvmbaX' => 9357104, // Juan Arceo
    'PCmfjjFzA0M7T0FJeHJS' => 9363553, // Raúl Santiago
    'rmnpri2YtCeVlkjwMKk8' => 9357058, // Denisse Jalife
    'VFd98tdUzrwHPFw71bZW' => 9357138, // Sofía Santos
    'XJFKjmrZwSILCLAxIA3U' => 9393113, // Diana González
    'sfjhuDtLVQBJHH7bS5FZ' => 9553503, // María Herrera
];

function b2b_log(string $message): void
{
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log('[sendpulse_bienvenida_2b] ' . $message);
        return;
    }
    @file_put_contents(
        $dir . '/sendpulse_bienvenida_2b.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function b2b_respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function b2b_phone(string $input): string
{
    $phone = preg_replace('/\D+/', '', $input) ?? '';
    if (strlen($phone) === 10) {
        return '52' . $phone;
    }
    if ((strlen($phone) === 12 && str_starts_with($phone, '52')) ||
        (strlen($phone) === 13 && str_starts_with($phone, '521'))) {
        return $phone;
    }
    // Mantiene la política existente del V2 para números de otros países.
    return $phone;
}

/** @return array{status:int, decoded:mixed, error:string} */
function b2b_http_request(string $method, string $url, ?array $body, array $headers): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize cURL');
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = (string) curl_error($ch);
    curl_close($ch);

    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return ['status' => $status, 'decoded' => $decoded, 'error' => $error];
}

function b2b_sp_request(string $method, string $url, ?array $body, string $spKey): array
{
    return b2b_http_request($method, $url, $body, ['Authorization: Bearer ' . $spKey]);
}

function b2b_success_status(array $response): bool
{
    return $response['status'] >= 200 && $response['status'] < 300;
}

function b2b_assignment_success(array $response): bool
{
    $decoded = $response['decoded'];
    return b2b_success_status($response)
        && is_array($decoded)
        && ($decoded['success'] ?? false) === true
        && ($decoded['data'] ?? false) === true;
}

function b2b_template_payload(string $phone, string $development): array
{
    return [
        'bot_id' => B2B_SP_BOT_ID,
        'phone' => $phone,
        'template' => [
            'name' => B2B_TEMPLATE_NAME,
            'components' => [
                [
                    'type' => 'body',
                    'parameters' => [
                        [
                            'type' => 'text',
                            'text' => $development,
                            'parameter_name' => 'desarrollo',
                        ],
                    ],
                ],
                [
                    'type' => 'button',
                    'sub_type' => 'quick_reply',
                    'index' => 0,
                    'parameters' => [
                        ['type' => 'payload', 'payload' => ['to_chain_id' => B2B_CHAIN_SEND_INFO]],
                    ],
                ],
                [
                    'type' => 'button',
                    'sub_type' => 'quick_reply',
                    'index' => 1,
                    'parameters' => [
                        ['type' => 'payload', 'payload' => ['to_chain_id' => B2B_CHAIN_REQUEST_CALL]],
                    ],
                ],
            ],
            'language' => ['policy' => 'deterministic', 'code' => B2B_TEMPLATE_LANG],
        ],
    ];
}

try {
    require_once __DIR__ . '/bootstrap_env.php';

    // Flag aislado: habilitarlo no habilita ni modifica el script V2.
    if (!filter_var(env_optional('SP_BIENVENIDA_2B_LIVE_ENABLED', '0'), FILTER_VALIDATE_BOOLEAN)) {
        b2b_respond(503, ['success' => false, 'message' => 'Bienvenida 2b disabled']);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        b2b_respond(405, ['success' => false, 'message' => 'POST required']);
    }

    // Autenticación propia del nuevo webhook; no exponer el token en la URL o en logs.
    $secret = env_required('SP_BIENVENIDA_2B_WEBHOOK_TOKEN');
    $received = (string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? '');
    if ($received === '' || !hash_equals($secret, $received)) {
        b2b_log('REJECTED invalid webhook token');
        b2b_respond(401, ['success' => false, 'message' => 'Unauthorized']);
    }

    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data)) {
        b2b_respond(400, ['success' => false, 'message' => 'Invalid JSON body']);
    }
    $customData = is_array($data['customData'] ?? null) ? $data['customData'] : [];
    $contactId = trim((string) ($data['contact_id'] ?? $data['contactId'] ?? ''));
    $development = trim((string) (
        $customData['proyecto_relacionado']
        ?? $data['proyecto_relacionado']
        ?? $data['Proyecto Relacionado']
        ?? ''
    ));
    if ($contactId === '' || $development === '') {
        b2b_respond(422, [
            'success' => false,
            'message' => 'contact_id and proyecto_relacionado are required',
        ]);
    }

    $ghlToken = env_required('GHL_TOKEN');
    $spKey = env_required('SP_API_KEY');

    $ghl = b2b_http_request(
        'GET',
        B2B_GHL_CONTACTS_ENDPOINT . rawurlencode($contactId),
        null,
        ['Authorization: Bearer ' . $ghlToken, 'Version: ' . B2B_GHL_API_VERSION]
    );
    $ghlContact = is_array($ghl['decoded']) ? ($ghl['decoded']['contact'] ?? null) : null;
    if (!b2b_success_status($ghl) || !is_array($ghlContact)) {
        b2b_log('GHL READ FAILED status=' . $ghl['status'] . ' contact_id=' . $contactId);
        b2b_respond(502, [
            'success' => false,
            'message' => 'Could not read GHL contact; no SendPulse writes performed',
            'ghl_status' => $ghl['status'],
        ]);
    }
    if (($ghlContact['id'] ?? '') !== $contactId || ($ghlContact['locationId'] ?? '') !== B2B_GHL_LOCATION_ID) {
        b2b_log('GHL CONTACT / LOCATION MISMATCH contact_id=' . $contactId);
        b2b_respond(409, ['success' => false, 'message' => 'GHL contact/location mismatch']);
    }

    $ghlOwnerId = trim((string) ($ghlContact['assignedTo'] ?? ''));
    $operatorId = B2B_GHL_TO_SP_OPERATOR[$ghlOwnerId] ?? null;
    if ($operatorId === null) {
        b2b_log('UNMAPPED GHL OWNER contact_id=' . $contactId);
        b2b_respond(422, [
            'success' => false,
            'message' => 'Assigned GHL user is missing or has no SendPulse operator mapping',
        ]);
    }

    // Preferir teléfono actual de GHL; aceptar el valor recibido solo si GHL no lo tiene.
    $phone = b2b_phone((string) ($ghlContact['phone'] ?? ''));
    if ($phone === '') {
        $phone = b2b_phone((string) ($data['phone'] ?? ''));
    }
    if ($phone === '' || strlen($phone) < 10) {
        b2b_respond(422, ['success' => false, 'message' => 'Valid phone is required']);
    }

    $name = trim((string) ($ghlContact['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($data['full_name'] ?? ''));
    }
    if ($name === '') {
        $name = trim((string) (($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')));
    }
    if ($name === '') {
        $name = 'Contacto'; // No forma parte de las variables de plantilla.
    }

    // No modificar camp_key, first_touch_mode ni el storage del webhook V2.
    $contactPayload = [
        'bot_id' => B2B_SP_BOT_ID,
        'phone' => $phone,
        'name' => $name,
        'tags' => ['ghl_lead'],
        'variables' => [
            ['name' => 'ghl_contact_id', 'value' => $contactId],
            ['name' => 'proyecto_interes', 'value' => $development],
        ],
    ];
    $created = b2b_sp_request('POST', B2B_SP_CONTACTS_ENDPOINT, $contactPayload, $spKey);
    $createdBody = is_array($created['decoded']) ? $created['decoded'] : [];
    $subscriberId = $createdBody['id'] ?? $createdBody['data']['id'] ?? null;
    $subscriberCreated = b2b_success_status($created) && $subscriberId !== null;

    if ($subscriberId === null) {
        // El contacto puede existir: la creación devuelve error, pero getByPhone permite recuperarlo.
        $url = B2B_SP_GET_BY_PHONE_ENDPOINT . '?' . http_build_query([
            'phone' => $phone,
            'bot_id' => B2B_SP_BOT_ID,
        ]);
        $lookup = b2b_sp_request('GET', $url, null, $spKey);
        $lookupBody = is_array($lookup['decoded']) ? $lookup['decoded'] : [];
        $subscriberId = $lookupBody['data']['id'] ?? $lookupBody['id'] ?? null;
        if (!b2b_success_status($lookup) || !is_scalar($subscriberId) || (string) $subscriberId === '') {
            b2b_log('SP SUBSCRIBER ERROR create=' . $created['status'] . ' lookup=' . $lookup['status'] . ' contact_id=' . $contactId);
            b2b_respond(502, [
                'success' => false,
                'message' => 'Could not create or locate SendPulse subscriber; template not sent',
                'sp_create_status' => $created['status'],
                'sp_lookup_status' => $lookup['status'],
            ]);
        }
    }
    $subscriberId = (string) $subscriberId;

    $assigned = b2b_sp_request('POST', B2B_SP_ASSIGN_OPERATOR_ENDPOINT, [
        'contact_id' => $subscriberId,
        'operator_id' => (int) $operatorId,
    ], $spKey);
    if (!b2b_assignment_success($assigned)) {
        b2b_log('SP OPERATOR ASSIGN FAILED status=' . $assigned['status'] . ' contact_id=' . $contactId);
        b2b_respond(502, [
            'success' => false,
            'message' => 'SendPulse operator assignment failed; template not sent',
            'sp_status' => $assigned['status'],
            'sp_response' => $assigned['decoded'],
        ]);
    }

    $sent = b2b_sp_request('POST', B2B_SP_SEND_TEMPLATE_ENDPOINT, b2b_template_payload($phone, $development), $spKey);
    if (!b2b_success_status($sent) || (is_array($sent['decoded']) && ($sent['decoded']['success'] ?? true) === false)) {
        b2b_log('SP TEMPLATE SEND FAILED status=' . $sent['status'] . ' contact_id=' . $contactId);
        b2b_respond(502, [
            'success' => false,
            'message' => 'Subscriber and operator ready but template send failed',
            'sp_status' => $sent['status'],
            'sp_response' => $sent['decoded'],
        ]);
    }

    b2b_log('SUCCESS template=' . B2B_TEMPLATE_NAME . ' contact_id=' . $contactId . ' subscriber_id=' . $subscriberId);
    b2b_respond(200, [
        'success' => true,
        'message' => 'Template submitted to SendPulse',
        'template_name' => B2B_TEMPLATE_NAME,
        'contact_id' => $contactId,
        'sp_subscriber_id' => $subscriberId,
        'subscriber_created' => $subscriberCreated,
        'ghl_assigned_to' => $ghlOwnerId,
        'sp_operator_id' => (int) $operatorId,
        'operator_assigned' => true,
        'button_0_chain_id' => B2B_CHAIN_SEND_INFO,
        'button_1_chain_id' => B2B_CHAIN_REQUEST_CALL,
        'sp_status' => $sent['status'],
    ]);
} catch (Throwable $e) {
    b2b_log('FATAL ' . get_class($e) . ': ' . $e->getMessage());
    b2b_respond(500, ['success' => false, 'message' => 'Internal server error']);
}
