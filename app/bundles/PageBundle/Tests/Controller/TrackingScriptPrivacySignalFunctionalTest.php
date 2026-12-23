<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The tracking script passes the Do Not Track and Global Privacy Control signals of a page view on to the lookup of
 * the contact that follows it.
 */
final class TrackingScriptPrivacySignalFunctionalTest extends MauticMysqlTestCase
{
    /**
     * Runs the tracking script itself in a minimal browser.
     *
     * Loading the tracking script marks the whole process as not trackable, which would break the tests that follow.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testContactLookupCarriesTheSignalsOfThePageView(): void
    {
        if (null === new ExecutableFinder()->find('node')) {
            $this->markTestSkipped('Node.js is needed to run the tracking script.');
        }

        $this->client->request(Request::METHOD_GET, '/mtc.js');
        $this->assertResponseIsSuccessful();

        $scriptPath = (string) tempnam(sys_get_temp_dir(), 'mautic-tracking-');
        file_put_contents($scriptPath, (string) $this->client->getResponse()->getContent());

        try {
            $process = new Process(['node', __DIR__.'/../Fixtures/privacy-signals-in-contact-lookup.js', $scriptPath]);
            $process->mustRun();
            $this->assertSame('', $process->getErrorOutput());
        } finally {
            unlink($scriptPath);
        }
    }
}
