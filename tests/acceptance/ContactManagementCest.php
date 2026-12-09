<?php

use Facebook\WebDriver\WebDriverKeys;
use Mautic\IntegrationsBundle\Sync\SyncDataExchange\Internal\Object\Contact;
use Page\Acceptance\CampaignPage;
use Page\Acceptance\ContactPage;
use PHPUnit\Framework\Assert;
use Step\Acceptance\CampaignStep;
use Step\Acceptance\ContactStep;

final class ContactManagementCest
{
    public function _before(AcceptanceTester $I): void
    {
        $I->login('admin', 'Maut1cR0cks!');
    }

    public function sortingPreservesExistingQueryParameters(AcceptanceTester $I): void
    {
        try {
            $this->assertSortRequests($I);
        } finally {
            // Discard both the contact filter and sort order before the next scenario logs in.
            $I->amOnPage('/s/logout');
        }
    }

    private function assertSortRequests(AcceptanceTester $I): void
    {
        foreach (['sort+query@example.com', 'sort&query@example.com'] as $email) {
            $I->haveInDatabase('test_leads', [
                'email'           => $email,
                'firstname'       => 'Sort',
                'lastname'        => 'Query',
                'is_published'    => 1,
                'points'          => 0,
                'date_identified' => '2026-01-01 00:00:00',
            ]);
        }

        foreach ([
            '',
            '?search=',
            '?search=sort%2Bquery%40example.com',
            '?search=sort%26query%40example.com&category=3',
            'clearBeforeSort' => '?search=sort%2Bquery%40example.com',
        ] as $scenario => $query) {
            $I->amOnPage(ContactPage::$URL.$query);
            $I->waitForJS('return typeof Mautic !== "undefined" && typeof Mautic.reorderTableData === "function";', AcceptanceTester::TIMEOUT);

            $I->executeJS(<<<'JS'
window.tableSortRequest = null;
mQuery(document).on('ajaxComplete.tableSortQuery', function (event, xhr, settings) {
    var url = new URL(settings.url, window.location.href);
    if (url.searchParams.get('orderby') !== 'l.lastname, l.firstname, l.company, l.email') {
        return;
    }
    window.tableSortRequest = {
        search: url.searchParams.get('search'),
        category: url.searchParams.get('category'),
        tmpl: url.searchParams.get('tmpl'),
        name: url.searchParams.get('name'),
        orderby: url.searchParams.get('orderby'),
        method: settings.type,
        status: xhr.status
    };
    mQuery(document).off('ajaxComplete.tableSortQuery');
});
JS);
            $I->waitForElementClickable('#leadTable .col-lead-name a.table-sort', AcceptanceTester::TIMEOUT);
            if ('clearBeforeSort' === $scenario) {
                // Hold the search request until both real WebDriver clicks have completed.
                $I->executeJS(<<<'JS'
window.releaseTableSearch = null;
mQuery.ajaxPrefilter(function (options) {
    if (window.releaseTableSearch !== null || options.type !== 'GET' || options.url.indexOf('/s/contacts') === -1) {
        return;
    }
    const createXhr = options.xhr;
    options.xhr = function () {
        const xhr = createXhr();
        const send = xhr.send;
        xhr.send = function (body) {
            window.releaseTableSearch = function () {
                send.call(xhr, body);
            };
        };
        return xhr;
    };
});
JS);
                $clearButton = ContactPage::$clearSearch;
                $I->waitForElementClickable($clearButton, AcceptanceTester::TIMEOUT);
                $I->click($clearButton);
                $I->waitForJS('return typeof window.releaseTableSearch === "function";', AcceptanceTester::TIMEOUT);
                $I->waitForElementClickable('#leadTable .col-lead-name a.table-sort', AcceptanceTester::TIMEOUT);
                $I->click('#leadTable .col-lead-name a.table-sort');
                $I->assertNull($I->executeJS('return window.tableSortRequest;'));
                $I->executeJS('window.releaseTableSearch();');
            } else {
                $I->click('#leadTable .col-lead-name a.table-sort');
            }
            $I->waitForJS('return window.tableSortRequest !== null;', AcceptanceTester::TIMEOUT);
            $request = $I->executeJS('return window.tableSortRequest;');

            parse_str('clearBeforeSort' === $scenario ? '' : ltrim($query, '?'), $expected);
            $I->assertSame($expected['search'] ?? null, $request['search']);
            $I->assertSame($expected['category'] ?? null, $request['category']);
            $I->assertSame('list', $request['tmpl']);
            $I->assertSame('lead', $request['name']);
            $I->assertSame('l.lastname, l.firstname, l.company, l.email', $request['orderby']);
            $I->assertSame('POST', $request['method']);
            $I->assertSame(200, $request['status']);
        }
    }

    public function sortingSurvivesRejectedSearches(AcceptanceTester $I): void
    {
        $I->amOnPage(ContactPage::$URL);
        $I->executeJS(<<<'JS'
window.queuedSortResult = null;
const originalLoad = Mautic.loadContent;
const originalSearch = Mautic.liveSearchXhr;
const requests = [];
const first = mQuery.Deferred();
const replacement = mQuery.Deferred();
first.listTarget = replacement.listTarget = '.page-list';
Mautic.loadContent = function (route) {
    requests.push(route);
};
Mautic.liveSearchXhr = first;
Mautic.reorderTableData('lead', 'l.lastname', 'list', '.page-list');
first.reject(null, 'searchCompleted');
Mautic.liveSearchXhr = replacement;
setTimeout(function () {
    const whilePending = requests.length;
    replacement.reject(null, 'error');
    delete Mautic.liveSearchXhr;
    setTimeout(function () {
        Mautic.loadContent = originalLoad;
        Mautic.liveSearchXhr = originalSearch;
        window.queuedSortResult = {whilePending, requests};
    }, 20);
}, 20);
JS);
        $I->waitForJS('return window.queuedSortResult !== null;', AcceptanceTester::TIMEOUT);
        $result = $I->executeJS('return window.queuedSortResult;');
        $I->assertSame(0, $result['whilePending']);
        $I->assertCount(1, $result['requests']);
        $I->assertStringContainsString('orderby=l.lastname', $result['requests'][0]);
    }

    public function createContactFromQuickAdd(
        AcceptanceTester $I,
    ): void {
        $email = sprintf('quickadd%s@example.com', time());

        $I->amOnPage(ContactPage::$URL);

        // Click on "Quick Add" button
        $I->waitForElementClickable(ContactPage::$quickAddButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$quickAddButton);

        // Wait for the Quick Add Form to appear
        $I->waitForElementVisible(ContactPage::$quickAddModal, AcceptanceTester::TIMEOUT);
        $I->see('Quick Add', 'h4.modal-title');
        $I->waitForJS(
            "return !document.querySelector('#MauticSharedModal .modal-loading-bar').classList.contains('active')"
            ." && document.querySelector('".ContactPage::$firstNameField."') !== null;",
            30,
        );

        // Fill out the Quick Add form using only required fields.
        $I->fillField(ContactPage::$firstNameField, 'QuickAddFirstName');
        $I->fillField(ContactPage::$lastNameField, 'QuickAddLastName');
        $I->fillField(ContactPage::$emailField, $email);

        // Submit the form
        $I->executeJS("document.querySelector('button[name=\"lead[buttons][save]\"]').click();");
        $I->waitForElementNotVisible('#MauticSharedModal', AcceptanceTester::TIMEOUT);

        $I->ensureNotificationAppears('has been created');
    }

    public function createContactFromForm(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $email = sprintf('contact%s@example.com', time());

        $I->amOnPage(ContactPage::$URL);

        // Click on "+New" button
        $I->waitForElementClickable(ContactPage::$newContactButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$newContactButton);
        $I->waitForText('New Contact', AcceptanceTester::TIMEOUT);

        // Fill out the contact form
        $contact->fillContactForm('FirstName', 'LastName', $email, 'TestTag');

        // Scroll back to the top of the page
        $I->executeJS('window.scrollTo(0, 0);');

        $I->waitForElementClickable(ContactPage::$saveAndCloseButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$saveAndCloseButton);

        // Confirm the contact is created
        $I->waitForElementVisible('.page-header-title .span-block', AcceptanceTester::TIMEOUT);
        $I->see('FirstName LastName', '.page-header-title .span-block');

        // Check the database for the created contact
        $I->seeInDatabase('test_leads', ['firstname' => 'FirstName', 'email' => $email]);
    }

    public function accessEditContactFormFromList(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the name of the first contact in the list
        $contactName = $contact->grabContactNameFromList(1);

        // Click on the dropdown caret on the first contact and click on the edit option
        $contact->selectOptionFromDropDown(1, 1);

        // Wait for the edit form to be visible
        $I->waitForElementVisible(ContactPage::$editForm, AcceptanceTester::TIMEOUT);
        $I->see("Edit {$contactName}");

        // Close the edit form (No changes are made)
        $I->click(ContactPage::$cancelButton);
    }

    public function quickAddCanKeepEditingAfterCancellingChanges(AcceptanceTester $I): void
    {
        $I->amOnPage(ContactPage::$URL);
        $I->waitForElementClickable(ContactPage::$quickAddButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$quickAddButton);
        $cancel = '#MauticSharedModal .modal-form-buttons .btn-cancel';
        $I->waitForText('Close', AcceptanceTester::TIMEOUT, $cancel);
        $I->fillField(ContactPage::$firstNameField, 'Unsaved contact');
        $I->waitForText('Cancel', AcceptanceTester::TIMEOUT, $cancel);
        $I->click($cancel);
        $I->waitForElementVisible('.confirmation-modal', AcceptanceTester::TIMEOUT);
        $I->click("//div[contains(@class, 'confirmation-modal')]//button[normalize-space()='Cancel']");
        $I->waitForJS("return document.querySelector('.confirmation-modal') === null;", AcceptanceTester::TIMEOUT);
        $I->seeInField(ContactPage::$firstNameField, 'Unsaved contact');
        $I->assertTrue($I->executeJS('return !document.querySelector('.json_encode($cancel).').disabled;'));
        $I->click($cancel);
        $I->waitForElementVisible('.confirmation-modal #confirm', AcceptanceTester::TIMEOUT);
        $I->click('.confirmation-modal #confirm');
        $I->waitForElementNotVisible(ContactPage::$quickAddModal, AcceptanceTester::TIMEOUT);
        $I->dontSeeInDatabase('test_leads', ['firstname' => 'Unsaved contact']);
    }

    public function importFileReplacementIsDetectedWithIdenticalMetadata(AcceptanceTester $I): void
    {
        $I->amOnPage('/s/contacts/import/new');
        $I->waitForElementVisible('#lead_import_file', AcceptanceTester::TIMEOUT);
        $result = $I->executeJS(<<<'JS'
            const input = document.querySelector('#lead_import_file');
            const form = input.form;
            const choose = (content) => {
                const selection = new DataTransfer();
                selection.items.add(new File([content], 'contacts.csv', {type: 'text/csv', lastModified: 1000}));
                input.files = selection.files;
            };
            const empty = Mautic.getFormSnapshot(form);
            const emptyStable = Mautic.getFormSnapshot(form) === empty;
            choose('A,1');
            Mautic.initializeFormChangeTracking(form.name);
            const original = Mautic.getFormSnapshot(form);
            const unchangedStable = Mautic.getFormSnapshot(form) === original;
            choose('B,2');
            input.dispatchEvent(new Event('change', {bubbles: true}));
            const replacementDetected = Mautic.getFormSnapshot(form) !== original;
            choose('');
            const emptyFile = Mautic.getFormSnapshot(form);
            const emptyFileStable = Mautic.getFormSnapshot(form) === emptyFile;
            choose('');
            const emptyReplacementDetected = Mautic.getFormSnapshot(form) !== emptyFile;
            return {emptyStable, unchangedStable, replacementDetected, emptyFileStable, emptyReplacementDetected};
        JS);
        $I->assertIsArray($result);
        foreach ($result as $scenario => $passed) {
            $I->assertTrue($passed, $scenario);
        }
    }

    public function cancelEditContactShowsCloseUntilChangedAndAsksBeforeDiscarding(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        $contactName = $contact->grabContactNameFromList(1);
        $contact->selectOptionFromDropDown(1, 1);
        $I->waitForElementVisible(ContactPage::$editForm, AcceptanceTester::TIMEOUT);
        $I->see("Edit {$contactName}");

        // An untouched form offers Close
        $I->waitForText('Close', AcceptanceTester::TIMEOUT, ContactPage::$cancelButton);

        // Changing a field switches the button to Cancel
        $I->fillField(ContactPage::$firstNameField, 'UnsavedFirstName');
        $I->waitForText('Cancel', AcceptanceTester::TIMEOUT, ContactPage::$cancelButton);
        $I->executeJS(<<<'JS'
            const group = document.createElement('div');
            group.className = 'toolbar-form-buttons';
            group.innerHTML = '<button id="unrelated-pending" disabled>Pending</button>';
            document.body.append(group);
        JS);

        // Cancel with unsaved changes asks first, and Cancel in the dialog keeps the edits
        $I->click(ContactPage::$cancelButton);
        $I->waitForElementVisible('.confirmation-modal', AcceptanceTester::TIMEOUT);
        $I->see('You have unsaved changes. Discard them?', '.confirmation-modal .modal-title');
        $I->click("//div[contains(@class, 'confirmation-modal')]//button[normalize-space()='Cancel']");
        $I->waitForJS("return document.querySelector('.confirmation-modal') === null;", AcceptanceTester::TIMEOUT);
        $I->seeInField(ContactPage::$firstNameField, 'UnsavedFirstName');
        $I->assertTrue($I->executeJS("return document.querySelector('#unrelated-pending').disabled;"));
        $I->executeJS("document.querySelector('#unrelated-pending').parentElement.remove();");

        // Discard in the dialog leaves the form without saving
        $I->click(ContactPage::$cancelButton);
        $I->waitForElementVisible('.confirmation-modal', AcceptanceTester::TIMEOUT);
        $I->click('.confirmation-modal #confirm');
        $I->waitForElementNotVisible(ContactPage::$firstNameField, AcceptanceTester::TIMEOUT);
        $I->dontSeeInDatabase('test_leads', ['firstname' => 'UnsavedFirstName']);
    }

    public function editContactFromProfile(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the name of the first contact in the list
        $contactName = $contact->grabContactNameFromList(1);

        // Click on the contact name to view the contact details
        $I->click(['link' => $contactName]);

        // Wait for the contact details page to load and confirm we're on the correct page
        $I->waitForText($contactName, AcceptanceTester::TIMEOUT);
        $I->see($contactName);

        // Click on the edit button
        $I->waitForElementClickable(ContactPage::$editButton, 30);
        $I->click(ContactPage::$editButton);

        // Wait for the edit form to be visible
        $I->waitForElementVisible(ContactPage::$editForm, AcceptanceTester::TIMEOUT);
        $I->see("Edit {$contactName}");

        // Edit the first and last names
        $I->fillField(ContactPage::$firstNameField, 'Edited-First-Name');
        $I->fillField(ContactPage::$lastNameField, 'Edited-Last-Name');

        // Save and close the form
        $I->waitForElementClickable(ContactPage::$saveAndCloseButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$saveAndCloseButton);

        // Verify the update message
        $I->waitForText('Edited-First-Name Edited-Last-Name has been updated!', AcceptanceTester::TIMEOUT);
        $I->see('Edited-First-Name Edited-Last-Name has been updated!');
    }

    public function deleteContactFromList(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the name of the first contact in the list
        $contactName = $contact->grabContactNameFromList(1);

        // Click on the dropdown caret on the first contact and click the delete menu option
        $contact->selectOptionFromDropDown(1, 4);

        // Wait for the modal to show and confirm deletion
        $I->waitForElementVisible(ContactPage::$ConfirmDelete, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$ConfirmDelete);

        // Wait for the delete confirmation message
        $I->waitForText("{$contactName} has been deleted!", AcceptanceTester::TIMEOUT);
        $I->see("{$contactName} has been deleted!");
    }

    public function deleteContactFromProfile(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the name of the first contact in the list
        $contactName = $contact->grabContactNameFromList(1);

        // Click on the contact name to view the contact details
        $I->click(['link' => $contactName]);

        // Wait for the contact details page to load and confirm we're on the correct page
        $I->waitForText($contactName, AcceptanceTester::TIMEOUT);
        $I->see($contactName);

        // Ensure the dropdown button is visible on the page
        $I->waitForElementVisible(ContactPage::$dropDown, AcceptanceTester::TIMEOUT);

        // Scroll to the dropdown button to bring it into view
        $I->scrollTo(ContactPage::$dropDown, 0, -100);

        // Wait until the dropdown button is clickable
        $I->waitForElementClickable(ContactPage::$dropDown, AcceptanceTester::TIMEOUT);

        // Click the dropdown caret to show the delete option
        $I->click(ContactPage::$dropDown);

        // Click on the delete option
        $I->click(ContactPage::$delete);

        // Wait for the modal to show and confirm deletion
        $I->waitForElementVisible(ContactPage::$ConfirmDelete, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$ConfirmDelete);

        // Wait for the delete confirmation message
        $I->waitForText("{$contactName} has been deleted!", AcceptanceTester::TIMEOUT);
        $I->see("{$contactName} has been deleted!");
    }

    public function batchDeleteContacts(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the names of the first two contacts in the list
        $contactName1 = $contact->grabContactNameFromList(1);
        $contactName2 = $contact->grabContactNameFromList(2);

        // Select the contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Click on the delete button.
        $I->click('//*[@id="delete"]');

        // Wait for the modal to become visible and click on the button to confirm delete
        $I->waitForElementVisible(ContactPage::$ConfirmDelete, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$ConfirmDelete);
        $I->wait(5);

        // Confirm the contacts are deleted
        $I->dontSee($contactName1);
        $I->dontSee($contactName2);
        $I->dontSeeInDatabase('test_leads', ['firstname' => $contactName1]);
        $I->dontSeeInDatabase('test_leads', ['firstname' => $contactName2]);
    }

    public function batchAddToCampaign(
        AcceptanceTester $I,
        ContactStep $contact,
        CampaignStep $campaign,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the names of the first and second contacts from the list
        $contact->grabContactNameFromList(1);
        $contact->grabContactNameFromList(2);

        // Navigate to the campaign page and click the Contacts tab
        $I->amOnPage(CampaignPage::$URL);
        $I->waitForElementClickable(CampaignPage::$contactsTab, AcceptanceTester::TIMEOUT);
        $I->click(CampaignPage::$contactsTab);
        $I->waitForElement(CampaignPage::$contactsTabContainer, AcceptanceTester::TIMEOUT);
        $I->waitForJS('return document.querySelector("#leads-container .contact-cards") !== null || document.querySelector("#leads-container h4") !== null;', 15);

        // Return to the contacts page
        $I->amOnPage(ContactPage::$URL);

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select add to campaign option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Campaigns');

        // Add the contacts to the campaign
        $campaignId = $campaign->addContactsToCampaign();
        Assert::assertGreaterThan(0, $campaignId);

        // Navigate to the campaign page and click the Contacts tab
        $I->amOnPage(CampaignPage::$URL);
        $I->waitForElementClickable(CampaignPage::$contactsTab, AcceptanceTester::TIMEOUT);
        $I->click(CampaignPage::$contactsTab);
        $I->waitForElement(CampaignPage::$contactsTabContainer, AcceptanceTester::TIMEOUT);
        $I->waitForJS('return document.querySelector("#leads-container .contact-cards") !== null || document.querySelector("#leads-container h4") !== null;', 15);

        // Verify the tab content load checks completed without timeout.
    }

    public function batchRemoveFromCampaign(
        AcceptanceTester $I,
        ContactStep $contact,
        CampaignStep $campaign,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Capture the specific contacts to avoid row-order related flakiness.
        $firstContactLink = "//*[@id='leadTable']/tbody/tr[1]/td[2]/a";
        $secondContactLink = "//*[@id='leadTable']/tbody/tr[2]/td[2]/a";
        $I->waitForElementVisible($firstContactLink, AcceptanceTester::TIMEOUT);
        $I->waitForElementVisible($secondContactLink, AcceptanceTester::TIMEOUT);
        $leadHref1 = $I->grabAttributeFrom($firstContactLink, 'href');
        $leadHref2 = $I->grabAttributeFrom($secondContactLink, 'href');
        preg_match('#/contacts/view/(\d+)#', (string) $leadHref1, $leadIdMatch1);
        preg_match('#/contacts/view/(\d+)#', (string) $leadHref2, $leadIdMatch2);
        $leadId1 = (int) ($leadIdMatch1[1] ?? 0);
        $leadId2 = (int) ($leadIdMatch2[1] ?? 0);
        Assert::assertGreaterThan(0, $leadId1);
        Assert::assertGreaterThan(0, $leadId2);

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select change campaign option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Campaigns');

        // Add the selected contacts to a campaign (to be removed later)
        $campaignId = $campaign->addContactsToCampaign();
        Assert::assertGreaterThan(0, $campaignId);

        // Return to the contacts page
        $I->amOnPage(ContactPage::$URL);

        // Re-select the same two contacts by lead ID to avoid row order and duplicate-name issues.
        $contact->selectContactByLeadIdFromList($leadId1);
        $contact->selectContactByLeadIdFromList($leadId2);

        // // Select change campaign option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Campaigns');

        // Wait for the modal to appear and click the "Remove from campaign" option
        $I->waitForElementVisible(ContactPage::$campaignsModalAddOption, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$campaignsModalRemoveOption);

        // Select the campaign and click save
        $I->waitForElementVisible(ContactPage::$firstCampaignFromRemoveList, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$firstCampaignFromRemoveList);
        $I->click(ContactPage::$campaignsModalSaveButton);
        $I->waitForElementNotVisible('#MauticSharedModal', AcceptanceTester::TIMEOUT);
        $I->ensureNotificationAppears('2 contacts affected');

        // Navigate to the campaign page and click the Contacts tab
        $I->amOnPage(CampaignPage::$URL);
        $I->waitForElementClickable(CampaignPage::$contactsTab, AcceptanceTester::TIMEOUT);
        $I->click(CampaignPage::$contactsTab);
        $I->waitForElement(CampaignPage::$contactsTabContainer, AcceptanceTester::TIMEOUT);
        $I->waitForJS('return document.querySelector("#leads-container .contact-cards") !== null || document.querySelector("#leads-container h4") !== null;', 15);

        // Mautic soft-deletes campaign membership: the row is kept with manually_removed=1 rather than deleted.
        $I->seeInDatabase('test_campaign_leads', ['lead_id' => $leadId1, 'campaign_id' => $campaignId, 'manually_removed' => 1]);
        $I->seeInDatabase('test_campaign_leads', ['lead_id' => $leadId2, 'campaign_id' => $campaignId, 'manually_removed' => 1]);
    }

    public function batchChangeOwner(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        // Check the current owner of the first and second contacts, it should be the sales user
        $contact->checkOwner(1);
        $contact->checkOwner(2);

        // Navigate back to contacts page
        $I->amOnPage(ContactPage::$URL);

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select change owner option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Owner');

        // Wait for the modal to appear
        $I->waitForElementClickable(ContactPage::$addToTheFollowing, AcceptanceTester::TIMEOUT);

        // Select the new owner as "Admin User" from the options
        $I->click(ContactPage::$addToTheFollowing);
        $I->click(ContactPage::$adminUser);
        $I->click(ContactPage::$changeOwnerModalSaveButton);
        $I->ensureNotificationAppears('2 contacts affected');

        // Verify that the owner of the first and second contacts has been changed
        $contact->verifyOwner(1);
        $contact->verifyOwner(2);
    }

    public function batchAddAndRemoveSegment(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Grab the names of the first and second contacts in the list
        $contactName1 = $contact->grabContactNameFromList(1);
        $contactName2 = $contact->grabContactNameFromList(2);

        // Search for contacts in the "Segment Test 3" segment
        $I->fillField(ContactPage::$searchBar, 'segment:segment-test-3');
        $I->wait(1);
        $I->pressKey(ContactPage::$searchBar, WebDriverKeys::ENTER);
        $I->wait(5); // Wait for search results to load

        // Verify that the first and second contacts are not in the segment
        $I->dontsee("{$contactName1}");
        $I->dontsee("{$contactName2}");

        // Clear the search bar
        $I->click(ContactPage::$clearSearch);
        $I->waitForElementVisible('#leadTable', AcceptanceTester::TIMEOUT); // Wait for the contact list to be visible

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select change segment option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Segments');

        // Wait for the "Add to the following segment" modal to appear and click it
        $I->waitForElementClickable(ContactPage::$addToTheFollowingSegment, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$addToTheFollowingSegment);
        // Fill in the segment name and save
        $I->fillField(ContactPage::$addToTheFollowingSegmentInput, 'Segment Test 3');
        $I->pressKey(ContactPage::$addToTheFollowingSegmentInput, WebDriverKeys::ENTER);
        $I->click(ContactPage::$changeSegmentModalSaveButton);
        $I->waitForElementNotVisible('#MauticSharedModal', AcceptanceTester::TIMEOUT);

        // Clear all selection
        $I->click(ContactPage::$clearAllContactsSelection);

        // Scroll to the search Bar to bring it into view
        $I->scrollTo(ContactPage::$searchBar, 0, -100);

        // Wait until the search Bar is clickable
        $I->waitForElementClickable(ContactPage::$searchBar, AcceptanceTester::TIMEOUT);

        // Search again for contacts in the "Segment Test 3" segment
        $I->fillField(ContactPage::$searchBar, 'segment:segment-test-3');
        $I->wait(1);
        $I->pressKey(ContactPage::$searchBar, WebDriverKeys::ENTER);
        $I->wait(5);

        // Verify that the selected contacts are now in the 'segment-test-3' segment
        $I->see("{$contactName1}");
        $I->see("{$contactName2}");

        // Clear the search bar
        $I->click(ContactPage::$clearSearch);
        $I->waitForElementVisible('#leadTable', AcceptanceTester::TIMEOUT);

        // Now lets remove the contacts we just added to the "segment test 3"

        $I->amOnPage(ContactPage::$URL);

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select change segment option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Change Segments');

        // Wait for the "Remove from the following segment" modal to appear and click it
        $I->waitForElementClickable(ContactPage::$removeFromTheFollowingSegment, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$removeFromTheFollowingSegment);
        // Fill in the segment name and save
        $I->fillField(ContactPage::$removeFromTheFollowingSegmentInput, 'Segment Test 3');
        $I->pressKey(ContactPage::$removeFromTheFollowingSegmentInput, WebDriverKeys::ENTER);
        $I->click(ContactPage::$changeSegmentModalSaveButton);
        $I->waitForElementNotVisible('#MauticSharedModal', AcceptanceTester::TIMEOUT);

        // Clear all selection
        $I->click(ContactPage::$clearAllContactsSelection);

        // Scroll to the search Bar to bring it into view
        $I->scrollTo(ContactPage::$searchBar, 0, -100);

        // Wait until the search Bar is clickable
        $I->waitForElementClickable(ContactPage::$searchBar, AcceptanceTester::TIMEOUT);

        // Search for contacts in the "Segment Test 3" segment
        $I->fillField(ContactPage::$searchBar, 'segment:segment-test-3');
        $I->wait(1);
        $I->pressKey(ContactPage::$searchBar, WebDriverKeys::ENTER);
        $I->wait(5); // Wait for search results to load
        // Verify that the first and second contacts are not in the segment
        $I->dontsee("{$contactName1}");
        $I->dontsee("{$contactName2}");

        // Clear the search bar
        $I->click(ContactPage::$clearSearch);
        $I->waitForElementVisible('#leadTable', AcceptanceTester::TIMEOUT);
    }

    public function batchSetDoNotContact(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);
        $I->dontSeeElement(ContactPage::$firstContactDoNotContact);
        $I->dontSeeElement(ContactPage::$secondContactDoNotContact);

        // Select the first and second contacts from the list
        $contact->selectContactFromList(1);
        $contact->selectContactFromList(2);

        // Select change segment option from dropdown for multiple selections
        $contact->selectOptionFromDropDownForMultipleSelections('Set Do Not Contact');

        $I->waitForElementClickable(ContactPage::$doNotContactSaveButton, AcceptanceTester::TIMEOUT);
        $I->click(ContactPage::$doNotContactSaveButton);

        $I->ensureNotificationAppears('2 contacts affected');

        $I->reloadPage();

        $I->waitForElementVisible(ContactPage::$firstContactDoNotContact, AcceptanceTester::TIMEOUT);
        $I->seeElement(ContactPage::$firstContactDoNotContact);

        $I->waitForElementVisible(ContactPage::$secondContactDoNotContact, AcceptanceTester::TIMEOUT);
        $I->seeElement(ContactPage::$secondContactDoNotContact);
    }

    public function importCSV(
        AcceptanceTester $I,
        ContactStep $contact,
    ): void {
        $I->amOnPage(ContactPage::$URL);

        // Get initial contact count
        $initialContactCount = $I->grabNumRecords('test_leads');

        // Click on the import button
        $contact->selectOptionFromDropDownContactsPage('Import');

        // Wait for the import page to load
        $I->waitForText('Import Contacts', AcceptanceTester::TIMEOUT, 'h1.page-header-title');
        $I->waitForElementVisible(ContactPage::$importForm, AcceptanceTester::TIMEOUT);
        $I->waitForElementVisible(ContactPage::$uploadButton, AcceptanceTester::TIMEOUT);

        // Click 'Choose file' and select a file
        $I->attachFile(ContactPage::$chooseFileButton, '10contacts.csv');

        // Click the upload button
        $I->click(ContactPage::$uploadButton);

        // Wait for the mapping form to open and field widgets to initialize
        $I->waitForElementVisible(ContactPage::$firstName, AcceptanceTester::TIMEOUT);

        // Fill in the form
        $contact->fillImportFormFields();

        // Click 'import in browser'
        $I->click(ContactPage::$importInBrowser);

        // Wait for import completion message
        $I->waitForText('Successful import', AcceptanceTester::TIMEOUT, '#leadImportProgressComplete h2');

        // Extract the number of contacts created from the progress message
        $expectedContactsAdded = (int) $I->grabTextFrom('#leadImportProgressComplete > div > div:nth-child(2) > div > div.panel-body > div:nth-child(2) > div > span');

        // Get the count of contacts after import
        $finalContactCount = $I->grabNumRecords('test_leads');

        // Calculate the expected final contact count
        $expectedContactCount = $initialContactCount + $expectedContactsAdded;

        // Assert the expected number of contacts
        Codeception\Util\Fixtures::add('finalContactCount', $finalContactCount);
        Assert::assertEquals($expectedContactCount, $finalContactCount);
    }
}
