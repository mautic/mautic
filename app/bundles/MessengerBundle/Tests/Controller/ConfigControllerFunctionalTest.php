<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Controller;

use Mautic\CoreBundle\Configurator\Configurator;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

final class ConfigControllerFunctionalTest extends MauticMysqlTestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function pathsProvider(): iterable
    {
        yield 'default vhost' => ['%2f/emails', '%2f/hits', '%2F/emails', '%2F/hits'];
        yield 'encoded zero' => ['%30', '%30', '0', '0'];
    }

    #[DataProvider('pathsProvider')]
    public function testEncodedPathsSurviveRepeatedConfigSaves(string $emailPath, string $hitPath, string $expectedEmailPath, string $expectedHitPath): void
    {
        // Exercise the Messenger configuration form without requiring the optional AMQP transport or a broker.
        $configurator = self::getContainer()->get(Configurator::class);
        $configurator->mergeParameters([
            'messenger_dsn_email' => 'in-memory://default/'.str_replace('%', '%%', $emailPath),
            'messenger_dsn_hit'   => 'in-memory://default/'.str_replace('%', '%%', $hitPath),
        ]);
        $configurator->write();

        for ($save = 0; $save < 3; ++$save) {
            $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/messengerconfig');
            self::assertResponseIsSuccessful();

            $form = $crawler->selectButton('config[buttons][save]')->form();
            $this->assertSame(0 === $save ? $emailPath : $expectedEmailPath, $form['config[messengerconfig][messenger_dsn_email][path]']->getValue());
            $this->assertSame(0 === $save ? $hitPath : $expectedHitPath, $form['config[messengerconfig][messenger_dsn_hit][path]']->getValue());

            $this->client->submit($form);
            self::assertResponseIsSuccessful();

            /** @var array<string, mixed> $parameters */
            $parameters = [];
            /** @var \AppKernel $kernel */
            $kernel = self::getContainer()->get(KernelInterface::class);
            include $kernel->getLocalConfigFile();

            $this->assertSame('in-memory://default/'.str_replace('%', '%%', $expectedEmailPath), $parameters['messenger_dsn_email']);
            $this->assertSame('in-memory://default/'.str_replace('%', '%%', $expectedHitPath), $parameters['messenger_dsn_hit']);
        }
    }
}
