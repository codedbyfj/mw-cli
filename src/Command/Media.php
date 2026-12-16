<?php

declare(strict_types=1);

namespace MwCli\Command;

use File;
use MediaWiki\MainConfigNames;
use MediaWiki\User\User;
use MwCli\Command;
use MwCli\FileUpload;
use MwCli\Runner;
use StatusValue;
use UploadBase;
use Wikimedia\FileBackend\FSFile\TempFSFile;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Imports files into the wiki.
 */
class Media extends Command
{
    /**
     * Uploads files to the wiki: local files, files from URLs, or a file from stdin.
     *
     * Each file goes through MediaWiki's upload checks, gets a file description page, and shows
     * up in the file history and the upload log. Every file is checked before the first upload,
     * and a file that fails the checks stops the whole import. An extension can still refuse a
     * file during its upload; the other files are imported then. A file that already exists
     * fails unless --overwrite uploads it as a new version. A file that is the same as its wiki
     * file is skipped.
     *
     * ## OPTIONS
     *
     * <file>...
     * : Path to a file to import, an http(s) URL to download it from, or - to read it from stdin
     * (with --title); a local file named - is ./-. Over SSH, a path is a path on the remote
     * host and the remote host downloads a URL, while stdin comes from the local one. A URL is
     * downloaded through the wiki's HTTP settings, whatever $wgAllowCopyUploads says, which only
     * applies to uploads through the web. Its time limit is $wgCopyUploadTimeout, or else
     * $wgHTTPTimeout, for the whole download, at most $wgHTTPMaxTimeout. A URL can't hold a
     * user or password, which would show in the process list; download such a file and pipe it
     * in with - instead, with a tool that fails on errors (curl -f), because a pipe that ends
     * early looks like a complete file.
     *
     * [--title=<title>]
     * : File name in the wiki, without the File: prefix. Only with a single file; otherwise each
     * file keeps its own name.
     *
     * [--desc=<text>]
     * : Wikitext for the description page, if the file has none yet. Default: the summary. An
     * existing description page, for example of a new version, keeps its text.
     *
     * [--summary=<summary>]
     * : Upload summary for the file history and the upload log.
     *
     * [--overwrite]
     * : Upload a file that already exists as a new version.
     *
     * [--skip-duplicates]
     * : Skip a file whose content the wiki already has under any name, or that an earlier file
     * of the same import has.
     *
     * [--porcelain]
     * : Print only the page ID of each file description page, for scripts.
     *
     * ## EXAMPLES
     *
     *     mw media import logo.png --title=Wiki_logo.png --summary='New logo' --overwrite
     *     mw media import photos/*.jpg --desc='[[Category:Photos]]' --skip-duplicates
     *     mw media import https://example.org/images/banner.png
     *     cat logo.png | mw @prod media import - --title=Logo.png
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    public function import(array $args, array $assocArgs): void
    {
        $args = array_values(array_unique($args));
        self::checkArgs($args, $assocArgs);
        $this->failIfStorageReadOnly();
        $performer = $this->performer();
        // Each file in the order given: its argument, its upload or why it is skipped, and the
        // checked copy if the upload has to use it.
        $plan = [];
        // Wiki file => file as shown, and content hash => file as shown, within this import.
        $targets = [];
        $hashes = [];
        $failed = 0;
        foreach ($args as $path) {
            $name = (string) ($assocArgs['title'] ?? self::defaultName($path));
            $shown = self::shown($path);
            $result = $this->check($path, $name, $performer, $assocArgs);
            if (is_string($result)) {
                $failed++;
                Runner::warning("Unable to import file '$shown'. Reason: $result");
                continue;
            }
            [$upload, $target, $duplicate, $existing, $unchanged, $kept] = $result;
            $hash = (string) $upload->getTempFileSha1Base36();
            // A file that would be the same as its wiki file is never uploaded again.
            $reason = $unchanged
                ? "'$target' already has this content."
                : self::skipReason($duplicate, $hashes[$hash] ?? null, $assocArgs);
            if ($reason !== null) {
                $plan[] = [$path, $reason, null];
                continue;
            }
            $problem = self::conflict($target, $targets[$target] ?? null, $existing, $assocArgs);
            if ($problem !== null) {
                $failed++;
                Runner::warning("Unable to import file '$shown'. Reason: $problem");
                continue;
            }
            $targets[$target] = $shown;
            $hashes[$hash] ??= $shown;
            $plan[] = [$path, $upload, $kept];
        }
        // Nothing is imported unless every file passes the checks.
        $skipped = count(array_filter($plan, static fn (array $entry): bool => is_string($entry[1])));
        $skips = $skipped ? ", $skipped skipped" : '';
        $failed && Runner::error("No files imported ($failed failed$skips).");
        $this->upload($plan, $performer, $assocArgs);
    }

    /**
     * Ends the command if the file arguments and --title don't fit together.
     *
     * @param string[] $args
     * @param array<string,string|bool> $assocArgs
     */
    private static function checkArgs(array $args, array $assocArgs): void
    {
        if (in_array('-', $args, true)) {
            count($args) > 1 && Runner::error('A file from stdin (-) can only be imported alone.');
            isset($assocArgs['title']) || Runner::error('A file from stdin (-) needs --title.');
            // Reading a terminal would wait for typed input that is never a file.
            stream_isatty(STDIN) && Runner::error('The file is read from stdin. Pipe it in.');
        }
        if (isset($assocArgs['title']) && count($args) > 1) {
            Runner::error('--title works only with a single file.');
        }
    }

    /**
     * Ends the command if the wiki, or its file storage on its own (e.g. during maintenance),
     * is read-only.
     */
    private function failIfStorageReadOnly(): void
    {
        $this->failIfReadOnly();
        $reason = $this->services()->getRepoGroup()->getLocalRepo()->getReadOnlyReason();
        $reason === false || Runner::error(self::readOnlyMessage((string) $reason));
    }

    /**
     * Why --skip-duplicates skips a checked file, if it does.
     *
     * @param ?string $duplicate A wiki file with the same content.
     * @param ?string $earlier An earlier file of this import with the same content, as shown.
     * @param array<string,string|bool> $assocArgs
     */
    private static function skipReason(?string $duplicate, ?string $earlier, array $assocArgs): ?string
    {
        if (empty($assocArgs['skip-duplicates'])) {
            return null;
        }
        $reason = $duplicate === null ? null : "Its content already exists as '$duplicate'.";
        $inImport = "It has the same content as '$earlier' in this import.";
        return $reason ?? ($earlier === null ? null : $inImport);
    }

    /**
     * Why a checked file can't go to its wiki file, if it can't.
     *
     * @param ?string $earlier An earlier file of this import with the same target, as shown.
     * @param array<string,string|bool> $assocArgs
     */
    private static function conflict(
        string $target,
        ?string $earlier,
        bool $existing,
        array $assocArgs
    ): ?string {

        if ($existing && empty($assocArgs['overwrite'])) {
            return "'$target' already exists. Pass --overwrite to upload a new version.";
        }
        $other = "'$earlier' in this import is also uploaded as '$target'.";
        return $earlier === null ? null : $other;
    }

    /**
     * Uploads the checked files and reports them.
     *
     * @param list<array{0:string,1:FileUpload|string,2:?TempFSFile}> $plan Path, the upload or
     *     why it is skipped, and the checked copy if the upload has to use it.
     * @param array<string,string|bool> $assocArgs
     */
    private function upload(array $plan, User $performer, array $assocArgs): void
    {
        $porcelain = !empty($assocArgs['porcelain']);
        $overwrite = !empty($assocArgs['overwrite']);
        $summary = (string) ($assocArgs['summary'] ?? '');
        // Without --desc, the summary describes a new file, as in MediaWiki's upload API.
        $text = (string) ($assocArgs['desc'] ?? $summary);
        $imported = 0;
        $skipped = 0;
        foreach ($plan as [$path, $upload, $kept]) {
            $shown = self::shown($path);
            if (is_string($upload)) {
                $skipped++;
                $porcelain || Runner::progress(
                    "Skipped importing file '$shown'. Reason: $upload"
                );
                continue;
            }
            // The upload moves its source into the wiki, so a local file gets a new copy here,
            // deleted when this loop moves on. The checked copy of stdin or a URL is kept in
            // the plan until the end.
            $copy = $kept ?? $this->copy($path);
            // Since the checks, the file may have changed, or someone uploaded its wiki file.
            $problem = match (true) {
                is_string($copy) => $copy,
                // A kept copy is the checked one, private to this process.
                $kept === null && !$upload->useCopy($copy->getPath())
                    => 'The file changed after it was checked.',
                !$overwrite && $upload->targetExists() => 'Its wiki file was uploaded meanwhile.',
                default => null,
            };
            if ($problem === null) {
                $status = $upload->performUpload($summary, $text, false, $performer);
                $problem = $status->isOK() ? null : $this->statusText($status);
            }
            if ($problem !== null) {
                Runner::warning("Unable to import file '$shown'. Reason: $problem");
                continue;
            }
            $imported++;
            $title = $upload->getTitle();
            $porcelain
                ? Runner::line((string) $title?->getArticleID(IDBAccessObject::READ_LATEST))
                : Runner::progress("Imported file '$shown' as '{$title?->getPrefixedText()}'.");
        }
        self::report($imported, $skipped, count($plan), $porcelain);
    }

    /**
     * Ends the import with the counts: an error if a file failed, otherwise a success message.
     */
    private static function report(int $imported, int $skipped, int $total, bool $porcelain): void
    {
        $failed = $total - $skipped - $imported;
        $parts = array_filter([
            $failed ? "$failed failed" : '',
            $skipped ? "$skipped skipped" : '',
        ]);
        $details = $parts ? ' (' . implode(', ', $parts) . ')' : '';
        $counts = "$imported of " . self::plural($total, 'file') . $details;
        if ($failed) {
            Runner::error($imported ? "Only imported $counts." : "No files imported$details.");
        }
        $porcelain || Runner::success("Imported $counts.");
    }

    /**
     * Checks one file. Returns why it can't be imported, or its upload, the wiki file it
     * becomes, a wiki file with the same content, whether its wiki file exists, whether that
     * one has the same content, and the checked copy if the upload has to use it.
     *
     * @param array<string,string|bool> $assocArgs
     * @return string|array{0:FileUpload,1:string,2:?string,3:bool,4:bool,5:?TempFSFile}
     */
    private function check(
        string $path,
        string $name,
        User $performer,
        array $assocArgs
    ): string|array {

        $url = self::isUrl($path);
        $local = $path !== '-' && !$url;
        $problem = match (true) {
            // A password in the command line shows in the process list and the shell history.
            // Whatever shown() hides is a login, even in a URL that parse_url() can't read.
            $url && self::shown($path) !== $path
                => "A URL can't hold a user or password. Download the file and pipe it in with -.",
            // A URL such as https://example.org/download/ has no file name to take.
            $url && !isset($assocArgs['title']) && !str_contains($name, '.')
                => "Pass --title with a file name.",
            !$local => null,
            !file_exists($path) => "File doesn't exist.",
            !is_file($path) => "It isn't a file.",
            !is_readable($path) => "File isn't readable.",
            default => null,
        };
        if ($problem !== null) {
            return $problem;
        }
        // MediaWiki reads the file several times while it checks it, so the checks run on a
        // private copy that nobody can change in between. Its hash is what the upload compares
        // against later. A local copy is deleted when this method returns; stdin and a URL
        // can't be read again, so their copy is kept for the upload.
        $copy = $this->copy($path);
        if (is_string($copy)) {
            return $copy;
        }
        $upload = new FileUpload($copy->getPath(), $name, $url ? 'url' : null);
        // The UploadVerifyUpload hook isn't part of these checks: as in MediaWiki, it only runs
        // during the upload. Running it twice would let extensions such as AbuseFilter log every
        // file twice, so a refusal there stops only that file.
        $verification = $upload->verifyUpload();
        if ($verification['status'] !== UploadBase::OK) {
            return $this->verificationText($verification, $name);
        }
        $warnings = $upload->checkWarnings($performer);
        $target = (string) $upload->getTitle()?->getPrefixedText();
        $existing = ($warnings['exists']['warning'] ?? '') === 'exists';
        $unchanged = isset($warnings['no-change']);
        $kept = $local ? null : $copy;
        return [$upload, $target, self::duplicate($warnings), $existing, $unchanged, $kept];
    }

    /**
     * A copy of the file, from its path, stdin (-) or a URL, in a temporary file that is deleted
     * with the object; or why there is none. It has no extension: MediaWiki takes the type from
     * the file name in the wiki, and a long local extension could make the temporary name too
     * long.
     */
    private function copy(string $source): TempFSFile|string
    {
        // Each failure is a reason for this file only, so an import that already uploaded files
        // goes on with the rest. MediaWiki gives no temporary file if $wgTmpDirectory is
        // missing or can't be written.
        $copy = $this->services()->getTempFSFileFactory()->newTempFSFile('mw-import-');
        if ($copy === null) {
            return "Can't create a temporary file.";
        }
        $target = $copy->getPath();
        $result = match (true) {
            $source === '-' => self::readStdin($target) ?? true,
            self::isUrl($source) => $this->download($source, $target) ?? true,
            default => copy($source, $target),
        };
        $failed = is_string($result) ? $result : "Can't copy it to a temporary file.";
        return $result === true ? $copy : $failed;
    }

    /**
     * Copies stdin into the file, but not more than one byte above what an upload may be: that
     * byte lets the upload checks report the file as too large. Returns why it failed, if it did.
     */
    private static function readStdin(string $path): ?string
    {
        $max = (int) UploadBase::getMaxUploadSize();
        $file = fopen($path, 'wb');
        // Without a limit, all of it.
        $length = $max < PHP_INT_MAX ? $max + 1 : null;
        $copied = $file ? stream_copy_to_stream(STDIN, $file, $length) : false;
        $file && fclose($file);
        return $copied === false ? "Can't copy it to a temporary file." : null;
    }

    /**
     * Downloads the URL into the file through MediaWiki's HTTP client, which follows the wiki's
     * proxy and timeout settings. Returns why the download failed, if it did.
     */
    private function download(string $url, string $path): ?string
    {
        $file = fopen($path, 'wb');
        $max = (int) UploadBase::getMaxUploadSize('url');
        $config = $this->services()->getMainConfig();
        $timeout = $config->get(MainConfigNames::CopyUploadTimeout);
        $options = ['followRedirects' => false, 'timeout' => $timeout ?: null];
        $proxy = $config->get(MainConfigNames::CopyUploadProxy);
        $options += $proxy ? ['proxy' => $proxy] : [];
        $written = 0;
        $short = false;
        $request = null;
        // MediaWiki's client would write the body of each redirect into the file too, so this
        // follows redirects itself, as MediaWiki's own URL uploads do, and starts the file over.
        // Unlike them, it follows every 3xx response with a Location, and up to five redirects
        // rather than four.
        for ($hops = 0; $hops <= 5; $hops++) {
            $file && ftruncate($file, 0) && rewind($file);
            $written = 0;
            $short = false;
            $request = $this->services()->getHttpRequestFactory()->create($url, $options, __METHOD__);
            // Streams the body into the file, so a large file doesn't have to fit into memory,
            // and stops once it is larger than an upload from a URL may be.
            // Without curl, the client doesn't stop on a short write, so it is noted here.
            $request->setCallback(
                static function (mixed $handle, string $data) use ($file, $max, &$written, &$short): int {
                    $written += strlen($data);
                    $length = $file && $written <= $max ? (int) fwrite($file, $data) : 0;
                    $short = $short || $length < strlen($data);
                    return $length;
                }
            );
            $status = $request->execute();
            $location = (string) $request->getResponseHeader('location');
            $next = self::redirect($request->getStatus(), $location, $url);
            if ($next === null) {
                break;
            }
            $url = $next;
        }
        $file && fclose($file);
        $code = (int) $request?->getStatus();
        // An HTTP error comes first: the body of an error page isn't the file.
        return match (true) {
            $code < 400 && $written > $max => "The file is larger than $max bytes.",
            $code < 400 && $short => "Can't copy it to a temporary file.",
            // MediaWiki counts a redirect as a success, but its body isn't the file.
            $code >= 300 && $code < 400 => "Can't download it: it redirects too often, or nowhere.",
            $status->isOK() => null,
            // A failed connection brings a second error, a meaningless "0 Error" status.
            default => "Can't download it: " . rtrim($this->statusText(
                StatusValue::newFatal($status->getMessages()[0])
            ), '.') . '.',
        };
    }

    /**
     * The URL a response with this status and Location header redirects to, or null if it
     * isn't a redirect.
     */
    private static function redirect(int $code, string $location, string $url): ?string
    {
        if ($code < 300 || $code >= 400 || $location === '') {
            return null;
        }
        // The Location may be relative to the URL that sent it.
        $parts = parse_url($url) ?: [];
        $scheme = $parts['scheme'] ?? 'http';
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';
        $origin = "$scheme://" . ($parts['host'] ?? '') . $port;
        $path = $parts['path'] ?? '/';
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);
        // A Location with any scheme, which goes in lower case to MediaWiki's client; the
        // client refuses those it can't fetch.
        $absolute = preg_match('#^([a-z][a-z0-9+.-]*)(:.*)$#is', $location, $match)
            ? strtolower($match[1]) . $match[2]
            : null;
        return match (true) {
            $absolute !== null => $absolute,
            str_starts_with($location, '//') => "$scheme:$location",
            str_starts_with($location, '/') => $origin . $location,
            str_starts_with($location, '?') => $origin . $path . $location,
            default => $origin . $directory . $location,
        };
    }

    /**
     * The file name in the wiki without --title: the local file's name, or the last part of the
     * URL's path.
     */
    private static function defaultName(string $source): string
    {
        if (!self::isUrl($source)) {
            return basename($source);
        }
        // The last part of the path is decoded only once it is split off, so an encoded slash
        // stays in the name. A URL that ends in a directory names no file.
        $path = (string) parse_url($source, PHP_URL_PATH);
        return str_ends_with($path, '/') ? '' : rawurldecode(basename($path));
    }

    /**
     * The file argument for messages: a URL without its user and password, which would end up
     * in logs.
     */
    private static function shown(string $source): string
    {
        // Only at the start, up to the last @ before the path, as PHP and curl read a URL, in
        // any case.
        return (string) preg_replace('~^(https?://)[^\s/?#]*@~i', '$1', $source);
    }

    /**
     * Whether the file argument is a URL to download.
     */
    private static function isUrl(string $source): bool
    {
        // Lower case only, as MediaWiki's HTTP client accepts.
        return (bool) preg_match('#^https?://#', $source);
    }

    /**
     * The name of a file in the wiki with the same content, from the upload warnings.
     *
     * @param array<string,mixed> $warnings
     */
    private static function duplicate(array $warnings): ?string
    {
        // Another name with the same content; the same name is handled as 'no-change'.
        // Duplicates in a shared repository such as Wikimedia Commons don't count.
        $files = array_filter(
            (array) ($warnings['duplicate'] ?? []),
            static fn (mixed $file): bool => $file instanceof File && $file->isLocal()
        );
        $file = reset($files);
        return $file instanceof File ? $file->getTitle()->getPrefixedText() : null;
    }

    /**
     * Why MediaWiki rejected the file, as a sentence.
     *
     * @param array<string,mixed> $verification The result of UploadBase::verifyUpload().
     */
    private function verificationText(array $verification, string $name): string
    {
        // A failed content check brings a message of its own.
        if (isset($verification['details'])) {
            return $this->statusText(StatusValue::newFatal(...(array) $verification['details']));
        }
        $config = $this->services()->getMainConfig();
        $allowed = (array) $config->get(MainConfigNames::FileExtensions);
        $strict = (bool) $config->get(MainConfigNames::StrictFileExtensions);
        // Without strict extensions, or for a prohibited type, the list doesn't help.
        $list = isset($verification['blacklistedExt']) || !$strict
            ? '' : ' Use one of: ' . implode(', ', array_unique($allowed)) . '.';
        // A prohibited extension anywhere in the name, as in evil.exe.png, is what MediaWiki
        // rejected, not the final one.
        $banned = (array) ($verification['blacklistedExt'] ?? [$verification['finalExt'] ?? '']);
        $types = self::quoted(array_map('strval', $banned));
        $max = (int) ($verification['max'] ?? 0);
        $nonAscii = "'$name' has characters the file storage can't keep.";
        // The other statuses are about the file name.
        return [
            UploadBase::EMPTY_FILE => 'The file is empty.',
            UploadBase::FILE_TOO_LARGE => "The file is larger than $max bytes.",
            UploadBase::FILETYPE_MISSING => "'$name' has no file extension.",
            UploadBase::FILETYPE_BADTYPE => "Files of type $types aren't allowed.$list",
            UploadBase::FILENAME_TOO_LONG => "'$name' is too long for a file name.",
            UploadBase::MIN_LENGTH_PARTNAME => "'$name' needs a name before its extension.",
            UploadBase::WINDOWS_NONASCII_FILENAME => $nonAscii,
        ][$verification['status']] ?? "'$name' isn't a valid file name.";
    }
}
