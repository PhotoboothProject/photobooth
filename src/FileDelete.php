<?php

namespace Photobooth;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\FileUtility;

/**
 * Class FileDelete.
 */
class FileDelete
{
    /** @var string The filename of the file. */
    private $file;

    /** @var array The paths of the files to be deleted. */
    private $paths = [];

    /** @var array The file paths of the files that could not be deleted. */
    private $unavailableFiles = [];

    /** @var array The file paths of the files that were attempted to be deleted, but failed. */
    private $failedFiles = [];

    /** @var bool Whether or not the deletion of the filess was successful. */
    private $success = true;

    /** @var bool Archive temp files instead of deleting. */
    private bool $archiveTempFiles;

    /**
     * FileDelete constructor.
     *
     * @param string $file The filename of the file.
     * @param array $paths The file paths of the files.
     */
    public function __construct($file, $paths, bool $archiveTempFiles = false)
    {
        $this->file = $file;
        $this->paths = $paths;
        $this->archiveTempFiles = $archiveTempFiles;
    }

    /**
     * Deletes the files.
     */
    public function deleteFiles(): void
    {
        $archivePath = $this->archiveTempFiles ? FolderEnum::TEMP->absolute() : null;
        $paths = $this->paths;
        if ($archivePath !== null && in_array($archivePath, $paths, true)) {
            $paths = [$archivePath, ...array_diff($paths, [$archivePath])];
        }

        foreach ($paths as $path) {
            $file = $path . DIRECTORY_SEPARATOR . $this->file;
            $archive = $path === $archivePath;
            if ($archive ? !is_file($file) : !is_readable($file)) {
                $this->unavailableFiles[] = $file;
                continue;
            }

            try {
                $removed = $archive ? FileUtility::moveToDeleted($file) : unlink($file);
            } catch (\Exception $e) {
                $removed = false;
            }

            if (!$removed) {
                $this->success = false;
                $this->failedFiles[] = $file;
                if ($archive) {
                    return;
                }
            }
        }
    }

    /**
     * Sets the paths.
     *
     * @param array $paths The file paths of the files.
     */
    public function setPaths(array $paths): void
    {
        $this->paths = $paths;
    }

    /**
     * Sets the unavailable files.
     *
     * @param array $unavailableFiles The file paths of the unavailable files.
     */
    public function setUnavailableFiles(array $unavailableFiles): void
    {
        $this->unavailableFiles = $unavailableFiles;
    }

    /**
     * Sets the failed files.
     *
     * @param array $failedFiles The file incl. paths of the failed files.
     */
    public function setFailedFiles(array $failedFiles): void
    {
        $this->failedFiles = $failedFiles;
    }

    /**
     * Gets the log data.
     *
     * @return array The log data.
     */
    public function getLogData()
    {
        return [
            'success' => $this->success,
            'file' => $this->file,
            'unavailable' => $this->unavailableFiles,
            'failed' => $this->failedFiles,
        ];
    }
}
