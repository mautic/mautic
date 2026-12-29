#!/bin/bash

# Starts the SAML identity provider in the running project.

set -e

# Starting the project runs start-if-enabled.sh, which must not start the provider again.
export DDEV_SAML_STARTING=true

# DDEV only reads a new or changed service when the project starts.
if ! cmp -s .ddev/saml/docker-compose.saml.yaml .ddev/docker-compose.saml.yaml; then
    cp .ddev/saml/docker-compose.saml.yaml .ddev/docker-compose.saml.yaml
    ddev start -y
fi

ddev start -y --profiles=saml
