# Runs one student program. See docker/sandbox/python/Dockerfile.
FROM node:24-alpine
COPY --chmod=755 run.sh /usr/local/bin/run
USER 65534:65534
WORKDIR /tmp
ENTRYPOINT ["/usr/local/bin/run"]
