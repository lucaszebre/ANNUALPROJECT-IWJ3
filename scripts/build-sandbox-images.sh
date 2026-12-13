#!/bin/sh
# Builds the images the code sandbox runs student code in, on the Docker host
# (the sandbox starts containers with --pull never, so they must exist locally).
set -eu
cd "$(dirname "$0")/.."
docker build -t "${SANDBOX_IMAGE_PYTHON:-elearning-sandbox-python:1}" docker/sandbox/python
docker build -t "${SANDBOX_IMAGE_JAVASCRIPT:-elearning-sandbox-node:1}" docker/sandbox/node
