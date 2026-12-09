<?php

declare(strict_types=1);

namespace MwCli;

/**
 * Prints rows in the format picked with --format, limited to --fields (or one --field).
 */
class Formatter
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * A list of records.
     *
     * @param array<array<string,mixed>> $rows
     * @param array<string,string|bool> $assoc
     * @param string[] $defaultFields Shown unless --fields is passed.
     */
    public static function items(array $rows, array $assoc, array $defaultFields): void
    {
        $fields = self::fields($assoc, $defaultFields, $rows[array_key_first($rows)] ?? null);
        $rows = array_map(static fn (array $row): array => self::pick($row, $fields), array_values($rows));
        $format = Format::fromOption($assoc);
        if (isset($assoc['field'])) {
            $values = array_column($rows, $fields[0]);
            if ($format === Format::Json) {
                // One JSON array, `[]` for no rows.
                echo json_encode($values, self::JSON), "\n";
                return;
            }
            foreach ($values as $value) {
                echo self::scalar($value), "\n";
            }
            return;
        }

        switch ($format) {
            case Format::Json:
                // Objects even when the fields are named 0, 1, … (SELECT 0, 1).
                $objects = array_map(static fn (array $row): array|object => $row ? (object) $row : $row, $rows);
                echo json_encode($objects, self::JSON), "\n";
                break;
            case Format::Csv:
                self::csv($fields, $rows);
                break;
            case Format::Yaml:
                echo self::yaml($rows);
                break;
            case Format::Ids:
                if (!$fields) {
                    Runner::error('There is no field to print.');
                }
                $ids = array_map([self::class, 'scalar'], array_column($rows, $fields[0]));
                echo implode(' ', $ids), "\n";
                break;
            case Format::Count:
                echo count($rows), "\n";
                break;
            default:
                echo self::table($fields, $rows);
        }
    }

    /**
     * A single record. The table format prints it as Field/Value rows.
     *
     * @param array<string,mixed> $row
     * @param array<string,string|bool> $assoc
     */
    public static function item(array $row, array $assoc): void
    {
        $fields = self::fields($assoc, array_keys($row), $row);
        $row = self::pick($row, $fields);
        $one = [Format::Table, Format::Json, Format::Csv, Format::Yaml];
        $format = Format::fromOption($assoc, $one);
        if (isset($assoc['field'])) {
            $value = $row[$fields[0]];
            echo $format === Format::Json
                ? json_encode($value, self::JSON)
                : self::scalar($value), "\n";
            return;
        }
        $pairs = static fn (): array => array_map(
            static fn (string $field, mixed $value): array
                => ['Field' => $field, 'Value' => $value],
            array_keys($row),
            $row
        );
        switch ($format) {
            case Format::Json:
                echo json_encode($row, self::JSON), "\n";
                break;
            case Format::Csv:
                self::csv(['Field', 'Value'], $pairs());
                break;
            case Format::Yaml:
                echo self::yaml($row);
                break;
            default:
                echo self::table(['Field', 'Value'], $pairs());
        }
    }

    /**
     * @param string[] $header
     * @param list<array<string,mixed>> $rows
     */
    private static function csv(array $header, array $rows): void
    {
        $out = fopen('php://output', 'w') ?: Runner::error("Can't write to stdout.");
        fputcsv($out, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'scalar'], $row), ',', '"', '');
        }
        fclose($out);
    }

    /**
     * @param array<string,string|bool> $assoc
     * @param string[] $defaults
     * @param array<string,mixed>|null $sample A row to check the requested fields against.
     * @return string[]
     */
    public static function fields(array $assoc, array $defaults, ?array $sample): array
    {
        if (!isset($assoc['field']) && !isset($assoc['fields'])) {
            return $defaults;
        }
        $fields = isset($assoc['field'])
            ? [(string) $assoc['field']]
            : array_map('trim', explode(',', (string) $assoc['fields']));
        $unknown = $sample === null ? [] : array_diff($fields, array_keys($sample));
        if ($unknown) {
            Runner::error('Invalid field: ' . implode(', ', $unknown) . '.');
        }
        return $fields;
    }

    /**
     * @param array<string,mixed> $row
     * @param string[] $fields
     * @return array<string,mixed>
     */
    private static function pick(array $row, array $fields): array
    {
        // Not array_merge(): it renumbers fields named like a number, e.g. from SELECT 1.
        return array_replace(
            array_fill_keys($fields, null),
            array_intersect_key($row, array_flip($fields))
        );
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, self::JSON),
        };
    }

    /**
     * A box table on a terminal, tab-separated values when piped.
     *
     * @param string[] $fields
     * @param array<array<string,mixed>> $rows
     */
    private static function table(array $fields, array $rows): string
    {
        $cells = array_map(
            static fn (array $row): array => array_map([self::class, 'scalar'], array_values($row)),
            $rows
        );
        if (!stream_isatty(STDOUT)) {
            // One record per line: escape what would split it.
            $escape = static fn (string $cell): string => strtr(
                $cell,
                ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']
            );
            $lines = array_map(
                static fn (array $row): string => implode("\t", array_map($escape, $row)),
                [$fields, ...$cells]
            );
            return implode("\n", $lines) . "\n";
        }
        $widths = array_map('mb_strwidth', $fields);
        foreach ($cells as $row) {
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column], mb_strwidth($cell));
            }
        }
        $dashes = array_map(static fn (int $width): string => str_repeat('-', $width + 2), $widths);
        $rule = '+' . implode('+', $dashes) . "+\n";
        $line = static function (array $row) use ($widths): string {
            $out = '|';
            foreach ($row as $column => $cell) {
                $padding = str_repeat(' ', $widths[$column] - mb_strwidth($cell));
                $out .= ' ' . $cell . $padding . ' |';
            }
            return "$out\n";
        };
        return $rule . $line($fields) . $rule . implode('', array_map($line, $cells)) . $rule;
    }

    /**
     * Block YAML. Strings are plain where YAML reads them unchanged; others
     * are written as JSON scalars.
     *
     * @param array<string,mixed>|list<array<string,mixed>> $data
     */
    private static function yaml(array $data): string
    {
        $out = "---\n";
        $map = static function (array $row, string $indent): string {
            $lines = '';
            foreach ($row as $key => $value) {
                $lines .= "$indent$key: " . self::yamlScalar($value) . "\n";
            }
            return $lines;
        };
        if (!array_is_list($data)) {
            return $out . $map($data, '');
        }
        foreach ($data as $row) {
            $out .= "-\n" . $map($row, '  ');
        }
        return $out;
    }

    private static function yamlScalar(mixed $value): string
    {
        $reserved = ['true', 'false', 'null', 'yes', 'no', 'on', 'off', 'y', 'n'];
        // Quoted: anything a YAML 1.1 parser reads as a number, date, bool or null, or that
        // breaks the line's syntax.
        $plain = is_string($value) && $value !== ''
            && !preg_match('/^[\s\-?:,\[\]{}#&*!|>\'"%@`~.+=\d]|: | #|:$|\s$/', $value)
            && !preg_match('/[\x00-\x1F\x7F\x{85}\x{2028}\x{2029}]/u', $value)
            && !in_array(strtolower($value), $reserved, true);
        return $plain ? $value : (string) json_encode($value, self::JSON);
    }
}
