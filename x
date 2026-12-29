#!/usr/bin/env bash
# Run a command in the PHP container on the esol-int network; cwd = <this checkout>/app (called from the repo root)
exec podman run --rm -i --network esol-int -v "$HOME/work:/work:z" -w "/work${PWD#$HOME/work}/app" \
  -e COMPOSER_HOME=/work/tools/.composer ${XENV:-} esol-int-php:8.4 "$@"
