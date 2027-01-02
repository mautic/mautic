<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\EncryptionHelper;
use Mautic\CoreBundle\Helper\Filesystem;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\SMimeHelper;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class SMimeHelperHandoverTest extends TestCase
{
    public function testUnsignedMessageDoesNotExposeTrackingHashes(): void
    {
        $helper  = $this->helper(false, sys_get_temp_dir());
        $message = $this->messageWithTwoHashes();

        $prepared = $helper->signContent($message);

        $this->assertSame($message, $prepared);
        $this->assertNotInstanceOf(\Symfony\Component\Mime\Header\HeaderInterface::class, $prepared->getHeaders()->get(EmailHandoverMarker::HASH_HEADER));
    }

    public function testSignedMessageCarriesItsOwnHashes(): void
    {
        $directory = sys_get_temp_dir().'/mautic-smime-'.uniqid();
        mkdir($directory);
        $this->writeCertificate($directory, 'from@example.com');

        try {
            $helper  = $this->helper(true, $directory);
            $message = $this->messageWithTwoHashes();
            $message->from('from@example.com');
            $message->to('a@example.com');
            $message->subject('Signed');
            $message->text('Hello');

            $signed = $helper->signContent($message);

            $this->assertNotSame($message, $signed);
            $header = $signed->getHeaders()->get(EmailHandoverMarker::HASH_HEADER);
            $this->assertInstanceOf(\Symfony\Component\Mime\Header\HeaderInterface::class, $header);
            $this->assertSame('hash-a hash-b', $header->getBody());
            $this->assertNotInstanceOf(\Symfony\Component\Mime\Header\HeaderInterface::class, $message->getHeaders()->get(EmailHandoverMarker::HASH_HEADER));
        } finally {
            @unlink($directory.'/from@example.com.crt');
            @unlink($directory.'/from@example.com.pem');
            @rmdir($directory);
        }
    }

    public function testSigningWithoutAHandoverMarkerLeavesTheHeaderOff(): void
    {
        $directory = sys_get_temp_dir().'/mautic-smime-'.uniqid();
        mkdir($directory);
        $this->writeCertificate($directory, 'from@example.com');

        try {
            $helper  = $this->helper(true, $directory, false);
            $message = $this->messageWithTwoHashes();
            $message->from('from@example.com');
            $message->to('a@example.com');
            $message->subject('Signed');
            $message->text('Hello');

            $signed = $helper->signContent($message);

            $this->assertNotSame($message, $signed);
            $this->assertNotInstanceOf(\Symfony\Component\Mime\Header\HeaderInterface::class, $signed->getHeaders()->get(EmailHandoverMarker::HASH_HEADER));
        } finally {
            @unlink($directory.'/from@example.com.crt');
            @unlink($directory.'/from@example.com.pem');
            @rmdir($directory);
        }
    }

    private function helper(bool $signingEnabled, string $certificateDirectory, bool $withMarker = true): SMimeHelper
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => match ($name) {
                'smime_signing_enabled'   => $signingEnabled,
                'smime_certificates_path' => $certificateDirectory,
                default                   => $default,
            }
        );

        $filesystem = $this->createStub(Filesystem::class);
        $encryption = $this->createStub(EncryptionHelper::class);
        $logger     = $this->createStub(LoggerInterface::class);

        if (!$withMarker) {
            return new SMimeHelper($parameters, $filesystem, $encryption, $logger);
        }

        return new SMimeHelper(
            $parameters,
            $filesystem,
            $encryption,
            $logger,
            new EmailHandoverMarker($this->createStub(StatRepository::class)),
        );
    }

    private function messageWithTwoHashes(): MauticMessage
    {
        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $message->addMetadata('b@example.com', ['hashId' => 'hash-b']);

        return $message;
    }

    private function writeCertificate(string $directory, string $address): void
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $this->assertNotFalse($key);

        $csr = openssl_csr_new(['commonName' => $address], $key);
        $this->assertNotFalse($csr);

        $certificate = openssl_csr_sign($csr, null, $key, 1);
        $this->assertNotFalse($certificate);

        $exportedCertificate = '';
        $exportedKey         = '';
        $this->assertTrue(openssl_x509_export($certificate, $exportedCertificate));
        $this->assertTrue(openssl_pkey_export($key, $exportedKey));
        $this->assertNotFalse(file_put_contents($directory.'/'.$address.'.crt', $exportedCertificate));
        $this->assertNotFalse(file_put_contents($directory.'/'.$address.'.pem', $exportedKey));
    }
}
