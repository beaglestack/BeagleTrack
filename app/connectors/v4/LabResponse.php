<?php
declare(strict_types=1);

function labSensitive(string $name): bool
{
    return preg_match('/password|passwd|passkey|secret|authorization|cookie|api[-_]?key|csrf|xsrf|authenticity|token|session[-_]?id|mam_id|(?:^|[-_])(?:otp|totp|2fa|sid|auth|pwd|pass)(?:$|[-_])/i', $name) === 1;
}

final class LabSecrets
{
    private array $variants = [];

    public function add(?string $value): void
    {
        if ($value === null || $value === '' || $value === '[redacted]') return;
        $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        foreach (array_unique([$value, rawurlencode($value), urlencode($value), htmlspecialchars($value, ENT_QUOTES), substr($json, 1, -1)]) as $variant) {
            $this->variants[$variant] = '[redacted]';
        }
    }

    public function known(string $value): string
    {
        return strtr($value, $this->variants);
    }

    public function definitionContainsSecret(array $definition): bool
    {
        $knownSecrets = array_filter($this->variants, static fn($key) => strlen((string) $key) >= 4, ARRAY_FILTER_USE_KEY);
        $walker = static function (mixed $value) use (&$walker, $knownSecrets): bool {
            if (is_array($value)) {
                foreach ($value as $key => $item) {
                    if (in_array($key, ['mode','method','format','response_type','connector','rpc_method'], true)) continue;
                    if ($walker($item)) return true;
                }
                return false;
            }
            return is_string($value) && strtr($value, $knownSecrets) !== $value;
        };
        return $walker($definition);
    }

    public function data(mixed $value, string $key = ''): mixed
    {
        if (labSensitive($key)) return '[redacted]';
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $name => $item) {
                $safe[is_int($name) ? $name : $this->known($name)] = $this->data($item, (string) $name);
            }
            return $safe;
        }
        if (is_string($value) || is_int($value) || is_float($value)) {
            $safe = $this->text((string) $value);
            return $safe === (string) $value ? $value : $safe;
        }
        return $value;
    }

    public function learnJson(array $value): void
    {
        foreach ($value as $name => $item) {
            if (is_array($item)) {
                $this->learnJson($item);
            } elseif (labSensitive((string) $name) && (is_string($item) || is_int($item)) && strlen((string) $item) >= 4) {
                $this->add((string) $item);
            }
        }
    }

    public function text(string $value): string
    {
        $value = $this->known($value);
        $value = preg_replace('/^(\s*(?:set-cookie|cookie|authorization|proxy-authorization)\s*:)[^\r\n]*/im', '$1 [redacted]', $value) ?? '[redacted]';
        $value = preg_replace_callback(
            '~(["\']?)([\w.-]{1,100})\1(\s*[:=]\s*)("(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|[^\s,;<&#]+)~',
            static fn(array $match) => labSensitive($match[2])
                ? $match[1].$match[2].$match[1].$match[3].'[redacted]'
                : $match[0],
            $value,
        ) ?? '[redacted]';
        return preg_replace('/\b(Basic|Bearer)\s+[-\w.+\/=]+/i', '$1 [redacted]', $value) ?? '[redacted]';
    }
}

function labResponseType(string $type, string $contentType, string $body): string
{
    if ($type !== 'auto') return $type;
    if (preg_match('~(?:/|\+)json(?:\s*;|$)~i', $contentType)) return 'json';
    if (preg_match('~^(?:text/html|application/xhtml\+xml)(?:\s*;|$)~i', $contentType)) return 'html';
    if (preg_match('/\A\s*[\[{]/', $body)) return 'json';
    if (preg_match('/\A\s*<(?:!doctype\s+html|!--|[a-z][\w-]*(?:\s|\/?>))/i', $body)) return 'html';
    return 'text';
}

function labParsedResponse(array $record, string $expected): array
{
    $body = $record['body'];
    $mediaType = $record['type'];
    $type = labResponseType($expected, $mediaType, $body);
    $data = null;
    $error = null;
    try {
        if ($type === 'json') {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (!is_array($data)) throw new JsonException();
        } elseif ($type === 'html') {
            preg_match('/charset\s*=\s*["\']?([-\w]+)/i', $mediaType, $charset);
            $data = recipeHtml($body, $charset[1] ?? null);
        }
    } catch (JsonException) {
        $data = null;
        $error = 'Expected a JSON object or array.';
    } catch (AppError $exception) {
        $error = $exception->getMessage();
    }
    return ['type'=>$type, 'data'=>$data, 'error'=>$error];
}
