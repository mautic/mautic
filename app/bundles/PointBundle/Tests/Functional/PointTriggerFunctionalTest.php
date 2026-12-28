<?php

declare(strict_types=1);

namespace Mautic\PointBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Entity\LeadTriggerLog;
use Mautic\PointBundle\Entity\Point;
use Mautic\PointBundle\Entity\Trigger;
use Mautic\PointBundle\Entity\TriggerEvent;
use Mautic\PointBundle\Model\PointGroupModel;
use Mautic\PointBundle\Model\TriggerModel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;

final class PointTriggerFunctionalTest extends MauticMysqlTestCase
{
    use TriggerTrait;

    public function testPointsTriggerWithTagAction(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $trigger = $this->createTrigger('Trigger', 5);
        $this->createAddTagEvent('tag5', $trigger);
        $trigger = $this->createTrigger('Trigger', 6);
        $this->createAddTagEvent('tag6', $trigger);

        $lead = new Lead();
        $data = ['email' => 'pointtest@example.com', 'points' => 5];
        $model->setFieldValues($lead, $data, false, true, true);
        $model->saveEntity($lead);

        $this->em->getUnitOfWork()->clear(Lead::class);

        $lead = $model->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $lead);
        $this->assertFalse($lead->getTags()->isEmpty());
        $this->assertTrue($this->leadHasTag($lead, 'tag5'));
        $this->assertFalse($this->leadHasTag($lead, 'tag6'));
    }

    public function testPointsTriggerSendsAnEmail(): void
    {
        $triggerEvent = $this->createSendEmailEvent($this->createTrigger('Trigger', 5));

        $leadModel = self::getContainer()->get(LeadModel::class);
        $lead      = new Lead();
        $leadModel->setFieldValues($lead, ['email' => 'pointtest@example.com', 'points' => 5], false, true, true);
        $leadModel->saveEntity($lead);

        $this->assertQueuedEmailCount(1);
        $this->assertSame(1, $this->em->getRepository(Stat::class)->count(['email' => $triggerEvent->getProperties()['email'], 'lead' => $lead->getId()]));
        $this->assertSame(1, $this->countTriggerLogs($triggerEvent, $lead));
    }

    /**
     * An email that fails to send does not mark the trigger as done, so the next points change sends it, and only once.
     */
    public function testPointsTriggerSendsAFailedEmailOnTheNextPointsChange(): void
    {
        $triggerEvent = $this->createSendEmailEvent($this->createTrigger('Trigger', 5));
        $dispatcher   = self::getContainer()->get(EventDispatcherInterface::class);
        $failSend     = fn (): never => throw new TransportException('The mail server is down.');
        $dispatcher->addListener(MessageEvent::class, $failSend);

        $leadModel = self::getContainer()->get(LeadModel::class);
        $lead      = new Lead();
        $leadModel->setFieldValues($lead, ['email' => 'pointtest@example.com', 'points' => 5], false, true, true);
        $leadModel->saveEntity($lead);

        $this->assertQueuedEmailCount(0);
        $this->assertSame(0, $this->countTriggerLogs($triggerEvent, $lead));

        $dispatcher->removeListener(MessageEvent::class, $failSend);
        foreach ([1, 1] as $points) {
            $lead->adjustPoints($points);
            $leadModel->saveEntity($lead);

            $this->assertQueuedEmailCount(1);
            $this->assertSame(1, $this->countTriggerLogs($triggerEvent, $lead));
        }
    }

    /**
     * When sent emails give points, each trigger sends its email once, also a trigger that only these points reach.
     */
    public function testPointsForATriggerEmailDoNotSendItAgain(): void
    {
        $this->createSentEmailPointAction(2, false);
        $triggerEvents = [];
        foreach ([5, 5, 7] as $points) {
            $triggerEvents[] = $this->createSendEmailEvent($this->createTrigger('Trigger', $points));
        }

        $leadModel = self::getContainer()->get(LeadModel::class);
        $lead      = new Lead();
        $leadModel->setFieldValues($lead, ['email' => 'pointtest@example.com', 'points' => 5], false, true, true);
        $leadModel->saveEntity($lead);

        $this->assertSame(7, $lead->getPoints());
        $this->assertQueuedEmailCount(3);
        foreach ($triggerEvents as $triggerEvent) {
            $this->assertSame(1, $this->em->getRepository(Stat::class)->count(['email' => $triggerEvent->getProperties()['email'], 'lead' => $lead->getId()]));
            $this->assertSame(1, $this->countTriggerLogs($triggerEvent, $lead));
        }
    }

    /**
     * An email that fails to send but gives points is not sent again because of its own points.
     */
    public function testPointsForAFailedTriggerEmailDoNotSendItAgain(): void
    {
        $this->createSentEmailPointAction(1, true);
        $triggerEvent = $this->createSendEmailEvent($this->createTrigger('Trigger', 5));
        $lead         = new Lead();
        $dispatcher   = self::getContainer()->get(EventDispatcherInterface::class);
        $dispatcher->addListener(EmailEvents::EMAIL_ON_SEND, function () use ($lead): void {
            $this->assertSame(5, $lead->getPoints(), 'The email is sent only for the first points.');
        }, 1);
        $dispatcher->addListener(MessageEvent::class, fn (): never => throw new TransportException('The mail server is down.'));

        $leadModel = self::getContainer()->get(LeadModel::class);
        $leadModel->setFieldValues($lead, ['email' => 'pointtest@example.com', 'points' => 5], false, true, true);
        $leadModel->saveEntity($lead);

        $this->assertSame(6, $lead->getPoints());
        $this->assertSame(0, $this->countTriggerLogs($triggerEvent, $lead));
    }

    /**
     * The same for a trigger that is saved for the existing contacts.
     */
    public function testPointsForAnEmailToAnExistingContactDoNotSendItAgain(): void
    {
        $lead = $this->createLeadWithFivePoints();
        $this->createSentEmailPointAction(1, true);
        $triggerEventForNewPoints = $this->createSendEmailEvent($this->createTrigger('Trigger', 6));

        $triggerEvent = $this->saveTriggerForExistingLeads();

        $this->assertSame(7, $lead->getPoints());
        $this->assertQueuedEmailCount(2);
        $this->assertSame(1, $this->countTriggerLogs($triggerEvent, $lead));
        $this->assertSame(1, $this->countTriggerLogs($triggerEventForNewPoints, $lead));
    }

    public function testPointsForAFailedEmailToAnExistingContactDoNotSendItAgain(): void
    {
        $lead = $this->createLeadWithFivePoints();
        $this->createSentEmailPointAction(1, true);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(MessageEvent::class, fn (): never => throw new TransportException('The mail server is down.'));

        $triggerEvent = $this->saveTriggerForExistingLeads();

        $this->assertSame(6, $lead->getPoints());
        $this->assertSame(0, $this->countTriggerLogs($triggerEvent, $lead));
    }

    public function testGroupPointsTriggerWithTagAction(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        /** @var PointGroupModel $pointGroupModel */
        $pointGroupModel = self::getContainer()->get(PointGroupModel::class);

        $groupA = $this->createGroup('Group A');
        $groupB = $this->createGroup('Group B');

        $triggerA = $this->createTrigger('Group A Trigger (should trigger)', 5, $groupA);
        $this->createAddTagEvent('tagA', $triggerA);

        $triggerB = $this->createTrigger('Group B Trigger (should not trigger)', 5, $groupB);
        $this->createAddTagEvent('tagB', $triggerB);

        $lead = new Lead();
        $data = ['email' => 'pointtest@example.com', 'points' => 0];
        $model->setFieldValues($lead, $data, false, true, true);
        $model->saveEntity($lead);

        $this->em->getUnitOfWork()->clear(Lead::class);

        $lead = $model->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $lead);
        $pointGroupModel->adjustPoints($lead, $groupA, 5);
        $lead = $model->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $lead);

        $this->assertFalse($this->leadHasTag($lead, 'tagB'));
        $this->assertTrue($this->leadHasTag($lead, 'tagA'));
    }

    public function testTriggerForExistingContacts(): void
    {
        /** @var LeadModel $leadModel */
        $leadModel = self::getContainer()->get(LeadModel::class);

        /** @var TriggerModel $triggerModel */
        $triggerModel = self::getContainer()->get(TriggerModel::class);

        $lead = new Lead();
        $data = ['email' => 'pointtest@example.com', 'points' => 5];
        $leadModel->setFieldValues($lead, $data, false, true, true);
        $leadModel->saveEntity($lead);

        $this->em->getUnitOfWork()->clear(Lead::class);

        $triggerA      = $this->createTrigger('Group A Trigger (should trigger)', 5, null, true);
        $triggerEventA = $this->createAddTagEvent('tagA', $triggerA);
        $triggerA->addTriggerEvent(0, $triggerEventA);
        $triggerModel->saveEntity($triggerA);

        $triggerB      = $this->createTrigger('Group B Trigger (should not trigger)', 6, null, true);
        $triggerEventB = $this->createAddTagEvent('tagB', $triggerB);
        $triggerB->addTriggerEvent(0, $triggerEventB);
        $triggerModel->saveEntity($triggerB);

        $lead = $leadModel->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $lead);

        $this->assertFalse($this->leadHasTag($lead, 'tagB'));
        $this->assertTrue($this->leadHasTag($lead, 'tagA'));
    }

    public function testTriggerWithGroupForExistingContacts(): void
    {
        /** @var LeadModel $leadModel */
        $leadModel = self::getContainer()->get(LeadModel::class);

        /** @var TriggerModel $triggerModel */
        $triggerModel = self::getContainer()->get(TriggerModel::class);

        /** @var PointGroupModel $pointGroupModel */
        $pointGroupModel = self::getContainer()->get(PointGroupModel::class);

        $groupA = $this->createGroup('Group A');
        $groupB = $this->createGroup('Group B');

        $lead = new Lead();
        $data = ['email' => 'pointtest@example.com'];
        $leadModel->setFieldValues($lead, $data, false, true, true);
        $leadModel->saveEntity($lead);
        $pointGroupModel->adjustPoints($lead, $groupA, 5);

        $triggerA      = $this->createTrigger('Group A Trigger (should trigger)', 5, $groupA, true);
        $triggerEventA = $this->createAddTagEvent('tagA', $triggerA);
        $triggerA->addTriggerEvent(0, $triggerEventA);
        $triggerModel->saveEntity($triggerA);

        $triggerB      = $this->createTrigger('Group B Trigger (should not trigger)', 5, $groupB, true);
        $triggerEventB = $this->createAddTagEvent('tagB', $triggerB);
        $triggerB->addTriggerEvent(0, $triggerEventB);
        $triggerModel->saveEntity($triggerB);
        $lead = $leadModel->getEntity($lead->getId());

        $triggerC      = $this->createTrigger('General Trigger (should not trigger)', 5, $groupB, true);
        $triggerEventB = $this->createAddTagEvent('tagC', $triggerC);
        $triggerC->addTriggerEvent(0, $triggerEventB);
        $triggerModel->saveEntity($triggerC);
        $this->assertInstanceOf(Lead::class, $lead);
        $lead = $leadModel->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $lead);

        $this->assertFalse($this->leadHasTag($lead, 'tagC'));
        $this->assertFalse($this->leadHasTag($lead, 'tagB'));
        $this->assertTrue($this->leadHasTag($lead, 'tagA'));
    }

    private function createLeadWithFivePoints(): Lead
    {
        $leadModel = self::getContainer()->get(LeadModel::class);
        $lead      = new Lead();
        $leadModel->setFieldValues($lead, ['email' => 'pointtest@example.com', 'points' => 5], false, true, true);
        $leadModel->saveEntity($lead);

        return $lead;
    }

    /**
     * Saves a trigger at 5 points that sends an email to the leads who already have the points.
     */
    private function saveTriggerForExistingLeads(): TriggerEvent
    {
        $trigger      = $this->createTrigger('Trigger', 5, null, true);
        $triggerEvent = $this->createSendEmailEvent($trigger);
        $trigger->addTriggerEvent(0, $triggerEvent);
        self::getContainer()->get(TriggerModel::class)->saveEntity($trigger);

        return $triggerEvent;
    }

    /**
     * Creates an email and the event of the trigger that sends it.
     */
    private function createSendEmailEvent(Trigger $trigger): TriggerEvent
    {
        $email = new Email();
        $email->setName('Welcome');
        $email->setSubject('Welcome');
        $email->setCustomHtml('Hello');
        $this->em->persist($email);
        $this->em->flush();

        $triggerEvent = new TriggerEvent();
        $triggerEvent->setTrigger($trigger);
        $triggerEvent->setName('Send the welcome email');
        $triggerEvent->setType('email.send');
        $triggerEvent->setProperties(['email' => $email->getId()]);
        $this->em->persist($triggerEvent);

        return $triggerEvent;
    }

    /**
     * Creates a point action that gives points for a sent email, for each email or only once for each contact.
     */
    private function createSentEmailPointAction(int $points, bool $isRepeatable): void
    {
        $pointAction = new Point();
        $pointAction->setName('Points for a sent email');
        $pointAction->setType('email.send');
        $pointAction->setDelta($points);
        $pointAction->setRepeatable($isRepeatable);
        $this->em->persist($pointAction);
    }

    /**
     * Counts how often the event is marked as done for the contact.
     */
    private function countTriggerLogs(TriggerEvent $triggerEvent, Lead $lead): int
    {
        return $this->em->getRepository(LeadTriggerLog::class)->count(['event' => $triggerEvent->getId(), 'lead' => $lead->getId()]);
    }

    private function createGroup(
        string $name,
    ): Group {
        $group = new Group();
        $group->setName($name);
        $this->em->persist($group);

        return $group;
    }

    private function leadHasTag(
        Lead $lead,
        string $tagName,
    ): bool {
        /** @var Tag $tag */
        foreach ($lead->getTags() as $tag) {
            if ($tag->getTag() === $tagName) {
                return true;
            }
        }

        return false;
    }
}
