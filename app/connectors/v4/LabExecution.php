<?php
declare(strict_types=1);

const LAB_BODY_LIMIT = 262144;

final class LabHttp
{
    private ?CurlShareHandle $cookies = null;
    private int $lastRequest = 0;
    private int $deadline;
    private int $requestCount = 0;

    public function __construct(private array $recipe, private int $timeout, private LabSecrets $secrets, bool $extended,
        private ?Closure $guard = null)
    {

        $this->deadline = hrtime(true) + 60_000_000_000;
        if ($extended) {
            $this->cookies = curl_share_init();
            curl_share_setopt($this->cookies, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);
        }
    }

    public function fetch(array $request): array
    {
        [$url, $headers] = $request;
        $body = $request[2] ?? null;
        $options = $request[3] ?? [];
        $method = $options['method'] ?? ($body === null ? 'GET' : 'POST');
        $elapsed = 0;
        $chain = [];
        for ($hop = 0; ; $hop++) {
            $record = $this->exchange($url, $headers, $body, $method, $options);
            $chain[] = ['url'=>$url,'status'=>$record['status']];
            $record['chain'] = $chain;
            $record['url'] = $url;
            $elapsed += $record['time'];
            $record['time'] = $elapsed;
            if ($record['error'] !== null) return $record;
            if (!($options['redirects'] ?? $this->recipe['redirects'] ?? false) || !in_array($record['status'], [301,302,303,307,308], true)) break;
            $next = $record['redirect'];
            if ($hop >= ($options['max_redirects'] ?? 4) || !$next) {
                $record['error'] = 'Redirect limit reached or the redirect target is missing.';
                return $record;
            }
            try {
                $allowed = 'https://' . endpointHost($next) === $this->recipe['origin'];
            } catch (AppError) {
                $allowed = false;
            }
            if (!$allowed) {
                $record['error'] = 'Redirect blocked. Only the original HTTPS origin is allowed.';
                return $record;
            }
            if (($record['status'] === 303 && $method !== 'HEAD') || ($method === 'POST' && in_array($record['status'], [301,302], true))) {
                $body = null;
                $method = 'GET';
                $headers = array_values(array_filter($headers, static fn($header) => !str_starts_with(strtolower($header), 'content-type:')));
            }
            $url = $next;
        }
        $status = $record['status'];
        if (!($options['transport_only'] ?? false) && ($status < 200 || $status >= 300 || ($this->cookies === null && $status !== 200))) {
            $record['error'] = in_array($status, [401,403], true)
                ? 'Authentication rejected by the endpoint (HTTP '.$status.').'
                : 'Unexpected HTTP status '.$status.'.';
        }
        return $record;
    }

    public function cookieLines(?array $replace = null): array
    {
        if ($this->cookies === null) return [];
        $handle = curl_init();
        curl_setopt_array($handle, [CURLOPT_SHARE=>$this->cookies, CURLOPT_COOKIEFILE=>'']);
        if ($replace !== null) {
            curl_setopt($handle, CURLOPT_COOKIELIST, 'ALL');
            foreach ($replace as $line) curl_setopt($handle, CURLOPT_COOKIELIST, $line);
        }
        return curl_getinfo($handle, CURLINFO_COOKIELIST) ?: [];
    }

    private function exchange(string $url, array $headers, ?string $body, string $method, array $options): array
    {
        if (++$this->requestCount > ($this->recipe['max_requests'] ?? 36)) throw new AppError('HTTP request limit reached.');
        $host = endpointHost($url);
        if ($this->recipe['origin'] !== 'https://' . $host) throw new AppError('Request origin is outside the recipe.');
        $connection = [CURLOPT_RESOLVE=>[$host.':443:'.publicDnsAddress($host)]];
        $interval = ($options['delay'] ?? $this->recipe['interval_ms'] ?? 2100) * 1_000_000;
        $delay = $this->lastRequest + $interval - hrtime(true);
        if ($delay > 0) usleep((int) ceil($delay / 1000));
        $remaining = min(($options['timeout'] ?? $this->timeout) * 1000, (int) floor(($this->deadline - hrtime(true)) / 1_000_000));
        if ($remaining < 1) throw new AppError('Recipe exceeded its total execution time.');

        $response = '';
        $received = [];
        $headerBytes = 0;
        $limited = false;
        $handle = curl_init($url);
        if ($this->cookies !== null) curl_setopt_array($handle, [CURLOPT_SHARE=>$this->cookies, CURLOPT_COOKIEFILE=>'']);
        if ($body !== null) curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        if ($method === 'HEAD') curl_setopt($handle, CURLOPT_NOBODY, true);
        else curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS_STR=>'HTTPS', CURLOPT_FOLLOWLOCATION=>false, CURLOPT_PROXY=>'',
            CURLOPT_CONNECTTIMEOUT_MS=>min($remaining,4000), CURLOPT_TIMEOUT_MS=>$remaining,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>$options['user_agent'] ?? BEAGLETRACK_AGENT,
            CURLOPT_HTTPHEADER=>['Accept: '.($this->cookies === null ? 'application/json' : 'application/json, text/html, text/plain, */*;q=0.1'), ...$headers],
            CURLOPT_HEADERFUNCTION=>function ($handle, string $line) use (&$received, &$headerBytes): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 32768) return 0;
                if (str_starts_with($line, 'HTTP/')) $received = [];
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $name = strtolower(trim($name));
                    $value = trim($value);
                    if ($name === 'set-cookie' && preg_match('/^[^=;]+=(?:"([^"]*)"|([^;]*))/', $value, $cookie)) {
                        $this->secrets->add(isset($cookie[2]) ? trim($cookie[2]) : $cookie[1]);
                    } elseif (labSensitive($name) && strlen($value) >= 4) {
                        $this->secrets->add($value);
                    }
                    $received[] = [$name, $value];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$response, &$limited): int {
                if (strlen($response) + strlen($chunk) > LAB_BODY_LIMIT) {
                    $limited = true;
                    return 0;
                }
                $response .= $chunk;
                return strlen($chunk);
            },
        ] + $connection);
        if ($this->guard !== null) ($this->guard)($host, $interval);
        $this->lastRequest = hrtime(true);
        $ok = curl_exec($handle);
        return [
            'status'=>curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            'time'=>round(curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000),
            'type'=>curl_getinfo($handle, CURLINFO_CONTENT_TYPE) ?: '',
            'redirect'=>curl_getinfo($handle, CURLINFO_REDIRECT_URL),
            'body'=>$response, 'limited'=>$limited, 'headers'=>$received,
            'errno'=>curl_errno($handle),
            'error'=>$ok ? null : ($limited ? 'Response exceeded the 256 KiB transport limit.' : 'Connection failed, timed out or exceeded the header limit.'),
        ];
    }
}

function labFormBody(array $form, array $documents, LabSecrets $secrets): string
{
    $pairs = [];
    if (isset($form['hidden'])) {
        $binding = $form['hidden'];
        $document = $documents[$binding['step']] ?? null;
        if (!$document instanceof Dom\HTMLDocument) throw new AppError('The earlier form step did not return HTML.');
        $pairs = recipeFormFields($document, $binding['selector']);
        foreach ($pairs as [, $value]) {
            if (strlen($value) >= 4) $secrets->add($value);
        }
        $pairs = array_filter($pairs, static fn(array $pair) => !array_key_exists($pair[0], $form['fields']));
    }
    foreach ($form['fields'] as $name => $value) {
        $pairs[] = [$name,$value];
    }
    return implode('&', array_map(static fn(array $pair) => urlencode($pair[0]).'='.urlencode($pair[1]), $pairs));
}
