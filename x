#!/usr/bin/env bash
# Run a command in the PHP container on the esol-int network; cwd = /work/esol/_integration/app
exec podman run --rm -i --network esol-int -v "$HOME/work:/work:z" -w /work/esol/_integration/app \
  -e COMPOSER_HOME=/work/tools/.composer ${XENV:-} esol-int-php:8.4 "$@"
