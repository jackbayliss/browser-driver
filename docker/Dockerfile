# Chrome for tests that run in another container, and a screen to watch it on:
# https://github.com/jackbayliss/browser-driver#docker
FROM rust:alpine AS driverd
RUN apk add --no-cache musl-dev
WORKDIR /src
COPY Cargo.toml Cargo.lock ./
COPY crates crates
COPY runtime runtime
RUN cargo build --release --locked --bin driverd

FROM debian:trixie-slim

LABEL org.opencontainers.image.source=https://github.com/jackbayliss/browser-driver
LABEL org.opencontainers.image.description="Chrome for Laravel browser tests, with a screen you can watch over VNC"
LABEL org.opencontainers.image.licenses=MIT

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        chromium chromium-l10n fonts-liberation fonts-noto-cjk fonts-noto-color-emoji \
        tigervnc-standalone-server tigervnc-tools novnc websockify tini \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home browser

COPY docker/index.html /usr/share/novnc/index.html
COPY --chmod=755 docker/start /usr/local/bin/start
COPY --from=driverd /src/target/release/driverd /usr/local/bin/driverd

ENV DISPLAY=:0 SCREEN=1920x1080
USER browser
EXPOSE 5900 6080 9222

# GitLab, GitHub Actions and Compose can wait for this before they start the tests.
HEALTHCHECK --interval=5s --start-period=30s --start-interval=250ms \
    CMD python3 -c "import socket; socket.create_connection(('localhost', 9222), 1)"

ENTRYPOINT ["tini", "-g", "--", "start"]
