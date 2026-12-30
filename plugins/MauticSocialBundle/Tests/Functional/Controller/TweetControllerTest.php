<?php

declare(strict_types=1);

namespace MauticPlugin\MauticSocialBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\MauticSocialBundle\Entity\Tweet;
use MauticPlugin\MauticSocialBundle\Entity\TweetRepository;
use MauticPlugin\MauticSocialBundle\Model\TweetModel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class TweetControllerTest extends MauticMysqlTestCase
{
    private TweetRepository $tweetsRepo;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var TweetModel $tweetsModel */
        $tweetsModel      = self::getContainer()->get(TweetModel::class);
        $this->tweetsRepo = $tweetsModel->getRepository();

        $tweet = new Tweet();
        $tweet->setName('Tweet One')
            ->setText('Tweet One');

        $tweetsModel->saveEntity($tweet);
    }

    public function testTweetListPage(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/tweets');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString('Tweet One', (string) $response->getContent());
    }

    public function testCreateTweet(): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/tweets/new');
        $saveButton = $crawler->selectButton('Save & Close');
        $form       = $saveButton->form();
        $name       = 'The first tweet';
        $form['twitter_tweet[name]']->setValue($name);
        $form['twitter_tweet[text]']->setValue('Here is the first tweet');

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertSame(1, $this->tweetsRepo->count(['name' => $name]));
    }

    /**
     * A list of tweets opens this window for a new tweet, and gets the tweet when it is saved.
     */
    public function testCreateTweetInTheWindowOfAList(): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/tweets/new?modal=1&contentOnly=1&updateSelect=list_of_tweets');
        $this->assertResponseIsSuccessful();
        $window  = json_decode((string) $this->client->getResponse()->getContent(), true);
        $crawler = new Crawler($window['newContent'], $this->client->getInternalRequest()->getUri());
        $form    = $crawler->filter('#twitter_tweet_buttons_save')->form();
        $form['twitter_tweet[name]']->setValue('Tweet of the window');
        $form['twitter_tweet[text]']->setValue('Here is the tweet of the window');

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest($form->getMethod(), $form->getUri(), $form->getPhpValues());

        $this->assertResponseIsSuccessful();
        $tweet = $this->tweetsRepo->findOneBy(['name' => 'Tweet of the window']);
        $this->assertInstanceOf(Tweet::class, $tweet);
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(
            [true, 'list_of_tweets', $tweet->getId(), 'Tweet of the window'],
            [$response['closeModal'], $response['updateSelect'], $response['id'], $response['name']]
        );
    }

    public function testEditAction(): void
    {
        $tweet = $this->tweetsRepo->findOneBy([]);
        $this->assertInstanceOf(Tweet::class, $tweet);

        $crawler               = $this->client->request('GET', '/s/tweets/edit/'.$tweet->getId());
        $clientResponse        = $this->client->getResponse();
        $clientResponseContent = $clientResponse->getContent();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Edit tweet '.$tweet->getName(), (string) $clientResponseContent, 'The return must contain \'Edit tweet\' text');

        $form = $crawler->selectButton('Save & Close')->form();
        $form['twitter_tweet[name]']->setValue('Updated tweet name');
        $this->client->submit($form);

        $this->assertSame(1, $this->tweetsRepo->count(['name' => 'Updated tweet name']));
    }
}
