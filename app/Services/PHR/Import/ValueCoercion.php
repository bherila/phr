<?php

namespace App\Services\PHR\Import;

use App\Support\PHR\PhrDocumentSource;
use App\Support\PHR\PhrDocumentType;
use Illuminate\Support\Carbon;

final class ValueCoercion
{
    /**
     * @param  array<string, mixed>  $record
     * @param  array{external_id?: string|null}  $options
     */
    public static function externalId(array $record, array $options): ?string
    {
        return self::string($options['external_id'] ?? null)
            ?? self::string($record['external_id'] ?? $record['record_key'] ?? $record['source_key'] ?? $record['id'] ?? null);
    }

    public static function requiredString(mixed $value): ?string
    {
        $string = self::string($value);

        return $string === '' ? null : $string;
    }

    public static function string(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_scalar($value)) {
            $trimmed = trim((string) $value);

            return $trimmed === '' ? null : $trimmed;
        }

        return null;
    }

    /**
     * A plain number. Commas are dropped only where they group thousands ("1,234"): one
     * anywhere else may be a decimal comma, and "5,4" must not become 54, so it is not read.
     */
    public static function numeric(mixed $value): ?string
    {
        $string = self::string($value);
        if ($string === null) {
            return null;
        }

        $normalized = preg_match('/^[+-]?[1-9]\d{0,2}(?:,\d{2,3})*,\d{3}(?:\.\d*)?$/', $string) === 1 ? str_replace(',', '', $string) : $string;

        return is_numeric($normalized) ? $normalized : null;
    }

    /** A yes/no a source stated, or null when it stated none (or something else). */
    public static function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (is_string($value) ? strtolower(trim($value)) : $value) {
            1, '1', 'true' => true,
            0, '0', 'false' => false,
            default => null,
        };
    }

    public static function integer(mixed $value): ?int
    {
        $string = self::numeric($value);

        return $string === null ? null : (int) $string;
    }

    public static function date(mixed $value): ?string
    {
        $string = self::string($value);
        if ($string === null) {
            return null;
        }

        try {
            return Carbon::parse($string)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    public static function dateTime(mixed $value): ?string
    {
        $string = self::string($value);
        if ($string === null) {
            return null;
        }

        try {
            return Carbon::parse($string)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array{code: string, description: string}>|null
     */
    public static function codes(mixed $value): ?array
    {
        if (! is_array($value)) {
            $string = self::string($value);
            if ($string === null) {
                return null;
            }

            return array_map(
                static fn (string $code): array => ['code' => trim($code), 'description' => ''],
                array_filter(explode(',', $string), static fn (string $code): bool => trim($code) !== '')
            );
        }

        $codes = [];
        foreach ($value as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $codes[] = ['code' => trim($entry), 'description' => ''];

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $code = self::string($entry['code'] ?? null);
            if ($code === null) {
                continue;
            }

            $codes[] = [
                'code' => $code,
                'description' => self::string($entry['description'] ?? $entry['display'] ?? null) ?? '',
            ];
        }

        return $codes === [] ? null : $codes;
    }

    /**
     * @return array<int, string>|null
     */
    public static function tags(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return null;
        }

        $tags = [];
        foreach ($value as $tag) {
            $tagText = self::string($tag);
            if ($tagText === null) {
                continue;
            }

            $tags[strtolower($tagText)] = $tagText;
        }

        return $tags === [] ? null : array_values($tags);
    }

    /**
     * @return array<int, string>|null
     */
    public static function stringList(mixed $value): ?array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (! is_array($value)) {
            return null;
        }

        $strings = [];
        foreach ($value as $entry) {
            $string = self::string($entry);
            if ($string !== null) {
                $strings[] = $string;
            }
        }

        return $strings === [] ? null : $strings;
    }

    public static function normalizeDocumentSource(mixed $source): string
    {
        return PhrDocumentSource::normalize(self::string($source));
    }

    public static function normalizeDocumentType(mixed $type): string
    {
        return PhrDocumentType::normalize(self::string($type));
    }
}
