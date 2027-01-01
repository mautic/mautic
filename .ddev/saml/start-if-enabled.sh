#!/bin/bash

# Runs after every project start. DDEV does not start the SAML identity provider by itself,
# so start it here if Mautic still uses it.

# Set while the provider is being started, because that runs this script again.
if [ "${DDEV_SAML_STARTING:-}" = true ]; then
    exit 0
fi

if [ -n "$(docker ps -q --filter "name=^ddev-${DDEV_SITENAME}-saml$")" ]; then
    # Copied by the pre-start hook in config.yaml.
    rm -f .ddev/docker-compose.saml.yaml
    exit 0
fi

if ddev exec php .ddev/saml/configure.php is-on > /dev/null 2>&1; then
    echo "SAML login is on, starting the local identity provider..."
    bash .ddev/saml/start-provider.sh
fi
