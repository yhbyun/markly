# Frontend assets.
FROM docker.io/library/node:22-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.ts tsconfig.json ./
COPY resources ./resources
RUN npm run build

# One static binary: the Go code and the views (embedded).
FROM docker.io/library/golang:1.27-trixie AS binary
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/app .

# Runtime: the binary, public/, and Chromium + Korean fonts for screenshots. No PHP, no web server.
FROM docker.io/library/debian:trixie-slim
RUN apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-noto-cjk ca-certificates curl \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 1000 markly

WORKDIR /app
COPY --from=binary /out/app ./app
COPY --from=assets /app/public ./public
COPY docker/entrypoint.sh ./docker/entrypoint.sh
RUN mkdir -p storage && chown -R markly:markly storage

# Chromium refuses to drop its sandbox for root (support/screenshot): run as a normal user.
USER markly

ENV APP_ENV=production \
    APP_DEBUG=false \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8080 \
    DATABASE_URL=sqlite:storage/database.sqlite \
    CHROMIUM_PATH=/usr/bin/chromium

EXPOSE 8080
ENTRYPOINT ["docker/entrypoint.sh"]
CMD ["./app"]
