<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Helper\DTO\AddressDTO;
use Mautic\EmailBundle\Helper\Exception\OwnerNotFoundException;
use Mautic\EmailBundle\Helper\FromEmailHelper;
use Mautic\LeadBundle\Entity\LeadRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class FromEmailHelperTest extends TestCase
{
    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    /**
     * @var MockObject&LeadRepository
     */
    private MockObject $leadRepository;

    protected function setUp(): void
    {
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->leadRepository       = $this->createMock(LeadRepository::class);
    }

    public function testOwnerIsReturnedWhenEmailEntityNotSet(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $defaultFrom = new AddressDTO('someone@somewhere.com', 'Someone');
        $contact     = ['owner_id' => 1];

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'hello there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertSame(['user@somewhere.com' => 'First Last'], $fromEmail->getAddressArray());
    }

    public function testOwnerIsReturnedWhenEmailEntityIsSet(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $defaultFrom = new AddressDTO('someone@somewhere.com', 'Someone');
        $contact     = ['owner_id' => 1];

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'hello there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $email = new Email();
        $email->setUseOwnerAsMailer(true);

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact, $email);

        $this->assertSame(['user@somewhere.com' => 'First Last'], $fromEmail->getAddressArray());
    }

    public function testTokenizedEmailIsGivenPreference(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = ['other_email' => 'someone@somewhere.com'];

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertEquals(['someone@somewhere.com' => null], $fromEmail->getAddressArray());
    }

    public function testDefaultIsReturnedIfOwnerNotSet(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('someone@somewhere.com');
        $contact     = [];

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertEquals(['someone@somewhere.com' => null], $fromEmail->getAddressArray());
    }

    public function testDefaultIsReturnedWhenOwnerNotFound(): void
    {
        $helper    = $this->createHelperWithoutOwners();
        $fromEmail = $helper->getFromAddressConsideringOwner(new AddressDTO('someone@somewhere.com', 'Someone'), ['owner_id' => 1]);

        $this->assertSame(['someone@somewhere.com' => 'Someone'], $fromEmail->getAddressArray());
        $this->assertSame('', $helper->getSignature());
    }

    public function testTokenizedEmailIsReplacedWithOwnerWhenFieldEmptyAndDefaultNotOverriddenAndMailAsOwnerEnabled(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'hello there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
        ];

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertSame(['user@somewhere.com' => 'First Last'], $fromEmail->getAddressArray());
    }

    /**
     * The owner is kept for the signature and the reply-to address also when the contact field wins.
     */
    #[DataProvider('provideSendersOfContactWithOwner')]
    public function testOwnerComesBeforeTheDefaultOfAField(string $otherEmail, string $expectedSender): void
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturn(true);
        $leadRepository = $this->createStub(LeadRepository::class);
        $leadRepository->method('getLeadOwner')
            ->willReturn(['id' => 1, 'first_name' => 'First', 'last_name' => 'Last', 'email' => 'user@somewhere.com', 'signature' => 'hello there']);

        $helper    = new FromEmailHelper($coreParametersHelper, $leadRepository);
        $fromEmail = $helper->getFromAddressConsideringOwner(
            new AddressDTO('{contactfield=other_email|default@somewhere.com}', 'Sender'),
            ['owner_id' => 1, 'other_email' => $otherEmail]
        );

        $this->assertSame($expectedSender, $fromEmail->toMailerAddress()->toString());
        $this->assertSame('user@somewhere.com', $helper->getLastOwnerEmail());
        $this->assertSame('hello there', $helper->getSignature());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSendersOfContactWithOwner(): iterable
    {
        yield 'a field with a value' => ['other@somewhere.com', '"Sender" <other@somewhere.com>'];
        yield 'a field without a value' => ['', '"First Last" <user@somewhere.com>'];
        yield 'a field with a value that is no email address' => ['Madrid', '"First Last" <user@somewhere.com>'];
    }

    public function testDefaultOfAFieldIsUsedWithoutAnOwner(): void
    {
        $helper    = $this->getHelper();
        $fromEmail = $helper->getFromAddressConsideringOwner(
            new AddressDTO('{contactfield=other_email|default@somewhere.com}', 'Sender'),
            ['owner_id' => 0, 'other_email' => '']
        );

        $this->assertSame(['default@somewhere.com' => 'Sender'], $fromEmail->getAddressArray());
        $this->assertNull($helper->getLastOwnerEmail());
    }

    public function testSystemSenderReplacesAFieldThatGivesNoEmailAddressWithoutAnOwner(): void
    {
        $helper = $this->createHelperWithoutOwners();
        $helper->setDefaultFrom(new AddressDTO('system@somewhere.com', 'System'));
        $sender  = new AddressDTO('{contactfield=other_email|default@somewhere.com}', 'Sender');
        $contact = ['owner_id' => 1, 'other_email' => 'Madrid'];

        $this->assertSame(['system@somewhere.com' => 'System'], $helper->getFromAddressDto($sender, $contact)->getAddressArray());
        $this->assertSame(['system@somewhere.com' => 'System'], $helper->getFromAddressConsideringOwner($sender, $contact)->getAddressArray());
    }

    public function testFieldInTheSystemNameIsReplacedWhenTheSystemAddressHasNoValue(): void
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnMap([
                ['mailer_from_email', null, '{contactfield=system_email}'],
                ['mailer_from_name', null, '{contactfield=firstname|System}'],
            ]);

        $helper    = new FromEmailHelper($coreParametersHelper, $this->createStub(LeadRepository::class));
        $fromEmail = $helper->getFromAddressDto(
            new AddressDTO('{contactfield=email}', '{contactfield=city}'),
            ['email' => 'alice@somewhere.com', 'firstname' => 'Alice', 'city' => '', 'system_email' => '']
        );

        $this->assertSame(['alice@somewhere.com' => 'Alice'], $fromEmail->getAddressArray());
    }

    public function testTokenizedEmailIsReplacedWithSystemDefaultWhenFieldEmptyAndDefaultNotOverriddenAndMailAsOwnerDisabled(): void
    {
        $matcher = $this->exactly(3);
        $this->coreParametersHelper->expects($matcher)
            ->method('get')->willReturnCallback(function (...$parameters) use ($matcher) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_is_owner', $parameters[0]);

                    return false;
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_email', $parameters[0]);

                    return 'default@somewhere.com';
                }
                if (3 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_name', $parameters[0]);

                    return 'Default';
                }
            });

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
        ];

        $fromEmail = $this->getHelper()->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertSame(['default@somewhere.com' => 'Default'], $fromEmail->getAddressArray());
    }

    public function testTokenizedEmailIsReplacedWithOverriddenDefaultWhenFieldEmptyAndMailAsOwnerDisabled(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(false);

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
        ];

        $helper = $this->getHelper();
        $helper->setDefaultFrom(new AddressDTO('overridden@somewhere.com'));
        $fromEmail = $helper->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertEquals(['overridden@somewhere.com' => null], $fromEmail->getAddressArray());
    }

    public function testMultipleCallsReturnAppropriateEmail(): void
    {
        $this->coreParametersHelper->expects($this->exactly(2))
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $defaultFrom = new AddressDTO('someone@somewhere.com', 'Someone');

        $contacts = [
            ['owner_id' => 1],
            ['owner_id' => 2],
        ];

        $users = [
            [
                'id'         => 1,
                'first_name' => 'First',
                'last_name'  => 'Last',
                'email'      => 'user@somewhere.com',
                'signature'  => 'hello there',
            ],
            [
                'id'         => 3,
                'first_name' => 'First',
                'last_name'  => 'Last',
                'email'      => 'user2@somewhere.com',
                'signature'  => 'hello there again',
            ],
        ];
        $matcher = $this->exactly(2);

        $this->leadRepository->expects($matcher)
            ->method('getLeadOwner')->willReturnCallback(function (...$parameters) use ($matcher, $users) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame(1, $parameters[0]);

                    return $users[0];
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame(2, $parameters[0]);

                    return $users[1];
                }
            });

        $helper = $this->getHelper();
        foreach ($contacts as $key => $contact) {
            $fromEmail = $helper->getFromAddressConsideringOwner($defaultFrom, $contact);
            $this->assertEquals([$users[$key]['email'] => 'First Last'], $fromEmail->getAddressArray());
        }
    }

    public function testTokenizedEmailIsReplacedWithContactField(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = ['other_email' => 'someone@somewhere.com'];

        $fromEmail = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertEquals(['someone@somewhere.com' => null], $fromEmail->getAddressArray());
    }

    public function testTokenizedNameIsReplacedWithContactField(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('someone@somewhere.com', '{contactfield=other_name}');
        $contact     = [
            'other_name' => 'Thing One',
        ];

        $fromEmail = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['someone@somewhere.com' => 'Thing One'], $fromEmail->getAddressArray());
    }

    public function testTokenizedFromIsReplacedWithContactField(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}', '{contactfield=other_name}');
        $contact     = [
            'other_email'=> 'thingone@somewhere.com',
            'other_name' => 'Thing One',
        ];

        $fromEmail = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['thingone@somewhere.com' => 'Thing One'], $fromEmail->getAddressArray());
    }

    public function testTokenizedEmailIsReplacedWithSystemDefaultWhenFieldEmptyAndDefaultNotOverridden(): void
    {
        $matcher = $this->exactly(2);
        $this->coreParametersHelper->expects($matcher)
            ->method('get')->willReturnCallback(function (...$parameters) use ($matcher) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_email', $parameters[0]);

                    return 'default@somewhere.com';
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_name', $parameters[0]);

                    return 'Default';
                }
            });

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
        ];

        $fromEmail = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['default@somewhere.com' => 'Default'], $fromEmail->getAddressArray());
    }

    public function testTokenizedNameIsReplacedWithSystemDefaultWhenFieldEmptyAndDefaultNotOverridden(): void
    {
        $matcher = $this->exactly(2);
        $this->coreParametersHelper->expects($matcher)
            ->method('get')->willReturnCallback(function (...$parameters) use ($matcher) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_email', $parameters[0]);

                    return 'default@somewhere.com';
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_name', $parameters[0]);

                    return 'Default';
                }
            });

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('someone@somewhere.com', '{contactfield=other_name}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
            'other_name'  => '',
        ];

        $fromEmail = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['someone@somewhere.com' => 'Default'], $fromEmail->getAddressArray());
    }

    public function testTokenizedEmailIsReplacedWithOverriddenDefaultWhenFieldEmpty(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
        ];

        $helper = $this->getHelper();
        $helper->setDefaultFrom(new AddressDTO('overridden@somewhere.com'));
        $fromEmail = $helper->getFromAddressDto($defaultFrom, $contact);

        $this->assertEquals(['overridden@somewhere.com' => null], $fromEmail->getAddressArray());
    }

    public function testTokenizedNameIsReplacedWithOverriddenDefaultWhenFieldEmpty(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');
        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('someone@somewhere.com', '{contactfield=other_name}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
            'other_name'  => '',
        ];

        $helper = $this->getHelper();
        $helper->setDefaultFrom(new AddressDTO('overridden@somewhere.com', 'Thing Two'));
        $fromEmail = $helper->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['someone@somewhere.com' => 'Thing Two'], $fromEmail->getAddressArray());
    }

    public function testTokenizedNameIsReplacedWithSystemDefaultWhenFieldEmptyWithoutDefaultBeingOverriden(): void
    {
        $matcher = $this->exactly(2);
        $this->coreParametersHelper->expects($matcher)
            ->method('get')->willReturnCallback(function (...$parameters) use ($matcher) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_email', $parameters[0]);

                    return 'default@somewhere.com';
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mailer_from_name', $parameters[0]);

                    return 'Default Name';
                }
            });

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('someone@somewhere.com', '{contactfield=other_name}');
        $contact     = [
            'owner_id'    => 1,
            'other_email' => '',
            'other_name'  => '',
        ];

        $helper = $this->getHelper();
        $from   = $helper->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['someone@somewhere.com' => 'Default Name'], $from->getAddressArray());
    }

    public function testTokenizedEmailFallsBackToTokenizedSystemDefault(): void
    {
        $this->coreParametersHelper->expects($this->atLeast(3))->method('get')
            ->willReturnMap(
                [
                    ['mailer_from_email', null, '{contactfield=default_email|fallback@somewhere.com}'],
                    ['mailer_from_name', null, '{contactfield=default_name|Fallback Name}'],
                ]
            );

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('{contactfield=other_email}', '{contactfield=other_name}');
        $contact     = [
            'other_email'   => '',
            'other_name'    => '',
            'default_email' => 'default-token@somewhere.com',
            'default_name'  => 'Default Token Name',
        ];

        $from = $this->getHelper()->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame(['default-token@somewhere.com' => 'Default Token Name'], $from->getAddressArray());
    }

    public function testNullContactReturnsDefaultAddress(): void
    {
        $this->coreParametersHelper->expects($this->never())
            ->method('get');
        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('default@somewhere.com', 'Default Name');
        $contact     = null;
        $helper      = $this->getHelper();
        $helper->setDefaultFrom(new AddressDTO('overridden@somewhere.com'));
        $from = $helper->getFromAddressConsideringOwner($defaultFrom, $contact);

        $this->assertSame('default@somewhere.com', $from->getEmail());
        $this->assertSame('Default Name', $from->getName());
    }

    public function testNullContactReturnsDefaultAddressWhenMailerIsOwnerEnabled(): void
    {
        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $defaultFrom = new AddressDTO('default@somewhere.com', 'Default Name');
        $contact     = null;
        $helper      = $this->getHelper();
        $helper->setDefaultFrom(new AddressDTO('overridden@somewhere.com'));
        $from = $helper->getFromAddressDto($defaultFrom, $contact);

        $this->assertSame('default@somewhere.com', $from->getEmail());
        $this->assertSame('Default Name', $from->getName());
    }

    public function testContactOwnerIsReturnedWhenMailAsOwnerIsEnabled(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'hello there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $owner = $this->getHelper()->getContactOwner(1);

        $this->assertSame($user, $owner);
    }

    public function testExceptionIsThrownWhenMailAsOwnerIsDisabled(): void
    {
        $this->expectException(OwnerNotFoundException::class);

        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(false);

        $this->leadRepository->expects($this->never())
            ->method('getLeadOwner');

        $this->getHelper()->getContactOwner(1);
    }

    public function testExceptionIsThrownWhenOwnerNotFound(): void
    {
        $this->expectException(OwnerNotFoundException::class);

        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn(null);

        $this->getHelper()->getContactOwner(1);
    }

    public function testSignatureOfLastFetchedOwnerReturned(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'hello there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $helper = $this->getHelper();
        $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $this->assertSame($user['signature'], $helper->getSignature());
    }

    public function testSignatureHasUserTokensReplaces(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => '|USER_EMAIL| |USER_FIRST_NAME| there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $helper = $this->getHelper();
        $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $this->assertSame('user@somewhere.com First there', $helper->getSignature());
    }

    public function testEmptySignatureIsReturnedWhenOwnerIsReset(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => '|USER_EMAIL| |USER_FIRST_NAME| there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $helper = $this->getHelper();
        $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $helper->getFromAddressDto(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $this->assertSame('', $helper->getSignature());
    }

    public function testEmptySignatureIsReturnedWhenOwnerIsNotFound(): void
    {
        $helper    = $this->createHelperWithoutOwners();
        $fromEmail = $helper->getFromAddressConsideringOwner(new AddressDTO('someone@somewhere.com'), ['owner_id' => 1]);

        $this->assertSame(['someone@somewhere.com' => null], $fromEmail->getAddressArray());
        $this->assertSame('', $helper->getSignature());
    }

    public function testSignatureIsReturnedForAppropriateUser(): void
    {
        $this->coreParametersHelper->expects($this->exactly(2))
            ->method('get')
            ->with('mailer_is_owner')
            ->willReturn(true);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user@somewhere.com',
            'signature'  => 'user 1',
        ];

        $user2 = [
            'id'         => 2,
            'first_name' => 'First',
            'last_name'  => 'Last',
            'email'      => 'user2@somewhere.com',
            'signature'  => 'user 2',
        ];
        $matcher = $this->exactly(2);

        $this->leadRepository->expects($matcher)
            ->method('getLeadOwner')->willReturnCallback(function (...$parameters) use ($matcher, $user, $user2) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame(1, $parameters[0]);

                    return $user;
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame(2, $parameters[0]);

                    return $user2;
                }
            });

        $helper = $this->getHelper();
        $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 2]
        );

        $this->assertSame('user 2', $helper->getSignature());
    }

    public function testOwnerWithEncodedCharactersInName(): void
    {
        $params = [
            ['mailer_is_owner', null, true],
        ];
        $this->coreParametersHelper->method('get')->willReturnMap($params);

        $user = [
            'id'         => 1,
            'first_name' => 'First',
            'last_name'  => 'No Body&#39;s Business',
            'email'      => 'user@somewhere.com',
            'signature'  => '|USER_EMAIL| |USER_FIRST_NAME| there',
        ];

        $this->leadRepository->expects($this->once())
            ->method('getLeadOwner')
            ->with(1)
            ->willReturn($user);

        $helper = $this->getHelper();
        $from   = $helper->getFromAddressConsideringOwner(
            new AddressDTO('someone@somewhere.com'),
            ['owner_id' => 1]
        );

        $this->assertSame(['user@somewhere.com' => "First No Body's Business"], $from->getAddressArray());
    }

    private function getHelper(): FromEmailHelper
    {
        return new FromEmailHelper($this->coreParametersHelper, $this->leadRepository);
    }

    /**
     * Creates a helper that sends as the contact's owner, but finds no owner.
     */
    private function createHelperWithoutOwners(): FromEmailHelper
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturn(true);
        $leadRepository = $this->createStub(LeadRepository::class);
        $leadRepository->method('getLeadOwner')->willReturn(null);

        return new FromEmailHelper($coreParametersHelper, $leadRepository);
    }
}
