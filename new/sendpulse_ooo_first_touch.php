<?php
declare (strict_types = 1);

/**
 * SendPulse OOO First Touch — webhook independiente para GoHighLevel.
 *
 * Responsabilidades:
 *   GHL: evalua horario y decide si invoca este webhook OOO.
 *   PHP: NO comprueba horarios. Lee contacto y owner de GHL, crea/recupera
 *        suscriptor SendPulse, asigna operador y envia plantilla OOO del proyecto
 *        con imagen de encabezado cuando la plantilla lo requiere.
 *        No programa reactivacion, igual que el V2 original para OOO.
 *
 * Instalar junto a bootstrap_env.php (misma ubicacion que bienvenida_2b).
 * Variables en .env: GHL_TOKEN, SP_API_KEY,
 *   SP_OOO_FIRST_TOUCH_ENABLED=1,
 *   SP_OOO_FIRST_TOUCH_WEBHOOK_TOKEN=<secreto_distinto_al_de_bienvenida>
 *
 * GHL Custom Webhook: POST, Content-Type: application/json,
 *   X-Webhook-Token: <secreto>
 *   JSON: {"contact_id":"{{contact.id}}",
 *          "customData":{"proyecto_relacionado":"<valor del campo GHL>"}}
 *
 * Importante: reintentos del mismo POST pueden causar otro envio; evite doble
 * invocacion desde workflows de GHL. El HTTP 2xx confirma aceptacion API,
 * no prueba entrega/lectura en WhatsApp.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
date_default_timezone_set('America/Mexico_City'); // Solo para timestamps de auditoria.

const OOO_GHL_CONTACTS_ENDPOINT = 'https://services.leadconnectorhq.com/contacts/';
const OOO_GHL_LOCATION_ID       = '2cOAVW7auz2agTWyCnxF';
const OOO_GHL_API_VERSION       = '2021-07-28';

const OOO_SP_BOT_ID                   = '699c711bc687e92ca105ad00';
const OOO_SP_CONTACTS_ENDPOINT        = 'https://api.sendpulse.com/whatsapp/contacts';
const OOO_SP_GET_BY_PHONE_ENDPOINT    = 'https://api.sendpulse.com/whatsapp/contacts/getByPhone';
const OOO_SP_ASSIGN_OPERATOR_ENDPOINT = 'https://api.sendpulse.com/whatsapp/contacts/operators/assign';
const OOO_SP_SEND_TEMPLATE_ENDPOINT   = 'https://api.sendpulse.com/whatsapp/contacts/sendTemplateByPhone';
const OOO_TEMPLATE_LANG               = 'es';

// Mapeo de owners GHL a operadores SendPulse, igual que outbound V2.
const OOO_GHL_TO_SP_OPERATOR = [
    'wiEh4slRyJ4kcTrvmbaX' => 9357104, // Juan Arceo
    'PCmfjjFzA0M7T0FJeHJS' => 9363553, // Raul Santiago
    'rmnpri2YtCeVlkjwMKk8' => 9357058, // Denisse Jalife
    'VFd98tdUzrwHPFw71bZW' => 9357138, // Sofia Santos
    'XJFKjmrZwSILCLAxIA3U' => 9393113, // Diana Gonzalez
    'sfjhuDtLVQBJHH7bS5FZ' => 9553503, // Maria Herrera
];

// Plantilla temporal sin header de imagen, solo para los proyectos autorizados abajo.
const OOO_PLACEHOLDER_TEMPLATE = 'prev_ooo_placeholder';

// Las plantillas especificas requieren imagen HTTPS por defecto.
const OOO_TEMPLATES_BY_PROJECT = [
    'SENNSE HAMBURGO'    => [
        'template'      => 'new_ooo_hamburgo',
        'project_label' => 'SENNSE HAMBURGO',
        'image_url'     => 'https://fm.sendpul.se/68a4b23958acc5869480fa46b78dc9e58780312/flujo_ooo/hamburgo_ooo.png',
    ],
    'SENNSE LIVERPOOL'   => [
        'template'      => 'new_ooo_liverpool',
        'project_label' => 'SENNSE LIVERPOOL',
        'image_url'     => 'https://fm.sendpul.se/68a4b23958acc5869480fa46b78dc9e58780312/flujo_ooo/liverpool_ooo.png',
    ],
    'COVA CHILPANCINGO'  => [
        'template'      => 'new_ooo_chilpancingo',
        'project_label' => 'COVA CHILPANCINGO',
        'image_url'     => 'https://fm.sendpul.se/68a4b23958acc5869480fa46b78dc9e58780312/flujo_ooo/chilpancingo_ooo.png',
    ],
    'SENNSE JUAREZ'      => [
        'template'      => 'new_ooo_juarez',
        'project_label' => 'SENNSE JUAREZ',
        'image_url'     => 'https://fm.sendpul.se/68a4b23958acc5869480fa46b78dc9e58780312/flujo_ooo/juarez_ooo.jpeg',
    ],
    'SENNSE VASCONCELOS' => [
        'template'      => 'new_ooo_vasconcelos',
        'project_label' => 'SENNSE VASCONCELOS',
        'image_url'     => 'https://fm.sendpul.se/68a4b23958acc5869480fa46b78dc9e58780312/flujo_ooo/vasconcelos_ooo.jpeg',
    ],
    'SENNSE TABACALERA'  => [
        'template'       => OOO_PLACEHOLDER_TEMPLATE,
        'project_label'  => 'SENNSE TABACALERA',
        'requires_image' => false,
    ],
];

const OOO_PROJECT_ALIASES = [
    'SENNSE HAMBURGO'    => 'SENNSE HAMBURGO',
    'HAMBURGO'           => 'SENNSE HAMBURGO',
    'SENNSE LIVERPOOL'   => 'SENNSE LIVERPOOL',
    'LIVERPOOL'          => 'SENNSE LIVERPOOL',
    'COVA CHILPANCINGO'  => 'COVA CHILPANCINGO',
    'CHILPANCINGO'       => 'COVA CHILPANCINGO',
    'SENNSE JUAREZ'      => 'SENNSE JUAREZ',
    'JUAREZ'             => 'SENNSE JUAREZ',
    'SENNSE VASCONCELOS' => 'SENNSE VASCONCELOS',
    'VASCONCELOS'        => 'SENNSE VASCONCELOS',
    'SENNSE TABACALERA'  => 'SENNSE TABACALERA',
    'TABACALERA'         => 'SENNSE TABACALERA',
];

function ooo_log(string $message): void
{
    $dir = __DIR__ . '/logs';
    if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
        error_log('[sendpulse_ooo_first_touch] ' . $message);
        return;
    }
    @file_put_contents(
        $dir . '/sendpulse_ooo_first_touch.log',
        '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
}

function ooo_respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ooo_phone(string $input): string
{
    $phone = preg_replace('/\D+/', '', $input) ?? '';
    if (strlen($phone) === 10) {
        return '52' . $phone;
    }

    if ((strlen($phone) === 12 && str_starts_with($phone, '52')) ||
        (strlen($phone) === 13 && str_starts_with($phone, '521'))) {
        return $phone;
    }

    return $phone;
}

function ooo_resolve_project(string $value): ?array
{
    $normalized = strtoupper(preg_replace('/\s+/', ' ', trim($value)) ?? trim($value));
    $canonical  = OOO_PROJECT_ALIASES[$normalized] ?? $normalized;
    return OOO_TEMPLATES_BY_PROJECT[$canonical] ?? null;
}

/** @return array{status:int, decoded:mixed, error:string} */
function ooo_http_request(string $method, string $url, ?array $body, array $headers): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize cURL');
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json', 'Content-Type: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS,
            json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = (string) curl_error($ch);
    curl_close($ch);
    return ['status' => $status, 'decoded' => is_string($raw) ? json_decode($raw, true) : null, 'error' => $error];
}

function ooo_sp_request(string $method, string $url, ?array $body, string $key): array
{
    return ooo_http_request($method, $url, $body, ['Authorization: Bearer ' . $key]);
}

function ooo_success_status(array $res): bool
{
    return $res['status'] >= 200 && $res['status'] < 300;
}

function ooo_assignment_success(array $res): bool
{
    $d = $res['decoded'];
    return ooo_success_status($res) && is_array($d)
        && ($d['success'] ?? false) === true && ($d['data'] ?? false) === true;
}

// Solo una configuracion explicitamente sin imagen puede omitir el header.
function ooo_template_image_is_valid(array $config): bool
{
    if (($config['requires_image'] ?? true) === false) {
        return true;
    }

    $imageUrl = $config['image_url'] ?? '';
    return is_string($imageUrl)
    && filter_var($imageUrl, FILTER_VALIDATE_URL) !== false
    && strtolower((string) parse_url($imageUrl, PHP_URL_SCHEME)) === 'https';
}

function ooo_template_payload(string $phone, string $firstName, array $config): array
{
    $components = [
        [
            'type'       => 'body',
            'parameters' => [
                [
                    'type'           => 'text',
                    'text'           => $firstName,
                    'parameter_name' => 'nombre',
                ],
                [
                    'type'           => 'text',
                    'text'           => $config['project_label'],
                    'parameter_name' => 'proyecto_interes',
                ],
            ],
        ],
    ];
    if (($config['requires_image'] ?? true) !== false) {
        $components[] = [
            'type'       => 'header',
            'parameters' => [[
                'type'  => 'image',
                'image' => [
                    'link' => $config['image_url'],
                ],
            ]],
        ];
    }
    return [
        'bot_id'   => OOO_SP_BOT_ID,
        'phone'    => $phone,
        'template' => [
            'name'       => $config['template'],
            'language'   => ['policy' => 'deterministic', 'code' => OOO_TEMPLATE_LANG],
            'components' => $components,
        ],
    ];
}

try {
    require_once __DIR__ . '/bootstrap_env.php';
    if (! filter_var(env_optional('SP_OOO_FIRST_TOUCH_ENABLED', '0'), FILTER_VALIDATE_BOOLEAN)) {
        ooo_respond(503, ['success' => false, 'message' => 'OOO first touch disabled']);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        ooo_respond(405, ['success' => false, 'message' => 'POST required']);
    }
    $secret   = env_required('SP_OOO_FIRST_TOUCH_WEBHOOK_TOKEN');
    $received = (string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? '');
    if ($received === '' || ! hash_equals($secret, $received)) {
        ooo_log('REJECTED invalid webhook token');
        ooo_respond(401, ['success' => false, 'message' => 'Unauthorized']);
    }
    $data = json_decode((string) file_get_contents('php://input'), true);
    if (! is_array($data)) {
        ooo_respond(400, ['success' => false, 'message' => 'Invalid JSON body']);
    }

    $customData = is_array($data['customData'] ?? null) ? $data['customData'] : [];
    $contactId  = trim((string) ($data['contact_id'] ?? $data['contactId'] ?? ''));
    $projectRaw = trim((string) (
        $customData['proyecto_relacionado'] ?? $data['proyecto_relacionado'] ?? $data['Proyecto Relacionado'] ?? ''
    ));
    if ($contactId === '' || $projectRaw === '') {
        ooo_respond(422, ['success' => false, 'message' => 'contact_id and proyecto_relacionado are required']);
    }
    $config = ooo_resolve_project($projectRaw);
    if ($config === null) {
        ooo_log('UNSUPPORTED PROJECT contact_id=' . $contactId);
        ooo_respond(422, ['success' => false, 'message' => 'No approved OOO template configured for project']);
    }

    // No realizar escrituras si falta la imagen de una plantilla que la requiere.
    // El placeholder de texto no tiene header y no necesita URL de imagen.
    if (! ooo_template_image_is_valid($config)) {
        ooo_log('OOO IMAGE NOT CONFIGURED template=' . $config['template'] . ' contact_id=' . $contactId);
        ooo_respond(503, [
            'success'       => false,
            'message'       => 'OOO template image URL missing or invalid',
            'template_name' => $config['template'],
        ]);
    }

    $ghlToken = env_required('GHL_TOKEN');
    $spKey    = env_required('SP_API_KEY');
    $ghl      = ooo_http_request(
        'GET', OOO_GHL_CONTACTS_ENDPOINT . rawurlencode($contactId), null,
        ['Authorization: Bearer ' . $ghlToken, 'Version: ' . OOO_GHL_API_VERSION]
    );
    $contact = is_array($ghl['decoded']) ? ($ghl['decoded']['contact'] ?? null) : null;
    if (! ooo_success_status($ghl) || ! is_array($contact)) {
        ooo_log('GHL READ FAILED status=' . $ghl['status'] . ' contact_id=' . $contactId);
        ooo_respond(502, [
            'success'    => false,
            'message'    => 'Could not read GHL contact; no SendPulse writes performed',
            'ghl_status' => $ghl['status'],
        ]);
    }
    if (($contact['id'] ?? '') !== $contactId || ($contact['locationId'] ?? '') !== OOO_GHL_LOCATION_ID) {
        ooo_log('GHL CONTACT / LOCATION MISMATCH contact_id=' . $contactId);
        ooo_respond(409, ['success' => false, 'message' => 'GHL contact/location mismatch']);
    }
    $ownerId    = trim((string) ($contact['assignedTo'] ?? ''));
    $operatorId = OOO_GHL_TO_SP_OPERATOR[$ownerId] ?? null;
    if ($operatorId === null) {
        ooo_log('UNMAPPED GHL OWNER contact_id=' . $contactId);
        ooo_respond(422, ['success' => false, 'message' => 'Assigned GHL user missing or unmapped']);
    }

    $phone = ooo_phone((string) ($contact['phone'] ?? ''));
    if ($phone === '') {
        $phone = ooo_phone((string) ($data['phone'] ?? ''));
    }

    if ($phone === '' || strlen($phone) < 10) {
        ooo_respond(422, ['success' => false, 'message' => 'Valid phone is required']);
    }
    $name = trim((string) ($contact['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($data['full_name'] ?? ''));
    }

    if ($name === '') {
        $name = trim((string) (($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? '')));
    }

    if ($name === '') {
        $name = 'Contacto';
    }

    // Personalizacion del body sin modificar el nombre del suscriptor.
    $firstName = trim((string) ($contact['firstName'] ?? ''));
    if ($firstName === '') {
        $firstName = trim((string) ($data['first_name'] ?? ''));
    }

    if ($firstName === '') {
        $firstName = preg_split('/\s+/u', $name, 2)[0] ?? 'Contacto';
    }

    if ($firstName === '') {
        $firstName = 'Contacto';
    }

    // El horario lo decide GHL; local_time sirve solo para auditoria.
    $now               = (new DateTimeImmutable('now', new DateTimeZone('America/Mexico_City')))->format(DateTimeInterface::ATOM);
    $subscriberPayload = [
        'bot_id'    => OOO_SP_BOT_ID,
        'phone'     => $phone,
        'name'      => $name,
        'tags'      => ['ghl_lead', 'wa_ooo_first_touch'],
        'variables' => [
            ['name' => 'camp_key', 'value' => 'flujo_lead_nuevo'],
            ['name' => 'ghl_contact_id', 'value' => $contactId],
            ['name' => 'proyecto_interes', 'value' => $projectRaw],
            ['name' => 'first_touch_mode', 'value' => 'ooo'],
            ['name' => 'business_timezone', 'value' => 'America/Mexico_City'],
            ['name' => 'business_local_time', 'value' => $now],
        ],
    ];
    $created           = ooo_sp_request('POST', OOO_SP_CONTACTS_ENDPOINT, $subscriberPayload, $spKey);
    $body              = is_array($created['decoded']) ? $created['decoded'] : [];
    $subscriberId      = $body['id'] ?? $body['data']['id'] ?? null;
    $subscriberCreated = ooo_success_status($created) && $subscriberId !== null;
    if ($created['status'] >= 500 || $created['status'] === 0) {
        ooo_log('SP CREATE UNAVAILABLE status=' . $created['status'] . ' contact_id=' . $contactId);
        ooo_respond(502, ['success' => false, 'message' => 'SendPulse contact API unavailable', 'sp_status' => $created['status']]);
    }
    if (! is_scalar($subscriberId) || (string) $subscriberId === '') {
        $lookupUrl    = OOO_SP_GET_BY_PHONE_ENDPOINT . '?' . http_build_query(['phone' => $phone, 'bot_id' => OOO_SP_BOT_ID]);
        $lookup       = ooo_sp_request('GET', $lookupUrl, null, $spKey);
        $lookupBody   = is_array($lookup['decoded']) ? $lookup['decoded'] : [];
        $subscriberId = $lookupBody['data']['id'] ?? $lookupBody['id'] ?? null;
        if (! ooo_success_status($lookup) || ! is_scalar($subscriberId) || (string) $subscriberId === '') {
            ooo_log('SP SUBSCRIBER ERROR create=' . $created['status'] . ' lookup=' . $lookup['status'] . ' contact_id=' . $contactId);
            ooo_respond(502, [
                'success'          => false, 'message'                       => 'Could not create or locate subscriber',
                'sp_create_status' => $created['status'], 'sp_lookup_status' => $lookup['status'],
            ]);
        }
    }
    $subscriberId = (string) $subscriberId;

    $assigned = ooo_sp_request('POST', OOO_SP_ASSIGN_OPERATOR_ENDPOINT, [
        'contact_id'  => $subscriberId,
        'operator_id' => (int) $operatorId,
    ], $spKey);
    if (! ooo_assignment_success($assigned)) {
        ooo_log('SP OPERATOR ASSIGN FAILED status=' . $assigned['status'] . ' contact_id=' . $contactId);
        ooo_respond(502, [
            'success'     => false,
            'message'     => 'SendPulse operator assignment failed; OOO template not sent',
            'sp_status'   => $assigned['status'],
            'sp_response' => $assigned['decoded'],
        ]);
    }

    $sent = ooo_sp_request('POST', OOO_SP_SEND_TEMPLATE_ENDPOINT, ooo_template_payload($phone, $firstName, $config), $spKey);
    if (! ooo_success_status($sent) || (is_array($sent['decoded']) && ($sent['decoded']['success'] ?? true) === false)) {
        ooo_log('SP OOO SEND FAILED status=' . $sent['status'] . ' contact_id=' . $contactId);
        ooo_respond(502, [
            'success'       => false, 'message'                 => 'Subscriber and operator ready, OOO template send failed',
            'template_name' => $config['template'], 'sp_status' => $sent['status'],
            'sp_response'   => $sent['decoded'],
        ]);
    }
    // Igual que QUEUE_REACTIVATION_FOR_OOO=false en outbound_v2: no crear storage.
    ooo_log('SUCCESS template=' . $config['template'] . ' contact_id=' . $contactId . ' subscriber_id=' . $subscriberId);
    ooo_respond(200, [
        'success'             => true,
        'message'             => 'OOO template submitted to SendPulse',
        'template_name'       => $config['template'],
        'template_mode'       => 'ooo',
        'contact_id'          => $contactId,
        'sp_subscriber_id'    => $subscriberId,
        'subscriber_created'  => $subscriberCreated,
        'ghl_assigned_to'     => $ownerId,
        'sp_operator_id'      => (int) $operatorId,
        'operator_assigned'   => true,
        'queued_reactivation' => false,
        'sp_status'           => $sent['status'],
    ]);
} catch (Throwable $e) {
    ooo_log('FATAL ' . get_class($e) . ': ' . $e->getMessage());
    ooo_respond(500, ['success' => false, 'message' => 'Internal server error']);
}
