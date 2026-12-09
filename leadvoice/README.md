# LeadVoice v2: AI voice widget for your website

LeadVoice adds a **"Talk to us"** button to the bottom of your website. Visitors can speak or type. Claude answers, and an **ElevenLabs** voice reads the reply aloud. When a visitor is interested, the assistant asks for their name and phone/WhatsApp number and saves the lead.

```
Visitor's browser                      Your server (this app)
┌─────────────────────┐   /api/chat    ┌────────────────────┐ ──► Claude API
│ widget.js           │ ─────────────► │ server.js          │
│  mic → text         │   /api/tts     │  keeps API keys    │ ──► ElevenLabs TTS
│  plays voice reply  │ ◄───────────── │  saves leads       │ ──► LEAD_WEBHOOK_URL (optional)
└─────────────────────┘                └────────────────────┘
```

## Install (Ubuntu/Debian server)

1. Point a domain at your server, e.g. DNS A record `chat.mysite.com → SERVER_IP`.
2. Copy this folder to the server and run the installer:

```bash
scp -r leadvoice root@SERVER_IP:/root/
ssh root@SERVER_IP
cd /root/leadvoice
sudo DOMAIN=chat.mysite.com LE_EMAIL=you@mysite.com bash deploy/install.sh
```

The installer asks for your **Claude API key**, **ElevenLabs API key** and business details. It then installs Node.js, sets up a `leadvoice` systemd service, configures nginx with free HTTPS, and prints the embed code.

## Add it to your website

Paste this just before `</body>` on your main page:

```html
<script src="https://chat.mysite.com/widget.js" defer></script>
```

Options: `data-position="bottom-center|bottom-right|bottom-left"`, `data-label="Talk to us"`, `data-color="#16a34a"`, `data-open="true"`.

Try it first at `https://chat.mysite.com/demo.html`.

## Settings

All settings are in `/opt/leadvoice/.env` (see `.env.example`). After editing, run `systemctl restart leadvoice`.

- `ELEVENLABS_VOICE_ID`: pick any voice in ElevenLabs (Voices → ⋯ → Copy voice ID)
- `BUSINESS_INFO`: what the assistant may tell visitors
- `ALLOWED_ORIGINS`: your website address(es); other sites are blocked
- `LEAD_WEBHOOK_URL`: send each lead to n8n/Zapier/Make (e.g. to WhatsApp or a CRM)
- `WHATSAPP_NUMBER`: shows a WhatsApp button in the widget

## Run locally

```bash
cp .env.example .env   # fill in the keys, set ALLOWED_ORIGINS= (empty) for local testing
npm install
npm start              # http://127.0.0.1:3000/demo.html
```

## Useful commands

```bash
journalctl -u leadvoice -f                 # logs
systemctl restart leadvoice                # restart
sudo bash deploy/install.sh --update       # deploy new code, keep settings and leads
curl -H "Authorization: Bearer $(grep ^ADMIN_TOKEN= /opt/leadvoice/.env | cut -d= -f2)" https://chat.mysite.com/api/leads
```

Notes: the microphone needs HTTPS and a browser with speech recognition (Chrome, Edge, Safari); in other browsers, visitors can type. Chat sessions are kept in memory for 30 minutes, so restarting the service clears ongoing chats but not saved leads.
