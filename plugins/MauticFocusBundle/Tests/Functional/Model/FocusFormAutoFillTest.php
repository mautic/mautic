<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFocusBundle\Tests\Functional\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use MauticPlugin\MauticFocusBundle\Model\FocusModel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class FocusFormAutoFillTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['form_field_autofill'] = true;
        $this->configParams['form_track_submitters'] = true;

        parent::setUp();
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testFocusDisplayAndTrackingScriptsStayAnonymousUntilPersonalization(): void
    {
        // Step 1: Create a form with an email field that has auto-fill enabled
        $form = new Form();
        $form->setName('Test Form for Focus');
        $form->setAlias('testformforfocus');

        $emailField = new Field();
        $emailField->setLabel('{contactfield=firstname|Visitor}');
        $emailField->setType('email');
        $emailField->setAlias('email');
        $emailField->setIsRequired(true);
        $emailField->setForm($form);
        $emailField->setOrder(1);
        $emailField->setIsAutoFill(true);
        $emailField->setMappedObject('contact');
        $emailField->setMappedField('email');

        $form->addField('email', $emailField);

        $this->em->persist($form);
        $this->em->flush();

        // Step 2: Create a Focus item using this form
        $focus = new Focus();
        $focus->setName('Test Focus Item');
        $focus->setType('form');
        $focus->setStyle('bar');
        $focus->setForm($form);
        $focus->setHtmlMode('basic');
        $focus->setWebsite(1);
        $focus->setProperties([
            'bar' => [
                'push_page'  => true,
                'placement'  => 'top',
                'size'       => 'large',
                'sticky'     => false,
                'allow_hide' => true,
            ],
            'colors' => [
                'primary'     => '3498db',
                'text'        => 'ffffff',
                'button'      => 'ffffff',
                'button_text' => '3498db',
            ],
            'size'    => '600px',
            'when'    => 'immediately',
            'frequency' => 'everypage',
            'content' => [
                'headline' => 'Hello {contactfield=firstname|there} {contactfield=lastname|friend}',
                'link_url' => '',
                'font'     => 'Arial, sans-serif',
            ],
        ]);

        $this->em->persist($focus);
        $this->em->flush();

        // Step 3: Create a contact with email
        $contact = new Lead();
        $contact->setEmail('test-autofill@example.com');
        $contact->setFirstname('<Ada & Co>');
        $this->em->persist($contact);

        $device = new LeadDevice();
        $device->setDateAdded(new \DateTime());
        $device->setTrackingId('focus-autofill-device');
        $device->setLead($contact);
        $this->em->persist($device);
        $this->em->flush();

        // Step 4: Track the contact using setSystemContact (bypasses HTTP request requirement)
        /** @var ContactTracker $contactTracker */
        $contactTracker = self::getContainer()->get(ContactTracker::class);
        $contactTracker->setSystemContact($contact);

        // Step 5: Generate Focus content directly
        /** @var FocusModel $focusModel */
        $focusModel = self::getContainer()->get(FocusModel::class);
        $content    = $focusModel->getContent($focus->toArray());

        // Step 6: Verify the generated form HTML contains auto-filled email value
        // getContent returns an array with 'focus' and 'form' keys
        $formHtml = $content['form'];
        $this->assertStringContainsString('name="mauticform[email]"', (string) $formHtml);
        $this->assertStringContainsString('value="test-autofill@example.com"', (string) $formHtml);
        $this->assertStringContainsString('type="email"', (string) $formHtml);

        $anonymousContent = $focusModel->getContent($focus->toArray(), false, '#', false);
        $anonymousForm    = (string) $anonymousContent['form'];
        $this->assertStringNotContainsString('value="test-autofill@example.com"', $anonymousForm);
        $this->assertStringNotContainsString('mauticform[focusId]', $anonymousForm);

        // The script that shows the item never fills the form with the contact's data
        $this->client->request(Request::METHOD_GET, "/focus/{$focus->getId()}.js");
        $displayContent = (string) $this->client->getResponse()->getContent();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Visitor', $displayContent);
        $this->assertStringNotContainsString('contactfield', $displayContent);
        $this->assertStringNotContainsString('mauticform\u005BfocusId\u005D', $displayContent);
        $this->assertStringNotContainsString('test-autofill@example.com', $displayContent);
        $this->assertStringNotContainsString('Ada', $displayContent);
        $this->assertStringContainsString('Hello\u0020there\u0020friend', $displayContent);

        $this->client->getCookieJar()->clear();
        $this->client->setServerParameters(['HTTP_HOST' => 'localhost', 'HTTP_USER_AGENT' => 'Functional tester']);
        $url = "https://localhost/focus/{$focus->getId()}/personalization";
        $xhr = ['HTTP_ORIGIN' => 'https://localhost', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $this->client->request(Request::METHOD_POST, $url, [], [], $xhr);
        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertSame('[]', $this->client->getResponse()->getContent());

        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', 'focus-autofill-device'));
        $this->client->request(Request::METHOD_GET, "/focus/{$focus->getId()}/tracking.js");
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('test-autofill@example.com', (string) $this->client->getResponse()->getContent());

        $this->client->request(Request::METHOD_POST, $url, [], [], ['HTTP_ORIGIN' => 'https://other.example'] + $xhr);
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('[]', $this->client->getResponse()->getContent());

        $this->client->request(Request::METHOD_POST, $url, [], [], $xhr);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $personalized = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['content'];
        $this->assertStringContainsString('Hello &lt;Ada &amp; Co&gt; friend', (string) $personalized);
        $this->assertStringContainsString('value="test-autofill@example.com"', (string) $personalized);

        $this->client->getCookieJar()->set(new Cookie('Blocked-Tracking', '1'));
        $this->client->request(Request::METHOD_POST, $url, [], [], $xhr);
        $this->assertResponseIsSuccessful();
        $this->assertSame('[]', $this->client->getResponse()->getContent());
    }
}
