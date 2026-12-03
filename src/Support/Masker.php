<?php

declare(strict_types=1);

namespace Diarsa\Logview\Support;

/**
 * Redacts sensitive values from raw log text and decoded context arrays.
 */
final class Masker
{
    /** @var list<string> */
    private readonly array $keys;

    /**
     * @param array<string, string> $patterns regex => replacement
     * @param list<string>          $keys
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly array $patterns,
        array $keys,
        private readonly string $replacement = '********',
    ) {
        $this->keys = array_values(array_map(static fn (string $k): string => strtolower($k), $keys));
    }

    public function text(string $text): string
    {
        if (! $this->enabled || $text === '') {
            return $text;
        }

        foreach ($this->patterns as $pattern => $replacement) {
            $result = @preg_replace($pattern, $replacement, $text);
            if (is_string($result)) {
                $text = $result;
            }
        }

        return $text;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function array(array $data): array
    {
        if (! $this->enabled) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $data[$key] = $this->replacement;
            } elseif (is_array($value)) {
                $data[$key] = $this->array($value);
            }
        }

        return $data;
    }

    private function isSensitiveKey(string $key): bool
    {
        $key = strtolower($key);
        foreach ($this->keys as $needle) {
            if ($needle !== '' && str_contains($key, $needle)) {
                return true;
            }
        }

        return false;
    }
}
