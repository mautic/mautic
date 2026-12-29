<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security\SAML;

use LightSaml\Credential\KeyHelper;
use LightSaml\Credential\X509Certificate;
use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Assertion\EncryptedAssertionReader;
use LightSaml\Model\Assertion\EncryptedAssertionWriter;
use LightSaml\Model\Assertion\Issuer;
use LightSaml\Model\Context\DeserializationContext;
use LightSaml\Model\Context\SerializationContext;
use LightSaml\Model\XmlDSig\SignatureWriter;
use LightSaml\Model\XmlDSig\SignatureXmlReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobRichards\XMLSecLibs\XMLSecurityDSig;
use RobRichards\XMLSecLibs\XMLSecurityKey;

/**
 * Identity providers choose these algorithms, so a change in what xmlseclibs accepts can break SAML login and belongs in the UPGRADE file.
 */
final class SamlAlgorithmsTest extends TestCase
{
    private const string ISSUER = 'https://idp.example.com';

    private string $privateKey;

    private X509Certificate $certificate;

    protected function setUp(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $csr = openssl_csr_new(['commonName' => 'idp.example.com'], $key, ['digest_alg' => 'sha256']);
        $this->assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $x509 = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        $this->assertNotFalse($x509);

        openssl_pkey_export($key, $privateKey);
        openssl_x509_export($x509, $certificate);

        $this->privateKey  = $privateKey;
        $this->certificate = new X509Certificate();
        $this->certificate->loadPem($certificate);
    }

    #[DataProvider('provideAcceptedEncryptionAlgorithms')]
    public function testEncryptedAssertionIsDecrypted(string $algorithm): void
    {
        $assertion = $this->encryptAndDecrypt($algorithm, XMLSecurityKey::RSA_OAEP_MGF1P);

        $this->assertSame(self::ISSUER, $assertion->getIssuer()->getValue());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAcceptedEncryptionAlgorithms(): iterable
    {
        yield 'AES-128-GCM' => [XMLSecurityKey::AES128_GCM];
        yield 'AES-256-GCM' => [XMLSecurityKey::AES256_GCM];
    }

    #[DataProvider('provideRefusedEncryptionAlgorithms')]
    public function testEncryptedAssertionIsRefused(string $algorithm, string $keyTransport, string $message): void
    {
        $this->expectExceptionMessageIsOrContains($message);

        $this->encryptAndDecrypt($algorithm, $keyTransport);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRefusedEncryptionAlgorithms(): iterable
    {
        yield 'AES-128-CBC' => [XMLSecurityKey::AES128_CBC, XMLSecurityKey::RSA_OAEP_MGF1P, 'not allowed'];
        yield 'AES-192-CBC' => [XMLSecurityKey::AES192_CBC, XMLSecurityKey::RSA_OAEP_MGF1P, 'not allowed'];
        yield 'AES-256-CBC' => [XMLSecurityKey::AES256_CBC, XMLSecurityKey::RSA_OAEP_MGF1P, 'not allowed'];
        yield 'Triple DES'  => [XMLSecurityKey::TRIPLEDES_CBC, XMLSecurityKey::RSA_OAEP_MGF1P, 'not allowed'];
        yield 'RSA-1.5'     => [XMLSecurityKey::AES256_GCM, XMLSecurityKey::RSA_1_5, 'RSA-1.5 key transport is disabled'];
    }

    #[DataProvider('provideAcceptedSignatureAlgorithms')]
    public function testSignatureIsVerified(string $signatureAlgorithm, string $digestAlgorithm): void
    {
        $signature = $this->signAndReload($signatureAlgorithm, $digestAlgorithm);

        $this->assertSame($signatureAlgorithm, $signature->getAlgorithm());
        $this->assertTrue($signature->validate(KeyHelper::createPublicKey($this->certificate)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAcceptedSignatureAlgorithms(): iterable
    {
        yield 'RSA-SHA256 with SHA-256 digest' => [XMLSecurityKey::RSA_SHA256, XMLSecurityDSig::SHA256];
        yield 'RSA-SHA512 with SHA-512 digest' => [XMLSecurityKey::RSA_SHA512, XMLSecurityDSig::SHA512];
    }

    #[DataProvider('provideRefusedSignatureAlgorithms')]
    public function testSignatureIsRefused(string $signatureAlgorithm, string $digestAlgorithm, string $message): void
    {
        $signature = $this->signAndReload($signatureAlgorithm, $digestAlgorithm);

        $this->expectExceptionMessageIsOrContains($message);
        $signature->validate(KeyHelper::createPublicKey($this->certificate));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRefusedSignatureAlgorithms(): iterable
    {
        yield 'RSA-SHA256 with SHA-1 digest' => [XMLSecurityKey::RSA_SHA256, XMLSecurityDSig::SHA1, 'DigestMethod algorithm is not allowed'];
        yield 'RSA-SHA1 with SHA-256 digest' => [XMLSecurityKey::RSA_SHA1, XMLSecurityDSig::SHA256, 'not allowed'];
    }

    private function encryptAndDecrypt(string $algorithm, string $keyTransport): Assertion
    {
        $writer = new EncryptedAssertionWriter($algorithm, $keyTransport);
        $writer->encrypt($this->createAssertion(), KeyHelper::createPublicKey($this->certificate));
        $serialization = new SerializationContext();
        $writer->serialize($serialization->getDocument(), $serialization);

        $deserialization = $this->reload($serialization);
        $reader          = new EncryptedAssertionReader();
        $reader->deserialize($deserialization->getDocument()->documentElement, $deserialization);

        return $reader->decryptAssertion(KeyHelper::createPrivateKey($this->privateKey, ''), new DeserializationContext());
    }

    private function signAndReload(string $signatureAlgorithm, string $digestAlgorithm): SignatureXmlReader
    {
        $assertion = $this->createAssertion();
        $assertion->setSignature(new SignatureWriter(
            $this->certificate,
            KeyHelper::createPrivateKey($this->privateKey, '', false, $signatureAlgorithm),
            $digestAlgorithm
        ));
        $serialization = new SerializationContext();
        $assertion->serialize($serialization->getDocument(), $serialization);

        $deserialization = $this->reload($serialization);
        $signed          = new Assertion();
        $signed->deserialize($deserialization->getDocument()->documentElement, $deserialization);

        $signature = $signed->getSignature();
        $this->assertInstanceOf(SignatureXmlReader::class, $signature);

        return $signature;
    }

    private function createAssertion(): Assertion
    {
        $assertion = new Assertion();
        $assertion->setId('_assertion');
        $assertion->setIssuer(new Issuer(self::ISSUER));

        return $assertion;
    }

    private function reload(SerializationContext $serialization): DeserializationContext
    {
        $deserialization = new DeserializationContext();
        $deserialization->getDocument()->loadXML((string) $serialization->getDocument()->saveXML());

        return $deserialization;
    }
}
