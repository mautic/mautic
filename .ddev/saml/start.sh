#!/bin/sh

# Starts the SAML identity provider. In Codespaces every port has its own host name, so its URLs are different there.
if [ -n "$CODESPACE_NAME" ]; then
    mautic_url="https://${CODESPACE_NAME}-8443.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN}"

    export SIMPLESAMLPHP_SP_ENTITY_ID="$mautic_url"
    export SIMPLESAMLPHP_SP_ASSERTION_CONSUMER_SERVICE="$mautic_url/s/saml/login_check"
    export SIMPLESAMLPHP_IDP_BASE_URL="https://${CODESPACE_NAME}-8087.${GITHUB_CODESPACES_PORT_FORWARDING_DOMAIN}/simplesaml/"
fi

exec apache2-foreground
