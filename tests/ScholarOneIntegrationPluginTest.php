<?php

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\scholarOneIntegration\classes\APIKeyEncryption;
use APP\plugins\generic\scholarOneIntegration\ScholarOneIntegrationPlugin;
use APP\core\Request;
use PKP\core\Core;
use PKP\core\Registry;
use PKP\tests\DatabaseTestCase;
use PKP\user\User;

class ScholarOneIntegrationPluginTest extends DatabaseTestCase
{
    private $contextId = 1;
    private $plugin;
    private $originalRequest;
    private $submissionId;

    protected function getAffectedTables(): array
    {
        return ['plugin_settings', 'event_log', 'event_log_settings'];
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->originalRequest = Registry::get('request');
        $user = new User();
        $user->setId(1);
        $request = $this->createMock(Request::class);
        $request->method('getUser')->willReturn($user);
        Registry::set('request', $request);
        $this->plugin = new ScholarOneIntegrationPlugin();
        $encrypter = new APIKeyEncryption();
        $this->plugin->updateSetting($this->contextId, 'journalShortName', 'lepiduspreprints');
        $this->plugin->updateSetting($this->contextId, 'clientKey', $encrypter->encryptString('client-key'));
        $this->plugin->updateSetting($this->contextId, 'accessKey', $encrypter->encryptString('access-key'));
        $this->plugin->updateSetting($this->contextId, 'secretKey', $encrypter->encryptString('secret-key'));
    }

    public function tearDown(): void
    {
        Registry::set('request', $this->originalRequest);
        if ($this->submissionId) {
            Repo::submission()->dao->deleteById($this->submissionId);
        }
        parent::tearDown();
    }

    private function getSubmissionLogMessages(int $submissionId): array
    {
        $entries = Repo::eventLog()->getCollector()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submissionId])
            ->getMany();

        return $entries
            ->map(fn ($entry) => $entry->getMessage())
            ->filter(fn ($message) => str_starts_with($message, 'plugins.generic.scholarOneIntegration.'))
            ->values()
            ->all();
    }

    public function testPostingWithoutBuildablePackageIsRecordedInSubmissionHistory(): void
    {
        $submission = Repo::submission()->newDataObject([
            'contextId' => $this->contextId,
            'locale' => 'en',
            'dateLastActivity' => Core::getCurrentDate(),
        ]);
        $this->submissionId = Repo::submission()->dao->insert($submission);
        $submission->setId($this->submissionId);
        $publicationWithoutGalleys = Repo::publication()->newDataObject([
            'id' => 999999,
            'submissionId' => $submission->getId(),
            'version' => 1,
        ]);

        $this->plugin->ingestSubmissionOnPosting('Publication::publish', [$publicationWithoutGalleys, $publicationWithoutGalleys, $submission]);

        self::assertSame(
            ['plugins.generic.scholarOneIntegration.log.errorBuildingPackage'],
            $this->getSubmissionLogMessages($submission->getId())
        );
    }
}
