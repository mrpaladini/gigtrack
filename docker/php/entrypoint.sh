#!/bin/sh
# GigTrack — ao subir o container: espera o MySQL, aplica as migrações e (se pedido) cria o gigadmin.
set -e
cd /var/www/html

chown -R www-data:www-data /var/www/gigtrack-arquivos 2>/dev/null || true

tries=0
until php bin/gigtrack.php status >/dev/null 2>&1; do
  tries=$((tries+1))
  if [ "$tries" -ge 30 ]; then
    echo "[gigtrack] MySQL não respondeu; seguindo mesmo assim (veja: docker compose logs db)"
    break
  fi
  echo "[gigtrack] aguardando o MySQL..."
  sleep 2
done

php bin/gigtrack.php migrar || echo "[gigtrack] falha ao aplicar migrações (veja acima)"

if [ -n "$GIGADMIN_PASSWORD" ]; then
  php bin/gigtrack.php criar-admin gigadmin "$GIGADMIN_PASSWORD" "Administrador" || true
fi

exec docker-php-entrypoint "$@"
