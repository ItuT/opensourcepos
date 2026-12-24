# Prepares the POS source the way the project's release build does: PHP
# packages, then the front-end assets. The asset build calls composer, so
# both tools have to be in one place.
FROM node:22-bookworm AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends php-cli php-mbstring php-xml php-curl php-zip unzip git \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /app
COPY . .

# The lock file is what gets installed; the PHP here only runs composer.
RUN composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs
RUN npm ci --no-audit --no-fund \
    && npm run build \
    && rm -rf node_modules

FROM scratch AS export
COPY --from=build /app /
