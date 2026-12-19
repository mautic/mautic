<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional\Form;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\FormBundle\Tests\Model\FormSubmissionTrait;
use Mautic\LeadBundle\Entity\DoNotContact;
use PHPUnit\Framework\Attributes\DataProvider;

final class FormActionFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;
    use FormSubmissionTrait;

    protected $useCleanupRollback = false;

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function deliveryCases(): iterable
    {
        yield 'transactional email reaches unsubscribed contact' => [DoNotContact::UNSUBSCRIBED, 1];
        yield 'bounced contact is excluded' => [DoNotContact::BOUNCED, 0];
    }

    #[DataProvider('deliveryCases')]
    public function testFormEmailDelivery(int $reason, int $expectedCount): void
    {
        $email = $this->createEmail('Form response');
        $email->setCustomHtml('Thank you for submitting the form.');
        $lead = $this->createLead('Jane', 'Doe', 'jane@example.com');
        $dnc  = new DoNotContact();
        $dnc->setLead($lead);
        $dnc->setChannel('email');
        $dnc->setReason($reason);
        $dnc->setDateAdded(new \DateTime());
        $this->em->persist($dnc);
        $this->em->flush();

        [$formId, $alias] = $this->createForm([
            'name'        => 'dnctest',
            'formType'    => 'standalone',
            'isPublished' => true,
            'fields'      => [
                [
                    'label'        => 'Email',
                    'type'         => 'email',
                    'alias'        => 'email',
                    'mappedObject' => 'contact',
                    'mappedField'  => 'email',
                ],
                ['label' => 'Submit', 'type' => 'button'],
            ],
            'actions' => [
                [
                    'name'       => 'Send email to contact',
                    'type'       => 'email.send.lead',
                    'properties' => ['email' => $email->getId()],
                ],
            ],
        ]);
        $this->submitForm($formId, $alias, ['mauticform[email]' => $lead->getEmail()]);

        $this->assertSame($expectedCount, $this->getService(StatRepository::class)->count([
            'email' => $email->getId(),
            'lead'  => $lead->getId(),
        ]));
    }
}
