<?php

namespace APP\plugins\generic\scholarOneIntegration\classes;

use APP\submission\Submission;
use FilesystemIterator;
use PKP\config\Config;
use RuntimeException;
use ZipArchive;

class IngestionPackageBuilder
{
    public const ARCHIVE_FILE_NAME = 'archive_file.zip';
    public const GO_XML_NAME = 'go.xml';
    public const METADATA_XML_NAME = 'metadata.xml';

    private $clientKey;
    private $journalShortName;
    private $submission;
    private $galleys;
    private ?string $packageDir = null;

    public function __construct(string $clientKey, string $journalShortName)
    {
        $this->clientKey = $clientKey;
        $this->journalShortName = $journalShortName;
    }

    public function setSubmission(Submission $submission): void
    {
        $this->submission = $submission;
    }

    public function setGalleys(array $galleys): void
    {
        $this->galleys = $galleys;
    }

    public function getPackageDir(): string
    {
        if ($this->packageDir === null) {
            $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'scholarone-' . bin2hex(random_bytes(16));
            if (!mkdir($path, 0700)) {
                throw new RuntimeException('Could not create the ScholarOne package directory.');
            }
            $this->packageDir = $path;
        }
        return $this->packageDir;
    }

    public function cleanPackageDirectory(): void
    {
        if ($this->packageDir === null) {
            return;
        }
        foreach (new FilesystemIterator($this->packageDir) as $file) {
            unlink($file->getPathname());
        }
        if (rmdir($this->packageDir)) {
            $this->packageDir = null;
        }
    }

    public function buildIngestionPackage(): bool
    {
        $this->cleanPackageDirectory();
        $built = false;
        try {
            $files = $this->extractsGalleysFiles();
            if ($files === false) {
                return false;
            }
            $packageDir = $this->getPackageDir();
            $metadataXmlPath = $packageDir . DIRECTORY_SEPARATOR . self::METADATA_XML_NAME;
            $metadata = new MetadataXmlBuilder($this->clientKey, $this->journalShortName);
            $metadata->createMetadataXml($this->submission, $files, $metadataXmlPath);

            if (!$this->createArchiveFileZip($metadataXmlPath, $files)) {
                return false;
            }
            $goXmlPath = $packageDir . DIRECTORY_SEPARATOR . self::GO_XML_NAME;
            $go = new GoXmlBuilder($this->clientKey, $this->journalShortName);
            $go->createGoXml($goXmlPath, self::ARCHIVE_FILE_NAME, $metadataXmlPath, $files);
            foreach (array_merge([self::METADATA_XML_NAME], $files) as $file) {
                if (!unlink($packageDir . DIRECTORY_SEPARATOR . $file)) {
                    return false;
                }
            }
            $built = true;
            return true;
        } catch (RuntimeException $error) {
            error_log('ScholarOne Integration - Could not build the ingestion package.');
            return false;
        } finally {
            if (!$built) {
                $this->cleanPackageDirectory();
            }
        }
    }

    private function createArchiveFileZip(string $metadataXmlPath, array $files): bool
    {
        $packageDir = $this->getPackageDir();
        $zip = new ZipArchive();
        if ($zip->open($packageDir . DIRECTORY_SEPARATOR . self::ARCHIVE_FILE_NAME, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            return false;
        }
        $added = $zip->addFile($metadataXmlPath, self::METADATA_XML_NAME);
        foreach ($files as $file) {
            $added = $added && $zip->addFile($packageDir . DIRECTORY_SEPARATOR . $file, $file);
        }
        return $zip->close() && $added;
    }

    public function extractsGalleysFiles(): array|bool
    {
        if (empty($this->galleys)) {
            error_log('ScholarOne Integration - No galleys available for extraction.');
            return false;
        }

        $files = [];
        $usedNames = array_fill_keys([self::ARCHIVE_FILE_NAME, self::GO_XML_NAME, self::METADATA_XML_NAME], true);
        foreach ($this->galleys as $galley) {
            $file = $galley->getFile();
            $name = $file ? $file->getLocalizedData('name', $galley->getData('locale')) : null;
            if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
                || strpbrk($name, "/\\") !== false || preg_match('/[\x00-\x1f\x7f]/', $name)) {
                error_log('ScholarOne Integration - A galley has no usable package filename.');
                return false;
            }
            $source = Config::getVar('files', 'files_dir') . DIRECTORY_SEPARATOR . $file->getData('path');
            if (!is_file($source)) {
                error_log('ScholarOne Integration - Galley file not found.');
                return false;
            }
            // Keep editorial punctuation in OPS and use a compatible name inside the package.
            $name = str_replace(':', '-', $name);
            $candidate = $name;
            for ($suffix = 2; isset($usedNames[strtolower($candidate)]); $suffix++) {
                $candidate = $suffix . '-' . $name;
            }
            $usedNames[strtolower($candidate)] = true;
            $files[$candidate] = $source;
        }

        $dir = $this->getPackageDir();
        foreach ($files as $name => $source) {
            if (!copy($source, $dir . DIRECTORY_SEPARATOR . $name)) {
                $this->cleanPackageDirectory();
                return false;
            }
        }
        return array_map('strval', array_keys($files));
    }
}
