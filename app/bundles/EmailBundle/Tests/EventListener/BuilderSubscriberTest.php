<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\EventListener\BuilderSubscriber;
use Mautic\EmailBundle\Helper\FromEmailHelper;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Model\RedirectModel;
use Mautic\PageBundle\Model\TrackableModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class BuilderSubscriberTest extends TestCase
{
    private MockObject&CoreParametersHelper $coreParametersHelper;

    private MockObject&EmailModel $emailModel;

    private MockObject&TranslatorInterface $translator;

    private BuilderSubscriber $builderSubscriber;

    private MockObject&LeadRepository $leadRepository;

    protected function setUp(): void
    {
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->emailModel           = $this->createMock(EmailModel::class);
        $this->translator           = $this->createMock(TranslatorInterface::class);
        $this->leadRepository       = $this->createMock(LeadRepository::class);
        $fromEmailHelper            = new FromEmailHelper($this->coreParametersHelper, $this->leadRepository);
        $this->builderSubscriber    = new BuilderSubscriber(
            $this->coreParametersHelper,
            $this->emailModel,
            $this->createStub(TrackableModel::class),
            $this->createStub(RedirectModel::class),
            $this->translator,
            new MailHashHelper($this->coreParametersHelper),
            $fromEmailHelper,
            $this->createStub(TrackableRepository::class),
            $this->createStub(RedirectRepository::class)
        );

        parent::setUp();
    }

    public function testOwnerSignatureIsUsedOnEmailGenerate(): void
    {
        $lead = new Lead();
        $lead->setId(7);
        $lead->setLastname('Boss');
        $lead->setEmail('lukas.sykora@acquia.com');

        $company = new Company();
        $company->setName('ACME');

        $email = new Email();
        $email->setUseOwnerAsMailer(true);

        $leadArray                = $lead->convertToArray();
        $leadArray['owner_id']    = 1;
        $leadArray['companies'][] = ['companyname' => $company->getName(), 'is_primary' => true];

        $event = new EmailSendEvent(null, [
            'email'  => $email,
            'lead'   => $leadArray,
            'idHash' => 'hash',
        ]);

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn([
                'email'      => 'owner1@example.com',
                'first_name' => 'Owner',
                'last_name'  => 'One',
                'signature'  => 'Owner Signature',
            ]);

        $unsubscribeTokenizedText = '<a href="|URL|">Unsubscribe</a> {contactfield=companyname} {contactfield=lastname}';

        $this->coreParametersHelper->expects($this->exactly(11))->method('get')->willReturnMap([
            ['unsubscribe_text_translations', null, []],
            ['webview_text_translations', null, []],
            ['default_signature_text_translations', null, []],
            ['unsubscribe_text', null, $unsubscribeTokenizedText],
            ['validate_unsubscribe_emails', null, true],
            ['webview_text', null, 'Just a text'],
            ['default_signature_text', null, 'Default Signature'],
            ['brand_name', null, 'Brand Name'],
            ['mailer_from_email', null, 'nobody@nowhere.com'],
            ['mailer_from_name', null, 'No Body'],
            ['secret_key', null, 'secret'],
        ]);
        $emailHash = hash_hmac('sha256', 'lukas.sykora@acquia.com', 'secret');
        $this->emailModel
            ->method('buildUrl')
            ->willReturnCallback(static function (string $route, array $parameters): string {
                if ('mautic_email_validate_email_form' === $route) {
                    return sprintf('/email/validate/%s/%s/%s', $parameters['action'], $parameters['secretHash'], $parameters['idHash']);
                }

                if ('mautic_email_webview' === $route) {
                    return sprintf('/email/view/%s', $parameters['idHash']);
                }

                return sprintf('/email/%s/%s', str_replace('mautic_email_', '', $route), $parameters['idHash']);
            });

        $this->builderSubscriber->onEmailGenerate($event);
        $this->assertEquals(
            '<a href="/email/validate/unsubscribe/'.$emailHash.'/hash">Unsubscribe</a> '.$company->getName().' '.$lead->getLastname(),
            $event->getTokens()['{unsubscribe_text}']
        );
        $this->assertSame('/email/validate/unsubscribe/'.$emailHash.'/hash', $event->getTokens()['{unsubscribe_url}']);
        $this->assertSame('/email/validate/resubscribe/'.$emailHash.'/hash', $event->getTokens()['{resubscribe_url}']);
        $this->assertSame('Owner Signature', $event->getTokens()['{signature}']);
    }

    #[DataProvider('fixEmailAccessibilityContent')]
    public function testFixEmailAccessibility(string $content, string $expectedContent, ?string $emailLocale): void
    {
        $this->emailModel->method('buildUrl')->willReturn('https://some.url');
        $this->translator->method('trans')->willReturn('some translation');
        $this->coreParametersHelper->method('get')->willReturnCallback(function (string $key): string|false {
            if ('locale' === $key) {
                return 'default_locale';
            }

            return false;
        });

        $email = new Email();
        $email->setSubject('A unicorn spotted in Alaska');
        $email->setLanguage($emailLocale);

        $emailSendEvent = new EmailSendEvent(null, ['email' => $email]);
        $emailSendEvent->setContent($content);
        $this->builderSubscriber->fixEmailAccessibility($emailSendEvent);
        $this->builderSubscriber->onEmailGenerate($emailSendEvent);
        $this->assertSame($expectedContent, $emailSendEvent->getContent());
    }

    /**
     * @return iterable<array<int,string>>
     */
    public static function fixEmailAccessibilityContent(): iterable
    {
        yield [
            '<html><head></head></html>',
            '<html lang="en"><head><title>A unicorn spotted in Alaska</title></head></html>',
            'en',
        ];
        yield [
            '<html><head></head></html>',
            '<html lang="es"><head><title>A unicorn spotted in Alaska</title></head></html>',
            'es',
        ];
        yield [
            '<html><head></head></html>',
            '<html lang="default_locale"><head><title>A unicorn spotted in Alaska</title></head></html>',
            '',
        ];
        yield [
            "<html>\n\n<head>\n</head>\n</html>",
            "<html lang=\"en\">\n\n<head>\n<title>A unicorn spotted in Alaska</title></head>\n</html>",
            'en',
        ];
        yield [
            '<html lang="en"><head></head></html>',
            '<html lang="en"><head><title>A unicorn spotted in Alaska</title></head></html>',
            'en',
        ];
        yield [
            '<html lang="en"><head></head></html>',
            '<html lang="en"><head><title>A unicorn spotted in Alaska</title></head></html>',
            'es',
        ];
        yield [
            '<html lang="cs_CZ"><head></head></html>',
            '<html lang="cs_CZ"><head><title>A unicorn spotted in Alaska</title></head></html>',
            'en',
        ];
        yield [
            '<html lang="en"><head><title>Existed Title</title></head></html>',
            '<html lang="en"><head><title>Existed Title</title></head></html>',
            'en',
        ];
        yield [
            '<head><title>Existed Title</title></head>',
            '<head><title>Existed Title</title></head>',
            'en',
        ];
        yield [
            '<html><body>xxx</body></html>',
            '<html lang="en"><head><title>A unicorn spotted in Alaska</title></head><body>xxx</body></html>',
            'en',
        ];
    }

    public function testUnsubscribeTestTokensAreReplacedOnEmailGenerate(): void
    {
        $lead = new Lead();
        $lead->setId(7);
        $lead->setLastname('Boss');

        $company = new Company();
        $company->setName('ACME');

        $leadArray                = $lead->convertToArray();
        $leadArray['companies'][] = ['companyname' => $company->getName(), 'is_primary' => true];
        $email                    = new Email();
        $email->setSendToDnc(false);
        $args = [
            'lead'  => $leadArray,
            'email' => $email,
        ];
        $event = new EmailSendEvent(null, $args);

        $unsubscribeTokenizedText = '{contactfield=companyname} {contactfield=lastname}';
        $expectedCalls            = [
            ['unsubscribe_text_translations', []],
            ['unsubscribe_text', $unsubscribeTokenizedText],
            ['validate_unsubscribe_emails', false],
            ['webview_text_translations', []],
            ['webview_text', 'Just a text'],
            ['default_signature_text_translations', []],
            ['default_signature_text', 'Signature'],
            ['mailer_from_name', 'jan.kozak@acquia.com'],
            ['brand_name', 'ACME'],
        ];
        $matcher = $this->exactly(count($expectedCalls));

        $this->coreParametersHelper->expects($matcher)
            ->method('get')->willReturnCallback(function (string $key) use ($matcher, $expectedCalls): mixed {
                [$expectedKey, $value] = $expectedCalls[$matcher->numberOfInvocations() - 1];
                $this->assertSame($expectedKey, $key);

                return $value;
            });
        $this->emailModel->method('buildUrl')->willReturn('https://some.url');
        $this->translator->method('trans')->willReturn('some translation');

        $this->builderSubscriber->onEmailGenerate($event);
        $this->assertEquals(
            $company->getName().' '.$lead->getLastname(),
            $event->getTokens()['{unsubscribe_text}']
        );
    }

    public function testUnsubscribeTestTokensAreReplacedWithHashOnEmailGenerate(): void
    {
        $lead = new Lead();
        $lead->setId(7);
        $lead->setLastname('Sykora');
        $lead->setEmail('lukas.sykora@acquia.com');

        $company = new Company();
        $company->setName('Acquia');

        $leadArray                = $lead->convertToArray();
        $leadArray['companies'][] = ['companyname' => $company->getName(), 'is_primary' => true];

        $email = new Email();
        $email->setSendToDnc(true);
        $email->setId(111);

        $args = [
            'lead'   => $leadArray,
            'email'  => $email,
            'idHash' => 'hash',
        ];
        $event = new EmailSendEvent(null, $args);

        $unsubscribeTokenizedText = '<a href="|URL|">Unsubscribe</a> {contactfield=companyname} {contactfield=lastname}';

        $callCount         = 0;
        $expectedKeys      = ['secret_key', 'unsubscribe_text_translations', 'unsubscribe_text', 'validate_unsubscribe_emails', 'webview_text_translations', 'webview_text', 'default_signature_text_translations', 'default_signature_text', 'mailer_from_name', 'brand_name'];
        $expectedResponses = [
            'secret',
            [],
            $unsubscribeTokenizedText,
            true,
            [],
            'Just a text',
            [],
            'Signature',
            'jan.kozak@acquia.com',
            'ACME',
        ];
        $this->coreParametersHelper->method('get')
            ->willReturnCallback(function (string $key) use (&$callCount, $expectedKeys, $expectedResponses): array|string|bool|null {
                if ($callCount < count($expectedKeys)) {
                    $this->assertSame($expectedKeys[$callCount], $key);
                }

                return $expectedResponses[$callCount++] ?? null;
            });

        $emailHash = hash_hmac('sha256', 'lukas.sykora@acquia.com', 'secret');
        $this->emailModel->method('buildUrl')
            ->willReturnCallback(fn (string $route, array $routeParams = []): string => match (true) {
                'mautic_email_validate_email_form' === $route && ($routeParams['action'] ?? '') === 'unsubscribe' => '/email/validate/unsubscribe/'.$emailHash.'/hash',
                'mautic_email_validate_email_form' === $route                                                    => '/email/validate/resubscribe/'.$emailHash.'/hash',
                'mautic_email_webview' === $route                                                               => '/email/webview/'.$emailHash,
                'mautic_email_preview' === $route                                                               => '/email/preview/111',
                default                                                                                         => '',
            });

        $this->translator->method('trans')
            ->willReturn($unsubscribeTokenizedText);

        $this->builderSubscriber->onEmailGenerate($event);
        $this->assertEquals(
            '<a href="/email/validate/unsubscribe/'.$emailHash.'/hash">Unsubscribe</a> '.$company->getName().' '.$lead->getLastname(),
            $event->getTokens()['{unsubscribe_text}']
        );
    }

    public function testLocalizedTextsMatchEmailLanguageOnEmailGenerate(): void
    {
        $email = new Email();
        $email->setLanguage('pt_BR');

        $event = new EmailSendEvent(null, ['email' => $email, 'lead' => ['id' => 1, 'email' => 'contact@example.com'], 'idHash' => 'hash']);

        $this->coreParametersHelper->method('get')->willReturnCallback(fn (string $key): mixed => match ($key) {
            'unsubscribe_text'                    => 'Unsubscribe |URL|',
            'unsubscribe_text_translations'       => ['pt_BR' => 'Descadastrar |URL|', 'es' => 'Darse de baja |URL|'],
            'webview_text'                        => 'View online |URL|',
            'webview_text_translations'           => ['pt' => 'Ver online |URL|'],
            'default_signature_text'              => 'Best regards, |FROM_NAME|',
            'default_signature_text_translations' => ['es' => 'Saludos, |FROM_NAME|', 'pt_BR' => ''],
            'mailer_from_name'                    => 'Team',
            'locale'                              => 'es',
            'secret_key'                          => 'secret',
            default                               => null,
        });
        $this->emailModel->method('buildUrl')->willReturn('/url');

        $this->builderSubscriber->onEmailGenerate($event);

        $tokens = $event->getTokens();
        $this->assertSame('Descadastrar /url', $tokens['{unsubscribe_text}']);
        $this->assertSame('Ver online /url', $tokens['{webview_text}']);
        $this->assertSame('Saludos, Team', $tokens['{signature}']);
    }

    public function testUnsubscribeUrlsAreDirectWhenValidationDisabled(): void
    {
        $lead = new Lead();
        $lead->setId(7);
        $lead->setEmail('test@example.com');

        $leadArray = $lead->convertToArray();

        $email = new Email();
        $email->setSendToDnc(true);

        $args = [
            'lead'   => $leadArray,
            'email'  => $email,
            'idHash' => 'testhash',
        ];
        $event = new EmailSendEvent(null, $args);

        $this->coreParametersHelper
            ->method('get')
            ->willReturnCallback(fn (string $key): mixed => match ($key) {
                'secret_key'                  => 'secret',
                'unsubscribe_text'            => null,
                'validate_unsubscribe_emails' => false,
                'webview_text'                => null,
                'default_signature_text'      => null,
                'mailer_from_name'            => null,
                default                       => null,
            });

        $emailHash = hash_hmac('sha256', 'test@example.com', 'secret');
        $this->emailModel
            ->method('buildUrl')
            ->willReturnCallback(static function (string $route, array $parameters): string {
                if ('mautic_email_unsubscribe' === $route) {
                    return sprintf('/email/unsubscribe/%s/%s/%s', $parameters['idHash'], $parameters['urlEmail'], $parameters['secretHash']);
                }

                if ('mautic_email_resubscribe' === $route) {
                    return sprintf('/email/resubscribe/%s/%s/%s', $parameters['idHash'], $parameters['urlEmail'], $parameters['secretHash']);
                }

                if ('mautic_email_webview' === $route) {
                    return sprintf('/email/view/%s', $parameters['idHash']);
                }

                return '/';
            });

        $this->translator
            ->method('trans')
            ->willReturnCallback(static function (string $id, array $parameters = []): string {
                if ('mautic.email.unsubscribe.text' === $id) {
                    return str_replace('%link%', $parameters['%link%'], 'Click here to unsubscribe: %link%');
                }

                return $id;
            });

        $this->builderSubscriber->onEmailGenerate($event);

        $this->assertSame('/email/unsubscribe/testhash/test@example.com/'.$emailHash, $event->getTokens()['{unsubscribe_url}']);
        $this->assertSame('/email/resubscribe/testhash/test@example.com/'.$emailHash, $event->getTokens()['{resubscribe_url}']);
    }

    public function testTheSameContentIsParsedAgainWhenTheEmailTrackingOptionChanges(): void
    {
        $trackableModel    = $this->createMock(TrackableModel::class);
        $builderSubscriber = new BuilderSubscriber(
            $this->coreParametersHelper,
            $this->emailModel,
            $trackableModel,
            $this->createStub(RedirectModel::class),
            $this->translator,
            new MailHashHelper($this->coreParametersHelper),
            new FromEmailHelper($this->coreParametersHelper, $this->leadRepository),
            $this->createStub(TrackableRepository::class),
            $this->createStub(RedirectRepository::class)
        );

        $content = '<a href="https://example.com/offer">Offer</a>';
        $email   = new Email();
        $email->setId(5);
        $email->setTrackingEnabled(false);

        // Nothing is saved while tracking is off, so turning it on must parse and save the entities instead of reusing the unsaved ones
        $parseCalls = [];
        $trackableModel->expects($this->once())
            ->method('parseContentForTrackablesWithoutSaving')
            ->willReturnCallback(static function (array $content) use (&$parseCalls): array {
                $parseCalls[] = 'without saving';

                return [$content, []];
            });
        $trackableModel->expects($this->once())
            ->method('parseContentForTrackables')
            ->willReturnCallback(static function (array $content) use (&$parseCalls): array {
                $parseCalls[] = 'saving';

                return [$content, []];
            });

        $builderSubscriber->convertUrlsToTokens(new EmailSendEvent(null, ['email' => $email, 'content' => $content, 'internalSend' => false]));
        $builderSubscriber->convertUrlsToTokens(new EmailSendEvent(null, ['email' => $email, 'content' => $content, 'internalSend' => false]));

        $email->setTrackingEnabled(true);
        $builderSubscriber->convertUrlsToTokens(new EmailSendEvent(null, ['email' => $email, 'content' => $content, 'internalSend' => false]));

        $this->assertSame(['without saving', 'saving'], $parseCalls, 'the second parse with tracking off is served from the cache, turning tracking on parses again');
    }

    public function testEmailWithTrackingOffKeepsDirectLinksWhenTheShortenerIsEnabled(): void
    {
        $this->coreParametersHelper->method('get')->willReturnCallback(
            static fn (string $key): bool => 'shortener_email_enable' === $key
        );

        $url      = 'https://example.com/offer';
        $redirect = new Redirect();
        $redirect->setUrl($url);

        $trackableModel = $this->createStub(TrackableModel::class);
        $trackableModel->method('parseContentForTrackablesWithoutSaving')
            ->willReturnCallback(static fn (array $content): array => [$content, ['{trackable=1}' => $redirect]]);

        // The shortener is a separate service that would see every click, so it is not used for an email with tracking off
        $redirectModel = $this->createMock(RedirectModel::class);
        $redirectModel->expects($this->never())->method('shortenUrl');

        $builderSubscriber = new BuilderSubscriber(
            $this->coreParametersHelper,
            $this->emailModel,
            $trackableModel,
            $redirectModel,
            $this->translator,
            new MailHashHelper($this->coreParametersHelper),
            new FromEmailHelper($this->coreParametersHelper, $this->leadRepository),
            $this->createStub(TrackableRepository::class),
            $this->createStub(RedirectRepository::class)
        );

        $email = new Email();
        $email->setId(7);
        $email->setTrackingEnabled(false);

        $event = new EmailSendEvent(null, ['email' => $email, 'content' => '<a href="'.$url.'">Offer</a>', 'internalSend' => false]);
        $builderSubscriber->convertUrlsToTokens($event);

        $this->assertSame($url, $event->getTokens()['{trackable=1}']);
    }
}
