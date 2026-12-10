<?php

declare(strict_types=1);

namespace MwCli\Command;

use MwCli\Command;
use MwCli\Formatter;
use MwCli\Runner;
use SMW\DataItems\Property;
use SMW\DataTypeRegistry;
use SMW\RequestOptions;
use SMW\Services\ServicesFactory;

/**
 * Shows Semantic MediaWiki's data.
 */
class Smw extends Command
{
    public const GROUPS = ['property' => "Lists Semantic MediaWiki's properties."];

    /**
     * Lists the properties with their type and how often they are used.
     *
     * Like Special:Properties, the list comes from Semantic MediaWiki's property statistics and
     * includes its predefined properties, such as Modification date. Unused properties are listed
     * with a count of 0. It is sorted by name. A type without a name shows as its ID, such as
     * __typ, and a property without a name as its key.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : Maximum number of properties.
     *
     * [--format=<format>]
     * : table, json, csv, yaml or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show. Default: name,type,count.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw smw property list
     *     mw smw property list --format=csv
     *     mw smw property list --field=name
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function propertyList(array $args, array $assocArgs): void
    {
        $this->needsSmw('mw smw property list');
        $options = new RequestOptions();
        $limit = $this->limit($assocArgs);
        $limit === null || $options->setLimit($limit);
        $lookup = ServicesFactory::getInstance()->getStore()->getPropertiesSpecial($options);
        $types = DataTypeRegistry::getInstance();
        $rows = [];
        $skipped = "Skipped a property whose name Semantic MediaWiki can't resolve.";
        foreach ($lookup->fetchList() as [$property, $count]) {
            // An error item stands for a property whose name Semantic MediaWiki can't resolve.
            $known = $property instanceof Property;
            $known || Runner::warning($skipped);
            $type = $known ? $property->findPropertyValueType() : '';
            $known && $rows[] = [
                'name' => $property->getLabel() ?: $property->getKey(),
                'type' => $types->findTypeLabel($type) ?: $type,
                'count' => $count,
            ];
        }
        Formatter::items($rows, $assocArgs, ['name', 'type', 'count']);
    }
}
