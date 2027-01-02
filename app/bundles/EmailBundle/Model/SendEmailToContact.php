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

    private bool $shouldReturnErrors = false;

    public function __construct(
        private readonly MailHelper $mailer,
        private readonly StatHelper $statHelper,
        private readonly DoNotContact $dncModel,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * If true, an error while a batch is sent fails the contacts of that batch instead of being thrown.
     */
    public function setShouldReturnErrors(bool $shouldReturnErrors): void
    {
        $this->shouldReturnErrors = $shouldReturnErrors;
    }

    /**
     * @param bool $resetMailer
     */
    public function flush($resetMailer = true): static
    {
        // Flushes the batch in case of using API mailers
        if ($this->emailEntityId) {
            $this->mailer->setShouldReturnErrors($this->shouldReturnErrors);
            $this->mailer->flushQueue();
            if ($sendFailures = $this->mailer->getErrors()) {
                // Check to see if failed recipients were stored by the transport
                if (!empty($sendFailures['failures'])) {
                    $this->processSendFailures($sendFailures);
                }
            }
        }

        if ($resetMailer) {
            $this->mailer->reset(true);
        }

        return $this;
    }

    /**
     * Flush any remaining queued contacts, process spending stats, create DNC entries and reset this class.
     */
    public function finalFlush(): void
    {
        $this->flush();
        $this->cleanUp();
    }

    /**
     * Deletes the stats of the contacts who did not get the email and creates the DNC entries. Call it after the last flush().
     */
    public function cleanUp(): void
    {
        try {
            $this->statHelper->deletePending();
        } finally {
            $this->statHelper->reset();
            $this->processBadEmails();
        }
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
            $this->failContact(false, implode('; ', (array) $errors));
        }
    }

    /**
     * Fails all the contacts of an email that could not be prepared after an unexpected error.
     */
    public function failEmail(): void
    {
        $this->emailEntityErrors = [$this->translator->trans(MailHelper::UNEXPECTED_ERROR)];
        $this->emailEntityId     = null;
    }

    /**
     * Fails the contact after an unexpected error, so that the others still get the email.
     */
    public function failContactWithError(array $contact): void
    {
        $this->contact = $contact;
        $this->mailer->removeQueuedRecipients();

        try {
            $this->failContact(false, [$this->translator->trans(MailHelper::UNEXPECTED_ERROR)]);
        } catch (FailedToSendToContactException) {
        }
    }

    /**
     * Drops the contact whose message was being prepared and the contacts who wait in the batch. Their stats are marked for deletion, so that the next send does not skip them.
     *
     * @return int[] the IDs of the contacts who waited in the batch
     */
    public function discardBatch(array $contact): array
    {
        $this->markStatForDeletion($contact['email'], (int) $contact['id']);

        $discardedContactIds = [];
        foreach ($this->mailer->discardQueue() as $emailAddress => $contactIds) {
            foreach ($contactIds as $contactId) {
                $this->markStatForDeletion($emailAddress, $contactId);
                $discardedContactIds[] = $contactId;
            }
        }

        return $discardedContactIds;
    }

    /**
     * Reset everything.
     */
    public function reset(): void
    {
        $this->badEmails         = [];
        $this->errorMessages     = [];
        $this->failedContacts    = [];
        $this->emailEntityErrors = null;
        $this->emailEntityId     = null;
        $this->emailSentCounts   = [];
        $this->listId            = null;
        $this->statBatchCounter  = 0;
        $this->contact           = [];

        $this->shouldReturnErrors = false;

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

        $this->errorMessages[$this->contact['id']]  = $errorMessages;
        $this->failedContacts[$this->contact['id']] = $this->contact['email'];
        $this->markStatForDeletion($this->contact['email'], (int) $this->contact['id']);

        if ($hasBadEmail) {
            $this->badEmails[$this->contact['id']] = $this->contact['email'];
        }

        throw new FailedToSendToContactException($errorMessages);
    }

    protected function processSendFailures(array $sendFailures): void
    {
        $failedEmailAddresses = $sendFailures['failures'];
        unset($sendFailures['failures']);
        $error = implode('; ', array_map(
            fn (mixed $message): mixed => MailHelper::UNEXPECTED_ERROR === $message ? $this->translator->trans($message) : $message,
            $sendFailures
        ));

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
                $this->failedContacts[$stat->getLeadId()]  = $failedEmail;
                $this->errorMessages[$stat->getLeadId()]   = $error;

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

    /**
     * The stat is created before the contact joins the batch, so that a contact whose stat cannot be saved does not get the email.
     *
     * An error that stops the send deletes the stat at once, because the contact did not join the batch and nobody deletes it later.
     */
    protected function queueTokenizedEmail(): array
    {
        $this->mailer->dispatchSendEvent();
        $this->createContactStatEntry($this->contact['email']);

        try {
            return $this->mailer->queue(false, MailHelper::QUEUE_RETURN_ERRORS);
        } catch (\Throwable $error) {
            if (!$this->shouldReturnErrors) {
                $this->markStatForDeletion($this->contact['email'], (int) $this->contact['id']);
                $this->statHelper->deletePending();
            }

            throw $error;
        }
    }

    /**
     * Marks the contact's stat for deletion and takes the contact out of the sent count.
     */
    private function markStatForDeletion(string $emailAddress, int $contactId): void
    {
        try {
            $stat = $this->statHelper->getStat($emailAddress, $contactId);
            $this->downEmailSentCount($stat->getEmailId());
            $this->statHelper->markForDeletion($stat);
        } catch (StatNotFoundException) {
        }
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
