<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\State;

use ApiPlatform\Validator\Exception\ValidationException;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\PageBundle\Entity\Page;
use Mautic\ReportBundle\Entity\Report;
use Mautic\SmsBundle\Entity\Sms;
use Mautic\WebhookBundle\Entity\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RequiredValueProcessorTest extends MauticMysqlTestCase
{
    /**
     * @param class-string         $class
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideRequiredValues')]
    public function testNewRecordWithoutARequiredValueIsRejected(string $path, string $class, array $values, string $requiredField): void
    {
        $recordCount = $this->em->getRepository($class)->count([]);

        $this->sendValues(Request::METHOD_POST, $path, array_diff_key($values, [$requiredField => true]));

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame($recordCount, $this->em->getRepository($class)->count([]));
    }

    /**
     * @param class-string          $class
     * @param array<string, mixed>  $values
     * @param array<string, string> $newValues
     */
    #[DataProvider('provideRequiredValues')]
    public function testPutKeepsARequiredValueThatItLeavesOut(string $path, string $class, array $values, string $requiredField, array $newValues): void
    {
        $id = $this->createRecord($path, $values);

        $this->sendValues(Request::METHOD_PUT, "{$path}/{$id}", $newValues + array_diff_key($values, [$requiredField => true]));

        $this->assertResponseIsSuccessful();
        $record = $this->em->find($class, $id);
        $this->assertInstanceOf($class, $record);
        foreach ([$requiredField => $values[$requiredField]] + $newValues as $fieldName => $expectedValue) {
            $this->assertSame($expectedValue, $this->em->getClassMetadata($class)->getFieldValue($record, $fieldName));
        }
    }

    /**
     * @return iterable<string, array{string, class-string, array<string, mixed>, string, array<string, string>}>
     */
    public static function provideRequiredValues(): iterable
    {
        $segment = ['name' => 'Segment', 'alias' => 'segment', 'publicName' => 'Public segment'];

        yield 'alias of a segment' => ['/api/v2/segments', LeadList::class, $segment, 'alias', ['name' => 'New name']];
        yield 'public name of a segment' => ['/api/v2/segments', LeadList::class, $segment, 'publicName', ['alias' => 'new-alias']];
        yield 'alias of a category' => ['/api/v2/categories', Category::class, ['title' => 'Category', 'alias' => 'category', 'bundle' => 'page'], 'alias', ['title' => 'New title']];
        yield 'alias of a form' => ['/api/v2/forms', Form::class, ['name' => 'Form', 'alias' => 'form'], 'alias', ['name' => 'New name']];
        yield 'alias of a page' => ['/api/v2/pages', Page::class, ['title' => 'Page', 'alias' => 'page'], 'alias', ['title' => 'New title']];
        yield 'source of a report' => ['/api/v2/reports', Report::class, ['name' => 'Report', 'source' => 'leads'], 'source', ['name' => 'New name']];
        yield 'text of a text message' => ['/api/v2/sms', Sms::class, ['name' => 'Text message', 'message' => 'Hello'], 'message', ['name' => 'New name']];
        yield 'name of a tag' => ['/api/v2/tags', Tag::class, ['tag' => 'customer'], 'tag', ['description' => 'New description']];
        yield 'secret of a webhook' => ['/api/v2/webhooks', Webhook::class, ['name' => 'Webhook', 'webhookUrl' => 'https://example.com/webhook', 'secret' => 'abc'], 'secret', ['name' => 'New name']];
    }

    public function testCampaignEventNeedsItsCampaign(): void
    {
        $campaignId = $this->createRecord('/api/v2/campaigns', ['name' => 'Campaign']);
        $values     = ['name' => 'Change points', 'type' => 'lead.changepoints', 'eventType' => 'action'];

        $this->sendValues(Request::METHOD_POST, '/api/v2/events', $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        $eventId = $this->createRecord('/api/v2/events', $values + ['campaign' => "/api/v2/campaigns/{$campaignId}"]);
        $this->sendValues(Request::METHOD_PUT, "/api/v2/events/{$eventId}", ['name' => 'New name'] + $values);

        $this->assertResponseIsSuccessful();
        $event = $this->em->find(Event::class, $eventId);
        $this->assertInstanceOf(Event::class, $event);
        $this->assertSame('New name', $event->getName());
        $this->assertInstanceOf(Campaign::class, $event->getCampaign());
        $this->assertSame($campaignId, $event->getCampaign()->getId());
    }

    public function testErrorNamesEachMissingValue(): void
    {
        $message = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.core.value.required', [], 'validators');
        $this->client->catchExceptions(false);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("name: {$message}\nalias: {$message}");

        $this->sendValues(Request::METHOD_POST, '/api/v2/forms', ['description' => 'A form without a name and an alias']);
    }

    /**
     * The database stores the missing permissions as a text, so they are no missing value.
     */
    public function testNewRoleNeedsNoPermissions(): void
    {
        $this->sendValues(Request::METHOD_POST, '/api/v2/roles', ['name' => 'Role']);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function createRecord(string $path, array $values): int
    {
        $this->sendValues(Request::METHOD_POST, $path, $values);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['id'];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function sendValues(string $method, string $path, array $values): void
    {
        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => 'application/ld+json'], json_encode($values, JSON_THROW_ON_ERROR));
        $this->em->clear();
    }
}
