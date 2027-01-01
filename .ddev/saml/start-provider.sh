#!/bin/bash

# Starts the SAML identity provider in the running project.

set -e

# Starting the project runs start-if-enabled.sh, which must not start the provider again.
export DDEV_SAML_STARTING=true

# DDEV only reads the service when the project starts. Remove the copy afterwards, because every start
# downloads the image of a service in .ddev, also on a branch without this command.
trap 'rm -f .ddev/docker-compose.saml.yaml' EXIT
cp .ddev/saml/docker-compose.saml.yaml .ddev/docker-compose.saml.yaml
ddev start -y

ddev start -y --profiles=saml
