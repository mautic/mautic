<?php

declare(strict_types=1);

// Turns SAML login on or off in config/local.php. Run it with "ddev saml on" or "ddev saml off".
// With "is-on" it exits with 0 if Mautic uses the local identity provider, see start-if-enabled.sh.

const METADATA_PATH = '/simplesaml/saml2/idp/metadata.php';

// Stores which metadata this command installed, so that it still recognizes it after the project URL changes.
const METADATA_HASH = 'ddev_saml_metadata_hash';

// Stores the SAML settings from before "ddev saml on", so that "ddev saml off" can restore them.
const PREVIOUS_SETTINGS = 'ddev_saml_previous_settings';

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

$action = $argv[1] ?? '';
if (!in_array($action, ['on', 'off', 'is-on'], true)) {
    fail('Usage: php .ddev/saml/configure.php on|off|is-on');
}

$configFile = dirname(__DIR__, 2).'/config/local.php';
if ('is-on' === $action) {
    $parameters = [];
    if (is_file($configFile)) {
        include $configFile;
    }

    $current = (string) ($parameters['saml_idp_metadata'] ?? '');
    exit('' !== $current && hash('sha256', $current) === ($parameters[METADATA_HASH] ?? '') ? 0 : 1);
}

if (!is_file($configFile)) {
    fail('config/local.php does not exist. Install Mautic first.');
}

// The identity provider uses the host of Mautic with port 8087. In Codespaces the port is part of the host name.
$isCodespaces = 'true' === getenv('CODESPACES');
$mauticUrl    = (string) getenv($isCodespaces ? 'MAUTIC_URL' : 'DDEV_PRIMARY_URL');
$providerUrl  = $isCodespaces
    ? str_replace('-8443.', '-8087.', $mauticUrl)
    : preg_replace('/:\d+$/', '', $mauticUrl).':8087';

// Only these settings are changed, so that a saved SAML certificate and private key are kept.
$settings = [
    'saml_idp_metadata'            => '',
    'saml_idp_entity_id'           => $mauticUrl,
    'saml_idp_email_attribute'     => 'email',
    'saml_idp_username_attribute'  => 'username',
    'saml_idp_firstname_attribute' => 'firstname',
    'saml_idp_lastname_attribute'  => 'lastname',
    // The Administrator role, so that users created by SAML can open every page.
    'saml_idp_default_role'        => 1,
    METADATA_HASH                  => '',
];

if ('on' === $action) {
    $metadata = false;
    for ($try = 0; $try < 30 && false === $metadata; ++$try) {
        $metadata = @file_get_contents('http://saml:8080'.METADATA_PATH);
        if (false === $metadata) {
            sleep(1);
        }
    }

    if (false === $metadata || !str_contains($metadata, 'entityID="'.$providerUrl.METADATA_PATH.'"')) {
        fail('Could not read the metadata of '.$providerUrl.'. Run "ddev restart" and try again.');
    }

    $settings['saml_idp_metadata'] = base64_encode($metadata);
    $settings[METADATA_HASH]       = hash('sha256', $settings['saml_idp_metadata']);
}

$parameters = [];
include $configFile;

// Do not touch the settings of another identity provider.
$current = (string) ($parameters['saml_idp_metadata'] ?? '');
if ('' !== $current && hash('sha256', $current) !== ($parameters[METADATA_HASH] ?? '')) {
    fail('Mautic is already set up with another SAML identity provider. Remove it in Configuration > User/Authentication Settings first.');
}

if ('off' === $action && '' === $current && !isset($parameters[PREVIOUS_SETTINGS])) {
    exit(0);
}

// Running "ddev saml on" again must not replace the stored settings.
$previousSettings = $parameters[PREVIOUS_SETTINGS] ?? ('' === $current ? array_intersect_key($parameters, $settings) : []);

$parameters = array_diff_key($parameters, $settings, [PREVIOUS_SETTINGS => []]);
$parameters += 'on' === $action
    ? $settings + [PREVIOUS_SETTINGS => $previousSettings]
    : $previousSettings;

// Write to a temporary file first, so that a failed write does not damage the configuration.
// Its name ends in .php, because .htaccess blocks access to these files.
$content       = "<?php\n\$parameters = ".var_export($parameters, true).";\n";
$temporaryFile = dirname($configFile).'/local.'.getmypid().'.php';
if (strlen($content) !== @file_put_contents($temporaryFile, $content)
    || !chmod($temporaryFile, fileperms($configFile) & 0777)
    || !rename($temporaryFile, $configFile)
) {
    @unlink($temporaryFile);
    fail('Could not write config/local.php.');
}
