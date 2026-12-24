# Frontend assets.
FROM docker.io/library/node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
RUN npm run build

# One release binary, with the migrations built in.
FROM docker.io/library/rust:1-trixie AS binary
WORKDIR /src
COPY . .
RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    cargo build --release --locked && cp target/release/markly-rust /markly-rust

# Runtime: the binary, public/ and resources/views/ (read at run time), and Chromium + Korean fonts for
# screenshots. No web server process: the binary serves HTTP itself.
FROM docker.io/library/debian:trixie-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-noto-cjk ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 1000 markly

WORKDIR /app
COPY --from=binary /markly-rust ./app
COPY --from=assets /app/public ./public
COPY resources/views ./resources/views
COPY docker/entrypoint.sh ./docker/entrypoint.sh
RUN mkdir -p storage && chown -R markly:markly storage

# Chromium refuses to drop its sandbox for root (support/screenshot): run as a normal user.
USER markly

ENV APP_ENV=production \
    APP_DEBUG=false \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8080 \
    DATABASE_URL=sqlite://storage/app/database.sqlite?mode=rwc&journal_mode=wal&busy_timeout=5000 \
    QUEUE_CONNECTION=database \
    CHROMIUM_PATH=/usr/bin/chromium

EXPOSE 8080
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["./app"]
