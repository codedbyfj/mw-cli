<?php

declare(strict_types=1);

namespace MwCli;

use ArrayIterator;
use Generator;
use Iterator;

/**
 * Prints rows in the format picked with --format, limited to --fields (or one --field).
 */
class Formatter
{
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * A list of records.
     *
     * @param iterable<array<string,mixed>> $rows
     * @param array<string,string|bool> $assoc
     * @param string[] $defaultFields Shown unless --fields is passed.
     */
    public static function items(iterable $rows, array $assoc, array $defaultFields): void
    {
        $iterator = is_array($rows)
            ? new ArrayIterator($rows)
            : (static function (iterable $rows): Generator {
                yield from $rows;
            })($rows);
        $iterator->rewind();
        $first = $iterator->valid() ? $iterator->current() : null;
        $fields = self::fields($assoc, $defaultFields, $first);
        $format = Format::fromOption($assoc);
        if (isset($assoc['field'])) {
            self::streamField($iterator, $fields[0], $format);
            return;
        }

        match ($format) {
            Format::Json => self::streamJson($iterator, $fields),
            Format::Csv => self::csv($fields, self::picked($iterator, $fields)),
            Format::Yaml => self::streamYaml($iterator, $fields),
            Format::Ids => self::streamIds($iterator, $fields),
            Format::Count => self::streamCount($iterator),
            default => self::streamTable($fields, $iterator),
        };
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
                echo "---\n" . self::yamlMap($row, '');
                break;
            default:
                self::streamTable(['Field', 'Value'], new ArrayIterator($pairs()));
        }
    }

    /**
     * @param string[] $header
     * @param iterable<array<string,mixed>> $rows
     */
    private static function csv(array $header, iterable $rows): void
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
     * @param Iterator<mixed,array<string,mixed>> $rows
     * @param string[] $fields
     * @return Generator<int,array<string,mixed>>
     */
    private static function picked(Iterator $rows, array $fields): Generator
    {
        while ($rows->valid()) {
            yield self::pick($rows->current(), $fields);
            $rows->next();
        }
    }

    /**
     * @param Iterator<mixed,array<string,mixed>> $rows
     */
    private static function streamField(Iterator $rows, string $field, Format $format): void
    {
        if ($format === Format::Json) {
            echo '[';
            $first = true;
            while ($rows->valid()) {
                $value = $rows->current()[$field] ?? null;
                echo ($first ? '' : ',') . json_encode($value, self::JSON);
                $first = false;
                $rows->next();
            }
            echo "]\n";
            return;
        }
        while ($rows->valid()) {
            echo self::scalar($rows->current()[$field] ?? null), "\n";
            $rows->next();
        }
    }

    /**
     * @param Iterator<mixed,array<string,mixed>> $rows
     * @param string[] $fields
     */
    private static function streamJson(Iterator $rows, array $fields): void
    {
        echo '[';
        $first = true;
        while ($rows->valid()) {
            $picked = self::pick($rows->current(), $fields);
            // Objects even when the fields are named 0, 1, … (SELECT 0, 1).
            $item = $picked ? (object) $picked : $picked;
            echo ($first ? '' : ',') . json_encode($item, self::JSON);
            $first = false;
            $rows->next();
        }
        echo "]\n";
    }

    /**
     * @param Iterator<mixed,array<string,mixed>> $rows
     * @param string[] $fields
     */
    private static function streamYaml(Iterator $rows, array $fields): void
    {
        echo "---\n";
        while ($rows->valid()) {
            echo "-\n" . self::yamlMap(self::pick($rows->current(), $fields), '  ');
            $rows->next();
        }
    }

    /**
     * @param Iterator<mixed,array<string,mixed>> $rows
     * @param string[] $fields
     */
    private static function streamIds(Iterator $rows, array $fields): void
    {
        if (!$fields) {
            Runner::error('There is no field to print.');
        }
        $field = $fields[0];
        $first = true;
        while ($rows->valid()) {
            echo ($first ? '' : ' ') . self::scalar($rows->current()[$field] ?? null);
            $first = false;
            $rows->next();
        }
        echo "\n";
    }

    /**
     * @param Iterator<mixed,array<string,mixed>> $rows
     */
    private static function streamCount(Iterator $rows): void
    {
        $count = 0;
        while ($rows->valid()) {
            $count++;
            $rows->next();
        }
        echo $count, "\n";
    }

    /**
     * A box table on a terminal, tab-separated values when piped.
     *
     * @param string[] $fields
     * @param Iterator<mixed,array<string,mixed>> $rows
     */
    private static function streamTable(array $fields, Iterator $rows): void
    {
        if (!stream_isatty(STDOUT)) {
            // One record per line: escape what would split it.
            $escape = static fn (string $cell): string => strtr(
                $cell,
                ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']
            );
            echo implode("\t", array_map($escape, $fields)), "\n";
            while ($rows->valid()) {
                $picked = self::pick($rows->current(), $fields);
                $cells = array_map(
                    static fn (mixed $value): string => $escape(self::scalar($value)),
                    array_values($picked)
                );
                echo implode("\t", $cells), "\n";
                $rows->next();
            }
            return;
        }
        $cells = [];
        $widths = array_map('mb_strwidth', $fields);
        while ($rows->valid()) {
            $picked = self::pick($rows->current(), $fields);
            $row = array_map([self::class, 'scalar'], array_values($picked));
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column], mb_strwidth($cell));
            }
            $cells[] = $row;
            $rows->next();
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
        echo $rule, $line($fields), $rule, implode('', array_map($line, $cells)), $rule;
    }

    /**
     * Block YAML. Strings are plain where YAML reads them unchanged; others
     * are written as JSON scalars.
     *
     * @param array<string,mixed> $row
     */
    private static function yamlMap(array $row, string $indent): string
    {
        $lines = '';
        foreach ($row as $key => $value) {
            $lines .= "$indent$key: " . self::yamlScalar($value) . "\n";
        }
        return $lines;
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
