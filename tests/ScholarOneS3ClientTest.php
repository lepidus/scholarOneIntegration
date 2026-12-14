<?php

use PHPUnit\Framework\TestCase;
use APP\plugins\generic\scholarOneIntegration\classes\ScholarOneS3Client;

require __DIR__ . '/../vendor/autoload.php';

class ScholarOneS3ClientTest extends TestCase
{
    private $testAccessKey = 'test-access-key';
    private $testSecretKey = 'test-secret-key';
    private $scholarOneStack = 'impli1';
    private $scholarOneClientKey = 'test-client-key';

    public function setUp(): void
    {
        parent::setUp();
    }

    private function createScholarOneS3Client($fileName)
    {
        $s3Client = new ScholarOneS3Client($this->testAccessKey, $this->testSecretKey);
        $mockS3Client = $this->getS3ClientMock($fileName);
        $s3Client->setS3Client($mockS3Client);
        $s3Client->setStack($this->scholarOneStack);
        $s3Client->setClientKey($this->scholarOneClientKey);
        $s3Client->setDevelopmentMode(true);

        return $s3Client;
    }

    private function getS3ClientMock($fileName)
    {
        $mockS3Client = $this->getMockBuilder(\Aws\S3\S3Client::class)
            ->disableOriginalConstructor()
            ->setMethods(['putObject'])
            ->getMock();

        $response = new \Aws\Result([
            'ObjectURL' => 'http://s3-us-west-2.amazonaws.com/clarivate-scholarone-dev-us-west-2-s1m-submission/' .
                $this->scholarOneStack . '/incoming/' . $this->scholarOneClientKey . '/' . $fileName,
            '@metadata' => [
                'statusCode' => 200,
            ],
        ]);

        $mockS3Client->expects($this->any())
            ->method('putObject')
            ->will($this->returnValue($response));

        return $mockS3Client;
    }

    public function testClientDepositsPackage()
    {
        $filePath = __DIR__ . '/fixtures/go.xml';
        $s3Client = $this->createScholarOneS3Client('go.xml');
        $depositResult = $s3Client->depositFile($filePath);

        $expectedObjectUrl = 'http://s3-us-west-2.amazonaws.com/clarivate-scholarone-dev-us-west-2-s1m-submission/';
        $expectedObjectUrl .= $this->scholarOneStack . '/incoming/' . $this->scholarOneClientKey . '/go.xml';
        $expectedDepositResult = [
            'statusCode' => 200,
            'objectUrl' => $expectedObjectUrl
        ];
        $this->assertEquals($expectedDepositResult, $depositResult);
    }

    public function testPluginDoesNotBundleHttpLibrariesProvidedByOps()
    {
        $vendorDir = dirname(__DIR__) . '/vendor';

        $this->assertDirectoryDoesNotExist($vendorDir . '/guzzlehttp');
        $this->assertDirectoryDoesNotExist($vendorDir . '/psr');
    }

    public function testDepositSendsSignedPutRequestThroughOpsHttpClient()
    {
        $sentRequests = [];
        $handlerStack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, ['ETag' => '"etag"']),
        ]));
        $handlerStack->push(\GuzzleHttp\Middleware::history($sentRequests));
        $awsS3Client = new \Aws\S3\S3Client([
            'version' => 'latest',
            'region' => 'us-west-2',
            'credentials' => new \Aws\Credentials\Credentials($this->testAccessKey, $this->testSecretKey),
            'http_handler' => new \Aws\Handler\GuzzleV6\GuzzleHandler(new \GuzzleHttp\Client(['handler' => $handlerStack])),
        ]);
        $s3Client = new ScholarOneS3Client($this->testAccessKey, $this->testSecretKey);
        $s3Client->setS3Client($awsS3Client);
        $s3Client->setStack($this->scholarOneStack);
        $s3Client->setClientKey($this->scholarOneClientKey);
        $s3Client->setDevelopmentMode(true);

        $depositResult = $s3Client->depositFile(__DIR__ . '/fixtures/go.xml');

        $this->assertSame(200, $depositResult['statusCode']);
        $this->assertCount(1, $sentRequests);
        $request = $sentRequests[0]['request'];
        $this->assertSame('PUT', $request->getMethod());
        $this->assertStringContainsString('clarivate-scholarone-dev-us-west-2-s1m-submission', (string) $request->getUri());
        $this->assertStringEndsWith($this->scholarOneStack . '/incoming/' . $this->scholarOneClientKey . '/go.xml', $request->getUri()->getPath());
        $this->assertStringStartsWith('AWS4-HMAC-SHA256', $request->getHeaderLine('Authorization'));
        $this->assertSame(file_get_contents(__DIR__ . '/fixtures/go.xml'), (string) $request->getBody());
    }
}
