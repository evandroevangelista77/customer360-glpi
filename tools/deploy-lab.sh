#!/usr/bin/env bash
# Envia o plugin ao GLPI do laboratório e instala/atualiza.
#   tools/deploy-lab.sh                      → GLPI 12 do lab (/var/www/glpi)
#   GLPI_DIR=/var/www/glpi11test tools/deploy-lab.sh   → GLPI 11 de teste
set -euo pipefail
HOST="${1:-evandro@192.168.0.45}"
DIR="${GLPI_DIR:-/var/www/glpi}"
HERE="$(cd "$(dirname "$0")/.." && pwd)"
cd "$HERE"
COPYFILE_DISABLE=1 tar --exclude='.DS_Store' --exclude='.git' --exclude='docs' -czf - . | ssh "$HOST" "sudo rm -rf $DIR/plugins/customer360.new && sudo mkdir -p $DIR/plugins/customer360.new && sudo tar -xzmf - -C $DIR/plugins/customer360.new 2>/dev/null && sudo rm -rf $DIR/plugins/customer360 && sudo mv $DIR/plugins/customer360.new $DIR/plugins/customer360 && sudo chown -R www-data:www-data $DIR/plugins/customer360"
ssh "$HOST" "cd $DIR && for f in \$(find plugins/customer360 -name '*.php'); do php -l \"\$f\" >/dev/null || echo \"ERRO em \$f\"; done; sudo -u www-data php bin/console plugin:install customer360 --username=glpi -n 2>&1 | tail -3; sudo -u www-data php bin/console plugin:activate customer360 2>&1 | tail -2"
