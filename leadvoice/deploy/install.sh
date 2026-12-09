#!/usr/bin/env bash
# LeadVoice v2 installer for Ubuntu / Debian servers.
#
#   sudo bash deploy/install.sh            # first install (asks for keys)
#   sudo bash deploy/install.sh --update   # redeploy code, keep .env and leads
#
# Non-interactive: set any of these before running, e.g.
#   sudo DOMAIN=chat.example.com LE_EMAIL=you@example.com \
#        ANTHROPIC_API_KEY=... ELEVENLABS_API_KEY=... bash deploy/install.sh
#
# What it does: installs Node.js 22, copies the app to /opt/leadvoice,
# writes /opt/leadvoice/.env, runs it as a systemd service ("leadvoice"),
# and (if DOMAIN is set) puts nginx + a free Let's Encrypt HTTPS certificate
# in front of it.
set -euo pipefail

APP_NAME="leadvoice"
INSTALL_DIR="${INSTALL_DIR:-/opt/leadvoice}"
APP_USER="leadvoice"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ENV_FILE="$INSTALL_DIR/.env"
MODE="${1:-install}"

c_green=$'\e[32m'; c_yellow=$'\e[33m'; c_red=$'\e[31m'; c_bold=$'\e[1m'; c_off=$'\e[0m'
log()  { echo "${c_green}==>${c_off} ${c_bold}$*${c_off}"; }
warn() { echo "${c_yellow}WARN:${c_off} $*"; }
die()  { echo "${c_red}ERROR:${c_off} $*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "Run as root:  sudo bash deploy/install.sh"
command -v apt-get >/dev/null || die "This installer supports Ubuntu/Debian (apt-get) only."
[[ -f "$SRC_DIR/server.js" ]] || die "server.js not found in $SRC_DIR — run this from the unzipped LeadVoice folder."

INTERACTIVE=0; [[ -t 0 ]] && INTERACTIVE=1

# ---------- .env helpers (values with any characters are safe) ----------
env_get() { [[ -f "$ENV_FILE" ]] && awk -F= -v k="$1" '$1==k{sub(/^[^=]*=/,"");print;exit}' "$ENV_FILE" || true; }
env_set() {
  local key="$1" val="$2" tmp
  tmp="$(mktemp)"
  K="$key" V="$val" awk -F= 'BEGIN{k=ENVIRON["K"];v=ENVIRON["V"];done=0}
    $1==k{print k"="v;done=1;next}{print}
    END{if(!done)print k"="v}' "$ENV_FILE" > "$tmp"
  cat "$tmp" > "$ENV_FILE"; rm -f "$tmp"
}
# ask KEY "Question" [secret]  — uses env var if exported, else existing .env, else prompts
ask() {
  local key="$1" q="$2" secret="${3:-}" cur val
  cur="$(env_get "$key")"
  if [[ -n "${!key:-}" ]]; then env_set "$key" "${!key}"; return; fi
  if [[ -n "$cur" || $INTERACTIVE -eq 0 ]]; then return; fi
  if [[ -n "$secret" ]]; then read -r -s -p "$q: " val; echo; else read -r -p "$q: " val; fi
  [[ -n "$val" ]] && env_set "$key" "$val"
}

# ---------- 1. system packages ----------
log "Installing system packages"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq curl ca-certificates rsync gnupg openssl >/dev/null

# ---------- 2. Node.js ----------
node_major() { node -v 2>/dev/null | sed -E 's/^v([0-9]+).*/\1/' || echo 0; }
if ! command -v node >/dev/null || [[ "$(node_major)" -lt 18 ]]; then
  log "Installing Node.js 22"
  curl -fsSL https://deb.nodesource.com/setup_22.x | bash - >/dev/null
  apt-get install -y -qq nodejs >/dev/null
fi
log "Node $(node -v), npm $(npm -v)"

# ---------- 3. app user + files ----------
id "$APP_USER" &>/dev/null || useradd --system --home "$INSTALL_DIR" --shell /usr/sbin/nologin "$APP_USER"
mkdir -p "$INSTALL_DIR/data"
log "Copying app to $INSTALL_DIR"
rsync -a --delete \
  --exclude node_modules --exclude .env --exclude data --exclude .git \
  "$SRC_DIR"/ "$INSTALL_DIR"/

# ---------- 4. configuration ----------
if [[ ! -f "$ENV_FILE" ]]; then
  if [[ -f "$SRC_DIR/.env" ]]; then cp "$SRC_DIR/.env" "$ENV_FILE"; else cp "$INSTALL_DIR/.env.example" "$ENV_FILE"; fi
fi
chmod 600 "$ENV_FILE"

if [[ "$MODE" != "--update" ]]; then
  log "Configuration (press Enter to keep a value already in $ENV_FILE)"
  ask ANTHROPIC_API_KEY   "Claude API key (sk-ant-...)" secret
  ask ELEVENLABS_API_KEY  "ElevenLabs API key" secret
  ask ELEVENLABS_VOICE_ID "ElevenLabs voice ID [Enter = Rachel]"
  [[ "$(env_get BUSINESS_NAME)" == "Our Company" && $INTERACTIVE -eq 1 && -z "${BUSINESS_NAME:-}" ]] && env_set BUSINESS_NAME ""
  ask BUSINESS_NAME       "Business name"
  ask BUSINESS_INFO       "One paragraph about your business (services, prices, hours)"
  ask WHATSAPP_NUMBER     "WhatsApp number with country code, digits only [optional]"
  [[ "$(env_get ALLOWED_ORIGINS)" == *example.com* && -z "${ALLOWED_ORIGINS:-}" ]] && env_set ALLOWED_ORIGINS ""
  ask ALLOWED_ORIGINS     "Your website URL(s), comma-separated, e.g. https://www.mysite.com [Enter = any]"
  ask LEAD_WEBHOOK_URL    "Webhook URL for new leads (n8n/Zapier) [optional]"
  if [[ -z "${DOMAIN:-}" && $INTERACTIVE -eq 1 ]]; then
    read -r -p "Domain for this server, e.g. chat.mysite.com (DNS must point here) [Enter = skip, use IP]: " DOMAIN || true
  fi
  if [[ -n "${DOMAIN:-}" && -z "${LE_EMAIL:-}" && $INTERACTIVE -eq 1 ]]; then
    read -r -p "Email for HTTPS certificate notices: " LE_EMAIL || true
  fi
  [[ -z "$(env_get ADMIN_TOKEN)" ]] && env_set ADMIN_TOKEN "$(openssl rand -hex 24)"
  [[ -z "$(env_get BUSINESS_NAME)" ]] && env_set BUSINESS_NAME "Our Company"
  [[ -z "$(env_get ELEVENLABS_VOICE_ID)" ]] && env_set ELEVENLABS_VOICE_ID "21m00Tcm4TlvDq8ikWAM"
  [[ -z "$(env_get PORT)" ]] && env_set PORT 3000
  if [[ -n "${DOMAIN:-}" ]]; then env_set HOST 127.0.0.1; env_set PUBLIC_DOMAIN "$DOMAIN"; else env_set HOST 0.0.0.0; fi
fi

[[ -n "$(env_get ANTHROPIC_API_KEY)" ]] || warn "ANTHROPIC_API_KEY is empty — chat won't work until you set it in $ENV_FILE"
[[ -n "$(env_get ELEVENLABS_API_KEY)" ]] || warn "ELEVENLABS_API_KEY is empty — replies will be text-only"
PORT="$(env_get PORT)"; PORT="${PORT:-3000}"
DOMAIN="${DOMAIN:-$(env_get PUBLIC_DOMAIN)}"

# ---------- 5. dependencies ----------
log "Installing Node dependencies"
cd "$INSTALL_DIR"
if [[ -f package-lock.json ]]; then npm ci --omit=dev --no-audit --no-fund --loglevel=error
else npm install --omit=dev --no-audit --no-fund --loglevel=error; fi
chown -R "$APP_USER:$APP_USER" "$INSTALL_DIR"

# ---------- 6. systemd service ----------
log "Setting up systemd service '$APP_NAME'"
cat > /etc/systemd/system/$APP_NAME.service <<EOF
[Unit]
Description=LeadVoice AI voice widget
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=$APP_USER
WorkingDirectory=$INSTALL_DIR
EnvironmentFile=$ENV_FILE
ExecStart=$(command -v node) $INSTALL_DIR/server.js
Restart=always
RestartSec=3
NoNewPrivileges=true
ProtectSystem=strict
ProtectHome=true
ReadWritePaths=$INSTALL_DIR/data
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable "$APP_NAME" >/dev/null 2>&1
systemctl restart "$APP_NAME"

# ---------- 7. nginx + HTTPS (only with a domain) ----------
if [[ -n "$DOMAIN" ]]; then
  log "Configuring nginx for $DOMAIN"
  apt-get install -y -qq nginx certbot python3-certbot-nginx >/dev/null
  cat > /etc/nginx/sites-available/$APP_NAME <<EOF
server {
    listen 80;
    server_name $DOMAIN;
    client_max_body_size 64k;
    location / {
        proxy_pass http://127.0.0.1:$PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 90s;
    }
}
EOF
  ln -sf /etc/nginx/sites-available/$APP_NAME /etc/nginx/sites-enabled/$APP_NAME
  nginx -t -q && systemctl reload nginx
  if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then ufw allow 'Nginx Full' >/dev/null; fi
  if [[ ! -d /etc/letsencrypt/live/$DOMAIN ]]; then
    log "Requesting HTTPS certificate"
    if [[ -n "${LE_EMAIL:-}" ]]; then em=(-m "$LE_EMAIL"); else em=(--register-unsafely-without-email); fi
    certbot --nginx -d "$DOMAIN" --non-interactive --agree-tos --redirect "${em[@]}" \
      || warn "Certificate failed. Check the domain's DNS A record points to this server, then run: certbot --nginx -d $DOMAIN"
  fi
  BASE_URL="https://$DOMAIN"
else
  if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then ufw allow "$PORT/tcp" >/dev/null; fi
  IP="$(curl -fsS --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')"
  BASE_URL="http://$IP:$PORT"
  warn "No domain set: the widget runs over plain HTTP. Browsers block the microphone on HTTP and"
  warn "HTTPS sites can't load an HTTP widget. Re-run with DOMAIN=chat.yoursite.com for production."
fi

# ---------- 8. health check ----------
sleep 2
if curl -fsS "http://127.0.0.1:$PORT/health" >/dev/null; then
  log "LeadVoice is running"
else
  warn "Service did not answer yet. Check logs:  journalctl -u $APP_NAME -n 50 --no-pager"
fi

cat <<EOF

${c_bold}Done!${c_off}
  Demo page:   $BASE_URL/demo.html
  Health:      $BASE_URL/health

${c_bold}Add the widget to the bottom of your website's main page${c_off}
(paste just before </body>):

  <script src="$BASE_URL/widget.js" defer></script>

Useful commands:
  Logs:          journalctl -u $APP_NAME -f
  Restart:       systemctl restart $APP_NAME
  Edit settings: nano $ENV_FILE   (then restart)
  View leads:    curl -H "Authorization: Bearer \$(grep ^ADMIN_TOKEN= $ENV_FILE | cut -d= -f2)" $BASE_URL/api/leads
  Update code:   sudo bash deploy/install.sh --update
EOF
