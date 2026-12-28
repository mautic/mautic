<?php

declare(strict_types=1);

// Turns SAML login on or off in config/local.php. Run it with "ddev saml on" or "ddev saml off".

const METADATA_URL = 'http://saml:8080/simplesaml/saml2/idp/metadata.php';
const METADATA_PATH = '/simplesaml/saml2/idp/metadata.php';

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

$action     = $argv[1] ?? '';
$configFile = dirname(__DIR__, 2).'/config/local.php';

if (!is_file($configFile)) {
    fail('config/local.php does not exist. Install Mautic first.');
}

$parameters = [];
include $configFile;

// Do not overwrite the settings of another identity provider.
$current = base64_decode((string) ($parameters['saml_idp_metadata'] ?? ''));
if ('' !== $current && !str_contains($current, METADATA_PATH)) {
    fail('Mautic is already set up with another SAML identity provider. Remove it in Configuration > User/Authentication Settings first.');
}

foreach (array_keys($parameters) as $name) {
    if (str_starts_with((string) $name, 'saml_idp_')) {
        unset($parameters[$name]);
    }
}

if ('on' === $action) {
    $metadata = false;
    for ($try = 0; $try < 30 && false === $metadata; ++$try) {
        $metadata = @file_get_contents(METADATA_URL);
        if (false === $metadata) {
            sleep(1);
        }
    }

    if (false === $metadata || !str_contains($metadata, 'EntityDescriptor')) {
        fail('Could not read the metadata from '.METADATA_URL.'. Is the "saml" service running?');
    }

    $parameters += [
        'saml_idp_metadata'            => base64_encode($metadata),
        'saml_idp_entity_id'           => getenv('MAUTIC_URL') ?: getenv('DDEV_PRIMARY_URL'),
        'saml_idp_email_attribute'     => 'email',
        'saml_idp_username_attribute'  => 'username',
        'saml_idp_firstname_attribute' => 'firstname',
        'saml_idp_lastname_attribute'  => 'lastname',
        // The Administrator role, so that users created by SAML can open every page.
        'saml_idp_default_role'        => 1,
    ];
} elseif ('off' !== $action) {
    fail('Usage: php .ddev/saml/configure.php on|off');
}

if (false === file_put_contents($configFile, "<?php\n\$parameters = ".var_export($parameters, true).";\n")) {
    fail('Could not write config/local.php.');
}
