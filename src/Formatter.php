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
     * A list of records. Piped output is written row by row, so a list command can pass a
     * generator and doesn't need to hold every row in memory.
     *
     * @param array<array<string,mixed>>|Iterator<mixed,array<string,mixed>> $rows
     * @param array<string,string|bool> $assoc
     * @param string[] $defaultFields Shown unless --fields is passed.
     */
    public static function items(array|Iterator $rows, array $assoc, array $defaultFields): void
    {
        $iterator = is_array($rows) ? new ArrayIterator($rows) : $rows;
        $iterator->rewind();
        $first = $iterator->valid() ? $iterator->current() : null;
        // A generator without rows has finished and can't be read again.
        $first === null && $iterator = new ArrayIterator([]);
        $fields = self::fields($assoc, $defaultFields, $first);
        $format = Format::fromOption($assoc);
        // Each format reads the rows from the start again, which a generator allows before its
        // second row.
        $rows = self::map($iterator, static fn (array $row): array => self::pick($row, $fields));
        // --format=count prints the number of rows, also with --field.
        if (isset($assoc['field']) && $format !== Format::Count) {
            $values = self::map($rows, static fn (array $row): mixed => $row[$fields[0]]);
            if ($format === Format::Json) {
                self::jsonList($values);
                return;
            }
            foreach ($values as $value) {
                echo self::scalar($value), "\n";
            }
            return;
        }

        match ($format) {
            // Objects even when the fields are named 0, 1, … (SELECT 0, 1).
            Format::Json => self::jsonList(
                self::map($rows, static fn (array $row): array|object => $row ? (object) $row : $row)
            ),
            Format::Csv => self::csv($fields, $rows),
            Format::Yaml => self::yamlList($rows),
            Format::Ids => self::ids($rows, $fields),
            Format::Count => print iterator_count($iterator) . "\n",
            default => self::table($fields, $rows),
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
                self::table(['Field', 'Value'], $pairs());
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
     * @param iterable<mixed> $items
     * @return Generator<int,mixed>
     */
    private static function map(iterable $items, callable $callback): Generator
    {
        foreach ($items as $item) {
            yield $callback($item);
        }
    }

    /**
     * One JSON array, written item by item.
     *
     * @param Generator<int,mixed> $items
     */
    private static function jsonList(Generator $items): void
    {
        echo '[';
        foreach ($items as $index => $item) {
            echo $index ? ',' : '', json_encode($item, self::JSON);
        }
        echo "]\n";
    }

    /**
     * @param iterable<array<string,mixed>> $rows
     */
    private static function yamlList(iterable $rows): void
    {
        echo "---\n";
        foreach ($rows as $row) {
            echo "-\n", self::yamlMap($row, '  ');
        }
    }

    /**
     * @param Generator<int,array<string,mixed>> $rows
     * @param string[] $fields
     */
    private static function ids(Generator $rows, array $fields): void
    {
        $fields || Runner::error('There is no field to print.');
        foreach ($rows as $index => $row) {
            echo $index ? ' ' : '', self::scalar($row[$fields[0]]);
        }
        echo "\n";
    }

    /**
     * A box table on a terminal, tab-separated values when piped, which is what the tests see.
     *
     * @param string[] $fields
     * @param iterable<array<string,mixed>> $rows Rows with only the fields.
     */
    private static function table(array $fields, iterable $rows): void
    {
        if (!stream_isatty(STDOUT)) {
            // One record per line: escape what would split it.
            $escape = static fn (string $cell): string => strtr(
                $cell,
                ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']
            );
            echo implode("\t", array_map($escape, $fields)), "\n";
            foreach ($rows as $row) {
                $cells = array_map(
                    static fn (mixed $value): string => $escape(self::scalar($value)),
                    array_values($row)
                );
                echo implode("\t", $cells), "\n";
            }
            return;
        }
        // The column widths need every row first.
        $cells = [];
        $widths = array_map('mb_strwidth', $fields);
        foreach ($rows as $row) {
            $row = array_map([self::class, 'scalar'], array_values($row));
            foreach ($row as $column => $cell) {
                $widths[$column] = max($widths[$column], mb_strwidth($cell));
            }
            $cells[] = $row;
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
