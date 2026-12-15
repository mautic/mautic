<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\RequestOptions;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\LanguageHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class LanguageHelperTest extends TestCase
{
    /**
     * @var MockObject&PathsHelper
     */
    private MockObject $pathsHelper;

    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    /**
     * @var MockObject&Client
     */
    private MockObject $client;

    private string $translationsPath;

    private string $tmpPath;

    protected function setUp(): void
    {
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->client               = $this->createMock(Client::class);

        $this->translationsPath = __DIR__.'/resource/language';
        $this->tmpPath          = $this->translationsPath.'/tmp';

        $this->pathsHelper = $this->createMock(PathsHelper::class);
        $this->pathsHelper->method('getSystemPath')
            ->willReturnCallback(
                function (string $path) {
                    switch ($path) {
                        case 'translations_root':
                            return $this->translationsPath;
                        case 'cache':
                        case 'tmp':
                            return $this->tmpPath;
                    }
                }
            );
    }

    public function testLanguageIsInstalled(): void
    {
        $filesystem = new Filesystem();

        // copy the zip to the tmp folder so the helper does not delete the test zip
        $filesystem->copy($this->translationsPath.'/es.zip', $this->tmpPath.'/es.zip');

        $helper = $this->getHelper();
        $error  = $helper->extractLanguagePackage('es');

        $this->assertFalse($error['error']);
        $this->assertFileExists($this->translationsPath.'/translations/es');

        // Cleanup the test
        $filesystem->remove($this->translationsPath.'/translations/es');
    }

    public function testLanguageListIsFetchedAndWritten(): void
    {
        $langFile = $this->tmpPath.'/../languageList.txt';
        $matcher  = $this->exactly(2);
        $this->coreParametersHelper->expects($matcher)->method('get')->willReturnCallback(function (...$parameters) use ($matcher) {
            if (1 === $matcher->numberOfInvocations()) {
                $this->assertSame('language_list_file', $parameters[0]);

                return '';
            }
            if (2 === $matcher->numberOfInvocations()) {
                $this->assertSame('translations_list_url', $parameters[0]);

                return 'https://languages.test';
            }
        });

        $languages = ['languages' => [['name' => 'Spanish', 'locale' => 'es']]];
        $response  = new Response(200, [], json_encode($languages));

        $this->client->expects($this->once())
            ->method('get')
            ->with('https://languages.test', [
                RequestOptions::TIMEOUT => 10,
            ])
            ->willReturn($response);

        $this->getHelper()->fetchLanguages();

        $this->assertFileExists($langFile);

        $written = json_decode(file_get_contents($langFile), true);
        $this->assertEquals($languages['languages'][0], $written['languages']['es']);

        @unlink($langFile);
    }

    public function testUnexpectedStatusCodeIsLogged(): void
    {
        $this->coreParametersHelper->method('get')->willReturnCallback(
            fn (string $name): string => 'translations_list_url' === $name ? 'https://languages.test' : ''
        );

        $body = json_encode(['languages' => [['name' => 'Spanish', 'locale' => 'es']]]);
        $this->client->method('get')->willReturn(new Response(203, [], $body));

        $logger = $this->createMock(Logger::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('An unexpected 203 code was returned while attempting to fetch the language.  The message received was: '.$body);

        $helper = new LanguageHelper($this->pathsHelper, $logger, $this->coreParametersHelper, $this->client, $this->createStub(TranslatorInterface::class));

        $this->assertSame(
            ['error' => true, 'message' => 'mautic.core.language.helper.error.fetching.languages'],
            $helper->fetchLanguages(true, true)
        );
    }

    public function testLanguageIsFetched(): void
    {
        $languages = ['languages' => ['es' => []]];
        $langFile  = $this->tmpPath.'/../languageList.txt';
        file_put_contents($langFile, json_encode($languages));

        $this->coreParametersHelper->expects($this->once())->method('get')
            ->with('translations_fetch_url')
            ->willReturn('https://languages.test/');

        $response = new Response(200, [], file_get_contents($this->translationsPath.'/es.zip'));

        $this->client->expects($this->once())
            ->method('get')
            ->with('https://languages.test/es.zip')
            ->willReturn($response);

        $error = $this->getHelper()->fetchPackage('es');
        @unlink($langFile);
        $this->assertFalse($error['error']);

        $this->assertFileExists($this->tmpPath.'/es.zip');
        @unlink($this->tmpPath.'/es.zip');
    }

    public function testFetchPackageWithNullLanguageCodeReturnsInvalidLanguageError(): void
    {
        $languages = ['languages' => ['es' => []]];
        $langFile  = $this->tmpPath.'/../languageList.txt';
        file_put_contents($langFile, json_encode($languages));

        $this->client->expects($this->never())
            ->method('get');

        $error = $this->getHelper()->fetchPackage(null);
        @unlink($langFile);

        $this->assertTrue($error['error']);
        $this->assertSame('mautic.core.language.helper.invalid.language', $error['message']);
        $this->assertSame('', $error['vars']['%language%']);
    }

    public function testSupportedLanguagesAreReturned(): void
    {
        $helper = $this->getHelper();
        $this->assertSame(['en_US' => 'English - United States'], $helper->getSupportedLanguages());
    }

    private function getHelper(): LanguageHelper
    {
        return new LanguageHelper($this->pathsHelper, $this->createStub(Logger::class), $this->coreParametersHelper, $this->client, $this->createStub(TranslatorInterface::class));
    }
}
