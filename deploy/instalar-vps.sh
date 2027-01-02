#!/usr/bin/env bash
# Instala a API em um Ubuntu 24.04. Pode ser executado de novo: não sobrescreve
# o .env nem o banco. Passo a passo em doc/vps-e-r2.md.
#
#   sudo DOMAIN=api.exemplo.com EMAIL=voce@exemplo.com bash instalar-vps.sh
#
# DB_SERVER=mysql (padrão) ou mariadb: use o mesmo do servidor antigo.
set -euo pipefail

: "${DOMAIN:?Informe DOMAIN}"
EMAIL="${EMAIL:-}"
DB_SERVER="${DB_SERVER:-mysql}"
REPO="${REPO:-https://github.com/BuglivreOficial/project-root.git}"
DIR=/var/www/bug-livre
PHP=8.3

[[ $EUID -eq 0 ]] || { echo 'Execute com sudo.' >&2; exit 1; }
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+$ ]] || { echo 'DOMAIN inválido.' >&2; exit 1; }
[[ "$DB_SERVER" == mysql || "$DB_SERVER" == mariadb ]] || { echo 'DB_SERVER deve ser mysql ou mariadb.' >&2; exit 1; }

if ss -ltnpH '( sport = :80 or sport = :443 )' | grep -v nginx | grep -q .; then
    echo 'Outro programa já usa a porta 80 ou 443. Nada foi alterado.' >&2
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q nginx "$DB_SERVER-server" composer git unzip certbot python3-certbot-nginx cron \
    php$PHP-fpm php$PHP-cli php$PHP-mysql php$PHP-curl php$PHP-intl php$PHP-mbstring php$PHP-xml php$PHP-zip php$PHP-gd \
    libavif-bin

# Código
if [[ -d $DIR/.git ]]; then
    git -C "$DIR" pull --ff-only
else
    git clone "$REPO" "$DIR"
fi
COMPOSER_ALLOW_SUPERUSER=1 composer install --working-dir="$DIR" --no-dev --no-interaction --optimize-autoloader
chown -R www-data:www-data "$DIR/writable" "$DIR/public/uploads"

# Banco e .env (só na primeira vez). O banco aceita conexões apenas da própria VPS.
if [[ ! -f $DIR/.env ]]; then
    DB_PASS="$(openssl rand -hex 24)"
    mysql <<SQL
CREATE DATABASE IF NOT EXISTS buglivre CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS 'buglivre'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER 'buglivre'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON buglivre.* TO 'buglivre'@'localhost';
SQL
    install -m 640 -o root -g www-data /dev/null "$DIR/.env"
    cat > "$DIR/.env" <<ENV
CI_ENVIRONMENT = production
app.baseURL = 'https://$DOMAIN/'

database.default.hostname = localhost
database.default.database = buglivre
database.default.username = buglivre
database.default.password = $DB_PASS

NEXUS_CLIENT_ID =
NEXUS_CLIENT_SECRET =

# Mude para r2 depois de preencher as chaves abaixo.
MEDIA_DRIVER = local
R2_ENDPOINT =
R2_BUCKET =
R2_ACCESS_KEY_ID =
R2_SECRET_ACCESS_KEY =
R2_PUBLIC_URL =
ENV
fi

# PHP: CBZ de até 200 MB
cat > /etc/php/$PHP/fpm/conf.d/99-bug-livre.ini <<INI
upload_max_filesize = 200M
post_max_size = 210M
max_file_uploads = 500
memory_limit = 512M
max_execution_time = 300
expose_php = Off
INI

# Converter um CBZ em AVIF ocupa um processo por meio minuto; com 5 (o padrão), um lote travaria o leitor.
cat > /etc/php/$PHP/fpm/pool.d/zz-bug-livre.conf <<INI
[www]
pm.max_children = 12
INI

# Nginx (se o certbot já alterou o arquivo, ele é mantido)
SITE=/etc/nginx/sites-available/bug-livre
if [[ ! -f $SITE ]]; then
    IPV6=''
    grep -qs . /proc/net/if_inet6 && IPV6='listen [::]:80;'
    cat > "$SITE" <<NGINX
server {
    listen 80;
    $IPV6
    server_name $DOMAIN;
    root $DIR/public;
    index index.php;
    client_max_body_size 210m;

    location / {
        try_files \$uri /index.php\$is_args\$args;
    }

    location ~ ^/uploads/.*\.ph {
        deny all;
    }

    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_pass unix:/run/php/php$PHP-fpm.sock;
        fastcgi_read_timeout 300s;
    }

    location ~ (\.php\$|/\.(?!well-known)) {
        deny all;
    }
}
NGINX
    ln -sf "$SITE" /etc/nginx/sites-enabled/bug-livre
fi

# Tarefas diárias (ver doc/crons.md) e cópia do banco, guardada por 14 dias
install -d -m 700 /var/backups/bug-livre
cat > /etc/cron.d/bug-livre <<CRON
0 3 * * * www-data cd $DIR && php spark accounts:purge >> writable/logs/purge.log 2>&1
30 3 * * * www-data cd $DIR && php spark catalog:purge >> writable/logs/catalog-purge.log 2>&1
0 4 * * * root umask 077; mysqldump --single-transaction buglivre | gzip > /var/backups/bug-livre/\$(date +\%F).sql.gz; find /var/backups/bug-livre -name '*.sql.gz' -mtime +14 -delete
CRON

nginx -t
systemctl reload-or-restart php$PHP-fpm nginx

if command -v ufw >/dev/null && ufw status | grep -q '^Status: active'; then
    ufw allow 'Nginx Full'
fi

if [[ -n "$EMAIL" ]]; then
    certbot --nginx -d "$DOMAIN" -m "$EMAIL" --agree-tos --no-eff-email --redirect --non-interactive
else
    echo "Sem EMAIL: HTTPS não configurado. Depois rode: certbot --nginx -d $DOMAIN"
fi

echo "Pronto: $DIR. Falta importar o banco e preencher o R2 no .env (doc/vps-e-r2.md)."
