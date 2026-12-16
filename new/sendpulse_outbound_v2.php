<?php
declare (strict_types = 1);

/**
 * SendPulse / GHL First Touch V2 (QA independiente; no altera V1).
 *
 * Origen de verdad: GET /contacts/{contactId} en GHL -> contact.assignedTo.
 * Resolver usuario GHL -> operador SendPulse mediante mapa fijo.
 * Crear/encontrar contacto SP -> asignar operador -> enviar plantilla.
 *
 * Bienvenida: wa_bienvenida_correccion_1 (nombre, asesor, desarrollo).
 * GHL decide el horario y activa el webhook independiente de fuera de horario.
 * Este endpoint solo envia la bienvenida normal y encola su reactivacion.
 *
 * Seguridad: desactivado por defecto; requiere SP_OUTBOUND_V2_LIVE_ENABLED=1
 * para ejecutar escrituras reales. Storage y logs aislados de V1.
 */

header('Content-Type: application/json; charset=utf-8');

date_default_timezone_set('America/Mexico_City');

require_once __DIR__ . '/bootstrap_env.php';

$SP_API_KEY      = env_required('SP_API_KEY');
$GHL_TOKEN       = env_required('GHL_TOKEN');
$V2_LIVE_ENABLED = filter_var(
    env_optional('SP_OUTBOUND_V2_LIVE_ENABLED', '0'),
    FILTER_VALIDATE_BOOLEAN
);

const GHL_CONTACTS_ENDPOINT = 'https://services.leadconnectorhq.com/contacts/';
const GHL_LOCATION_ID       = '2cOAVW7auz2agTWyCnxF';
const GHL_API_VERSION       = '2021-07-28';

const SP_BOT_ID                     = '699c711bc687e92ca105ad00';
const SP_CONTACTS_ENDPOINT          = 'https://api.sendpulse.com/whatsapp/contacts';
const SP_GET_BY_PHONE_ENDPOINT      = 'https://api.sendpulse.com/whatsapp/contacts/getByPhone';
const SP_SEND_TEMPLATE_BY_PHONE_URL = 'https://api.sendpulse.com/whatsapp/contacts/sendTemplateByPhone';
const SP_ASSIGN_OPERATOR_URL        = 'https://api.sendpulse.com/whatsapp/contacts/operators/assign';

const SP_TEMPLATE_NAME = 'wa_bienvenida_correccion_1';
const SP_TEMPLATE_LANG = 'es';

/**
 * Mapa validado por email: GHL assignedTo => operador invitado a SendPulse.
 * El ID de SendPulse se envía como entero en operator_id (Swagger oficial).
 */
const GHL_TO_SENDPULSE_OPERATOR = [
    'wiEh4slRyJ4kcTrvmbaX' => ['operator_id' => 9357104, 'name' => 'Juan Arceo'],
    'PCmfjjFzA0M7T0FJeHJS' => ['operator_id' => 9363553, 'name' => 'Raúl Santiago'],
    'rmnpri2YtCeVlkjwMKk8' => ['operator_id' => 9357058, 'name' => 'Denisse Jalife'],
    'VFd98tdUzrwHPFw71bZW' => ['operator_id' => 9357138, 'name' => 'Sofía Santos'],
    'XJFKjmrZwSILCLAxIA3U' => ['operator_id' => 9393113, 'name' => 'Diana González'],
    'sfjhuDtLVQBJHH7bS5FZ' => ['operator_id' => 9553503, 'name' => 'María Herrera'],
];

const BUSINESS_TIMEZONE   = 'America/Mexico_City';

$logDir  = __DIR__ . '/logs';
$logFile = $logDir . '/sendpulse_outbound_v2.log';

if (! is_dir($logDir)) {
    mkdir($logDir, 0775, true);
}

function write_log(string $message): void
{
    global $logFile;
    $ts = date('Y-m-d H:i:s');
    file_put_contents($logFile, "[$ts] $message" . PHP_EOL, FILE_APPEND);
}

function respond(int $statusCode, array $data): void
{
    http_response_code($statusCode);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function normalize_phone(?string $phone): string
{
    if (! $phone) {
        return '';
    }

    $phone = preg_replace('/\D+/', '', $phone) ?? '';

    if (strlen($phone) === 10) {
        return '52' . $phone;
    }

    if (strlen($phone) === 12 && str_starts_with($phone, '52')) {
        return $phone;
    }

    if (strlen($phone) === 13 && str_starts_with($phone, '521')) {
        return $phone;
    }

    return $phone;
}

// Contexto temporal exclusivamente de auditoria; no decide que plantilla enviar.
function get_business_audit_context(?DateTimeImmutable $now = null): array
{
    $now = ($now ?? new DateTimeImmutable('now', new DateTimeZone(BUSINESS_TIMEZONE)))
        ->setTimezone(new DateTimeZone(BUSINESS_TIMEZONE));

    return [
        'timezone'       => BUSINESS_TIMEZONE,
        'local_datetime' => $now->format(DateTimeInterface::ATOM),
        'local_time'     => $now->format('H:i'),
    ];
}

function http_request(
    string $method,
    string $url,
    ?array $payload = null,
    array $extraHeaders = []
): array {
    $ch = curl_init($url);

    $headers = array_merge([
        'Accept: application/json',
        'Content-Type: application/json',
    ], $extraHeaders);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 30,
    ]);

    if ($payload !== null) {
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    $response = curl_exec($ch);
    $error    = curl_error($ch);
    $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return [
        'status'  => $status,
        'body'    => $response,
        'error'   => $error,
        'decoded' => json_decode((string) $response, true),
    ];
}

function sp_request(string $method, string $url, ?array $payload = null): array
{
    global $SP_API_KEY;
    return http_request($method, $url, $payload, [
        'Authorization: Bearer ' . $SP_API_KEY,
    ]);
}

/**
 * Consulta GHL para leer el owner ACTUAL del contacto.
 * No confiamos en un nombre de asesor enviado por el workflow.
 * contacts.readonly requerido para GHL_TOKEN.
 */
function ghl_get_contact(string $contactId): array
{
    global $GHL_TOKEN;

    $response = http_request(
        'GET',
        GHL_CONTACTS_ENDPOINT . rawurlencode($contactId),
        null,
        [
            'Authorization: Bearer ' . $GHL_TOKEN,
            'Version: ' . GHL_API_VERSION,
        ]
    );

    $contact = $response['decoded']['contact'] ?? null;
    if (
        $response['status'] < 200 ||
        $response['status'] >= 300 ||
        ! is_array($contact)
    ) {
        write_log('GHL CONTACT READ FAILED status=' . $response['status'] . ' error=' . $response['error']);
        respond(502, [
            'success'    => false,
            'message'    => 'Could not read GHL contact/assignment; no SendPulse writes performed',
            'ghl_status' => $response['status'],
        ]);
    }

    if (($contact['id'] ?? '') !== $contactId || ($contact['locationId'] ?? '') !== GHL_LOCATION_ID) {
        write_log('GHL CONTACT MISMATCH contact_id=' . $contactId);
        respond(409, [
            'success' => false,
            'message' => 'GHL contact does not belong to expected subaccount',
        ]);
    }

    return $contact;
}

function resolve_assigned_advisor(array $ghlContact): array
{
    $ghlUserId = trim((string) ($ghlContact['assignedTo'] ?? ''));

    if ($ghlUserId === '') {
        respond(409, [
            'success' => false,
            'message' => 'GHL contact has no assignedTo; assign advisor before first touch',
        ]);
    }

    $advisor = GHL_TO_SENDPULSE_OPERATOR[$ghlUserId] ?? null;
    if ($advisor === null) {
        write_log('UNMAPPED GHL OWNER ghl_user_id=' . $ghlUserId);
        respond(422, [
            'success' => false,
            'message' => 'Assigned GHL user has no SendPulse operator mapping',
        ]);
    }

    return [
        'ghl_user_id' => $ghlUserId,
        'operator_id' => (int) $advisor['operator_id'],
        'name'        => (string) $advisor['name'],
    ];
}

/**
 * Swagger SendPulse: POST /whatsapp/contacts/operators/assign
 * Body: {"contact_id":"...", "operator_id":1234567}
 */
function sp_assign_operator(string $spContactId, int $operatorId): array
{
    return sp_request('POST', SP_ASSIGN_OPERATOR_URL, [
        'contact_id'  => $spContactId,
        'operator_id' => $operatorId,
    ]);
}

function api_bool_success(array $response): bool
{
    if ($response['status'] < 200 || $response['status'] >= 300) {
        return false;
    }
    $decoded = $response['decoded'];
    if (! is_array($decoded)) {
        return false;
    }
    return ($decoded['success'] ?? false) === true && ($decoded['data'] ?? false) === true;
}

function build_normal_template_payload(
    string $phone,
    string $firstName,
    string $advisorName,
    string $projectName
): array {
    return [
        'bot_id'   => SP_BOT_ID,
        'phone'    => $phone,
        'template' => [
            'name'       => SP_TEMPLATE_NAME,
            'language'   => [
                'policy' => 'deterministic',
                'code'   => SP_TEMPLATE_LANG,
            ],
            'components' => [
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
                            'text'           => $advisorName,
                            'parameter_name' => 'asesor',
                        ],
                        [
                            'type'           => 'text',
                            'text'           => $projectName,
                            'parameter_name' => 'desarrollo',
                        ],
                    ],
                ],
            ],
        ],
    ];
}

function write_reactivation_storage(
    string $spSubscriberId,
    string $contactId,
    string $phone,
    string $email,
    string $firstName,
    string $proyectoInteres,
    string $templateMode,
    array $businessContext
): void {
    $storageFile = __DIR__ . '/jobs/storage/reactivacion_leads_v2.json';
    $storageDir  = dirname($storageFile);

    if (! is_dir($storageDir)) {
        mkdir($storageDir, 0775, true);
    }

    $storage = ['last_run_at' => null, 'contacts' => []];
    if (file_exists($storageFile)) {
        $decoded = json_decode((string) file_get_contents($storageFile), true);
        if (is_array($decoded)) {
            $storage = $decoded;
        }
    }

    $storage['contacts'][$spSubscriberId] = [
        'ghl_contact_id'      => $contactId,
        'phone'               => $phone,
        'email'               => $email,
        'first_name'          => $firstName,
        'proyecto_interes'    => $proyectoInteres,
        'sp_subscriber_id'    => $spSubscriberId,
        'template_mode'       => $templateMode,
        'business_timezone'   => $businessContext['timezone'],
        'business_local_time' => $businessContext['local_datetime'],
        'toque_1_at'          => date('c'),
        'toque_2_at'          => null,
        'toque_3_at'          => null,
        'status'              => 'pendiente',
    ];

    file_put_contents(
        $storageFile,
        json_encode($storage, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
    );

    write_log("STORAGE WRITTEN sp_subscriber_id={$spSubscriberId} template_mode={$templateMode} toque_1_at=" . $storage['contacts'][$spSubscriberId]['toque_1_at']);
}

try {
    // Flag de seguridad independiente: evita que V2 envíe mensajes por accidente.
    if (! $V2_LIVE_ENABLED) {
        respond(503, [
            'success' => false,
            'message' => 'SendPulse Outbound V2 disabled; set SP_OUTBOUND_V2_LIVE_ENABLED=1 only in QA',
        ]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        respond(405, ['success' => false, 'message' => 'POST required']);
    }

    $raw = file_get_contents('php://input');
    // No registrar RAW INPUT para evitar almacenar datos personales en logs.
    write_log('V2 REQUEST received bytes=' . strlen((string) $raw));

    if (! $raw) {
        write_log('VALIDATION ERROR: Empty request body');
        respond(400, ['success' => false, 'message' => 'Empty request body']);
    }

    $data = json_decode($raw, true);

    if (! is_array($data)) {
        write_log('VALIDATION ERROR: Invalid JSON');
        respond(400, ['success' => false, 'message' => 'Invalid JSON']);
    }

    $contactId = trim((string) ($data['contact_id'] ?? ''));
    $firstName = trim((string) ($data['first_name'] ?? ''));
    $lastName  = trim((string) ($data['last_name'] ?? ''));
    $fullName  = trim((string) ($data['full_name'] ?? ''));
    $email     = trim((string) ($data['email'] ?? ''));
    $phoneRaw  = trim((string) ($data['phone'] ?? ''));

    $pipeline = trim((string) (
        $data['pipeline_name'] ?? $data['customData']['pipeline_name'] ?? ''
    ));

    $proyectoInteres = trim((string) (
        $data['customData']['proyecto_relacionado'] ?? $data['proyecto_relacionado'] ?? $data['Proyecto Relacionado'] ?? ''
    ));

    $phone = normalize_phone($phoneRaw);

    if ($fullName === '') {
        $fullName = trim($firstName . ' ' . $lastName);
    }

    if ($firstName === '') {
        $firstName = explode(' ', $fullName)[0] ?? '';
    }

    if ($contactId === '') {
        write_log('VALIDATION ERROR: Missing contact_id');

        respond(422, [
            'success' => false,
            'message' => 'Missing contact_id',
        ]);
    }

    if ($phone === '') {
        write_log("VALIDATION ERROR: Missing phone contact_id={$contactId}");

        respond(422, [
            'success'    => false,
            'message'    => 'Phone is required',
            'contact_id' => $contactId,
        ]);
    }

    if ($proyectoInteres === '') {
        write_log("VALIDATION ERROR: Missing proyecto relacionado contact_id={$contactId}");

        respond(422, [
            'success'    => false,
            'message'    => 'Proyecto relacionado is required',
            'contact_id' => $contactId,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 0) LEER OWNER DESDE GHL (FUENTE DE VERDAD)
    |--------------------------------------------------------------------------
    | Si no existe asignación o no está mapeada, no crear contacto ni enviar WA.
    */
    $ghlContact = ghl_get_contact($contactId);
    $advisor    = resolve_assigned_advisor($ghlContact);
    write_log(
        'GHL OWNER RESOLVED ghl_contact_id=' . $contactId .
        ' ghl_user_id=' . $advisor['ghl_user_id'] .
        ' sp_operator_id=' . $advisor['operator_id']
    );

    // El nombre de la plantilla no debe estar vacío.
    if ($firstName === '') {
        $firstName = trim((string) ($ghlContact['firstName'] ?? ''));
    }
    if ($firstName === '') {
        respond(422, ['success' => false, 'message' => 'Missing first name for WhatsApp welcome template']);
    }
    if ($fullName === '') {
        $fullName = trim((string) ($ghlContact['name'] ?? $firstName));
    }

    $businessContext = get_business_audit_context();
    $firstTouchMode  = 'normal';

    write_log(
        "VALIDATED contact_id={$contactId} phone={$phone} first_name={$firstName} proyecto={$proyectoInteres} " .
        'bot_id=' . SP_BOT_ID .
        ' business_timezone=' . $businessContext['timezone'] .
        ' business_local_datetime=' . $businessContext['local_datetime']
    );

    /*
    |--------------------------------------------------------------------------
    | 1) CREATE / UPDATE SUBSCRIBER
    |--------------------------------------------------------------------------
    */
    $tags = ['ghl_lead'];

    $contactPayload = [
        'phone'     => $phone,
        'name'      => $fullName,
        'bot_id'    => SP_BOT_ID,
        'tags'      => $tags,
        'variables' => [
            ['name' => 'camp_key', 'value' => 'flujo_lead_nuevo'],
            ['name' => 'ghl_contact_id', 'value' => $contactId],
            //['name' => 'pipeline',            'value' => $pipeline],
            ['name' => 'proyecto_interes', 'value' => $proyectoInteres],
            ['name' => 'first_touch_mode', 'value' => $firstTouchMode],
            ['name' => 'business_timezone', 'value' => $businessContext['timezone']],
            ['name' => 'business_local_time', 'value' => $businessContext['local_datetime']],
        ],
    ];

    write_log('CONTACT PAYLOAD prepared ghl_contact_id=' . $contactId);

    $spContact = sp_request('POST', SP_CONTACTS_ENDPOINT, $contactPayload);

    $spResponseDetail = '';

    if ($spContact['status'] < 200 || $spContact['status'] >= 300) {

        $spResponseDetail = (string) ($spContact['body'] ?? '');

        foreach ([$phone, ltrim($phone, '+'), $contactId] as $sensitive) {
            if ($sensitive !== '') {
                $spResponseDetail = str_replace(
                    $sensitive,
                    '[REDACTED]',
                    $spResponseDetail
                );
            }
        }

        $spResponseDetail = preg_replace(
            '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
            '[EMAIL_REDACTED]',
            $spResponseDetail
        ) ?? $spResponseDetail;

        $spResponseDetail = preg_replace(
            '/\+?\d{10,15}/',
            '[PHONE_REDACTED]',
            $spResponseDetail
        ) ?? $spResponseDetail;

        $spResponseDetail = substr($spResponseDetail, 0, 1200);
    }

    write_log(
        'CONTACT RESPONSE status=' . $spContact['status'] .
        ' contact_id=' . $contactId .
        ' error=' . $spContact['error'] .
        ($spResponseDetail !== '' ? ' response=' . $spResponseDetail : '')
    );

    $subscriberCreated = ($spContact['status'] >= 200 && $spContact['status'] < 300);
    $spSubscriberId    = $spContact['decoded']['id'] ?? $spContact['decoded']['data']['id'] ?? null;

    if ($spContact['status'] >= 500 || $spContact['status'] === 0) {
        respond(502, [
            'success'   => false,
            'message'   => 'SendPulse contact operation unavailable',
            'sp_status' => $spContact['status'],
        ]);
    }

    if (! $subscriberCreated || ! $spSubscriberId) {
        $verifyUrl = SP_GET_BY_PHONE_ENDPOINT . '?' . http_build_query([
            'phone'  => $phone,
            'bot_id' => SP_BOT_ID,
        ]);
        $verifyResp = sp_request('GET', $verifyUrl);
        write_log('VERIFY RESPONSE status=' . $verifyResp['status']);

        $spSubscriberId = $verifyResp['decoded']['data']['id'] ?? $verifyResp['decoded']['id'] ?? null;

        if (! $spSubscriberId) {
            respond(502, [
                'success'    => false,
                'message'    => 'Could not create or find subscriber in SendPulse',
                'contact_id' => $contactId,
                'sp_status'  => $spContact['status'],
                'sp_body'    => $spContact['decoded'] ?? $spContact['body'],
            ]);
        }
    }

    write_log('SUBSCRIBER ID=' . ($spSubscriberId ?? 'null'));

    /*
    |--------------------------------------------------------------------------
    | 2) ASIGNAR OPERADOR SENDPULSE, ANTES DEL MENSAJE
    |--------------------------------------------------------------------------
    | Si falla la asignación, nunca anunciar un asesor erróneo por WhatsApp.
    */
    $assignResp = sp_assign_operator((string) $spSubscriberId, $advisor['operator_id']);
    write_log(
        'ASSIGN OPERATOR status=' . $assignResp['status'] .
        ' contact_id=' . $spSubscriberId .
        ' operator_id=' . $advisor['operator_id'] .
        ' error=' . $assignResp['error'] .
        ' response=' . json_encode($assignResp['decoded'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
    if (! api_bool_success($assignResp)) {
        respond(502, [
            'success'          => false,
            'message'          => 'SendPulse operator assignment failed; template was not sent',
            'contact_id'       => $contactId,
            'sp_subscriber_id' => $spSubscriberId,
            'sp_status'        => $assignResp['status'],
            'sp_response'      => $assignResp['decoded'],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 3) SEND TEMPLATE
    |--------------------------------------------------------------------------
    | Unica plantilla de bienvenida: wa_bienvenida_correccion_1.
    | La decision de horario y la comunicacion correspondiente son externas.
    |--------------------------------------------------------------------------
    */
    $templateMode    = $firstTouchMode;
    $templateName    = SP_TEMPLATE_NAME;
    $templatePayload = build_normal_template_payload($phone, $firstName, $advisor['name'], $proyectoInteres);

    write_log(
        'TEMPLATE MODE=' . $templateMode .
        ' template_name=' . $templateName .
        ' proyecto=' . $proyectoInteres .
        ' business_local_datetime=' . $businessContext['local_datetime']
    );
    write_log('TEMPLATE PAYLOAD prepared template_name=' . $templateName);

    $templateResp = sp_request('POST', SP_SEND_TEMPLATE_BY_PHONE_URL, $templatePayload);

    write_log(
        'TEMPLATE RESPONSE status=' . $templateResp['status'] .
        ' error=' . $templateResp['error']
    );

    if (! ($templateResp['status'] >= 200 && $templateResp['status'] < 300)) {
        respond(502, [
            'success'            => false,
            'message'            => 'Subscriber registered but template send failed',
            'contact_id'         => $contactId,
            'normalized_phone'   => $phone,
            'first_name'         => $firstName,
            'proyecto_interes'   => $proyectoInteres,
            'sp_subscriber_id'   => $spSubscriberId,
            'subscriber_created' => $subscriberCreated,
            'template_mode'      => $templateMode,
            'template_name'      => $templateName,
            'business_context'   => $businessContext,
            'template_status'    => $templateResp['status'],
            'template_error'     => $templateResp['error'],
            'template_body'      => $templateResp['decoded'] ?? $templateResp['body'],
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 4) ESCRIBIR EN STORAGE DE REACTIVACIÓN (V2 INDEPENDIENTE)
    |--------------------------------------------------------------------------
    | Solo se ejecuta despues de una respuesta HTTP 2xx de la API de plantilla.
    |--------------------------------------------------------------------------
    */
    write_reactivation_storage(
        (string) $spSubscriberId,
        $contactId,
        $phone,
        $email,
        $firstName,
        $proyectoInteres,
        $templateMode,
        $businessContext
    );

    respond(200, [
        'success'             => true,
        'message'             => 'Subscriber registered, template sent and queued for reactivation',
        'contact_id'          => $contactId,
        'normalized_phone'    => $phone,
        'first_name'          => $firstName,
        'proyecto_interes'    => $proyectoInteres,
        'sp_subscriber_id'    => $spSubscriberId,
        'subscriber_created'  => $subscriberCreated,
        'template_mode'       => $templateMode,
        'template_name'       => $templateName,
        'ghl_assigned_to'     => $advisor['ghl_user_id'],
        'advisor_name'        => $advisor['name'],
        'sp_operator_id'      => $advisor['operator_id'],
        'operator_assigned'   => true,
        'queued_reactivation' => true,
        'business_context'    => $businessContext,
        'template_response'   => $templateResp['decoded'] ?? $templateResp['body'],
    ]);

} catch (Throwable $e) {
    write_log('FATAL ERROR: ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    respond(500, [
        'success' => false,
        'message' => 'Internal server error',
    ]);
}
