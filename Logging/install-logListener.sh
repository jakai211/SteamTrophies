#!/bin/bash
# Sets up distributed logging on THIS VM. Run on every VM, WITHOUT sudo:
#   bash Logging/install-logListener.sh dev  100.102.145.49
#   bash Logging/install-logListener.sh qa   <QA broker IP>
#   bash Logging/install-logListener.sh prod <PROD broker IP>
# It writes /etc/steamtrophies/logRabbitMQ.ini (this VM's environment + its cluster's broker),
# makes /var/log/steamtrophies, and installs logListener.php as the steamLogListener service.
set -e

ENVIRONMENT="${1,,}"
BROKER="${2:-}"
SERVICE="steamLogListener"
DIR="$(cd "$(dirname "$0")" && pwd)"
RUN_AS="${SUDO_USER:-$(whoami)}"
PHP="$(command -v php || true)"
CONF=/etc/steamtrophies/logRabbitMQ.ini

if [ "$RUN_AS" = "root" ]; then echo "Run this as your normal user, not root."; exit 1; fi
case "$ENVIRONMENT" in dev|qa|prod|release) ;; *) echo "Usage: bash $0 dev|qa|prod|release <broker IP>"; exit 1 ;; esac
if [ -z "$PHP" ]; then echo "php not found"; exit 1; fi
if ! "$PHP" -m | grep -qi '^amqp$'; then echo "The PHP amqp extension is missing: sudo apt install php-amqp"; exit 1; fi

sudo mkdir -p /etc/steamtrophies
if [ -f "$CONF" ]; then
    echo "$CONF already exists, keeping it:"
    grep -E "ENVIRONMENT|BROKER_HOST" "$CONF"
else
    if [ -z "$BROKER" ]; then echo "Give the broker IP: bash $0 $ENVIRONMENT <broker IP>"; exit 1; fi
    sudo tee "$CONF" > /dev/null <<INI
[logServer]
ENVIRONMENT = $ENVIRONMENT
BROKER_HOST = $BROKER
BROKER_PORT = 5672
USER = webber
PASSWORD = 123
VHOST = SteamTrophies
INI
    sudo chmod 644 "$CONF"
    echo "wrote $CONF ($ENVIRONMENT, broker $BROKER)"
fi

# one shared log folder; sticky bit so each program (DMZ, web server, listener) can add its own file
sudo mkdir -p /var/log/steamtrophies
sudo chmod 1777 /var/log/steamtrophies

sudo tee /etc/systemd/system/$SERVICE.service > /dev/null <<UNIT
[Unit]
Description=SteamTrophies distributed log listener
After=network-online.target tailscaled.service
Wants=network-online.target
StartLimitIntervalSec=0

[Service]
Type=simple
User=$RUN_AS
WorkingDirectory=$DIR
ExecStart=$PHP $DIR/logListener.php
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
UNIT

sudo systemctl daemon-reload
sudo systemctl enable --now $SERVICE
sleep 2
systemctl --no-pager status $SERVICE | head -8
echo
echo "Send a test:     php $DIR/logTest.php"
echo "Watch the log:   tail -f /var/log/steamtrophies/distributed.log"
