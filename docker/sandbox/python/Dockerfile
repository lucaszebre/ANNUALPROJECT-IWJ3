# Runs one student program. Built on the Docker host (scripts/build-sandbox-images.sh)
# and started by App\Sandbox\SandboxRunner, never by compose.
FROM python:3.13-alpine
ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PYTHONIOENCODING=utf-8
COPY --chmod=755 run.sh /usr/local/bin/run
USER 65534:65534
WORKDIR /tmp
ENTRYPOINT ["/usr/local/bin/run"]
