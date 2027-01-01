<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

final class ConfigControllerFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        if ('testTranslationsAreSavedPerLanguage' === $this->name()) {
            $this->configParams['locale'] = 'pt_BR';
        }
        if ('testReorderingOtherLanguagesPreservesTheLegacyFallback' === $this->name()) {
            $this->configParams['locale']           = 'en_US';
            $this->configParams['unsubscribe_text'] = 'Existing fallback';
        }

        parent::setUp();
    }

    public function testValuesAreEscapedProperly(): void
    {
        $data = [
            'scheme'   => 'smtp',
            'host'     => 'local+@$#/:*!host',
            'port'     => '25',
            'path'     => 'pa+@$#/:*!th',
            'user'     => 'us+@$#/:*!er',
            'password' => 'pass+@$#/:*!word',
            'type'     => 'ty+@$#/:*!pe',
        ];

        // request config edit page
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        // set form data
        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();

        $values['config']['emailconfig']['mailer_dsn']['scheme']                         = $data['scheme'];
        $values['config']['emailconfig']['mailer_dsn']['host']                           = $data['host'];
        $values['config']['emailconfig']['mailer_dsn']['port']                           = $data['port'];
        $values['config']['emailconfig']['mailer_dsn']['path']                           = $data['path'];
        $values['config']['emailconfig']['mailer_dsn']['user']                           = $data['user'];
        $values['config']['emailconfig']['mailer_dsn']['password']                       = $data['password'];
        $values['config']['emailconfig']['mailer_dsn']['options']['list']['0']['label']  = 'type';
        $values['config']['emailconfig']['mailer_dsn']['options']['list']['0']['value']  = $data['type'];

        $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseIsSuccessful();

        // check the DSN is escaped properly in the config file (both using double percent signs and URL encoded)
        $configParameters = $this->getConfigParameters();
        $this->assertArrayHasKey('mailer_dsn', $configParameters, 'Existing keys are: ' . implode(', ', array_keys($configParameters)));
        $this->assertSame($this->escape(
            $data['scheme']
            .'://'.urlencode($data['user'])
            .':'.urlencode($data['password'])
            .'@'.urlencode($data['host'])
            .':'.$data['port']
            .'/'.urlencode($data['path'])
            .'?type='.urlencode($data['type'])
        ), $configParameters['mailer_dsn']);

        // check values are unescaped properly in the edit form
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $this->assertSame($data['scheme'], $form['config[emailconfig][mailer_dsn][scheme]']->getValue());
        $this->assertSame($data['host'], $form['config[emailconfig][mailer_dsn][host]']->getValue());
        $this->assertSame($data['port'], $form['config[emailconfig][mailer_dsn][port]']->getValue());
        $this->assertSame($data['path'], $form['config[emailconfig][mailer_dsn][path]']->getValue());
        $this->assertSame($data['user'], $form['config[emailconfig][mailer_dsn][user]']->getValue());
        $this->assertSame('🔒', $form['config[emailconfig][mailer_dsn][password]']->getValue());
        $this->assertSame($data['type'], $form['config[emailconfig][mailer_dsn][options][list][0][value]']->getValue());
    }

    public function testTranslationsAreSavedPerLanguage(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        $this->assertResponseIsSuccessful();

        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();

        $currentList = $values['config']['emailconfig']['unsubscribe_text_translations']['list'];
        $this->assertCount(1, $currentList);
        $this->assertSame('pt_BR', $currentList[0]['label']);
        $this->assertStringContainsString('Unsubscribe</a>', (string) $currentList[0]['value']);

        $values['config']['emailconfig']['unsubscribe_text_translations']['list'] = [
            ['label' => 'pt_BR', 'value' => '<a href="|URL|">Descadastrar</a>'],
            ['label' => 'es', 'value' => '<a href="|URL|">Darse de baja</a>'],
            ['label' => 'en_US', 'value' => '<a href="|URL|">Unsubscribe</a>'],
        ];
        $values['config']['emailconfig']['default_signature_text_translations']['list'] = [
            ['label' => 'en_US', 'value' => "Best regards,\n|FROM_NAME|"],
            ['label' => 'pt_BR', 'value' => '0'],
        ];

        $this->client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            ['pt_BR' => '<a href="|URL|">Descadastrar</a>', 'es' => '<a href="|URL|">Darse de baja</a>', 'en_US' => '<a href="|URL|">Unsubscribe</a>'],
            $this->getConfigParameters()['unsubscribe_text_translations']
        );
        $this->assertSame('<a href="|URL|">Descadastrar</a>', $this->getConfigParameters()['unsubscribe_text'] ?? null);
        $this->assertSame(['en_US' => "Best regards,\n|FROM_NAME|", 'pt_BR' => '0'], $this->getConfigParameters()['default_signature_text_translations']);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $this->assertSame('es', $form['config[emailconfig][unsubscribe_text_translations][list][1][label]']->getValue());
        $this->assertSame('<a href="|URL|">Darse de baja</a>', $form['config[emailconfig][unsubscribe_text_translations][list][1][value]']->getValue());
        $this->assertSame('0', $form['config[emailconfig][default_signature_text_translations][list][1][value]']->getValue());
    }

    public function testReorderingOtherLanguagesPreservesTheLegacyFallback(): void
    {
        $rows = [
            ['label' => 'es', 'value' => 'Darse de baja'],
            ['label' => 'pt_BR', 'value' => 'Descadastrar'],
        ];

        foreach ([$rows, array_reverse($rows)] as $order) {
            $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
            self::assertResponseIsSuccessful();
            $form   = $crawler->selectButton('config[buttons][save]')->form();
            $values = $form->getPhpValues();
            $values['config']['emailconfig']['unsubscribe_text_translations']['list'] = $order;

            $this->client->request($form->getMethod(), $form->getUri(), $values);
            self::assertResponseIsSuccessful();
            $parameters = $this->getConfigParameters();
            $this->assertSame(array_column($order, 'value', 'label'), $parameters['unsubscribe_text_translations']);
            $this->assertSame('Existing fallback', $parameters['unsubscribe_text']);
        }
    }

    public function testDuplicateTranslationLanguagesAreRejected(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        $this->assertResponseIsSuccessful();

        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();
        $values['config']['emailconfig']['unsubscribe_text_translations']['list'] = [
            ['label' => 'pt_BR', 'value' => 'Descadastrar'],
            ['label' => 'pt_BR', 'value' => 'Cancelar'],
        ];

        $this->client->request($form->getMethod(), $form->getUri(), $values);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Each language can only be added once.', (string) $this->client->getResponse()->getContent());

        $saved = $this->getConfigParameters()['unsubscribe_text_translations'] ?? [];
        $this->assertNotContains('Descadastrar', $saved);
        $this->assertNotContains('Cancelar', $saved);
    }

    /**
     * @param array<string, string> $data
     */
    #[DataProvider('dataInvalidDsn')]
    public function testInvalidDsn(array $data, string $expectedMessage): void
    {
        // request config edit page
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        // set form data
        $form = $crawler->selectButton('config[buttons][save]')->form();
        $form->setValues($data);

        // check if there is the given validation error
        $crawler = $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString($expectedMessage, $crawler->text());
    }

    /**
     * @return iterable<string, mixed[]>
     */
    public static function dataInvalidDsn(): iterable
    {
        yield 'Unsupported scheme' => [
            [
                'config[emailconfig][mailer_dsn][scheme]' => 'unknown',
            ],
            'The "unknown" scheme is not supported.',
        ];

        yield 'Invalid DSN' => [
            [
                'config[emailconfig][mailer_dsn][scheme]' => 'smtp',
                'config[emailconfig][mailer_dsn][host]'   => '',
            ],
            'The mailer DSN is invalid.',
        ];
    }

    /**
     * @return mixed[]
     */
    private function getConfigParameters(): array
    {
        $parameters = [];
        /** @var \AppKernel $kernel */
        $kernel = $this->getService(KernelInterface::class);
        include $kernel->getLocalConfigFile();

        return $parameters;
    }

    private function escape(string $value): string
    {
        return str_replace('%', '%%', $value);
    }
}
