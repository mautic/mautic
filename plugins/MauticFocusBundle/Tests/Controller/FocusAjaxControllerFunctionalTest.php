<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFocusBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Event\FormBuilderEvent;
use Mautic\FormBundle\FormEvents;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use MauticPlugin\MauticFocusBundle\Entity\Stat;
use MauticPlugin\MauticFocusBundle\Model\FocusModel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\HttpFoundation\Request;

final class FocusAjaxControllerFunctionalTest extends MauticMysqlTestCase
{
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPreviewRendersRegisteredCustomFormField(): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            FormEvents::FORM_ON_BUILD,
            static function (FormBuilderEvent $event): void {
                $event->addFormField('test.custom', [
                    'label'    => 'Custom field',
                    'formType' => FormType::class,
                    'template' => '@MauticForm/Field/text.html.twig',
                ]);
            },
        );

        $form = new Form();
        $form->setName('Focus custom form');
        $form->setAlias('focuscustomform');

        $field = new Field();
        $field->setLabel('Custom field');
        $field->setAlias('custom_field');
        $field->setType('test.custom');
        $field->setIsCustom(true);
        $field->setOrder(1);
        $field->setForm($form);
        $form->addField('custom_field', $field);

        $this->em->persist($form);
        $this->em->flush();

        $focus = $this->createFocus('Focus with custom form');
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=plugin:focus:generatePreview', [
            'focus' => [
                'type'       => 'form',
                'style'      => 'notification',
                'form'       => $form->getId(),
                'properties' => $focus->getProperties(),
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $preview = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('html', $preview);
        $this->assertStringContainsString('name="mauticform[custom_field]"', (string) $preview['html']);
    }

    public function testViewsCount(): void
    {
        /** @var FocusModel $focusModel */
        $focusModel = self::getContainer()->get(FocusModel::class);
        $focus      = $this->createFocus('popup');
        $focusModel->saveEntity($focus);

        $leads = [
            $this->createLead(),
            $this->createLead(),
        ];

        $focusModel->addStat($focus, Stat::TYPE_NOTIFICATION, null, $leads[0]);
        $focusModel->addStat($focus, Stat::TYPE_NOTIFICATION, null, $leads[0]);
        $focusModel->addStat($focus, Stat::TYPE_NOTIFICATION, null, $leads[1]);

        $this->client->xmlHttpRequest(Request::METHOD_GET, "/s/ajax?action=plugin:focus:getViewsCount&focusId={$focus->getId()}");
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'success'     => 1,
            'views'       => 3,
            'uniqueViews' => 2,
        ], json_decode($response->getContent(), true));
    }

    public function testClickThroughCount(): void
    {
        /** @var FocusModel $focusModel */
        $focusModel = self::getContainer()->get(FocusModel::class);
        $focus      = $this->createFocus('popup');
        $focusModel->saveEntity($focus);

        $lead1 = $this->createLead();
        $lead2 = $this->createLead();

        $focusModel->addStat($focus, Stat::TYPE_CLICK, $this->createHit($lead1), $lead1);
        $focusModel->addStat($focus, Stat::TYPE_CLICK, $this->createHit($lead1), $lead1);
        $focusModel->addStat($focus, Stat::TYPE_CLICK, $this->createHit($lead2), $lead2);

        $this->client->xmlHttpRequest(Request::METHOD_GET, "/s/ajax?action=plugin:focus:getClickThroughCount&focusId={$focus->getId()}");
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'success'      => 1,
            'clickThrough' => 2,
        ], json_decode($response->getContent(), true));
    }

    private function createHit(Lead $lead): Hit
    {
        $hit = new Hit();
        $hit->setLead($lead);

        return $hit;
    }

    private function createFocus(string $name): Focus
    {
        $focus = new Focus();
        $focus->setName($name);
        $focus->setType('link');
        $focus->setStyle('modal');
        $focus->setProperties([
            'bar' => [
                'allow_hide' => 1,
                'push_page'  => 1,
                'sticky'     => 1,
                'size'       => 'large',
                'placement'  => 'top',
            ],
            'modal' => [
                'placement' => 'top',
            ],
            'notification' => [
                'placement' => 'top_left',
            ],
            'page'            => [],
            'animate'         => 0,
            'link_activation' => 1,
            'colors'          => [
                'primary'     => '4e5d9d',
                'text'        => '000000',
                'button'      => 'fdb933',
                'button_text' => 'ffffff',
            ],
            'content' => [
                'headline'        => null,
                'tagline'         => null,
                'link_text'       => null,
                'link_url'        => null,
                'link_new_window' => 1,
                'font'            => 'Arial, Helvetica, sans-serif',
                'css'             => null,
            ],
            'when'                  => 'immediately',
            'timeout'               => null,
            'frequency'             => 'everypage',
            'stop_after_conversion' => 1,
        ]);

        return $focus;
    }

    private function createLead(): Lead
    {
        $lead = new Lead();
        $lead->setFirstname('Contact');
        $lead->setEmail('test@test.com');
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }
}
