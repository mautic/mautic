<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\MessageHandler;

use DeviceDetector\DeviceDetector;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use Mautic\MessengerBundle\Message\EmailHitNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;

final class EmailHitIpLookupResetTest extends TestCase
{
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[DataProvider('provideWorkerResetPolicy')]
    public function testTheNextMessageDoesNotInheritTheMailProxyPolicy(bool $resetBetweenMessages): void
    {
        $factory = $this->createStub(DeviceDetectorFactoryInterface::class);
        $factory->method('create')->willReturnCallback(static fn (string $agent): DeviceDetector => new DeviceDetector($agent));
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->method('__call')->with('findOneByIpAddress')->willReturn(null);
        $repository->expects($this->once())->method('saveEntity');
        $stack  = new RequestStack();
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([['anonymize_ip', null, true]]);
        $helper = new IpLookupHelper($stack, $repository, $parameters, $factory);
        $helper->reset();
        $decisions = [];
        $rawAddressesBeforeMessage = [];
        $handler   = static function (EmailHitNotification $message) use ($stack, $helper, &$decisions, &$rawAddressesBeforeMessage): void {
            $rawAddressesBeforeMessage[] = $helper->getRealIp();
            $request = $message->getRequest();
            $stack->push($request);

            try {
                if ('proxy' === $message->getStatId()) {
                    $decisions[] = $helper->isRequestTrackableForRequest($request, false);
                    $helper->getIpAddressForRequest($request, false);
                } else {
                    $decisions[] = $helper->isRequestTrackable();
                }
            } finally {
                $stack->pop();
            }
        };
        $transport = new InMemoryTransport();
        foreach (['proxy' => 'GoogleImageProxy', 'bot' => 'Mozilla/5.0 (compatible; Codewisebot/2.0; +http://www.nosite.com/somebot.htm)'] as $id => $agent) {
            $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142', 'HTTP_USER_AGENT' => $agent]);
            $transport->send(new Envelope(new EmailHitNotification($id, $request)));
        }

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        if ($resetBetweenMessages) {
            $resetter = new ServicesResetter(new \ArrayIterator(['ip_lookup' => $helper]), ['ip_lookup' => 'reset']);
            $dispatcher->addSubscriber(new ResetServicesListener($resetter));
        }

        $bus    = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([EmailHitNotification::class => [$handler]]))]);
        $worker = new Worker(['hits' => $transport], $bus, $dispatcher);

        try {
            $worker->run(['sleep' => 0]);
            $this->assertSame([true, false], $decisions);
            $this->assertSame([null, $resetBetweenMessages ? null : '81.2.69.142'], $rawAddressesBeforeMessage);
            $this->assertCount(2, $transport->getAcknowledged());
            $this->assertCount(0, $transport->getRejected());
        } finally {
            $helper->reset();
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideWorkerResetPolicy(): iterable
    {
        yield 'normal worker resets services' => [true];
        yield 'email policy stays isolated even without reset' => [false];
    }
}
