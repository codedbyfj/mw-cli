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
 * Installs and lists extensions.
 */
class Extension extends Command
{
    /**
     * Installs extensions from mediawiki.org, an archive, a git repository or a directory.
     *
     * A name is downloaded from mediawiki.org's ExtensionDistributor, for the branch of the
     * installed MediaWiki, such as REL1_43. Any other source goes into the directory its
     * extension.json names. It checks all of them, and the MediaWiki and PHP versions they require,
     * before it installs the first.
     * Extensions that need Composer, such as Semantic MediaWiki, are installed with Composer
     * instead.
     *
     * ## OPTIONS
     *
     * <extension>...
     * : Extension name as on mediawiki.org (e.g. Cargo), .zip or .tar.gz file or https URL, git
     * URL, or the path of a local directory starting with /, ./ or ../.
     *
     * [--branch=<branch>]
     * : Branch of a name or git URL, e.g. master. Default: the branch of the installed MediaWiki
     * for a name, the default branch of a git repository.
     *
     * [--with-dependencies]
     * : Also install the extensions they require that aren't active, by name from mediawiki.org.
     *
     * [--activate]
     * : Load the extensions with wfLoadExtension() in LocalSettings.php.
     *
     * [--force]
     * : Replace an extension directory that exists.
     *
     * ## EXAMPLES
     *
     *     mw extension install Cargo
     *     mw extension install Cargo --activate --with-dependencies
     *     mw extension install Cargo --branch=master --force
     *     mw extension install https://git.example.org/vendor/MyExtension.git
     *     mw extension install ~/Downloads/MyExtension.zip
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function install(array $args, array $assocArgs): void
    {
        $config = $this->services()->getMainConfig();
        $directory = (string) $config->get(MainConfigNames::ExtensionDirectory);
        $installer = ExtensionInstaller::extensions(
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
     * Lists the installed extensions, sorted by name.
     *
     * Active extensions are loaded with wfLoadExtension(). Inactive ones have an extension.json in
     * the extensions directory but aren't loaded with it. An extension loaded the old way, with
     * require_once, therefore shows as inactive, or isn't listed if it has no extension.json.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Only extensions with this status: active or inactive.
     *
     * [--limit=<n>]
     * : List at most this many extensions.
     *
     * [--format=<format>]
     * : table, json, csv, yaml, ids or count.
     *
     * [--fields=<fields>]
     * : Comma-separated fields to show: name, status, version, path (the extension's directory).
     * Default: name, status, version.
     *
     * [--field=<field>]
     * : Prints only the value of this field.
     *
     * ## EXAMPLES
     *
     *     mw extension list
     *     mw extension list --status=active --field=name
     *     mw extension list --format=json
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function list(array $args, array $assocArgs): void
    {
        $limit = $this->limit($assocArgs);
        $status = ExtensionStatus::fromOption($assocArgs);
        $directory = $this->services()->getMainConfig()->get(MainConfigNames::ExtensionDirectory);
        $registry = $this->services()->getExtensionRegistry();
        $rows = Extensions::extensions($registry, (string) $directory)->rows($status);
        // A wiki has a few dozen extensions at most, so they are cut here.
        Formatter::items(array_slice($rows, 0, $limit), $assocArgs, ['name', 'status', 'version']);
    }
}
