<?php

declare(strict_types=1);

namespace MwCli;

use MediaWiki\MediaWikiServices;
use UploadBase;
use Wikimedia\FileBackend\FSFile\FSFile;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * An upload of a file on disk (a local file, or a copy of stdin or a download) through
 * MediaWiki's upload checks, for `mw media import`.
 */
final class FileUpload extends UploadBase
{
    /**
     * @param ?string $sourceType 'url' for a downloaded file, so $wgMaxUploadSize['url'] applies.
     */
    public function __construct(string $path, string $name, ?string $sourceType = null)
    {
        parent::__construct();
        $this->mSourceType = $sourceType;
        $this->initializePathInfo($name, $path, null);
    }

    // phpcs:ignore Syde.Classes.DisallowGetterSetter -- Overrides UploadBase.
    public function getSourceType(): ?string
    {
        return $this->mSourceType;
    }

    /**
     * Not used: the upload starts from a path, not from a web request.
     *
     * @codeCoverageIgnore
     */
    // phpcs:ignore Syde.Functions.ArgumentTypeDeclaration -- Signature of UploadBase.
    public function initializeFromRequest(&$request): void
    {
    }

    /**
     * Whether the wiki file exists now, read from the primary database. A fresh file object,
     * because the upload's own one keeps what it loaded during the checks.
     */
    public function targetExists(): bool
    {
        $title = $this->getTitle();
        $repo = MediaWikiServices::getInstance()->getRepoGroup()->getLocalRepo();
        $file = $title === null ? null : $repo->newFile($title);
        $file?->load(IDBAccessObject::READ_LATEST);
        return (bool) $file?->exists();
    }

    /**
     * Uploads this copy instead of the checked file, if it has the same content, so the checks
     * and the file properties stay valid. The upload moves the copy into the wiki.
     */
    public function useCopy(string $path): bool
    {
        $same = FSFile::getSha1Base36FromPath($path) === $this->getTempFileSha1Base36();
        $this->mTempPath = $same ? $path : $this->mTempPath;
        return $same;
    }
}
