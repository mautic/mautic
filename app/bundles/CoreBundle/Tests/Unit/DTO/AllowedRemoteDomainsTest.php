<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\DTO;

use Mautic\CoreBundle\DTO\AllowedRemoteDomains;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllowedRemoteDomainsTest extends TestCase
{
    /**
     * Checks that there is no list of allowed domains while the validation is off.
     */
    public function testEveryDomainIsAllowedWhenTheValidationIsOff(): void
    {
        $this->assertNotInstanceOf(AllowedRemoteDomains::class, $this->getAllowedRemoteDomains(false));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideUrls(): iterable
    {
        yield 'allowed domain' => ['https://allowed.tld/file.jpg', true];
        yield 'allowed domain with a port' => ['http://allowed.tld:8080/file.jpg', true];
        yield 'allowed domain in other case' => ['https://ALLOWED.tld/file.jpg', true];
        yield 'domain of the site' => ['https://site.tld/file.jpg', true];
        yield 'other domain' => ['https://other.tld/file.jpg', false];
        yield 'subdomain of an allowed domain' => ['https://sub.allowed.tld/file.jpg', false];
        yield 'allowed domain at the start of another' => ['https://allowed.tld.other.tld/file.jpg', false];
        yield 'allowed domain as the user name' => ['https://allowed.tld@other.tld/file.jpg', false];
        yield 'allowed domain in the path' => ['https://other.tld/allowed.tld', false];
        yield 'no domain' => ['file:///etc/passwd', false];
        yield 'not a URL' => ['http:///', false];
    }

    /**
     * Checks which URLs are allowed when the validation is on.
     *
     * @param string $url       the remote URL
     * @param bool   $isAllowed whether the URL has to be allowed
     */
    #[DataProvider('provideUrls')]
    public function testOnlyTheListedDomainsAndTheSiteAreAllowed(string $url, bool $isAllowed): void
    {
        $this->assertSame($isAllowed, $this->getAllowedRemoteDomains(true)?->isAllowed($url));
    }

    /**
     * Reads the allowed domains of a site at site.tld that allows Allowed.tld.
     *
     * @param bool $isValidationOn whether remote domains are validated
     */
    private function getAllowedRemoteDomains(bool $isValidationOn): ?AllowedRemoteDomains
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnMap([
            ['validate_remote_domains', null, $isValidationOn],
            ['allowed_remote_domains', null, ['Allowed.tld']],
            ['site_url', null, 'https://site.tld/mautic'],
        ]);

        return AllowedRemoteDomains::fromConfiguration($coreParametersHelper);
    }
}
