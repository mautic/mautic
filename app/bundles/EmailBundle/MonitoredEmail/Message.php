<?php

namespace Mautic\EmailBundle\MonitoredEmail;

/**
 * @phpstan-import-type ImapAddress from Mailbox
 */
final class Message
{
    public ?int $id = null;

    public ?string $date = null;

    public ?string $subject = null;

    public ?string $fromName = null;

    public ?string $fromAddress = null;

    /**
     * @var array<string, string|null>
     */
    public array $to = [];

    public ?string $toString = null;

    /**
     * @var array<string, string|null>
     */
    public array $cc = [];

    /**
     * @var array<string, string|null>
     */
    public array $replyTo = [];

    public string|false $inReplyTo = false;

    /**
     * @var list<ImapAddress>|false
     */
    public array|false $returnPath = false;

    /**
     * @var list<string>
     */
    public array $references = [];

    public string $textPlain = '';

    public ?string $textHtml = null;

    public string $dsnReport  = '';

    public string $dsnMessage = '';

    public ?string $fblReport = null;

    public ?string $fblMessage = null;

    /**
     * @var array<string, string>
     */
    public array $xHeaders = [];

    /**
     * @var Attachment[]
     */
    private array $attachments = [];

    public function addAttachment(Attachment $attachment): void
    {
        $this->attachments[$attachment->id] = $attachment;
    }

    /**
     * @return Attachment[]
     */
    public function getAttachments(): array
    {
        return $this->attachments;
    }

    /**
     * Get array of internal HTML links placeholders.
     *
     * @return array attachmentId => link placeholder
     */
    public function getInternalLinksPlaceholders(): array
    {
        return preg_match_all('/=["\'](ci?d:([\w\.%*@-]+))["\']/i', $this->textHtml, $matches) ? array_combine($matches[2], $matches[1]) : [];
    }

    /**
     * @return mixed
     */
    public function replaceInternalLinks($baseUri)
    {
        $baseUri     = rtrim($baseUri, '\\/').'/';
        $fetchedHtml = $this->textHtml;
        foreach ($this->getInternalLinksPlaceholders() as $attachmentId => $placeholder) {
            if (isset($this->attachments[$attachmentId])) {
                $fetchedHtml = str_replace($placeholder, $baseUri.basename($this->attachments[$attachmentId]->filePath), $fetchedHtml);
            }
        }

        return $fetchedHtml;
    }
}
