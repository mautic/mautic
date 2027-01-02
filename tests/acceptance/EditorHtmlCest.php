<?php

declare(strict_types=1);

final class EditorHtmlCest
{
    private const DESCRIPTION_EDITOR = '#leadlist_description + .ck-editor';
    private const EMAIL_BODY_EDITOR   = '#lead_quickemail_body + .ck-editor';
    private const EMAIL_BODY_CONTENT  = self::EMAIL_BODY_EDITOR.' .ck-editor__editable';
    private const EMAIL_MODAL         = '#MauticSharedModal';
    private const EMAIL_SOURCE_BUTTON = self::EMAIL_BODY_EDITOR.' .ck-source-editing-button:not(.ck-disabled)';
    private const EMAIL_SOURCE_TEXT   = self::EMAIL_BODY_EDITOR.' .ck-source-editing-area textarea';
    private const STYLE_BLOCK         = '<style>.notice { color: #123456; }</style>';
    private const TEMPLATE_BODY       = '<table width="600"><tr><td class="notice"><p>Template text</p></td></tr></table>';
    private const TEMPLATE_HTML       = '<!DOCTYPE html><html><head>'.self::STYLE_BLOCK.'</head><body>'.self::TEMPLATE_BODY.'</body></html>';

    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function uneditedTemplateIsSentAsStored(AcceptanceTester $I): void
    {
        $subject = 'Unedited template';
        $this->pickTemplateOnContactPage($I, $subject);
        $I->waitForJS("return ckEditors.get(document.querySelector('#lead_quickemail_body')).plugins.get('Autosave').state === 'synchronized';", AcceptanceTester::TIMEOUT);

        $sentHtml = $this->sendEmail($I, $subject);

        $I->assertStringContainsString('<!DOCTYPE html>', $sentHtml);
        $I->assertStringContainsString(self::STYLE_BLOCK, $sentHtml);
        $I->assertStringContainsString(self::TEMPLATE_BODY, $sentHtml);
    }

    public function textTypedInTemplateIsSent(AcceptanceTester $I): void
    {
        $subject = 'Template with typed text';
        $this->pickTemplateOnContactPage($I, $subject);
        $I->click(self::EMAIL_BODY_CONTENT.' td');
        $I->type('Typed text ');

        $I->assertStringContainsString('Typed text', $this->sendEmail($I, $subject));
    }

    public function templateEditedInSourceModeIsSent(AcceptanceTester $I): void
    {
        $subject = 'Template edited in source mode';
        $this->pickTemplateOnContactPage($I, $subject);
        $this->editInSourceMode($I, '<p>Source text</p>');

        $sentHtml = $this->sendEmail($I, $subject);

        $I->assertStringContainsString('<p>Source text</p>', $sentHtml);
        $I->assertStringNotContainsString('Template text', $sentHtml);
    }

    public function openSourceEditIsSentAfterAnotherTemplateIsPicked(AcceptanceTester $I): void
    {
        $subject      = 'Template picked second';
        $otherEmailId = $this->createTemplate($I, $subject);
        $this->pickTemplateOnContactPage($I, 'Template picked first');
        $this->editInSourceMode($I, '<p>Source text</p>');
        $this->pickTemplate($I, $otherEmailId, $subject);

        $I->seeInField(self::EMAIL_SOURCE_TEXT, '<p>Source text</p>');
        $sentHtml = $this->sendEmail($I, $subject);

        $I->assertStringContainsString('<p>Source text</p>', $sentHtml);
        $I->assertStringNotContainsString('Template text', $sentHtml);
    }

    public function sourceEditWithTheSameBodyIsSentWithoutTheTemplateStyles(AcceptanceTester $I): void
    {
        $subject = 'Template with its body typed in source mode';
        $this->pickTemplateOnContactPage($I, $subject);
        $this->editInSourceMode($I, self::TEMPLATE_BODY);

        $sentHtml = $this->sendEmail($I, $subject);

        $I->assertStringContainsString('Template text', $sentHtml);
        $I->assertStringNotContainsString(self::STYLE_BLOCK, $sentHtml);
    }

    public function openSourceEditWithTheSameBodyIsSentWithoutTheStylesOfAnotherTemplate(AcceptanceTester $I): void
    {
        $subject      = 'Template with the same body picked second';
        $otherEmailId = $this->createTemplate($I, $subject);
        $this->pickTemplateOnContactPage($I, 'Template with the same body picked first');
        $this->editInSourceMode($I, self::TEMPLATE_BODY);
        $this->pickTemplate($I, $otherEmailId, $subject);

        $sentHtml = $this->sendEmail($I, $subject);

        $I->assertStringContainsString('Template text', $sentHtml);
        $I->assertStringNotContainsString(self::STYLE_BLOCK, $sentHtml);
    }

    public function templatePickedAfterASourceEditIsSentAsStored(AcceptanceTester $I): void
    {
        $subject      = 'Template picked after a source edit';
        $otherEmailId = $this->createTemplate($I, $subject);
        $this->pickTemplateOnContactPage($I, 'Template edited before');
        $this->editInSourceMode($I, self::TEMPLATE_BODY);
        $I->click(self::EMAIL_SOURCE_BUTTON);
        $I->waitForElementNotVisible(self::EMAIL_SOURCE_TEXT, AcceptanceTester::TIMEOUT);
        $this->pickTemplate($I, $otherEmailId, $subject);

        $I->assertStringContainsString(self::STYLE_BLOCK, $this->sendEmail($I, $subject));
    }

    public function uneditedDescriptionIsSavedAsStored(AcceptanceTester $I): void
    {
        $description = '<div class="notice"><table><tr><td>Stored text</td></tr></table></div>';
        $segmentId   = $I->haveInDatabase('test_lead_lists', [
            'is_published'         => 1,
            'name'                 => 'Segment with a table',
            'public_name'          => 'Segment with a table',
            'alias'                => 'segment-with-a-table',
            'description'          => $description,
            'filters'              => 'a:0:{}',
            'is_global'            => 1,
            'is_preference_center' => 0,
        ]);

        $I->amOnPage("/s/segments/edit/{$segmentId}");
        $I->waitForElementVisible(self::DESCRIPTION_EDITOR, AcceptanceTester::TIMEOUT);
        $I->fillField('#leadlist_name', 'Renamed segment');
        $I->click('#leadlist_buttons_save_toolbar');
        $I->ensureNotificationAppears('Renamed segment');

        $I->seeInDatabase('test_lead_lists', ['id' => $segmentId, 'name' => 'Renamed segment', 'description' => $description]);
    }

    private function pickTemplateOnContactPage(AcceptanceTester $I, string $subject): void
    {
        $emailId   = $this->createTemplate($I, $subject);
        $contactId = $I->haveInDatabase('test_leads', [
            'is_published'    => 1,
            'points'          => 0,
            'email'           => 'editor-html@example.com',
            'date_identified' => '2026-01-01 00:00:00',
        ]);

        $I->amOnPage("/s/contacts/view/{$contactId}");
        $sendEmailButton = "a[href='/s/contacts/email/{$contactId}']";
        $I->waitForElementClickable($sendEmailButton, AcceptanceTester::TIMEOUT);
        $I->click($sendEmailButton);
        $I->waitForElementVisible(self::EMAIL_BODY_EDITOR, AcceptanceTester::TIMEOUT);

        $this->pickTemplate($I, $emailId, $subject);
    }

    private function createTemplate(AcceptanceTester $I, string $subject): int
    {
        return $I->haveInDatabase('test_emails', [
            'is_published'       => 1,
            'name'               => $subject,
            'subject'            => $subject,
            'email_type'         => 'template',
            'template'           => 'mautic_code_mode',
            'custom_html'        => self::TEMPLATE_HTML,
            'lang'               => 'en',
            'headers'            => '[]',
            'read_count'         => 0,
            'sent_count'         => 0,
            'variant_read_count' => 0,
            'variant_sent_count' => 0,
            'revision'           => 1,
        ]);
    }

    private function pickTemplate(AcceptanceTester $I, int $emailId, string $subject): void
    {
        $I->executeJS("mQuery('#lead_quickemail_templates').val(arguments[0]).trigger('change');", [$emailId]);
        $I->waitForJS("return document.querySelector('#lead_quickemail_subject').value === '{$subject}';", AcceptanceTester::TIMEOUT);
    }

    private function editInSourceMode(AcceptanceTester $I, string $html): void
    {
        $I->waitForElementClickable(self::EMAIL_SOURCE_BUTTON, AcceptanceTester::TIMEOUT);
        $I->click(self::EMAIL_SOURCE_BUTTON);
        $I->waitForElementVisible(self::EMAIL_SOURCE_TEXT, AcceptanceTester::TIMEOUT);
        $I->fillField(self::EMAIL_SOURCE_TEXT, $html);
    }

    private function sendEmail(AcceptanceTester $I, string $subject): string
    {
        $I->click(self::EMAIL_MODAL.' .btn-primary.btn-copy');
        $I->waitForElementNotVisible(self::EMAIL_MODAL, AcceptanceTester::TIMEOUT);

        return $I->grabFromDatabase('test_email_copies', 'body', ['subject' => $subject]);
    }
}
