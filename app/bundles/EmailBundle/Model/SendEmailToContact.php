<?php

namespace Mautic\EmailBundle\Model;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Exception\FailedToSendToContactException;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Mailer\Exception\BatchQueueMaxException;
use Mautic\EmailBundle\Stat\Exception\StatNotFoundException;
use Mautic\EmailBundle\Stat\Reference;
use Mautic\EmailBundle\Stat\StatHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use Symfony\Contracts\Translation\TranslatorInterface;

class SendEmailToContact
{
    private array $failedContacts = [];

    /**
     * @var array<int, string>
     */
    private array $pendingContacts = [];

    private array $errorMessages = [];

    private array $badEmails = [];

    private array $emailSentCounts = [];

    /**
     * @var array|null
     */
    private $emailEntityErrors;

    /**
     * @var int|null
     */
    private $emailEntityId;

    private ?int $listId = null;

    private int $statBatchCounter = 0;

    private array $contact = [];

    private bool $isEmailQueueUnavailable = false;

    public function __construct(
        private readonly MailHelper $mailer,
        private readonly StatHelper $statHelper,
        private readonly DoNotContact $dncModel,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param bool $resetMailer
     */
    public function flush($resetMailer = true): static
    {
        // Flushes the batch in case of using API mailers
        if ($this->emailEntityId) {
            $this->mailer->flushQueue();
            if ($sendFailures = $this->mailer->getErrors()) {
                // Check to see if failed recipients were stored by the transport
                if (!empty($sendFailures['failures'])) {
                    $this->processSendFailures($sendFailures);
                }
            }
        }

        $this->isEmailQueueUnavailable = $this->isEmailQueueUnavailable();

        if ($resetMailer) {
            $this->mailer->reset(true);
        }

        return $this;
    }

    /**
     * Tells whether the message queue did not take an email since the last reset. No other contact is tried after that.
     */
    public function isEmailQueueUnavailable(): bool
    {
        return $this->isEmailQueueUnavailable || $this->mailer->isEmailQueueUnavailable();
    }

    /**
     * Flush any remaining queued contacts, process spending stats, create DNC entries and reset this class.
     */
    public function finalFlush(): void
    {
        $this->flush();
        $this->statHelper->deletePending();
        $this->statHelper->reset();

        $this->processBadEmails();
    }

    /**
     * Use an Email entity to populate content, from, etc.
     *
     * @param array $channel ['channelName', 'channelId']
     */
    public function setEmail(
        Email $email,
        array $channel = [],
        array $customHeaders = [],
        array $assetAttachments = [],
    ): self {
        // Flush anything that's pending from a previous email
        $this->flush();

        // Enable the queue if applicable to the transport
        $this->mailer->enableQueue();
        $this->mailer->failRecipientsOnQueueError();

        if ($this->mailer->setEmail($email, true, $assetAttachments)) {
            $this->mailer->setSource($channel);
            $this->mailer->setCustomHeaders($customHeaders);

            // Note that the entity is set so that addContact does not generate errors
            $this->emailEntityId = $email->getId();
        } else {
            // Fail all the contacts in this batch
            $this->emailEntityErrors = $this->mailer->getErrors();
            $this->emailEntityId     = null;
        }

        return $this;
    }

    /**
     * @param int|null $id
     */
    public function setListId($id): static
    {
        $this->listId = empty($id) ? null : (int) $id;

        return $this;
    }

    /**
     * @throws FailedToSendToContactException
     */
    public function setContact(array $contact, array $tokens = []): static
    {
        $this->contact = $contact;

        if (!$this->emailEntityId) {
            // There was an error configuring the email so auto fail
            $this->failContact(false, $this->emailEntityErrors);
        }

        $this->failContactIfEmailQueueIsUnavailable();

        $this->mailer->setTokens($tokens);
        $this->mailer->setLead($contact);
        $this->mailer->setIdHash(); // auto generates

        try {
            if (!$this->mailer->addTo($contact['email'], $contact['firstname'].' '.$contact['lastname'])) {
                $this->failContact();
            }
        } catch (BatchQueueMaxException) {
            // Queue full so flush then try again
            $this->flush(false);
            $this->failContactIfEmailQueueIsUnavailable();

            if (!$this->mailer->addTo($contact['email'], $contact['firstname'].' '.$contact['lastname'])) {
                $this->failContact();
            }
        }

        return $this;
    }

    /**
     * @throws FailedToSendToContactException
     */
    public function send(): void
    {
        if ($this->mailer->inTokenizationMode()) {
            [$success, $errors] = $this->queueTokenizedEmail();
        } else {
            [$success, $errors] = $this->sendStandardEmail();
        }

        // queue or send the message
        if (!$success) {
            unset($errors['failures']);
            $this->failContact(false, $this->getErrorMessage((array) $errors));
        }
    }

    /**
     * Reset everything.
     */
    public function reset(): void
    {
        $this->badEmails         = [];
        $this->errorMessages     = [];
        $this->failedContacts    = [];
        $this->pendingContacts   = [];
        $this->emailEntityErrors = null;
        $this->emailEntityId     = null;
        $this->emailSentCounts   = [];
        $this->listId            = null;
        $this->statBatchCounter  = 0;
        $this->contact           = [];

        $this->isEmailQueueUnavailable = false;

        $this->mailer->reset();
    }

    public function getSentCounts(): array
    {
        return $this->emailSentCounts;
    }

    public function getErrors(): array
    {
        return $this->errorMessages;
    }

    public function getFailedContacts(): array
    {
        return $this->failedContacts;
    }

    /**
     * Gets the failed contacts who are still pending, because the message queue was unavailable.
     *
     * @return array<int, string> the email addresses by contact ID
     */
    public function getPendingContacts(): array
    {
        return $this->pendingContacts;
    }

    /**
     * @param bool  $hasBadEmail
     * @param array $errorMessages
     *
     * @throws FailedToSendToContactException
     */
    protected function failContact($hasBadEmail = true, $errorMessages = null)
    {
        if (null === $errorMessages) {
            // Clear the errors so it doesn't stop the next send
            $errorMessages = implode('; ', (array) $this->mailer->getErrors());
        } elseif (is_array($errorMessages)) {
            $errorMessages = implode('; ', $errorMessages);
        }

        $this->addFailedContact((int) $this->contact['id'], $this->contact['email'], $errorMessages);

        try {
            $stat = $this->statHelper->getStat($this->contact['email'], (int) $this->contact['id']);
            $this->downEmailSentCount($stat->getEmailId());
            $this->statHelper->markForDeletion($stat);
        } catch (StatNotFoundException) {
        }

        if ($hasBadEmail) {
            $this->badEmails[$this->contact['id']] = $this->contact['email'];
        }

        throw new FailedToSendToContactException($errorMessages);
    }

    /**
     * Fails the contact without a try.
     *
     * @throws FailedToSendToContactException
     */
    private function failContactIfEmailQueueIsUnavailable(): void
    {
        if ($this->isEmailQueueUnavailable()) {
            $this->failContact(false, [$this->getErrorMessage([])]);
        }
    }

    /**
     * Records the failure. A contact who fails while the message queue is unavailable is still pending.
     */
    private function addFailedContact(int $contactId, string $emailAddress, string $errorMessage): void
    {
        $this->failedContacts[$contactId] = $emailAddress;
        $this->errorMessages[$contactId]  = $errorMessage;

        if ($this->isEmailQueueUnavailable()) {
            $this->pendingContacts[$contactId] = $emailAddress;
        }
    }

    /**
     * Gets one message from the errors of the mailer. The details of an unavailable queue are only in the log.
     *
     * @param string[] $mailerErrors
     */
    private function getErrorMessage(array $mailerErrors): string
    {
        if ($this->isEmailQueueUnavailable()) {
            return $this->translator->trans('mautic.email.queue.unavailable');
        }

        return implode('; ', $mailerErrors);
    }

    protected function processSendFailures(array $sendFailures): void
    {
        $failedEmailAddresses = $sendFailures['failures'];
        unset($sendFailures['failures']);
        $error = $this->getErrorMessage($sendFailures);

        $failedContactIds = $this->mailer->getFailedContactIds();

        // Delete the stat
        foreach (array_unique($failedEmailAddresses) as $failedEmail) {
            foreach ($failedContactIds[$failedEmail] ?? [null] as $contactId) {
                try {
                    /** @var Reference $stat */
                    $stat = $this->statHelper->getStat($failedEmail, $contactId);
                } catch (StatNotFoundException) {
                    continue;
                }

                // Add lead ID to list of failures
                $this->addFailedContact((int) $stat->getLeadId(), $failedEmail, $error);

                $this->statHelper->markForDeletion($stat);

                // Down sent counts
                $this->downEmailSentCount($stat->getEmailId());
            }
        }
    }

    /**
     * Add DNC entries for bad emails to get them out of the queue permanently.
     */
    protected function processBadEmails(): void
    {
        // Update bad emails as bounces
        if (count($this->badEmails)) {
            foreach ($this->badEmails as $contactId => $contactEmail) {
                $this->dncModel->addDncForContact(
                    $contactId,
                    ['email' => $this->emailEntityId],
                    DNC::BOUNCED,
                    $this->translator->trans('mautic.email.bounce.reason.bad_email'),
                    true,
                    false
                );
            }
        }
    }

    protected function createContactStatEntry($email): void
    {
        ++$this->statBatchCounter;

        $stat = $this->mailer->createEmailStat(false, null, $this->listId);

        // Store it in the statEntities array so that the stat can be deleted if the transport fails the
        // send for whatever reason after flushing the queue
        $this->statHelper->storeStat($stat, $email);

        $this->upEmailSentCount($stat->getEmail()->getId());
    }

    /**
     * Up sent counter for the given email ID.
     */
    protected function upEmailSentCount($emailId): void
    {
        // Up sent counts
        if (!isset($this->emailSentCounts[$emailId])) {
            $this->emailSentCounts[$emailId] = 0;
        }

        ++$this->emailSentCounts[$emailId];
    }

    /**
     * Down sent counter for the given email ID.
     */
    protected function downEmailSentCount($emailId): void
    {
        --$this->emailSentCounts[$emailId];
    }

    protected function queueTokenizedEmail(): array
    {
        [$queued, $queueErrors] = $this->mailer->queue(true, MailHelper::QUEUE_RETURN_ERRORS);

        if ($queued) {
            // Create stat first to ensure it is available for emails sent immediately
            $this->createContactStatEntry($this->contact['email']);
        }

        return [$queued, $queueErrors];
    }

    /**
     * @return array
     */
    protected function sendStandardEmail()
    {
        // Dispatch the event to generate the tokens
        $this->mailer->dispatchSendEvent();

        // Create the stat to ensure it is available for emails sent
        $this->createContactStatEntry($this->contact['email']);

        // Now send but don't redispatch the event
        return $this->mailer->queue(false, MailHelper::QUEUE_RETURN_ERRORS);
    }
}
