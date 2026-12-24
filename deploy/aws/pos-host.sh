#!/bin/sh
# Runs the POS on one small server: MariaDB, the POS itself, and Caddy for
# HTTPS, as three containers. Lives in the POS image and is copied out of it
# onto the server, so the script always matches the image it starts.
#
#   pos-host.sh init            first start: secrets, database, admin password, HTTPS
#   pos-host.sh update [image]  switch to a newer image (default: the configured one)
#   pos-host.sh status          what is running
#
# Settings come from /etc/pos-host.conf (or the file named in POS_HOST_CONF):
#   POS_IMAGE        image to run
#   POS_DOMAIN       public host name, e.g. pos.example.org
#   POS_TIMEZONE     e.g. Africa/Maseru
#   POS_DATA         directory on the data disk (default /data)
#   POS_ADMIN_PARAM  SSM parameter that receives the first admin password
#   POS_REGION       AWS region of that parameter and of the image registry
#   POS_HTTPS        "off" to skip Caddy (local trials only)
set -eu

CONF="${POS_HOST_CONF:-/etc/pos-host.conf}"
[ -f "$CONF" ] && . "$CONF"

POS_DATA="${POS_DATA:-/data}"
POS_TIMEZONE="${POS_TIMEZONE:-UTC}"
POS_HTTPS="${POS_HTTPS:-on}"
NETWORK=pos
SECRETS="$POS_DATA/config/secrets.env"
LOG_OPTS="--log-driver json-file --log-opt max-size=10m --log-opt max-file=3"

need() {
    eval "value=\${$1:-}"
    [ -n "$value" ] || { echo "pos-host: $1 is not set in $CONF" >&2; exit 1; }
}

random_hex() {
    od -An -N"$1" -tx1 /dev/urandom | tr -d ' \n'
}

write_config() {
    mkdir -p "$POS_DATA/config" "$POS_DATA/mysql" "$POS_DATA/uploads/item_pics" "$POS_DATA/logs" "$POS_DATA/caddy/data" "$POS_DATA/caddy/config"

    # Made once and kept on the data disk: replacing the server must not
    # change the key that the stored settings are encrypted with.
    if [ ! -f "$SECRETS" ]; then
        umask 077
        {
            echo "MYSQL_ROOT_PASSWORD=$(random_hex 24)"
            echo "MYSQL_PASSWORD=$(random_hex 24)"
            echo "ENCRYPTION_KEY=$(random_hex 32)"
            echo "THROTTLE_KEY=$(random_hex 32)"
        } > "$SECRETS"
        umask 022
    fi
    chmod 600 "$SECRETS"

    # The POS sits behind Caddy, so without this every visitor would appear
    # to come from Caddy's address and one person's failed sign-ins would
    # lock everyone out.
    cat > "$POS_DATA/config/apache-pos.conf" <<'CONF_EOF'
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy 10.0.0.0/8
RemoteIPInternalProxy 172.16.0.0/12
RemoteIPInternalProxy 192.168.0.0/16

# A 1 GB server: a few workers are plenty for a clinic and cannot exhaust it.
<IfModule mpm_prefork_module>
    StartServers            2
    MinSpareServers         2
    MaxSpareServers         4
    MaxRequestWorkers       12
    MaxConnectionsPerChild  500
</IfModule>
CONF_EOF

    cat > "$POS_DATA/config/php-pos.ini" <<'CONF_EOF'
upload_max_filesize = 8M
post_max_size = 10M
memory_limit = 256M
CONF_EOF

    cat > "$POS_DATA/config/Caddyfile" <<CONF_EOF
$POS_DOMAIN {
    encode gzip
    reverse_proxy pos-app:80
}
CONF_EOF

    # www-data inside the POS image. Only root can hand files to another
    # user; a local trial on a desktop is not root and does not need it.
    if [ "$(id -u)" -eq 0 ]; then
        chown -R 33:33 "$POS_DATA/uploads" "$POS_DATA/logs"
    fi
}

registry_login() {
    case "$POS_IMAGE" in
        *.dkr.ecr.*.amazonaws.com/*)
            aws ecr get-login-password --region "$POS_REGION" \
                | docker login --username AWS --password-stdin "${POS_IMAGE%%/*}" >/dev/null
            ;;
    esac
}

start_db() {
    docker inspect pos-db >/dev/null 2>&1 && { docker start pos-db >/dev/null; return; }

    # shellcheck disable=SC2086
    docker run -d --name pos-db --network "$NETWORK" --restart unless-stopped $LOG_OPTS \
        --env-file "$SECRETS" -e MYSQL_DATABASE=ospos -e MYSQL_USER=ospos -e MARIADB_AUTO_UPGRADE=1 \
        -v "$POS_DATA/mysql:/var/lib/mysql" \
        mariadb:10.11 \
        --innodb-buffer-pool-size=128M --performance-schema=OFF --max-connections=40 >/dev/null
}

start_app() {
    docker rm -f pos-app >/dev/null 2>&1 || true

    # shellcheck disable=SC2086
    docker run -d --name pos-app --network "$NETWORK" --restart unless-stopped $LOG_OPTS \
        --env-file "$SECRETS" \
        -e CI_ENVIRONMENT=production -e "ALLOWED_HOSTNAMES=$POS_DOMAIN" -e "FORCE_HTTPS=$FORCE_HTTPS" \
        -e "PHP_TIMEZONE=$POS_TIMEZONE" -e MYSQL_HOST_NAME=pos-db -e MYSQL_DB_NAME=ospos -e MYSQL_USERNAME=ospos \
        -v "$POS_DATA/uploads:/app/public/uploads" -v "$POS_DATA/logs:/app/writable/logs" \
        -v "$POS_DATA/config/apache-pos.conf:/etc/apache2/conf-enabled/zz-pos.conf:ro" \
        -v "$POS_DATA/config/php-pos.ini:/usr/local/etc/php/conf.d/zz-pos.ini:ro" \
        $APP_PORTS \
        "$POS_IMAGE" sh -c "a2enmod -q remoteip && exec apache2-foreground" >/dev/null
}

start_caddy() {
    [ "$POS_HTTPS" = "on" ] || return 0
    docker rm -f pos-caddy >/dev/null 2>&1 || true

    # shellcheck disable=SC2086
    docker run -d --name pos-caddy --network "$NETWORK" --restart unless-stopped $LOG_OPTS \
        -p 80:80 -p 443:443 -p 443:443/udp \
        -v "$POS_DATA/config/Caddyfile:/etc/caddy/Caddyfile:ro" \
        -v "$POS_DATA/caddy/data:/data" -v "$POS_DATA/caddy/config:/config" \
        caddy:2-alpine >/dev/null
}

# Asks the POS a question from inside its own container, so nothing has to be
# reachable from outside yet.
app_request() {
    docker exec -e "REQ_METHOD=$1" -e "REQ_PATH=$2" -e "REQ_HOST=$POS_DOMAIN" pos-app php -r '
        $context = stream_context_create(["http" => [
            "method"        => getenv("REQ_METHOD"),
            "header"        => "Host: " . getenv("REQ_HOST") . "\r\nX-Forwarded-Proto: https\r\n",
            "ignore_errors" => true,
            "timeout"       => 600,
        ]]);
        $body = @file_get_contents("http://127.0.0.1" . getenv("REQ_PATH"), false, $context);
        echo ($http_response_header[0] ?? "no response"), "\n", $body === false ? "" : substr($body, 0, 300), "\n";
    '
}

wait_for_app() {
    tries=0
    until app_request GET /login 2>/dev/null | head -1 | grep -q " 200 "; do
        tries=$((tries + 1))
        [ "$tries" -lt 60 ] || { echo "pos-host: the POS did not come up" >&2; docker logs --tail 40 pos-app >&2; exit 1; }
        sleep 5
    done
}

db_query() {
    . "$SECRETS"
    docker exec -i -e "MYSQL_PWD=$MYSQL_ROOT_PASSWORD" pos-db mariadb -uroot -N ospos
}

# A new database is created with a well-known admin password. Replace it
# before the POS is reachable, and hand the new one to the owner through the
# parameter store instead of printing it.
first_run() {
    marker="$POS_DATA/config/.admin-password-set"
    [ -f "$marker" ] && return 0

    echo "pos-host: creating the database"
    app_request POST /migrate | head -2

    tables=$(echo "SHOW TABLES LIKE 'ospos_employees'" | db_query | wc -l)
    [ "$tables" -eq 1 ] || { echo "pos-host: the database was not created" >&2; exit 1; }

    password=$(random_hex 12)
    hash=$(docker exec -e "NEW_PASSWORD=$password" pos-app php -r 'echo password_hash(getenv("NEW_PASSWORD"), PASSWORD_DEFAULT);')
    echo "UPDATE ospos_employees SET password = '$hash', hash_version = 2 WHERE person_id = 1" | db_query

    if [ -n "${POS_ADMIN_PARAM:-}" ]; then
        aws ssm put-parameter --region "$POS_REGION" --name "$POS_ADMIN_PARAM" --type SecureString \
            --value "$password" --overwrite >/dev/null
        echo "pos-host: admin password stored in $POS_ADMIN_PARAM"
    else
        umask 077
        echo "$password" > "$POS_DATA/config/admin-password.txt"
        umask 022
        echo "pos-host: admin password written to $POS_DATA/config/admin-password.txt"
    fi

    touch "$marker"
}

bring_up() {
    need POS_IMAGE
    need POS_DOMAIN

    if [ "$POS_HTTPS" = "on" ]; then
        FORCE_HTTPS=true
        APP_PORTS=""
    else
        FORCE_HTTPS=false
        APP_PORTS="-p ${POS_LOCAL_PORT:-8080}:80"
    fi

    write_config
    docker network inspect "$NETWORK" >/dev/null 2>&1 || docker network create "$NETWORK" >/dev/null
    registry_login
    docker pull -q "$POS_IMAGE" >/dev/null 2>&1 || docker image inspect "$POS_IMAGE" >/dev/null
    start_db
    start_app
    wait_for_app
}

case "${1:-}" in
    init)
        bring_up
        first_run
        start_caddy
        echo "pos-host: running $POS_IMAGE for $POS_DOMAIN"
        ;;
    update)
        if [ -n "${2:-}" ]; then
            POS_IMAGE="$2"
            if grep -q '^POS_IMAGE=' "$CONF" 2>/dev/null; then
                sed -i "s|^POS_IMAGE=.*|POS_IMAGE=$2|" "$CONF"
            fi
        fi
        bring_up
        # Table changes that come with the new image need the admin to sign
        # in once; the sign-in page says so when that is the case.
        start_caddy
        # Each POS image is most of a gigabyte and the system disk is small.
        # An older one can always be pulled again from the registry.
        docker image prune -af >/dev/null 2>&1 || true
        echo "pos-host: now running $POS_IMAGE"
        ;;
    status)
        docker ps --filter 'name=^pos-' --format '{{.Names}}\t{{.Image}}\t{{.Status}}'
        ;;
    *)
        echo "usage: pos-host.sh init | update [image] | status" >&2
        exit 2
        ;;
esac
