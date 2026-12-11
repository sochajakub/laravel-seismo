<?php

declare(strict_types=1);

namespace Verti\Seismo\Support;

use JsonSerializable;
use Stringable;
use Verti\Seismo\Data\SeismoConfig;

final class Scrubber
{
    public const string REDACTED = '[REDACTED]';

    private const int MAX_STRING_BYTES = 2048;

    private const int MAX_PAYLOAD_BYTES = 32768;

    private const int MAX_DEPTH = 10;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function scrubArray(array $data, SeismoConfig $config, int $maxBytes = self::MAX_PAYLOAD_BYTES): array
    {
        $patterns = $this->normalizeFields($config->scrubFields);
        $scrubbed = $this->scrubRecursive($data, $patterns, 0);

        if (! is_array($scrubbed)) {
            return [];
        }

        return $this->enforcePayloadSizeLimit($scrubbed, $maxBytes);
    }

    public function stripQueryString(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            $pos = strcspn($url, '?#');

            return substr($url, 0, $pos);
        }

        $result = $parts['scheme'].'://';

        if (isset($parts['host'])) {
            $result .= $parts['host'];
        }

        if (isset($parts['port'])) {
            $result .= ':'.$parts['port'];
        }

        if (isset($parts['path'])) {
            $result .= $parts['path'];
        }

        return $result;
    }

    public function truncateString(string $value, int $maxBytes = self::MAX_STRING_BYTES): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        return mb_strcut($value, 0, $maxBytes, 'UTF-8').'... [TRUNCATED]';
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function normalizeFields(array $fields): array
    {
        return array_values(array_unique(array_map(
            static fn (string $field): string => strtolower(str_replace('-', '_', trim($field))),
            $fields,
        )));
    }

    /**
     * @param  list<string>  $patterns
     */
    private function scrubRecursive(mixed $value, array $patterns, int $depth): mixed
    {
        if ($depth >= self::MAX_DEPTH) {
            return '[MAX_DEPTH]';
        }

        if (is_string($value)) {
            return $this->truncateString($value);
        }

        if (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        if ($value instanceof JsonSerializable) {
            $value = $value->jsonSerialize();
        } elseif ($value instanceof Stringable) {
            return $this->truncateString((string) $value);
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (! is_array($value)) {
            return '[UNSERIALIZABLE]';
        }

        $result = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->shouldScrubKey($key, $patterns)) {
                $result[$key] = self::REDACTED;

                continue;
            }

            $result[$key] = $this->scrubRecursive($item, $patterns, $depth + 1);
        }

        return $result;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function shouldScrubKey(string $key, array $patterns): bool
    {
        $normalized = strtolower(str_replace('-', '_', $key));
        $segments = explode('_', $normalized);

        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }

            if ($normalized === $pattern) {
                return true;
            }

            // Short patterns (e.g. pin, otp, pwd) match whole key segments to avoid
            // redacting unrelated fields like shipping_address.
            if (strlen($pattern) <= 3) {
                if (in_array($pattern, $segments, true)) {
                    return true;
                }

                continue;
            }

            if (str_contains($normalized, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function enforcePayloadSizeLimit(array $data, int $maxBytes): array
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $encoded = json_encode($data, $flags);

        if ($encoded !== false && strlen($encoded) <= $maxBytes) {
            return $data;
        }

        $trimmed = [];
        $currentSize = 2;

        foreach ($data as $key => $value) {
            $entryEncoded = json_encode([$key => $value], $flags);

            if ($entryEncoded === false) {
                continue;
            }

            $entrySize = strlen($entryEncoded);

            if ($currentSize + $entrySize > $maxBytes - 64) {
                // Half of the room that is left: quotes and slashes grow when the preview is encoded again.
                $previewBytes = intdiv($maxBytes - 64 - $currentSize - strlen((string) $key), 2) - 32;

                if ($previewBytes > 0) {
                    $preview = is_string($value) ? $value : (string) json_encode($value, $flags);
                    $trimmed[$key] = $this->truncateString($preview, $previewBytes);
                }

                $trimmed['_truncated'] = true;

                break;
            }

            $trimmed[$key] = $value;
            $currentSize += $entrySize;
        }

        return $trimmed;
    }
}
