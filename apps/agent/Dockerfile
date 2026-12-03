# The gateway, with the agents that servers download from it.
# No --platform=$BUILDPLATFORM here: docker-compose v1 builds without BuildKit, which does not
# know it and stops. TARGETOS and TARGETARCH are then empty, and Go builds for this machine.
FROM golang:1.27-alpine AS builder

WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download

COPY . .
ARG TARGETOS TARGETARCH
ENV CGO_ENABLED=0
RUN set -e; \
    for arch in amd64 arm64; do \
        GOOS=linux GOARCH=$arch go build -trimpath -ldflags="-s -w" \
            -o /out/agents/helix-agent-linux-$arch ./cmd/helix-agent; \
    done; \
    GOOS=$TARGETOS GOARCH=$TARGETARCH go build -trimpath -ldflags="-s -w" \
        -o /out/helix-gateway ./cmd/helix-gateway

FROM alpine:3

COPY --from=builder /out/agents /usr/share/helix-agent
COPY --from=builder /out/helix-gateway /usr/local/bin/helix-gateway

USER nobody
# 8090 is for agents, behind the public proxy. 8091 is for workers and must stay internal.
EXPOSE 8090 8091
ENTRYPOINT ["/usr/local/bin/helix-gateway"]
