<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ConfigControllerFunctionalTest extends MauticMysqlTestCase
{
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

    public function testForwardMessageTextsAreSavedPerLanguage(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();

        $values['config']['emailconfig']['forward_mail_subject']['list'] = [['label' => 'fr', 'value' => 'TR : |SUBJECT|']];
        $values['config']['emailconfig']['forward_mail_body']['list']    = [
            ['label' => 'fr', 'value' => "Cet e-mail pourrait t'intéresser : |URL|"],
            ['label' => 'de', 'value' => 'Schau mal: |URL|'],
        ];

        $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseIsSuccessful();

        $configParameters = $this->getConfigParameters();
        $this->assertSame(['fr' => 'TR : |SUBJECT|'], $configParameters['forward_mail_subject']);
        $this->assertSame(['fr', 'de'], array_keys($configParameters['forward_mail_body']));
        $this->assertSame('Schau mal: |URL|', $configParameters['forward_mail_body']['de']);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $this->assertSame('fr', $form['config[emailconfig][forward_mail_body][list][0][label]']->getValue());
        $this->assertSame("Cet e-mail pourrait t'intéresser : |URL|", $form['config[emailconfig][forward_mail_body][list][0][value]']->getValue());

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->assertSame($translator->trans('mautic.email.config.forward_mail.language'), $crawler->filter('#config_emailconfig_forward_mail_body_list_0_label')->attr('placeholder'));
        $this->assertSame($translator->trans('mautic.email.config.forward_mail_body.value'), $crawler->filter('#config_emailconfig_forward_mail_body_list_0_value')->attr('placeholder'));

        // A placeholder goes away while typing and isn't read as a name, so each input has a name of its own
        $this->assertSame($translator->trans('mautic.email.config.forward_mail.language'), $crawler->filter('#config_emailconfig_forward_mail_body_list_0_label')->attr('aria-label'));
        $this->assertSame($translator->trans('mautic.email.config.forward_mail_body.value'), $crawler->filter('#config_emailconfig_forward_mail_body_list_0_value')->attr('aria-label'));
        $this->assertNull($crawler->filter('#config_emailconfig_forward_mail_body_list_0_label')->attr('aria-invalid'));
        $this->assertNull($crawler->filter('#config_emailconfig_forward_mail_body_list_0_value')->attr('aria-describedby'));
    }

    /**
     * @return iterable<string, array{array{label: string, value: string}, string, string, string}>
     */
    public static function invalidForwardMessageTextProvider(): iterable
    {
        yield 'a language that does not exist' => [['label' => 'fe', 'value' => 'Regarde : |URL|'], 'mautic.email.config.forward_mail.language.invalid', 'label', 'value'];
        yield 'a text without a language' => [['label' => '', 'value' => 'Regarde : |URL|'], 'mautic.email.config.forward_mail.language.invalid', 'label', 'value'];
        yield 'a language without a text' => [['label' => 'fr', 'value' => ''], 'mautic.email.config.forward_mail.text.required', 'value', 'label'];
    }

    /**
     * @param array{label: string, value: string} $row
     */
    #[DataProvider('invalidForwardMessageTextProvider')]
    public function testInvalidForwardMessageTextIsNotSaved(array $row, string $expectedMessage, string $invalidInput, string $validInput): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();

        $values['config']['emailconfig']['forward_mail_body']['list'] = [$row];
        $savedBefore                                                  = $this->getConfigParameters()['forward_mail_body'] ?? [];

        $crawler = $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseIsSuccessful();

        // The message sits under the row it is about, so the row doesn't only change colour
        $message = self::getContainer()->get(TranslatorInterface::class)->trans($expectedMessage, [], 'validators');
        $this->assertStringContainsString($message, $crawler->filter('#config_emailconfig_forward_mail_body_list .sortable')->text());
        $this->assertSame($savedBefore, $this->getConfigParameters()['forward_mail_body'] ?? [], 'Nothing is saved.');

        // The input the message is about says so, and points at the message, for whoever doesn't see the page
        $input = $crawler->filter('#config_emailconfig_forward_mail_body_list_0_'.$invalidInput);
        $this->assertSame('true', $input->attr('aria-invalid'));
        $this->assertStringContainsString($message, $crawler->filter('#'.$input->attr('aria-describedby'))->text());

        $other = $crawler->filter('#config_emailconfig_forward_mail_body_list_0_'.$validInput);
        $this->assertNull($other->attr('aria-invalid'));
        $this->assertNull($other->attr('aria-describedby'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function sameLanguageProvider(): iterable
    {
        yield 'body, written with a hyphen and with an underscore' => ['forward_mail_body', 'pt-BR', 'pt_BR'];
        yield 'body, written in another case' => ['forward_mail_body', 'pt_BR', 'pt_br'];
        yield 'subject, written the same way' => ['forward_mail_subject', 'fr', 'fr'];
    }

    #[DataProvider('sameLanguageProvider')]
    public function testTwoForwardMessageTextsForOneLanguageAreNotSaved(string $field, string $first, string $second): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/emailconfig');
        self::assertResponseIsSuccessful();

        $form   = $crawler->selectButton('config[buttons][save]')->form();
        $values = $form->getPhpValues();

        $values['config']['emailconfig'][$field]['list'] = [
            ['label' => $first, 'value' => 'First: |URL|'],
            ['label' => 'de', 'value' => 'Schau mal: |URL|'],
            ['label' => $second, 'value' => 'Second: |URL|'],
        ];
        $savedBefore = $this->getConfigParameters()[$field] ?? [];

        $crawler = $this->client->request($form->getMethod(), $form->getUri(), $values);
        self::assertResponseIsSuccessful();

        $this->assertSame($savedBefore, $this->getConfigParameters()[$field] ?? [], 'Nothing is saved.');

        // The later row is the one to change, so the message is there and not on the rows that are fine
        $message   = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.email.config.forward_mail.language.duplicate', [], 'validators');
        $duplicate = $crawler->filter('#config_emailconfig_'.$field.'_list_2_label');
        $this->assertSame('true', $duplicate->attr('aria-invalid'));
        $this->assertStringContainsString($message, $crawler->filter('#'.$duplicate->attr('aria-describedby'))->text());
        $this->assertNull($crawler->filter('#config_emailconfig_'.$field.'_list_0_label')->attr('aria-invalid'));
        $this->assertNull($crawler->filter('#config_emailconfig_'.$field.'_list_1_label')->attr('aria-invalid'));
        $this->assertSame(1, substr_count($crawler->filter('#config_emailconfig_'.$field.'_list')->text(), $message));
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
