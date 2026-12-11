<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Security\SAML;

use LightSaml\Model\Assertion\Assertion;
use LightSaml\Model\Assertion\EncryptedAssertionReader;
use LightSaml\Model\Assertion\EncryptedAssertionWriter;
use LightSaml\Model\Context\DeserializationContext;
use LightSaml\Model\Context\SerializationContext;
use PHPUnit\Framework\TestCase;
use RobRichards\XMLSecLibs\XMLSecurityKey;

final class EncryptedAssertionTest extends TestCase
{
    public function testDecryptsAssertionWithPasswordProtectedPrivateKey(): void
    {
        $privateKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $this->assertNotFalse($privateKey);

        $password = 'saml-test-password';
        $this->assertTrue(openssl_pkey_export($privateKey, $encryptedPrivateKey, $password));

        $publicKeyDetails = openssl_pkey_get_details($privateKey);
        $this->assertNotFalse($publicKeyDetails);

        $publicKey = new XMLSecurityKey(XMLSecurityKey::RSA_OAEP_MGF1P, ['type' => 'public']);
        $publicKey->loadKey($publicKeyDetails['key']);

        $assertion = new Assertion();
        $assertion->setId('encrypted-assertion-test');

        $writer = new EncryptedAssertionWriter(XMLSecurityKey::AES128_CBC, XMLSecurityKey::RSA_OAEP_MGF1P);
        $writer->encrypt($assertion, $publicKey);

        $document             = new \DOMDocument();
        $serializationContext = new SerializationContext($document);
        $writer->serialize($document, $serializationContext);

        $privateKey = new XMLSecurityKey(XMLSecurityKey::RSA_OAEP_MGF1P, ['type' => 'private']);
        $privateKey->passphrase = $password;
        $privateKey->loadKey($encryptedPrivateKey);

        $deserializationContext = new DeserializationContext($document);
        $reader                 = new EncryptedAssertionReader();
        $reader->deserialize($document->documentElement, $deserializationContext);

        $this->assertSame('encrypted-assertion-test', $reader->decrypt($privateKey)->getAttribute('ID'));
    }
}
