<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

final class ScannerDiagnosticsConfigFunctionalTest extends MauticMysqlTestCase
{
    private const FIELD = 'config[emailconfig][email_scanner_diagnostics_enabled]';

    public function testTheSettingIsOffByDefaultAndSaysItChangesNoTracking(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();

        $this->assertSame('0', $form[self::FIELD]->getValue());
        $this->assertStringContainsString('does not change how opens, clicks', $crawler->html());
    }

    public function testTheSettingCanBeTurnedOn(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $form->setValues([self::FIELD => '1']);

        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $this->assertTrue((bool) ($this->getConfigParameters()['email_scanner_diagnostics_enabled'] ?? false));

        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        $form    = $crawler->selectButton('config[buttons][save]')->form();

        $this->assertSame('1', $form[self::FIELD]->getValue());
    }

    /**
     * @return mixed[]
     */
    private function getConfigParameters(): array
    {
        $parameters = [];
        /** @var \AppKernel $kernel */
        $kernel = self::getContainer()->get(KernelInterface::class);
        include $kernel->getLocalConfigFile();

        return $parameters;
    }
}
