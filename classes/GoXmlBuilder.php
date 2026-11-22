<?php

namespace APP\plugins\generic\scholarOneIntegration\classes;

use DOMDocument;
use APP\submission\Submission;
use PKP\db\DAORegistry;

class GoXmlBuilder
{
    private $clientKey;
    private $journalShortName;

    public function __construct(string $clientKey, string $journalShortName)
    {
        $this->clientKey = $clientKey;
        $this->journalShortName = $journalShortName;
    }

    public function createGoXml(string $filePath, string $packageFileName, string $metadataXmlPath, array $files): void
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;

        $docType = $dom->implementation->createDocumentType('GO', '', 'S1_GO.dtd');
        $dom->appendChild($docType);

        $goNode = $dom->createElement('GO');
        $dom->appendChild($goNode);

        $headerNode = $this->createHeaderNode($dom);
        $goNode->appendChild($headerNode);

        $packageNode = $this->createPackageNode($dom, $packageFileName, $metadataXmlPath, $files);
        $goNode->appendChild($packageNode);

        $documentVersionNode = $dom->createElement('document-version');
        $documentVersionNode->setAttribute('version', 'original');
        $documentVersionNode->setAttribute('attempt-submit', 'N');
        $goNode->appendChild($documentVersionNode);

        if (!$dom->save($filePath)) {
            throw new \RuntimeException('Could not write the ScholarOne go.xml file.');
        }
    }

    private function createHeaderNode($dom)
    {
        $headerNode = $dom->createElement('header');

        $clientKeyNode = $dom->createElement('clientkey', $this->clientKey);
        $headerNode->appendChild($clientKeyNode);
        $journalAbbreviationNode = $dom->createElement('journal_abbreviation', $this->journalShortName);
        $headerNode->appendChild($journalAbbreviationNode);

        return $headerNode;
    }

    private function createPackageNode($dom, $packageFileName, $metadataXmlPath, $files)
    {
        $packageNode = $dom->createElement('package');

        $archiveFileNode = $dom->createElement('archiveFile', $packageFileName);
        $packageNode->appendChild($archiveFileNode);

        $splitXmlPath = explode('/', $metadataXmlPath);
        $metadataFileNameNode = $dom->createElement('metadata-file-name', end($splitXmlPath));
        $packageNode->appendChild($metadataFileNameNode);

        foreach ($files as $fileName) {
            $fileNode = $dom->createElement('file-name');
            $packageNode->appendChild($fileNode);
            $nameNode = $dom->createElement('name');
            $nameNode->appendChild($dom->createTextNode($fileName));
            $fileNode->appendChild($nameNode);
        }

        return $packageNode;
    }
}
