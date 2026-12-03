# The bridge as an image: `docker build -t mercurius-mcp-a2a .`, then a client of MCP runs
# `docker run -i --rm --user "$(id -u)" -e MERCURIUS_A2A_TOKEN -e MERCURIUS_KEY_FILE=/keys/agent.pem -v <folder of the key>:/keys
#  mercurius-mcp-a2a --url=https://…`. The key of Mercurius is pinned next to the key file, so the folder is writable.
# --user: the key folder keeps its owner on the host. Make the key once: `docker run --rm --user "$(id -u)" -v <folder>:/keys mercurius-mcp-a2a keygen /keys/agent.pem`.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts --ignore-platform-req=ext-*

FROM php:8.2-cli-alpine
WORKDIR /app
COPY --from=vendor /app/vendor ./vendor
COPY src ./src
COPY bin/a2a-mcp ./bin/a2a-mcp
RUN adduser -D -u 1000 bridge && mkdir /keys && chown bridge /keys
USER bridge
ENTRYPOINT ["php", "/app/bin/a2a-mcp"]
