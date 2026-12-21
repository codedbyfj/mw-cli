<?php

declare(strict_types=1);

namespace MwCli\Command;

use MediaWiki\MainConfigNames;
use MwCli\Command;
use MwCli\Download;
use MwCli\ExtensionInstaller;
use MwCli\Extensions;
use MwCli\ExtensionStatus;
use MwCli\Formatter;

/**
 * Installs and lists skins.
 */
class Skin extends Command
{
    /**
     * Installs skins from mediawiki.org, an archive, a git repository or a directory.
     *
     * A name is downloaded from mediawiki.org's ExtensionDistributor, for the branch of the
     * installed MediaWiki, such as REL1_43. Any other source goes into the directory its
     * skin.json names. It checks all of them, and the MediaWiki and PHP versions they require,
     * before it installs the first.
     *
     * ## OPTIONS
     *
     * <skin>...
     * : Skin name as on mediawiki.org (e.g. Timeless), .zip or .tar.gz file or https URL, git URL,
     * or the path of a local directory starting with /, ./ or ../.
     *
     * [--branch=<branch>]
     * : Branch of a name or git URL, e.g. master. Default: the branch of the installed MediaWiki
     * for a name, the default branch of a git repository.
     *
     * [--with-dependencies]
     * : Also install the skins they require that aren't active, by name from mediawiki.org.
     *
     * [--activate]
     * : Load the skins with wfLoadSkin() in LocalSettings.php.
     *
     * [--force]
     * : Replace a skin directory that exists.
     *
     * ## EXAMPLES
     *
     *     mw skin install Timeless
     *     mw skin install Timeless --activate --with-dependencies
     *     mw skin install Timeless --branch=master --force
     *     mw skin install https://git.example.org/vendor/MySkin.git
     *     mw skin install ~/Downloads/MySkin.zip
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function install(array $args, array $assocArgs): void
    {
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::StyleDirectory);
        $installer = ExtensionInstaller::skins(
            new Download($this->services()->getHttpRequestFactory(), $this->statusText(...), true),
            $this->services()->getExtensionRegistry(),
            $directory
        );
        $branch = isset($assocArgs['branch']) ? (string) $assocArgs['branch'] : null;
        $activate = !empty($assocArgs['activate']);
        $force = !empty($assocArgs['force']);
        $withDependencies = !empty($assocArgs['with-dependencies']);
        $installer->install($args, $branch, $force, $activate, $withDependencies, MW_CONFIG_FILE);
    }

    /**
     * Lists the installed skins, sorted by name.
     *
     * Active skins are loaded with wfLoadSkin(), and users can pick them in their preferences
     * unless $wgSkipSkins hides them.
     * Inactive ones have a skin.json in the skins directory but aren't loaded. One skin can
     * register several skin names, the names that $wgDefaultSkin and ?useskin= take. The default
     * field is true for the active skin that registers $wgDefaultSkin.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only skins with this status: active or inactive.
     *
     * [--limit=<n>]
     * : List at most this many skins.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, status, version, default, skins, path (the skin's
     * directory). Default: name, status, version, default.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw skin list
     *     mw skin list --status=active --fields=name,skins
     *     mw skin list --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $status = ExtensionStatus::fromOption($assocArgs);
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::StyleDirectory);
        $registry = $this->services()->getExtensionRegistry();
        // MediaWiki reads skin names in lower case.
        $defaultSkin = strtolower((string) $config->get(MainConfigNames::DefaultSkin));
        $rows = [];
        foreach (Extensions::skins($registry, $directory)->rows($status) as $row) {
            $skins = self::skinNames("{$row['path']}/skin.json");
            $default = in_array($defaultSkin, array_map('strtolower', $skins), true);
            $rows[] = $row + [
                'default' => $row['status'] === ExtensionStatus::Active->value && $default,
                'skins' => implode(', ', $skins),
            ];
        }
        // A wiki has a few skins at most, so they are cut here.
        $fields = ['name', 'status', 'version', 'default'];
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, $fields);
    }

    /**
     * The skin names a skin.json registers in ValidSkinNames.
     *
     * @return string[]
     */
    private static function skinNames(string $file): array
    {
        $json = json_decode((string) @file_get_contents($file), true);
        $names = is_array($json) ? $json['ValidSkinNames'] ?? null : null;
        return array_map('strval', array_keys(is_array($names) ? $names : []));
    }
}
