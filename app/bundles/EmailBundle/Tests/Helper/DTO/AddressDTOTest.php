<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper\DTO;

use Mautic\EmailBundle\Helper\DTO\AddressDTO;
use Mautic\EmailBundle\Helper\Exception\TokenNotFoundOrEmptyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressDTOTest extends TestCase
{
    public function testNameTokenReturnsTrue(): void
    {
        $this->assertTrue(AddressDTO::fromAddressArray(['someone@somewhere.com' => '{contactfield=other_name}'])->isNameTokenized());
    }

    public function testNameTokenReturnsFalse(): void
    {
        $this->assertFalse((new AddressDTO('someone@somewhere.com', 'Someone Somewhere'))->isNameTokenized());
    }

    public function testNameTokenEmptyThrowsException(): void
    {
        $this->expectException(TokenNotFoundOrEmptyException::class);

        AddressDTO::fromAddressArray(['someone@somewhere.com' => '{contactfield=other_name}'])->getNameTokenValue([]);
    }

    public function testNameTokenIsReturned(): void
    {
        $contact = ['other_name' => 'Thing Two'];

        $this->assertSame(
            'Thing Two',
            (new AddressDTO('someone@somewhere.com', '{contactfield=other_name}'))->getNameTokenValue($contact)
        );
    }

    public function testEmailTokenReturnsTrue(): void
    {
        $this->assertTrue((new AddressDTO('{contactfield=other_email}', 'Someone Somewhere'))->isEmailTokenized());
    }

    public function testEmailTokenReturnsFalse(): void
    {
        $this->assertFalse((new AddressDTO('someone@somewhere.com', 'Someone Somewhere'))->isEmailTokenized());
    }

    public function testEmailTokenEmptyThrowsException(): void
    {
        $this->expectException(TokenNotFoundOrEmptyException::class);

        (new AddressDTO('{contactfield=other_email}', 'Thing One'))->getEmailTokenValue([]);
    }

    public function testEmailTokenIsReturned(): void
    {
        $contact = ['other_email' => 'other@somewhere.com'];

        $this->assertSame(
            'other@somewhere.com',
            (new AddressDTO('{contactfield=other_email}', ''))->getEmailTokenValue($contact)
        );
    }

    /**
     * @param array<string, string|null> $contact
     */
    #[DataProvider('provideEmailFields')]
    public function testEmailFieldValuesAreFoundWithoutDefaults(string $email, array $contact, bool $hasValues): void
    {
        $this->assertSame($hasValues, (new AddressDTO($email))->hasEmailFieldValues($contact));
    }

    /**
     * @return iterable<string, array{string, array<string, string|null>, bool}>
     */
    public static function provideEmailFields(): iterable
    {
        yield 'a value' => ['{contactfield=other_email}', ['other_email' => 'other@somewhere.com'], true];
        yield 'a value and a default' => ['{contactfield=other_email|default@somewhere.com}', ['other_email' => 'other@somewhere.com'], true];
        yield 'only a default' => ['{contactfield=other_email|default@somewhere.com}', ['other_email' => ''], false];
        yield 'a value of spaces' => ['{contactfield=other_email|default@somewhere.com}', ['other_email' => ' '], false];
        yield 'a field that the contact does not have' => ['{contactfield=other_email}', ['id' => '1'], false];
        yield 'one of two fields' => ['{contactfield=alias}@{contactfield=domain|somewhere.com}', ['alias' => 'other', 'domain' => null], false];
        yield 'both fields' => ['{contactfield=alias}@{contactfield=domain|somewhere.com}', ['alias' => 'other', 'domain' => 'example.com'], true];
        yield 'no contact' => ['{contactfield=other_email}', [], false];
        yield 'no field' => ['someone@somewhere.com', ['other_email' => 'other@somewhere.com'], false];
    }

    public function testTokenValuesReturned(): void
    {
        $contact = [
            'other_email' => 'thingtwo@somewhere.com',
            'other_name'  => 'Thing Two',
        ];

        $addressDTO = new AddressDTO('{contactfield=other_email}', '{contactfield=other_name}');

        $this->assertSame('thingtwo@somewhere.com', $addressDTO->getEmailTokenValue($contact));
        $this->assertSame('Thing Two', $addressDTO->getNameTokenValue($contact));
    }

    public function testDefaultsAreReturned(): void
    {
        $addressDTO = new AddressDTO('someone@somewhere.com', 'Someone Somewhere');

        $this->assertSame('someone@somewhere.com', $addressDTO->getEmail());
        $this->assertSame('Someone Somewhere', $addressDTO->getName());
    }

    public function testSpecialCharactersAreDecoded(): void
    {
        $addressDTO = new AddressDTO('someone@somewhere.com', 'No Body&#39;s Business');

        $this->assertSame('someone@somewhere.com', $addressDTO->getEmail());
        $this->assertSame("No Body's Business", $addressDTO->getName());
    }

    public function testTokenDefaultPreservesSurroundingTextWithoutContact(): void
    {
        $addressDTO = new AddressDTO('someone@somewhere.com', 'Sales - {contactfield=companyname|Default Name}');

        $this->assertSame('Sales - Default Name', $addressDTO->getNameTokenValue());
    }
}
