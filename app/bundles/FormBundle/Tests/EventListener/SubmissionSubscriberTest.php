<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\EventListener;

use Doctrine\Persistence\Event\LifecycleEventArgs;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\EventListener\SubmissionSubscriber;
use PHPUnit\Framework\TestCase;

final class SubmissionSubscriberTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $countChanges = [];

    private SubmissionSubscriber $subscriber;

    protected function setUp(): void
    {
        $repository = $this->createMock(FormRepository::class);
        $repository->method('incrementSubmissionCount')->willReturnCallback(function (int $formId): void {
            $this->countChanges[] = "+1 on form {$formId}";
        });
        $repository->method('decrementSubmissionCount')->willReturnCallback(function (int $formId): void {
            $this->countChanges[] = "-1 on form {$formId}";
        });

        $this->subscriber = new SubmissionSubscriber($repository);
    }

    public function testASavedSubmissionIncrementsTheCountOnceAfterTheFlush(): void
    {
        $this->subscriber->postPersist($this->args($this->submissionForForm(42)));
        $this->assertSame([], $this->countChanges, 'nothing changes inside the transaction of the flush');

        $this->subscriber->postFlush();
        $this->subscriber->postFlush();
        $this->assertSame(['+1 on form 42'], $this->countChanges);
    }

    public function testADeletedSubmissionDecrementsTheCountOnceAfterTheFlush(): void
    {
        $this->subscriber->postRemove($this->args($this->submissionForForm(7)));
        $this->assertSame([], $this->countChanges, 'nothing changes inside the transaction of the flush');

        $this->subscriber->postFlush();
        $this->subscriber->postFlush();
        $this->assertSame(['-1 on form 7'], $this->countChanges);
    }

    public function testEverySubmissionOfAFlushIsCounted(): void
    {
        $this->subscriber->postPersist($this->args($this->submissionForForm(42)));
        $this->subscriber->postPersist($this->args($this->submissionForForm(42)));
        $this->subscriber->postPersist($this->args($this->submissionForForm(43)));
        $this->subscriber->postRemove($this->args($this->submissionForForm(7)));
        $this->subscriber->postFlush();

        $this->assertSame(['+1 on form 42', '+1 on form 42', '+1 on form 43', '-1 on form 7'], $this->countChanges);
    }

    public function testTheSubmissionsOfAFailedFlushAreNotCounted(): void
    {
        $this->subscriber->postPersist($this->args($this->submissionForForm(42)));
        $this->subscriber->postRemove($this->args($this->submissionForForm(7)));
        $this->subscriber->onClear();
        $this->subscriber->postFlush();

        $this->assertSame([], $this->countChanges);
    }

    public function testIgnoresNonSubmissionEntity(): void
    {
        $this->subscriber->postPersist($this->args(new \stdClass()));
        $this->subscriber->postRemove($this->args(new \stdClass()));
        $this->subscriber->postFlush();

        $this->assertSame([], $this->countChanges);
    }

    public function testIgnoresSubmissionWithoutForm(): void
    {
        $submission = $this->createMock(Submission::class);
        $submission->method('getForm')->willReturn(null);

        $this->subscriber->postPersist($this->args($submission));
        $this->subscriber->postRemove($this->args($submission));
        $this->subscriber->postFlush();

        $this->assertSame([], $this->countChanges);
    }

    private function submissionForForm(int $formId): Submission
    {
        $form = $this->createMock(Form::class);
        $form->method('getId')->willReturn($formId);

        $submission = $this->createMock(Submission::class);
        $submission->method('getForm')->willReturn($form);

        return $submission;
    }

    private function args(object $entity): LifecycleEventArgs
    {
        $args = $this->createMock(LifecycleEventArgs::class);
        $args->method('getObject')->willReturn($entity);

        return $args;
    }
}
