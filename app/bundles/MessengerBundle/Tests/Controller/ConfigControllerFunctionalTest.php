<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Controller;

use Mautic\CoreBundle\Configurator\Configurator;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

final class ConfigControllerFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Exercise the Messenger configuration form without requiring the optional AMQP transport or a broker.
        $configurator = self::getContainer()->get(Configurator::class);
        $configurator->mergeParameters([
            'messenger_dsn_email' => 'in-memory://default/%%2f/emails',
            'messenger_dsn_hit'   => 'in-memory://default/%%2f/hits',
        ]);
        $configurator->write();
    }

    public function testEncodedVhostSurvivesRepeatedConfigSaves(): void
    {
        for ($save = 0; $save < 3; ++$save) {
            $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/messengerconfig');
            self::assertResponseIsSuccessful();

            $form = $crawler->selectButton('config[buttons][save]')->form();
            foreach (['messenger_dsn_email' => 'emails', 'messenger_dsn_hit' => 'hits'] as $parameter => $queue) {
                $this->assertSame(
                    (0 === $save ? '%2f/' : '%2F/').$queue,
                    $form['config[messengerconfig]['.$parameter.'][path]']->getValue()
                );
            }

            $this->client->submit($form);
            self::assertResponseIsSuccessful();

            /** @var array<string, mixed> $parameters */
            $parameters = [];
            /** @var \AppKernel $kernel */
            $kernel = self::getContainer()->get(KernelInterface::class);
            include $kernel->getLocalConfigFile();

            $this->assertSame('in-memory://default/%%2F/emails', $parameters['messenger_dsn_email']);
            $this->assertSame('in-memory://default/%%2F/hits', $parameters['messenger_dsn_hit']);
        }
    }
}
