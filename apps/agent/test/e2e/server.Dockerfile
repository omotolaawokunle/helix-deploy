# A server that boots with systemd, like the ones users have.
ARG BASE=debian:13
FROM $BASE
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends systemd curl ca-certificates procps \
    && useradd -m -s /bin/bash deploy \
    && ln -s /dev/null /etc/systemd/system/getty.target
# Without the last line, booting waits for a console that a container does not have.
STOPSIGNAL SIGRTMIN+3
CMD ["/lib/systemd/systemd"]
