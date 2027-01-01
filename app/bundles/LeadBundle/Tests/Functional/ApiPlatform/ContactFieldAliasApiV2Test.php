<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\ApiPlatform;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ContactFieldAliasApiV2Test extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    #[DataProvider('provideAliases')]
    public function testPatchKeepsTheAlias(string $alias, bool $isListable): void
    {
        $contact = $this->createContactInAmsterdam();
        $fieldId = $this->saveCityField($isListable)->getId();

        $this->patchField($fieldId, ['label' => 'Changed', 'alias' => $alias]);

        $this->assertResponseIsSuccessful();
        $savedField = $this->em->find(LeadField::class, $fieldId);
        $this->assertSame('Changed', $savedField?->getLabel());
        $this->assertSame('city', $savedField->getAlias());

        $this->client->request(Request::METHOD_PATCH, '/api/contacts/'.$contact->getId().'/edit', ['city' => 'Utrecht']);

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $this->assertSame('Utrecht', $this->em->find(Lead::class, $contact->getId())?->getCity());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideAliases(): iterable
    {
        yield 'new alias' => ['town', false];
        yield 'new alias of a field in the segment filters' => ['town', true];
        yield 'restricted alias' => ['contact_id', false];
    }

    public function testPatchWithANewAliasKeepsRoomForTheValues(): void
    {
        $this->createContactInAmsterdam();
        $fieldId = $this->saveCityField(false)->getId();

        $this->patchField($fieldId, ['alias' => 'town', 'charLengthLimit' => 5]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame(64, $this->em->find(LeadField::class, $fieldId)?->getCharLengthLimit());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function patchField(int $fieldId, array $payload): void
    {
        $this->client->request(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, [], [], ['CONTENT_TYPE' => 'application/merge-patch+json'], json_encode($payload, JSON_THROW_ON_ERROR));
        $this->em->clear();
    }

    private function createContactInAmsterdam(): Lead
    {
        $contact = $this->createLead('Ann');
        $contact->setCity('Amsterdam');
        $this->em->flush();

        return $contact;
    }

    private function saveCityField(bool $isListable): LeadField
    {
        $field = $this->em->getRepository(LeadField::class)->findOneBy(['alias' => 'city']);
        $this->assertInstanceOf(LeadField::class, $field);
        $field->setIsListable($isListable);
        $this->em->persist($field);
        $this->em->flush();
        $this->em->clear();

        return $field;
    }
}
