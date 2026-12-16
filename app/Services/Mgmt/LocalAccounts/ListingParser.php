<?php

// Modified by GIA Consulting: parse a Windows local-account listing.

namespace App\Services\Mgmt\LocalAccounts;

use App\Services\Mgmt\InvalidParams;

/** Turns agent output into the snapshot rows the panel stores. No secrets. */
final class ListingParser
{
    public const SOURCES = ['Local', 'MicrosoftAccount', 'ActiveDirectory', 'AzureAD', 'Unknown'];

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function parse(string $output): array
    {
        $json = $output;
        if (preg_match('/GIA_LA_LIST_BEGIN\s*(.*?)\s*GIA_LA_LIST_END/s', $output, $m)) {
            $json = $m[1];
        }
        $json = trim($json);
        if ($json === '' || strcasecmp($json, 'null') === 0) {
            return [];
        }
        $data = json_decode($json, true);
        if (! is_array($data)) {
            throw new InvalidParams('The account list was not valid JSON.');
        }
        if ($data !== [] && ! array_is_list($data)) {
            $data = [$data];
        }

        $rows = [];
        foreach ($data as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' || strlen($name) > 64 || ! LocalAccountService::validName($name)) {
                continue;
            }
            $source = self::source($row['source'] ?? null);
            $rows[] = [
                'name' => $name,
                'full_name' => self::text($row['full_name'] ?? null, 128),
                'enabled' => self::boolish($row['enabled'] ?? false),
                'is_admin' => self::boolish($row['is_admin'] ?? false),
                'password_required' => self::boolish($row['password_required'] ?? false),
                'password_last_set' => self::date($row['password_last_set'] ?? null),
                'password_expires' => self::date($row['password_expires'] ?? null),
                'password_never_expires' => self::boolish($row['password_never_expires'] ?? false),
                'last_logon' => self::date($row['last_logon'] ?? null),
                'locked_out' => self::boolish($row['locked_out'] ?? false),
                'source' => $source,
            ];
        }

        return $rows;
    }

    public static function source(mixed $value): string
    {
        $raw = is_string($value) ? trim($value) : '';

        return match (strtolower(str_replace([' ', '_', '-'], '', $raw))) {
            'local' => 'Local',
            'microsoftaccount', 'microsoft' => 'MicrosoftAccount',
            'activedirectory', 'ad', 'domain' => 'ActiveDirectory',
            'azuread', 'azureadaccount', 'entra', 'entraid' => 'AzureAD',
            default => 'Unknown',
        };
    }

    private static function text(mixed $value, int $max): string
    {
        $text = trim((string) (is_scalar($value) ? $value : ''));

        return mb_substr($text, 0, $max);
    }

    private static function boolish(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes'], true);
        }

        return false;
    }

    private static function date(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 40) {
            return null;
        }
        $stamp = strtotime($value);

        return $stamp === false ? null : gmdate('c', $stamp);
    }
}
