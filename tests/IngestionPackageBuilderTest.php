<?php

use PKP\tests\DatabaseTestCase;
use APP\submission\Submission;
use APP\publication\Publication;
use APP\author\Author;
use PKP\galley\Galley;
use PKP\submissionFile\SubmissionFile;
use APP\facades\Repo;
use APP\plugins\generic\scholarOneIntegration\classes\IngestionPackageBuilder;
use APP\plugins\generic\scholarOneIntegration\tests\helpers\SubmissionTestTrait;

class IngestionPackageBuilderTest extends DatabaseTestCase
{
    use SubmissionTestTrait;

    private $clientKey = '59b4ca87-2c51-exemplo-4a62jd-04woci';
    private $journalShortName = 'lepiduspreprints';
    private $submission;
    private $galley;
    private $builder;

    public function setUp(): void
    {
        parent::setUp();
        $this->submission = $this->createSubmission();
        $this->galley = $this->createSubmissionGalley();
        $this->createSubmissionKeywords();
        $this->builder = new IngestionPackageBuilder($this->clientKey, $this->journalShortName);
        $this->builder->setSubmission($this->submission);
        $this->builder->setGalleys([$this->galley]);
    }

    public function tearDown(): void
    {
        $this->builder->cleanPackageDirectory();
        $this->deleteSubmissionKeywords();
        parent::tearDown();
    }

    private function createSubmissionGalley()
    {
        $submissionFile = new SubmissionFile();
        $submissionFile->setAllData([
            'id' => 4285,
            'submissionId' => $this->submission->getId(),
            'name' => [
                'en' => 'main_document_' . $this->submission->getId() . '.pdf',
                'pt_BR' => 'documento_principal_' . $this->submission->getId() . '.pdf'
            ],
            'locale' => $this->locale,
            'path' => '../plugins/generic/scholarOneIntegration/tests/fixtures/dummy.pdf',
            'mimeType' => 'application/pdf'
        ]);

        $galley = new Galley();
        $galley->setAllData([
            'id' => 1712,
            'publicationId' => $this->submission->getCurrentPublication()->getId(),
            'submissionFileId' => $submissionFile->getId(),
            'locale' => $this->locale,
            'label' => 'PDF'
        ]);
        $galley->_submissionFile = $submissionFile;

        return $galley;
    }

    public function testExtractsGalleysFiles(): void
    {
        $extractedFiles = $this->builder->extractsGalleysFiles();
        $packageDir = $this->builder->getPackageDir();
        $submissionFile = $this->galley->getFile();
        $expectedFilePath = $packageDir . DIRECTORY_SEPARATOR . $submissionFile->getData('name', $this->locale);

        $this->assertEquals($expectedFilePath, $packageDir . DIRECTORY_SEPARATOR . $extractedFiles[0]);
        $this->assertFileExists($expectedFilePath);
        $this->assertFileEquals(__DIR__.'/fixtures/dummy.pdf', $expectedFilePath);

        self::assertSame(0700, fileperms($packageDir) & 0777);
    }

    public function testGalleysExtractionWithNoGalleys(): void
    {
        $this->builder->setGalleys([]);
        $this->assertFalse($this->builder->extractsGalleysFiles());
    }

    public function testBuildsIngestionPackage(): void
    {
        $editorialName = 'Resumo: resultados & revisão.pdf';
        $fileName = 'Resumo- resultados & revisão.pdf';
        $this->galley->getFile()->setData('name', $editorialName, $this->locale);
        $this->assertTrue($this->builder->buildIngestionPackage());
        $packageDir = $this->builder->getPackageDir();
        $this->assertDirectoryExists($packageDir);

        $goFilePath = $packageDir . DIRECTORY_SEPARATOR . IngestionPackageBuilder::GO_XML_NAME;
        $archiveFilePath = $packageDir . DIRECTORY_SEPARATOR . IngestionPackageBuilder::ARCHIVE_FILE_NAME;
        $this->assertFileExists($goFilePath);
        $this->assertFileExists($archiveFilePath);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($archiveFilePath));
        $this->assertEquals(2, $zip->numFiles);
        $this->assertNotFalse($zip->locateName(IngestionPackageBuilder::METADATA_XML_NAME));
        $this->assertSame(file_get_contents(__DIR__ . '/fixtures/dummy.pdf'), $zip->getFromName($fileName));
        $metadata = new DOMDocument();
        $metadata->loadXML($zip->getFromName(IngestionPackageBuilder::METADATA_XML_NAME));
        self::assertSame($fileName, $metadata->getElementsByTagName('supplementary-material')->item(0)->getAttribute('xlink:href'));
        $zip->close();

        $go = new DOMDocument();
        $go->load($goFilePath);
        self::assertSame($fileName, $go->getElementsByTagName('name')->item(0)->textContent);
        self::assertSame($editorialName, $this->galley->getFile()->getData('name', $this->locale));
    }

    public function testConcurrentPackagesForOneSubmissionHaveIndependentLifetimes(): void
    {
        self::assertTrue($this->builder->buildIngestionPackage());
        $firstDir = $this->builder->getPackageDir();
        $other = new IngestionPackageBuilder($this->clientKey, $this->journalShortName);
        $other->setSubmission($this->submission);
        $other->setGalleys([$this->galley]);
        try {
            self::assertTrue($other->buildIngestionPackage());
            $otherDir = $other->getPackageDir();
            self::assertNotSame($firstDir, $otherDir);
            $this->builder->cleanPackageDirectory();
            self::assertDirectoryDoesNotExist($firstDir);
            self::assertFileExists($otherDir . '/' . IngestionPackageBuilder::ARCHIVE_FILE_NAME);
        } finally {
            $other->cleanPackageDirectory();
        }
    }

    public function testPathSeparatorsAndControlCharactersInNamesBecomeHyphens(): void
    {
        $this->galley->getFile()->setData('name', "Part A/Intro\\duction\tv2.pdf", $this->locale);
        $otherGalley = $this->createSubmissionGalley();
        $otherGalley->getFile()->setData('name', '../escaped.pdf', $this->locale);
        $this->builder->setGalleys([$this->galley, $otherGalley]);

        self::assertSame(
            ['Part A-Intro-duction-v2.pdf', '..-escaped.pdf'],
            $this->builder->extractsGalleysFiles()
        );
        self::assertSame(
            ['.', '..', '..-escaped.pdf', 'Part A-Intro-duction-v2.pdf'],
            scandir($this->builder->getPackageDir())
        );
    }

    public function testNamesWithoutUsableCharactersAbortBeforeCopyingGalleys(): void
    {
        $this->galley->getFile()->setData('name', '..', $this->locale);
        self::assertFalse($this->builder->extractsGalleysFiles());
        self::assertFalse($this->builder->buildIngestionPackage());
    }

    public function testDuplicateAndReservedNamesKeepDistinctEntries(): void
    {
        $this->galley->getFile()->setData('name', 'go.xml', $this->locale);
        $this->builder->setGalleys([$this->galley, $this->galley]);
        self::assertTrue($this->builder->buildIngestionPackage());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->builder->getPackageDir() . '/' . IngestionPackageBuilder::ARCHIVE_FILE_NAME));
        self::assertSame(3, $zip->numFiles);
        self::assertNotFalse($zip->locateName('2-go.xml'));
        self::assertNotFalse($zip->locateName('3-go.xml'));
        $zip->close();
    }

    public function testNormalizedNamesThatMatchKeepDistinctEntries(): void
    {
        $this->galley->getFile()->setData('name', 'Resumo: resultados.pdf', $this->locale);
        $otherGalley = $this->createSubmissionGalley();
        $otherGalley->getFile()->setData('name', 'Resumo- resultados.pdf', $this->locale);
        $this->builder->setGalleys([$this->galley, $otherGalley]);

        self::assertSame(
            ['Resumo- resultados.pdf', '2-Resumo- resultados.pdf'],
            $this->builder->extractsGalleysFiles()
        );
    }
}
