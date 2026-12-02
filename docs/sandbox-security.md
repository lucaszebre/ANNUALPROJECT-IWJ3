# Code sandbox: threat model

Students submit code that the platform runs to grade it. That code is hostile by
default. This page lists what it could try and what stops it.

## How a run works
`RunSubmission` (queue `sandbox`, worker `queue-sandbox`) calls `SandboxRunner` once per
test case. Each call starts a new container from `elearning-sandbox-{python,node}` with
`docker run --rm`, sends the test input on stdin, reads stdout/stderr, and removes the container.
The code is passed base64-encoded in an env var and written to `/tmp` by the entrypoint.

## Threats and controls
| Threat                                                     | Control                                                                                                                     |
|------------------------------------------------------------|-----------------------------------------------------------------------------------------------------------------------------|
| Reach the internet, the database or other services         | `--network none`: no interface except loopback                                                                              |
| Escape to the host as root                                 | non-root user `65534`, `--cap-drop ALL`, `no-new-privileges`, Docker's seccomp profile (or ours, `SANDBOX_SECCOMP_PROFILE`) |
| Change the image or leave files for the next run           | `--read-only` root filesystem, `/tmp` is a 16 MB `noexec` tmpfs, one container per test, `--rm`                             |
| Infinite loop                                              | wall-clock deadline (exercise limit + start-up grace), then `docker kill`                                                   |
| Fork bomb                                                  | `--pids-limit 64`                                                                                                           |
| Use all the RAM                                            | `--memory` = `--memory-swap` = exercise limit: OOM-killed, no swap                                                          |
| Use all the CPU                                            | `--cpus 0.5`, one sandbox worker, so one container at a time                                                                |
| Endless output filling the worker's memory or the database | output read while it runs, killed past 64 KB, NUL bytes and invalid UTF-8 removed                                           |
| Fill the disk                                              | tmpfs size, `--ulimit fsize`, `nofile=64`                                                                                   |
| Read another student's code                                | nothing is shared between containers; the code is only in that container's env and tmpfs                                    |

## The Docker socket
Starting containers needs the Docker API, and access to the socket is root on the host.
So no PHP container mounts it. `queue-sandbox` talks to `docker-proxy`
(tecnativa/docker-socket-proxy), which only allows the container endpoints. Both sit on an
`internal` network that nothing else is on.

**Limit:** creating containers is still allowed, and someone who could send their own
requests to the proxy could start a privileged container. The protection is that only the
sandbox worker can reach it, and that worker only runs our code. Student code never sees the
proxy (`--network none`).

## Remaining risks
- Containers share the host kernel: a kernel exploit could escape. gVisor
  (`SANDBOX_RUNTIME=runsc` once installed on the host) would add a user-space kernel. Not enabled
  for the demo.
- Side channels (timing, CPU cache) are out of scope.
- If the worker dies during a run, the container keeps running until its program ends.
  Find them with `docker ps --filter label=elearning.sandbox=1`.

---
