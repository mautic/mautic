<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Controller;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\ProjectBundle\Entity\Project;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CampaignControllerTest extends MauticMysqlTestCase
{
    /**
     * Index should return status code 200.
     */
    public function testIndexActionWhenNotFiltered(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/campaigns');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Filtering should return status code 200.
     */
    public function testIndexActionWhenFiltering(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/campaigns?search=has%3Aresults&tmpl=list');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Get campaign's create page.
     */
    public function testNewActionCampaign(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/campaigns/new/');
        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());
    }

    /**
     * Test cancelling new campaign does not give a 500 error.
     *
     * @see https://github.com/mautic/mautic/issues/11181
     */
    public function testNewActionCampaignCancel(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/campaigns/new/');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="campaign"]')->selectButton('campaign_buttons_cancel')->form();
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
    }

    #[DataProvider('toggleValueProvider')]
    public function testCampaignToggleHasAccessibleNameAndPersistsSelection(bool $value): void
    {
        $campaign = new Campaign();
        $campaign->setName('Campaign settings');
        $campaign->setAllowRestart(!$value);
        $segment = new LeadList();
        $segment->setName('Campaign contacts');
        $segment->setPublicName('Campaign contacts');
        $segment->setAlias('campaign-contacts');
        $campaign->addList($segment);
        $event = new Event();
        $event->setName('Add points');
        $event->setType('lead.changepoints');
        $event->setEventType('action');
        $event->setProperties(['points' => 1]);
        $event->setCampaign($campaign);
        $campaign->addEvent('points', $event);
        $this->em->persist($campaign);
        $this->em->persist($event);
        $this->em->persist($segment);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/s/campaigns/edit/'.$campaign->getId());
        $this->assertResponseIsSuccessful();
        $switch = $crawler->filter('#campaign_allowRestart_label');
        $labelId = $switch->attr('aria-labelledby');
        $this->assertNotEmpty($labelId);
        $this->assertNotSame('', $crawler->filter('#'.$labelId)->text());

        $form = $crawler->selectButton('Save')->form();
        $form['campaign[allowRestart]']->setValue($value ? '1' : '0');
        $result = $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $result->filter('.has-error'), $result->filter('.has-error')->text(''));
        $this->em->clear();

        $savedCampaign = $this->em->find(Campaign::class, $campaign->getId());
        $this->assertInstanceOf(Campaign::class, $savedCampaign);
        $this->assertSame($value, $savedCampaign->getAllowRestart());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function toggleValueProvider(): iterable
    {
        yield 'enabled' => [true];
        yield 'disabled' => [false];
    }

    public function testCampaignWithProject(): void
    {
        $campaign = new Campaign();
        $campaign->setName('Test Campaign');
        $this->em->persist($campaign);

        $project = new Project();
        $project->setName('Test Project');
        $this->em->persist($project);

        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/campaigns/edit/'.$campaign->getId());
        $form    = $crawler->selectButton('Save')->form();
        $form['campaign[projects]']->setValue((string) $project->getId());

        $this->client->submit($form);

        $this->assertResponseIsSuccessful();

        $savedCampaign = $this->em->find(Campaign::class, $campaign->getId());
        $this->assertInstanceOf(Campaign::class, $savedCampaign);
        $this->assertSame($project->getId(), $savedCampaign->getProjects()->first()->getId());
    }

    /**
     * Test that campaign events include isRedirectTarget property when editing campaign.
     */
    public function testCampaignEditIncludesIsRedirectTargetProperty(): void
    {
        $campaign = new Campaign();
        $campaign->setName('Test Campaign for Redirect Target');
        $this->em->persist($campaign);

        // Create a target event (the one being redirected to)
        $targetEvent = new Event();
        $targetEvent->setName('Target Event');
        $targetEvent->setType('email.send');
        $targetEvent->setEventType('action');
        $targetEvent->setCampaign($campaign);
        $this->em->persist($targetEvent);

        // Create a source event that redirects to the target
        $sourceEvent = new Event();
        $sourceEvent->setName('Source Event');
        $sourceEvent->setType('campaign.jump_to_event');
        $sourceEvent->setEventType('action');
        $sourceEvent->setCampaign($campaign);
        $sourceEvent->setDeleted();
        $sourceEvent->setRedirectEvent($targetEvent);
        $this->em->persist($sourceEvent);

        $this->em->flush();
        $this->em->clear();

        // Request the edit page for the campaign
        $this->client->request(Request::METHOD_GET, '/s/campaigns/edit/'.$campaign->getId());
        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();

        // Check that the campaign elements data includes isRedirectTarget
        $content = $clientResponse->getContent();
        $this->assertStringContainsString('isRedirectTarget', (string) $content);

        // Verify that the target event is marked as a redirect target
        $this->assertStringContainsString('"isRedirectTarget": true', (string) $content);
    }

    public function testIndexActionWithTypeFilters(): void
    {
        $category = new Category();
        $category->setTitle('Campaign category');
        $category->setAlias('test-category');
        $category->setBundle('campaign');
        $this->em->persist($category);

        $campaign = new Campaign();
        $campaign->setName('Test Campaign for Filters');
        $campaign->setCategory($category);
        $this->em->persist($campaign);

        $uncategorizedCampaign = new Campaign();
        $uncategorizedCampaign->setName('Uncategorized Campaign for Filters');
        $this->em->persist($uncategorizedCampaign);
        $this->em->flush();
        $this->em->clear();

        $this->client->request('GET', '/s/campaigns');
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/s/campaigns?filters=["list:1"]');
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/s/campaigns?filters=["form:1"]');
        $this->assertResponseIsSuccessful();

        $categoryFilterPrefix = $this->getContainer()->get(TranslatorInterface::class)->trans('mautic.core.searchcommand.category');
        $this->client->request('GET', '/s/campaigns?filters=["'.$categoryFilterPrefix.':test-category"]');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#campaignTable', $campaign->getName());
        $this->assertSelectorTextNotContains('#campaignTable', $uncategorizedCampaign->getName());
    }
}
