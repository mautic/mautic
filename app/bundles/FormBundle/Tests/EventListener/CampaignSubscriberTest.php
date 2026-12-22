<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\EventListener;

use Mautic\CampaignBundle\Event\CampaignExecutionEvent;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\EventListener\CampaignSubscriber;
use Mautic\FormBundle\Helper\FormFieldHelper;
use Mautic\FormBundle\Model\FormModel;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class CampaignSubscriberTest extends TestCase
{
    /**
     * A form field value condition on a field the form no longer has logs a warning naming the campaign event, the form and the field.
     */
    public function testFieldValueConditionOnARemovedFieldLogsAWarning(): void
    {
        $form = $this->createMock(Form::class);
        $form->method('getId')->willReturn(7);

        $formRepository = $this->createMock(FormRepository::class);
        $formRepository->method('__call')->with('findOneById', [7])->willReturn($form);

        $formModel = $this->createMock(FormModel::class);
        $formModel->method('getFilterExpressionFunctions')->willReturn([]);
        $formModel->method('findFormFieldByAlias')->with($form, 'removed_field')->willReturn(null);

        $submissionRepository = $this->createMock(SubmissionRepository::class);
        $submissionRepository->expects($this->never())->method('compareValue');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Form field value condition of campaign event 12 is not met: form 7 has no field "removed_field".');

        $contact = new Lead();
        $contact->setId(3);

        $event = new CampaignExecutionEvent(
            [
                'lead'            => $contact,
                'event'           => ['id' => 12, 'properties' => ['form' => 7, 'field' => 'removed_field', 'value' => 'anything', 'operator' => '=']],
                'eventDetails'    => null,
                'systemTriggered' => true,
                'eventSettings'   => [],
            ],
            null
        );

        $subscriber = new CampaignSubscriber($formModel, $this->createStub(RealTimeExecutioner::class), $this->createStub(FormFieldHelper::class), $formRepository, $submissionRepository, $logger);
        $subscriber->onCampaignTriggerCondition($event);

        $this->assertFalse($event->getResult());
    }
}
