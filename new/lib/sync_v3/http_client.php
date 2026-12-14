<?php
declare (strict_types = 1);
namespace SyncV3;

final class ApiFailure extends \RuntimeException
{
    public string $reason;
    public int $status;
    public ?string $retryAfter;
    public array $rateLimits;
    public ?string $diagnosticOperation;

    public function __construct(
        string $reason,
        int $status = 0,
        ?string $retryAfter = null,
        array $rateLimits = [],
        ?\Throwable $previous = null,
        ?string $diagnosticOperation = null
    ) {
        parent::__construct($reason . ' HTTP=' . $status, 0, $previous);
        $this->diagnosticOperation = $diagnosticOperation;
        $this->reason     = $reason;
        $this->status     = $status;
        $this->retryAfter = $retryAfter;
        $this->rateLimits = $rateLimits;
    }
}

final class HttpClient
{
    private const RATE_LIMIT_HEADERS = [
        'x-ratelimit-max'                   => 'burst_limit',
        'x-ratelimit-remaining'             => 'burst_remaining',
        'x-ratelimit-interval-milliseconds' => 'burst_interval_ms',
        'x-ratelimit-limit-daily'           => 'daily_limit',
        'x-ratelimit-daily-remaining'       => 'daily_remaining',
        'x-ratelimit-daily-reset'           => 'daily_reset_ms',
    ];

    private $transport;
    public function __construct( ? callable $transport = null)
    {
        $this->transport = $transport ?? [self::class, 'curlTransport'];
    }

    // Missing or ambiguous quota information must never be interpreted as zero.
    // Durations are kept in milliseconds, exactly as reported by GHL.
    public static function normalizeRateLimitHeaders(array $headers) : array
    {
        $normalized = [];
        $seen       = [];
        $maxInt     = (string) PHP_INT_MAX;

        foreach ($headers as $name => $value) {
            $name = strtolower(trim((string) $name));
            if (! isset(self::RATE_LIMIT_HEADERS[$name])) {
                continue;
            }

            $key    = self::RATE_LIMIT_HEADERS[$name];
            $number = null;

            if (is_string($value) || is_int($value)) {
                $value = trim((string) $value);
                if ($value !== '' && ctype_digit($value)) {
                    $value = ltrim($value, '0');
                    if ($value === '') {
                        $value = '0';
                    }

                    if (strlen($value) < strlen($maxInt) ||
                        (strlen($value) === strlen($maxInt) && strcmp($value, $maxInt) <= 0)) {
                        $number = (int) $value;
                    }
                }
            }

            // Also handle case-variant duplicates supplied by injected transports.
            // Once a value is invalid or conflicting, it stays unknown.
            if (array_key_exists($key, $seen) && $seen[$key] !== $number) {
                $seen[$key] = null;
            } else {
                $seen[$key] = $number;
            }
        }

        foreach ($seen as $key => $value) {
            if ($value !== null) {
                $normalized[$key] = $value;
            }

        }
        return $normalized;
    }

    public function request(string $method, string $url, array $headers, ?array $payload = null, int $timeout = 25): array
    {
        $encoded       = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $started       = microtime(true);
        $r             = ($this->transport)($method, $url, $headers, $encoded, $timeout);
        $status        = (int) $r['status'];
        $retryAfter    = $r['retry_after'] ?? null;
        $rawRateLimits = $r['rate_limit_headers'] ?? [];
        $rateLimits    = self::normalizeRateLimitHeaders(is_array($rawRateLimits) ? $rawRateLimits : []);
        if ($status === 429) {
            throw new ApiFailure('rate_limit', $status, $retryAfter, $rateLimits);
        }

        // Preserve existing Retry-After semantics for non-429 failures.
        if (($r['errno'] ?? 0) !== 0 || $status === 0) {
            throw new ApiFailure('transport_error', $status, null, $rateLimits);
        }

        if ($status < 200 || $status >= 300) {
            throw new ApiFailure('http_error', $status, null, $rateLimits);
        }

        $body = (string) $r['body'];
        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ApiFailure('invalid_json', $status, null, $rateLimits);
        }
        if (! is_array($json)) {
            throw new ApiFailure('invalid_json_shape', $status, null, $rateLimits);
        }

        // Associative JSON decoding collapses {} and []; retain shape for empty fields.
        $emptyArrays = [];
        foreach (['data', 'contacts'] as $field) {
            if (($json[$field] ?? null) === []) {
                $shape               = json_decode($body);
                $emptyArrays[$field] = is_object($shape) && isset($shape->$field) && is_array($shape->$field);
            }
        }
        // Search returns embedded opportunities; retain array shape even for {}.
        if (isset($json['contacts']) && is_array($json['contacts'])) {
            $shape = json_decode($body);
            foreach ($json['contacts'] as $i => $row) {
                if (is_array($row) && array_key_exists('opportunities', $row)) {
                    $item                                             = is_array($shape->contacts ?? null) ? ($shape->contacts[$i] ?? null) : null;
                    $emptyArrays['contacts.' . $i . '.opportunities'] = is_object($item) && is_array($item->opportunities ?? null);
                }
            }
        }
        $contact = $json['contact'] ?? ($json['data']['contact'] ?? ($json['data'] ?? $json));
        if (is_array($contact) && array_key_exists('opportunities', $contact)) {
            $shape                                = json_decode($body);
            $object                               = $shape->contact ?? ($shape->data->contact ?? ($shape->data ?? $shape));
            $emptyArrays['contact.opportunities'] = is_object($object) && is_array($object->opportunities ?? null);
        }
        return ['json' => $json, 'empty_arrays'                                           => $emptyArrays, 'status' => $status, 'bytes' => strlen($body),
            'elapsed_ms'   => (int) round((microtime(true) - $started) * 1000), 'rate_limits' => $rateLimits];
    }

    public static function curlTransport(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (! extension_loaded('curl')) {
            throw new \RuntimeException('PHP cURL no disponible');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new ApiFailure('curl_init_failed');
        }

        $retryAfter       = null;
        $rateLimitHeaders = [];
        try {
            $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST   => $method,
                CURLOPT_HTTPHEADER                 => $headers, CURLOPT_TIMEOUT     => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_FOLLOWLOCATION             => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST     => 2,
                CURLOPT_HEADERFUNCTION             => static function ($ch, string $line) use (&$retryAfter, &$rateLimitHeaders): int {
                    // Discard intermediate response headers (e.g. HTTP 100 Continue).
                    if (stripos($line, 'HTTP/') === 0) {
                        $retryAfter       = null;
                        $rateLimitHeaders = [];
                        return strlen($line);
                    }
                    $separator = strpos($line, ':');
                    if ($separator === false) {
                        return strlen($line);
                    }

                    $name  = strtolower(trim(substr($line, 0, $separator)));
                    $value = trim(substr($line, $separator + 1));
                    if ($name === 'retry-after') {
                        $retryAfter = $value;
                    }

                    // Capture only approved quota headers; never retain arbitrary headers.
                    if (isset(self::RATE_LIMIT_HEADERS[$name])) {
                        if (array_key_exists($name, $rateLimitHeaders) && $rateLimitHeaders[$name] !== $value) {
                            $rateLimitHeaders[$name] = null;
                        } else {
                            $rateLimitHeaders[$name] = $value;
                        }
                    }
                    return strlen($line);
                }];
            if ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = $body;
            }

            if (! curl_setopt_array($ch, $options)) {
                throw new ApiFailure('curl_setup_failed');
            }

            $result = curl_exec($ch);
            return ['status'     => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
                'body'               => $result === false ? '' : $result,
                'errno'              => curl_errno($ch), 'retry_after' => $retryAfter,
                'rate_limit_headers' => $rateLimitHeaders];
        } finally {
            // PHP 8.5 deprecates curl_close; releasing the handle is sufficient on PHP 8+.
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }

        }
    }
}

function isList(array $rows): bool
{
    $i = 0;
    foreach ($rows as $key => $_) {
        if ($key !== $i++) {
            return false;
        }
    }

    return true;
}
