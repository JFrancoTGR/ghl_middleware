<?php
declare(strict_types=1);
namespace SyncV3;

final class ApiFailure extends \RuntimeException
{
    public string $reason;
    public int $status;
    public ?string $retryAfter;
    public function __construct(string $reason, int $status = 0, ?string $retryAfter = null)
    {
        parent::__construct($reason . ' HTTP=' . $status);
        $this->reason = $reason;
        $this->status = $status;
        $this->retryAfter = $retryAfter;
    }
}

final class HttpClient
{
    private $transport;
    public function __construct(?callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'curlTransport'];
    }

    public function request(string $method, string $url, array $headers, ?array $payload = null, int $timeout = 25): array
    {
        $encoded = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $started = microtime(true);
        $r = ($this->transport)($method, $url, $headers, $encoded, $timeout);
        $status = (int)$r['status'];
        $retryAfter = $r['retry_after'] ?? null;
        if ($status === 429) throw new ApiFailure('rate_limit', $status, $retryAfter);
        if (($r['errno'] ?? 0) !== 0 || $status === 0) throw new ApiFailure('transport_error', $status);
        if ($status < 200 || $status >= 300) throw new ApiFailure('http_error', $status);
        $body = (string)$r['body'];
        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiFailure('invalid_json', $status);
        }
        if (!is_array($json)) throw new ApiFailure('invalid_json_shape', $status);
        // Associative JSON decoding collapses {} and []; retain shape for empty fields.
        $emptyArrays = [];
        foreach (['data', 'contacts'] as $field) {
            if (($json[$field] ?? null) === []) {
                $shape = json_decode($body);
                $emptyArrays[$field] = is_object($shape) && isset($shape->$field) && is_array($shape->$field);
            }
        }
        // Search returns embedded opportunities; retain array shape even for {}.
        if (isset($json['contacts']) && is_array($json['contacts'])) {
            $shape = json_decode($body);
            foreach ($json['contacts'] as $i => $row) {
                if (is_array($row) && array_key_exists('opportunities', $row)) {
                    $item = is_array($shape->contacts ?? null) ? ($shape->contacts[$i] ?? null) : null;
                    $emptyArrays['contacts.' . $i . '.opportunities'] = is_object($item) && is_array($item->opportunities ?? null);
                }
            }
        }
        $contact = $json['contact'] ?? ($json['data']['contact'] ?? ($json['data'] ?? $json));
        if (is_array($contact) && array_key_exists('opportunities', $contact)) {
            $shape = json_decode($body);
            $object = $shape->contact ?? ($shape->data->contact ?? ($shape->data ?? $shape));
            $emptyArrays['contact.opportunities'] = is_object($object) && isset($object->opportunities) && is_array($object->opportunities);
        }
        return ['json' => $json, 'empty_arrays' => $emptyArrays, 'status' => $status, 'bytes' => strlen($body),
            'elapsed_ms' => (int)round((microtime(true) - $started) * 1000)];
    }

    public static function curlTransport(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (!extension_loaded('curl')) throw new \RuntimeException('PHP cURL no disponible');
        $ch = curl_init($url);
        if ($ch === false) throw new ApiFailure('curl_init_failed');
        $retryAfter = null;
        try {
            $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                    if (stripos($line, 'HTTP/') === 0) $retryAfter = null;
                    if (stripos($line, 'Retry-After:') === 0) $retryAfter = trim(substr($line, 12));
                    return strlen($line);
                }];
            if ($body !== null) $options[CURLOPT_POSTFIELDS] = $body;
            if (!curl_setopt_array($ch, $options)) throw new ApiFailure('curl_setup_failed');
            $result = curl_exec($ch);
            return ['status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body' => $result === false ? '' : $result,
                'errno' => curl_errno($ch), 'retry_after' => $retryAfter];
        } finally {
            // PHP 8.5 deprecates curl_close; releasing the handle is sufficient on PHP 8+.
            if (PHP_VERSION_ID < 80000) curl_close($ch);
        }
    }
}

function isList(array $rows): bool
{
    $i = 0;
    foreach ($rows as $key => $_) if ($key !== $i++) return false;
    return true;
}
