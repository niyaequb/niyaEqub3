#!/usr/bin/env bash
# Removes the Awash tunnel added by awash-vpn-install.sh. Leaves CBE and Hijra alone.
#   sudo bash awash-vpn-rollback.sh /root/vpn-backup-awash-YYYYMMDD-HHMMSS
set -uo pipefail
NAME=awash
AWASH_PEER=197.156.96.29
AWASH_HOST=10.10.88.136
[ "$(id -u)" = 0 ] || { echo "Run with sudo"; exit 1; }

if [ -f /etc/ipsec.d/$NAME.conf ]; then
  ipsec down $NAME 2>/dev/null
  sed -i "\#^include /etc/ipsec.d/$NAME.conf\$#d"    /etc/ipsec.conf
  sed -i "\#^include /etc/ipsec.d/$NAME.secrets\$#d" /etc/ipsec.secrets
  rm -f /etc/ipsec.d/$NAME.conf /etc/ipsec.d/$NAME.secrets
  ipsec rereadsecrets
  ipsec update
  echo "Awash tunnel removed (ipsec.conf style)."
fi
if [ -f /etc/swanctl/conf.d/$NAME.conf ]; then
  swanctl --terminate --ike $NAME --timeout 10 2>/dev/null
  rm -f /etc/swanctl/conf.d/$NAME.conf
  swanctl --load-conns
  swanctl --load-creds --noprompt
  echo "Awash tunnel removed (swanctl style)."
fi
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  ufw delete allow from $AWASH_PEER to any port 500,4500 proto udp 2>/dev/null
  ufw delete allow proto esp from $AWASH_PEER 2>/dev/null
  ufw delete allow from $AWASH_HOST to any port 443,8443 proto tcp 2>/dev/null
  echo "Awash firewall rules removed."
fi
[ -n "${1:-}" ] && echo "Original files are still in $1 if you need to compare."
ipsec status 2>/dev/null | head -5 || swanctl --list-sas 2>/dev/null | head -5
