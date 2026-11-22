<?php

namespace APP\plugins\generic\scholarOneIntegration\tests;

use APP\core\Application;
use APP\core\Request;
use APP\plugins\generic\scholarOneIntegration\classes\settings\SettingsForm;
use PKP\core\Registry;
use PKP\plugins\Plugin;
use PKP\tests\PKPTestCase;

class SettingsFormTest extends PKPTestCase
{
    public function testChangingIntegrationSettingsRequiresAConfirmedPost(): void
    {
        $plugin = $this->createMock(Plugin::class);
        $plugin->method('getTemplateResource')->willReturnArgument(0);
        $original = Application::get()->getRequest();
        try {
            foreach ([[true, true, true], [false, true, false], [true, false, false]] as [$isPost, $confirmed, $expected]) {
                $request = $this->createMock(Request::class);
                $request->method('isPost')->willReturn($isPost);
                $request->method('checkCSRF')->willReturn($confirmed);
                Registry::set('request', $request);

                $form = new SettingsForm($plugin, 1);
                self::assertSame($expected, $form->validate(false));
            }
        } finally {
            Registry::set('request', $original);
        }
    }
}
