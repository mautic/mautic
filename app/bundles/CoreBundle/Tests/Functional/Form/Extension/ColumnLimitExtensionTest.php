<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Form\Extension;

use Mautic\CoreBundle\Helper\IntHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PointBundle\Entity\Point;
use Mautic\StageBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ColumnLimitExtensionTest extends MauticMysqlTestCase
{
    private const MAX_NAME_LENGTH = 191;

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideTooBigValues')]
    public function testApiRejectsAValueThatIsTooBigForItsColumn(string $path, array $values, string $field): void
    {
        $this->client->jsonRequest(Request::METHOD_POST, $path, $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame([$field], array_keys($this->getApiError()['details']));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideTooBigValues(): iterable
    {
        $tooLongName = str_repeat('a', self::MAX_NAME_LENGTH + 1);

        yield 'number' => ['/api/stages/new', ['name' => 'Stage', 'weight' => IntHelper::MAX_INTEGER_VALUE + 1], 'weight'];
        yield 'negative number' => ['/api/stages/new', ['name' => 'Stage', 'weight' => IntHelper::MIN_INTEGER_VALUE - 1], 'weight'];
        yield 'text' => ['/api/stages/new', ['name' => $tooLongName, 'weight' => 1], 'name'];
        yield 'text of a short column' => ['/api/categories/new', ['title' => 'Category', 'bundle' => 'page', 'color' => 'darkblue'], 'color'];
        yield 'text of a form with its own validation groups' => ['/api/forms/new', ['name' => $tooLongName, 'formType' => 'standalone', 'postAction' => 'return', 'fields' => [['label' => 'Email', 'type' => 'email']]], 'name'];
    }

    /**
     * The parts of a form and the events of a trigger are sent through forms with an array or an entity as their data.
     *
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideRecordsWithATooLongPart')]
    public function testApiRejectsAPartWithATextThatIsTooLong(string $path, array $values): void
    {
        $this->client->jsonRequest(Request::METHOD_POST, $path, $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringEndsWith($this->getTooLongMessage(), $this->getApiError()['message']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideRecordsWithATooLongPart(): iterable
    {
        $tooLongName = str_repeat('a', self::MAX_NAME_LENGTH + 1);
        $form        = ['name' => 'Form', 'formType' => 'standalone', 'postAction' => 'return'];
        $textField   = ['label' => 'Text', 'type' => 'text'];

        yield 'form field' => ['/api/forms/new', [...$form, 'fields' => [[...$textField, 'inputAttributes' => $tooLongName]]]];
        yield 'form action' => ['/api/forms/new', [...$form, 'fields' => [$textField], 'actions' => [['name' => $tooLongName, 'type' => 'lead.pointschange', 'properties' => ['operator' => 'plus', 'points' => 1]]]]];
        yield 'trigger event' => ['/api/points/triggers/new', ['name' => 'Trigger', 'points' => 1, 'color' => '000000', 'events' => [['name' => $tooLongName, 'type' => 'lead.changetags', 'properties' => ['add_tags' => [], 'remove_tags' => []]]]]];
    }

    /**
     * @param array<string, string> $values
     */
    #[DataProvider('providePopupsWithATooLongText')]
    public function testPopupShowsTheErrorAtItsField(string $path, string $formName, array $values, string $fieldId): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, $path);
        $this->assertResponseIsSuccessful();
        $popup = new Crawler($this->getPopupContent(), $this->client->getInternalRequest()->getUri());
        $form  = $popup->filterXPath("//form[@name='{$formName}']")->form($values);

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest($form->getMethod(), $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $this->assertSame([$this->getTooLongMessage()], $this->getFieldErrors(new Crawler($this->getPopupContent()), $fieldId));
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>, string}>
     */
    public static function providePopupsWithATooLongText(): iterable
    {
        $tooLongName = str_repeat('a', self::MAX_NAME_LENGTH + 1);

        yield 'campaign event' => [
            '/s/campaigns/events/new?type=lead.changepoints&eventType=action&campaignId=mautic_new&anchor=leadsource&anchorEventType=source',
            'campaignevent',
            ['campaignevent[name]' => $tooLongName, 'campaignevent[properties][points]' => '1'],
            'campaignevent_name',
        ];
        yield 'trigger event' => [
            '/s/points/triggers/events/new?type=lead.changetags&triggerId=mautic_new',
            'pointtriggerevent',
            ['pointtriggerevent[name]' => $tooLongName],
            'pointtriggerevent_name',
        ];
        yield 'form action' => [
            '/s/forms/action/new?type=lead.pointschange&formId=mautic_new',
            'formaction',
            ['formaction[name]' => $tooLongName, 'formaction[properties][points]' => '1'],
            'formaction_name',
        ];
        yield 'form field' => [
            '/s/forms/field/new?type=text&formId=mautic_new',
            'formfield',
            ['formfield[label]' => 'Text', 'formfield[inputAttributes]' => $tooLongName],
            'formfield_inputAttributes',
        ];
    }

    public function testBiggestValuesOfAColumnAreSaved(): void
    {
        $name = str_repeat('é', self::MAX_NAME_LENGTH);

        $this->client->jsonRequest(Request::METHOD_POST, '/api/stages/new', ['name' => $name, 'weight' => IntHelper::MAX_INTEGER_VALUE]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertInstanceOf(Stage::class, $this->em->getRepository(Stage::class)->findOneBy(['name' => $name, 'weight' => IntHelper::MAX_INTEGER_VALUE]));
    }

    #[DataProvider('provideEditMethods')]
    public function testStoredValueStaysWhenTheNewOneIsRejected(string $method): void
    {
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight(5);
        $this->em->persist($stage);
        $this->em->flush();
        $this->em->clear();

        $this->client->jsonRequest($method, "/api/stages/{$stage->getId()}/edit", ['name' => 'New name', 'weight' => IntHelper::MAX_INTEGER_VALUE + 1]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->em->clear();
        $storedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertInstanceOf(Stage::class, $storedStage);
        $this->assertSame('Stage', $storedStage->getName());
        $this->assertSame(5, $storedStage->getWeight());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEditMethods(): iterable
    {
        yield 'PATCH' => [Request::METHOD_PATCH];
        yield 'PUT' => [Request::METHOD_PUT];
    }

    public function testPageShowsTheErrorAtItsField(): void
    {
        $this->assertPageShowsOneError('/s/stages/new', [
            'stage[name]'   => str_repeat('a', self::MAX_NAME_LENGTH + 1),
            'stage[weight]' => '1',
        ], 'stage_name', $this->getTooLongMessage());

        $this->assertSame(0, $this->em->getRepository(Stage::class)->count([]));
    }

    /**
     * The entity of a point action limits its points too.
     */
    public function testFieldWithAnErrorGetsNoSecondOne(): void
    {
        $this->assertPageShowsOneError('/s/points/new', [
            'point[name]'  => 'Point action',
            'point[delta]' => (string) (IntHelper::MAX_INTEGER_VALUE + 1),
        ], 'point_delta', $this->getOutOfRangeMessage());

        $this->assertSame(0, $this->em->getRepository(Point::class)->count([]));
    }

    /**
     * @param array<string, string> $values
     */
    private function assertPageShowsOneError(string $path, array $values, string $fieldId, string $message): void
    {
        $page = $this->client->request(Request::METHOD_GET, $path);
        $this->assertResponseIsSuccessful();

        $page = $this->client->submit($page->selectButton('Save')->form(), $values);

        $this->assertSame([$message], $this->getFieldErrors($page, $fieldId));
    }

    /**
     * @return string[]
     */
    private function getFieldErrors(Crawler $page, string $fieldId): array
    {
        return $page->filterXPath("//div[contains(@class, 'has-error')][.//*[@id='{$fieldId}']]//*[contains(@class, 'form-text')]")
            ->each(fn (Crawler $fieldError): string => trim($fieldError->text()));
    }

    private function getPopupContent(): string
    {
        return $this->getAnswer()['newContent'] ?? '';
    }

    private function getTooLongMessage(): string
    {
        return $this->getTranslator()->trans(
            'This value is too long. It should have {{ limit }} character or less.|This value is too long. It should have {{ limit }} characters or less.',
            ['{{ limit }}' => self::MAX_NAME_LENGTH, '%count%' => self::MAX_NAME_LENGTH],
            'validators'
        );
    }

    private function getOutOfRangeMessage(): string
    {
        return $this->getTranslator()->trans(
            'This value should be between {{ min }} and {{ max }}.',
            ['{{ min }}' => IntHelper::MIN_INTEGER_VALUE, '{{ max }}' => IntHelper::MAX_INTEGER_VALUE],
            'validators'
        );
    }

    private function getTranslator(): TranslatorInterface
    {
        return self::getContainer()->get(TranslatorInterface::class);
    }

    /**
     * @return array{message: string, details: array<string, string[]>}
     */
    private function getApiError(): array
    {
        return $this->getAnswer()['errors'][0];
    }

    /**
     * @return array<string, mixed>
     */
    private function getAnswer(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
