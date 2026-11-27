#!/usr/bin/env bash
# ---------------------------------------------------------------------------
# Niya <-> Awash Bank IPSec tunnel (site-to-site, IKEv2, pre-shared key)
#
# ADDS a new tunnel next to the ones already on this server (CBE, Hijra).
# It never edits, reloads or restarts an existing tunnel:
#   - the Awash settings go in their own file
#   - strongSwan is told to pick up NEW connections only (no restart)
#   - every file it touches is backed up first, and
#     awash-vpn-rollback.sh puts everything back
#   - before and after, it checks that the CBE and Hijra tunnels are unchanged
#   - it refuses to run if an existing tunnel already covers Awash's address
#
# Run on the Niya server (196.188.249.237) as root:
#   sudo bash awash-vpn-install.sh
# It asks for the pre-shared key (Awash share it privately; never by email).
#
# Settings from Awash's form "IPSec VPN Agreement Form (Site-to-Site VPN)":
#   Awash gateway   Check Point Quantum 7000, R82, 197.156.96.29
#   Encryption dom. 10.10.88.136
#   Phase 1         IKEv2, PSK, AES-256, SHA-256, DH group 14, 86400 s
#   Phase 2         ESP tunnel, AES-256, SHA-256, PFS on (group 14), 86400 s
# ---------------------------------------------------------------------------
set -euo pipefail

NAME=awash
NIYA_PUBLIC=196.188.249.237      # Niya VPN peer (public)
AWASH_PEER=197.156.96.29         # Awash VPN gateway (from Awash's form)
AWASH_HOST=10.10.88.136/32       # Awash encryption domain (from Awash's form)
NIYA_HOST=${NIYA_HOST:-172.27.250.10}   # Niya encryption domain, same host as the Hijra tunnel
OTHER_PEERS="197.156.127.97 197.156.127.98 196.188.122.81"   # CBE prod, CBE test, Hijra: only checked, never touched
IKE="aes256-sha256-modp2048"     # Phase 1: AES-256 / SHA-256 / DH group 14
ESP="aes256-sha256-modp2048"     # Phase 2: AES-256 / SHA-256 / PFS group 14

say()  { printf '\n== %s\n' "$*"; }
die()  { printf '\nSTOPPED: %s\nNothing was changed.\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "run it with sudo"
command -v ipsec >/dev/null || command -v swanctl >/dev/null || die "strongSwan is not installed on this server"
if ipsec --version 2>/dev/null | grep -qi libreswan; then
  die "this server runs Libreswan, not strongSwan. Send 'ipsec --version' to Claude for a Libreswan version."
fi

# --- Which strongSwan style do the existing tunnels use? -----------------------
MODE=""
if systemctl is-active --quiet strongswan-starter 2>/dev/null || pgrep -x starter >/dev/null; then
  MODE=legacy          # /etc/ipsec.conf + 'ipsec' command
elif systemctl is-active --quiet strongswan 2>/dev/null; then
  MODE=swanctl         # /etc/swanctl + 'swanctl' command
fi
[ -n "$MODE" ] || die "strongSwan is not running. Send 'systemctl status strongswan strongswan-starter' to Claude."
say "strongSwan style in use: $MODE"

# --- Refuse to run twice or to collide with an existing tunnel --------------
if grep -rqs -e "$AWASH_PEER" -e "${AWASH_HOST%/*}" /etc/ipsec.conf /etc/ipsec.d /etc/swanctl 2>/dev/null; then
  die "a tunnel to Awash ($AWASH_PEER / $AWASH_HOST) is already configured. Run awash-vpn-rollback.sh first if you want to redo it."
fi

# An existing tunnel whose remote network already contains 10.10.88.136 (a
# wide 10.0.0.0/8 on CBE, say) would steal Awash's traffic, or Awash would
# steal its. Check every installed IPSec policy before adding anything.
if command -v python3 >/dev/null; then
  CLASH=$(ip -4 xfrm policy 2>/dev/null | awk '/^src /{print $4}' | sort -u | python3 -c '
import sys, ipaddress
target = ipaddress.ip_network(sys.argv[1], strict=False)
for line in sys.stdin:
    line = line.strip()
    try:
        net = ipaddress.ip_network(line, strict=False)
    except ValueError:
        continue
    if net.prefixlen > 0 and net.overlaps(target):
        print(line)
' "$AWASH_HOST" || true)
  [ -z "$CLASH" ] || die "an existing tunnel already routes $CLASH, which includes Awash's $AWASH_HOST. Send 'ip xfrm policy' to Claude."
else
  echo "(python3 not found: skipped the overlap check against existing tunnels)"
fi

# --- Niya's private host must exist (CBE and Hijra use it) --------------------
if ! ip -4 addr show | grep -q "inet ${NIYA_HOST}/"; then
  echo "Addresses on this server:"; ip -4 -o addr show | awk '{print "  "$2, $4}'
  die "$NIYA_HOST is not on this server. Check which private IP the CBE tunnel uses and run again with:  sudo NIYA_HOST=<that ip> bash $0"
fi

# --- Snapshot -------------------------------------------------------------------
STAMP=$(date +%Y%m%d-%H%M%S)
BK=/root/vpn-backup-awash-$STAMP
mkdir -p "$BK"
for f in /etc/ipsec.conf /etc/ipsec.secrets /etc/ipsec.d /etc/swanctl; do
  [ -e "$f" ] && cp -a "$f" "$BK/" || true
done
status_now() {
  if [ "$MODE" = legacy ]; then ipsec statusall 2>&1 || true
  else swanctl --list-sas 2>&1 || true; fi
}
status_now > "$BK/status-before.txt"
echo "$MODE" > "$BK/mode"
declare -A BEFORE
for p in $OTHER_PEERS; do BEFORE[$p]=$(grep -c "$p" "$BK/status-before.txt" || true); done
say "Backup saved to $BK"
for p in $OTHER_PEERS; do echo "  lines for $p before: ${BEFORE[$p]}"; done

# --- swanctl safety: every loaded connection must come from a file -------------
if [ "$MODE" = swanctl ]; then
  for c in $(swanctl --list-conns 2>/dev/null | awk -F: '/^[^ ].*:/{print $1}'); do
    grep -rqs -E "^\s*${c}\s*\{" /etc/swanctl || die "connection '$c' is loaded but not in /etc/swanctl. Send 'swanctl --list-conns' to Claude."
  done
  grep -qs 'include conf.d/\*.conf' /etc/swanctl/swanctl.conf || die "/etc/swanctl/swanctl.conf does not include conf.d/*.conf. Send that file to Claude."
fi

# --- Pre-shared key -------------------------------------------------------------
read -rsp "Awash pre-shared key (shared privately by Awash): " PSK; echo
read -rsp "Type it again: " PSK2; echo
[ -n "$PSK" ] || die "empty key"
[ "$PSK" = "$PSK2" ] || die "the two keys do not match"
[ "${#PSK}" -ge 20 ] || echo "WARNING: the key is shorter than 20 characters. A longer random key is safer."
case "$PSK" in *\"*) die "the key must not contain a double quote";; esac

# --- Write the Awash connection -------------------------------------------------
umask 077
if [ "$MODE" = legacy ]; then
  mkdir -p /etc/ipsec.d
  cat > /etc/ipsec.d/$NAME.conf <<EOF
# Niya <-> Awash Bank. Added $STAMP by awash-vpn-install.sh
conn $NAME
    keyexchange=ikev2
    left=%defaultroute
    leftid=$NIYA_PUBLIC
    leftsubnet=$NIYA_HOST/32
    right=$AWASH_PEER
    rightid=$AWASH_PEER
    rightsubnet=$AWASH_HOST
    authby=secret
    ike=$IKE!
    esp=$ESP!
    ikelifetime=86400s
    lifetime=86400s
    rekeymargin=540s
    dpddelay=30s
    dpdtimeout=150s
    dpdaction=restart
    keyingtries=%forever
    auto=start
EOF
  printf '%s %s : PSK "%s"\n' "$NIYA_PUBLIC" "$AWASH_PEER" "$PSK" > /etc/ipsec.d/$NAME.secrets
  chmod 600 /etc/ipsec.d/$NAME.secrets
  chmod 644 /etc/ipsec.d/$NAME.conf
  addline() {  # append one line, adding a newline first only if the file lacks one
    grep -qx "$1" "$2" && return 0
    [ -s "$2" ] && [ "$(tail -c1 "$2")" != "" ] && echo >> "$2"
    echo "$1" >> "$2"
  }
  addline "include /etc/ipsec.d/$NAME.conf"    /etc/ipsec.conf
  addline "include /etc/ipsec.d/$NAME.secrets" /etc/ipsec.secrets

  say "Loading the Awash tunnel (existing tunnels are not restarted)"
  ipsec rereadsecrets
  ipsec update           # adds new/changed conns only; CBE and Hijra are unchanged so they are left alone
  sleep 3
  timeout 30 ipsec up $NAME || echo "(Awash did not answer yet; strongSwan keeps retrying. That is normal until Awash has configured their side.)"
else
  cat > /etc/swanctl/conf.d/$NAME.conf <<EOF
# Niya <-> Awash Bank. Added $STAMP by awash-vpn-install.sh
connections {
  $NAME {
    version = 2
    local_addrs = %any
    remote_addrs = $AWASH_PEER
    proposals = $IKE
    rekey_time = 86400s
    dpd_delay = 30s
    keyingtries = 0
    local {
      auth = psk
      id = $NIYA_PUBLIC
    }
    remote {
      auth = psk
      id = $AWASH_PEER
    }
    children {
      $NAME-net {
        local_ts  = $NIYA_HOST/32
        remote_ts = $AWASH_HOST
        esp_proposals = $ESP
        rekey_time = 86400s
        dpd_action = restart
        start_action = start
      }
    }
  }
}
secrets {
  ike-$NAME {
    id-niya  = $NIYA_PUBLIC
    id-awash = $AWASH_PEER
    secret = "$PSK"
  }
}
EOF
  chmod 600 /etc/swanctl/conf.d/$NAME.conf
  say "Loading the Awash tunnel (existing tunnels are not restarted)"
  swanctl --load-creds --noprompt
  swanctl --load-conns   # unchanged connections (CBE, Hijra) keep their tunnels
  sleep 3
  swanctl --initiate --child $NAME-net --timeout 20 || echo "(Awash did not answer yet; strongSwan keeps retrying. That is normal until Awash has configured their side.)"
fi
unset PSK PSK2

# --- Firewall: add rules for Awash only (nothing removed) -------------------------
if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  say "Firewall (ufw): allowing Awash"
  ufw allow from $AWASH_PEER to any port 500,4500 proto udp comment 'Awash IPSec IKE'
  ufw allow proto esp from $AWASH_PEER comment 'Awash IPSec ESP' 2>/dev/null \
    || echo "  (this ufw cannot open ESP by name; if the tunnel shows no traffic, ask Claude)"
  ufw allow from ${AWASH_HOST%/*} to any port 443,8443 proto tcp comment 'Awash API callbacks'
else
  say "ufw is not active: no firewall rules added. If you use another firewall, allow from $AWASH_PEER: UDP 500, UDP 4500, ESP; and from ${AWASH_HOST%/*}: TCP 443, 8443."
fi

# --- Check nothing else moved -------------------------------------------------------
status_now > "$BK/status-after.txt"

say "Result"
if [ "$MODE" = legacy ]; then ipsec status | grep -E "$NAME|Security Associations" || true
else swanctl --list-sas --ike $NAME 2>/dev/null || true; fi
CHANGED=0
for p in $OTHER_PEERS; do
  AFTER=$(grep -c "$p" "$BK/status-after.txt" || true)
  if [ "$AFTER" -lt "${BEFORE[$p]}" ]; then
    echo "WARNING: the tunnel to $p looks different from before."
    CHANGED=1
  fi
done
if [ "$CHANGED" = 1 ]; then
  echo "Compare $BK/status-before.txt and status-after.txt, or run: sudo bash awash-vpn-rollback.sh $BK"
else
  echo "CBE and Hijra tunnels: unchanged."
fi
cat <<EOF

Done. Backup: $BK
Test once Awash has configured their side:
  ping -I $NIYA_HOST ${AWASH_HOST%/*}
  curl -kv --interface $NIYA_HOST https://${AWASH_HOST%/*}/ -o /dev/null
  $( [ "$MODE" = legacy ] && echo "ipsec status $NAME" || echo "swanctl --list-sas --ike $NAME" )
  cd /var/www/<niya backend> && php artisan awash:test
Undo everything:  sudo bash awash-vpn-rollback.sh $BK
EOF
