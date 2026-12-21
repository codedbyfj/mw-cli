#!/bin/sh
# Installs the wiki on first start, keeps a snapshot for reset-wiki, then serves.
set -e
cd /var/www/html

if [ ! -f LocalSettings.php ]; then
	if [ "$DB" = mariadb ]; then
		until mariadb-admin ping -h db -uroot -proot --silent; do sleep 1; done
		set -- --dbtype=mysql --dbserver=db --dbname=wiki --dbuser=root --dbpass=root
	else
		set -- --dbtype=sqlite --dbpath=/var/www/data
	fi
	php maintenance/run.php install "$@" --server=http://localhost --scriptpath= \
		--pass=AdminPassword123 'Test Wiki' Admin
	# Lets a scenario make an extension refuse a group change, e.g. for the "hook stopped" warning,
	# or refuse an upload, or run without UserMerge or with its deletion turned off, make the
	# wiki read-only through $wgReadOnly, or read interwiki prefixes from $wgInterwikiCache.
	cat >> LocalSettings.php <<'PHP'
// Deprecation and other development warnings show up in the output, so scenarios catch them.
$wgDevelopmentWarnings = true;
// An extension that refuses adding a user to the group MW_CLI_TEST_REFUSE_GROUP names.
$wgHooks['UserAddGroup'][] = static fn ( $user, &$group ) => getenv( 'MW_CLI_TEST_REFUSE_GROUP' ) !== $group;
// A temporary directory that may not exist, so MediaWiki can't create temporary files.
if ( getenv( 'MW_CLI_TEST_TMP_DIRECTORY' ) ) {
	$wgTmpDirectory = getenv( 'MW_CLI_TEST_TMP_DIRECTORY' );
}
// A small upload size limit, in bytes, for every kind of upload.
if ( getenv( 'MW_CLI_TEST_MAX_UPLOAD' ) ) {
	$wgMaxUploadSize = (int) getenv( 'MW_CLI_TEST_MAX_UPLOAD' );
}
// An extension that refuses every upload in the UploadVerifyUpload hook, which only runs during
// the upload itself.
$wgHooks['UploadVerifyUpload'][] = static function ( $upload, $user, $props, $comment, $text, &$error ) {
	if ( getenv( 'MW_CLI_TEST_REFUSE_UPLOAD' ) ) {
		$error = 'badaccess-group0';
	}
};
// After each finished upload, changes a local file (MW_CLI_TEST_CHANGE_AFTER_UPLOAD=<path>) or
// uploads a wiki file (MW_CLI_TEST_UPLOAD_AFTER_UPLOAD=<name>=<path>), as if someone did it
// while `mw media import` was busy with the files before.
$wgHooks['UploadComplete'][] = static function ( $upload ) {
	$change = getenv( 'MW_CLI_TEST_CHANGE_AFTER_UPLOAD' );
	if ( $change ) {
		file_put_contents( $change, 'x', FILE_APPEND );
	}
	$other = getenv( 'MW_CLI_TEST_UPLOAD_AFTER_UPLOAD' );
	if ( $other ) {
		[ $name, $path ] = explode( '=', $other, 2 );
		$file = MediaWiki\MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo()->newFile( $name );
		$user = MediaWiki\User\User::newSystemUser( 'Maintenance script', [ 'steal' => true ] );
		$file->upload( $path, 'Meanwhile', '', 0, false, false, $user );
	}
};
// Interwiki prefixes from $wgInterwikiCache instead of the interwiki table.
if ( getenv( 'MW_CLI_TEST_INTERWIKI_CACHE' ) ) {
	$wgInterwikiCache = [
		'__list:__global' => 'zz aa',
		'__global:zz' => '0 https://zz.example.org/$1',
		'__global:aa' => '1 https://aa.example.org/$1',
	];
}
// The main cache is APCu. This sets another, e.g. 1 for CACHE_DB, -1 for CACHE_ANYTHING or 'apcu'.
$mainCache = (string)getenv( 'MW_CLI_TEST_MAIN_CACHE' );
if ( $mainCache !== '' ) {
	$wgMainCacheType = is_numeric( $mainCache ) ? (int)$mainCache : $mainCache;
}
// Turns off $wgInvalidateCacheOnLocalSettingsChange, which `mw cache flush` relies on.
if ( getenv( 'MW_CLI_TEST_NO_CACHE_EPOCH' ) ) {
	$wgInvalidateCacheOnLocalSettingsChange = false;
}
// A read-only wiki; the value is the reason $wgReadOnly gives.
if ( getenv( 'MW_CLI_TEST_READ_ONLY' ) ) {
	$wgReadOnly = getenv( 'MW_CLI_TEST_READ_ONLY' );
}
// A database the wiki can't reach: no such SQLite directory or MariaDB server.
if ( getenv( 'MW_CLI_TEST_DB_DOWN' ) ) {
	$wgSQLiteDataDir = '/nonexistent';
	$wgDBserver = 'nonexistent.invalid';
}
// UserMerge is loaded unless a scenario turns it off, or only its deletion, for `mw user delete
// --reassign`.
if ( !getenv( 'MW_CLI_TEST_NO_USERMERGE' ) ) {
	wfLoadExtension( 'UserMerge' );
	$wgUserMergeEnableDelete = !getenv( 'MW_CLI_TEST_NO_USERMERGE_DELETE' );
}
if ( !getenv( 'MW_CLI_TEST_NO_ABUSEFILTER' ) ) {
	wfLoadExtension( 'AbuseFilter' );
}
PHP
	if [ "$SMW" = 1 ]; then
		# Semantic MediaWiki stores no annotations from Parsoid, MediaWiki's default parser since
		# 1.47 (https://github.com/SemanticMediaWiki/SemanticMediaWiki/issues/7205).
		printf "\$wgUseParsoidParser = false;\n" >> LocalSettings.php
		# Semantic MediaWiki connects while MediaWiki loads, before a command could see the error.
		printf "if ( !getenv( 'MW_CLI_TEST_DB_DOWN' ) ) {\n\twfLoadExtension( 'SemanticMediaWiki' );\n}\n" >> LocalSettings.php
	fi
	php maintenance/run.php update --quick
	# The snapshot starts with an empty job queue; Semantic MediaWiki's install queues jobs.
	php maintenance/run.php runJobs --quiet
	cp -a /var/www/html/LocalSettings.php /var/www/LocalSettings.php.snapshot
	if [ "$DB" = mariadb ]; then
		mariadb-dump -h db -uroot -proot wiki > /var/www/snapshot.sql
	else
		cp -a /var/www/data /var/www/data.snapshot
	fi
fi

if [ "$COVERAGE" = 1 ]; then
	# The container runs as root; hand build/ to the owner of the checkout so the host can write the report.
	mkdir -p /mw-cli/build/coverage && chown -R "$(stat -c %u:%g /mw-cli)" /mw-cli/build
	printf 'pcov.enabled=1\npcov.directory=/mw-cli\nauto_prepend_file=/mw-cli/tests/coverage/prepend.php\n' \
		> /usr/local/etc/php/conf.d/zz-pcov.ini
fi

touch /ready
/usr/sbin/sshd
exec apache2-foreground
