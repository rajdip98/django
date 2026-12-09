---
name: leadvoice
description: Deploy, configure, update and troubleshoot LeadVoice — the AI voice + chat lead-capture widget (Claude replies, ElevenLabs voice) that is embedded at the bottom of a website's main page with one script tag. Use when the user asks to install LeadVoice on a server, run deploy/install.sh, add the widget to a website, change the ElevenLabs voice, business info or WhatsApp number, read captured leads, or fix the widget/server.
---

# LeadVoice

The app lives in `leadvoice/` in this repository:

| Path | What it is |
|---|---|
| `leadvoice/server.js` | Express server: `/api/chat` (Claude), `/api/tts` (ElevenLabs), `/api/config`, `/api/leads`, `/health` |
| `leadvoice/public/widget.js` | The embeddable widget (Shadow DOM, mic via browser speech recognition, ElevenLabs audio playback) |
| `leadvoice/public/demo.html` | Test page with the widget at the bottom |
| `leadvoice/deploy/install.sh` | One-shot Ubuntu/Debian installer (Node 22, systemd, nginx + HTTPS) |
| `leadvoice/.env.example` | Every setting, documented |

API keys always stay on the server in `/opt/leadvoice/.env`; the browser never sees them. Never ask the user to paste API keys into the chat. They type them into the installer prompt or into `.env` on their server.

## 1. Deploy to a server

Claude Code usually can't reach the user's server. Give the user these commands to run, and fill in their domain where you know it.

```bash
# on your computer
scp -r leadvoice root@SERVER_IP:/root/leadvoice      # or scp the zip and unzip it
ssh root@SERVER_IP
# on the server
cd /root/leadvoice
sudo DOMAIN=chat.example.com LE_EMAIL=you@example.com bash deploy/install.sh
```

- The installer asks for the Claude API key, ElevenLabs API key, voice ID, business name/info, WhatsApp number, allowed website origins and optional lead webhook. Any of these can be pre-set as environment variables for a non-interactive run, using the same names as in `.env.example`.
- **A domain is needed in production.** Point a DNS A record (e.g. `chat.example.com`) at the server first. Without HTTPS, browsers block the microphone, and HTTPS websites won't load an HTTP script.
- Without `DOMAIN`, the app serves on `http://IP:3000`, which is only good for testing.
- Redeploy after code changes: `sudo bash deploy/install.sh --update` (keeps `.env` and leads).

## 2. Add the widget to the website's main page

Paste just before `</body>` on the main page (or in the site's footer template):

```html
<script src="https://chat.example.com/widget.js" defer></script>
```

Optional attributes: `data-position="bottom-center|bottom-right|bottom-left"`, `data-label="Talk to us"`, `data-color="#16a34a"`, `data-open="true"`.

Platform hints:
- **WordPress**: Appearance → Theme File Editor → `footer.php` before `</body>`, or a "header & footer scripts" plugin (footer section).
- **Shopify**: Online Store → Themes → Edit code → `layout/theme.liquid` before `</body>`.
- **Wix / Squarespace / Webflow**: Custom code / code injection → Footer → "Body end".
- **Django template** (like `app/example_app/templates/` in this repo): add the tag at the end of the base template's `<body>`.

Then add the site's origin (e.g. `https://www.example.com,https://example.com`) to `ALLOWED_ORIGINS` in `/opt/leadvoice/.env` and run `systemctl restart leadvoice`. Otherwise other origins get 403 errors when ALLOWED_ORIGINS is set.

### Student Cart Online (https://studentcartonline.in)

- The site is static HTML on LiteSpeed shared hosting. Its source is `html_site/` on branch `ccr-6ab11cc7-fhi4ex` (PR #5). LeadVoice can't run on that hosting, so it runs on a separate VPS at `chat.studentcartonline.in` (DNS A record → VPS IP; install with `DOMAIN=chat.studentcartonline.in`).
- Widget tag in `html_site/index.html`, just before `</body>`, after `assets/site.js`:
  `<script src="https://chat.studentcartonline.in/widget.js" data-position="bottom-right" data-label="Ask us" data-color="#3b3fd8" defer></script>`
  Use `bottom-right` because the site's own "Install the app" bar sits at bottom-center. Keep the widget off the exam pages (`exams.html` and the exam portal), where full-screen anti-cheating rules apply.
- Server settings preset: `leadvoice/examples/studentcartonline.env` (business info, greeting, `en-IN`, brand colour, allowed origins, multilingual voice).

## 3. Common changes (edit `/opt/leadvoice/.env`, then `systemctl restart leadvoice`)

| Want | Setting |
|---|---|
| Different ElevenLabs voice | `ELEVENLABS_VOICE_ID` (copy the ID from ElevenLabs → Voices → ⋯ → Copy voice ID) |
| Better voice quality / other languages | `ELEVENLABS_MODEL_ID=eleven_multilingual_v2` (slower than `eleven_flash_v2_5`) |
| Hindi/Bengali/etc. mic input | `LANGUAGE=hi-IN`, `bn-IN`, `en-IN` … |
| What the assistant knows | `BUSINESS_INFO` (services, prices, hours, area, FAQs; one line) |
| Leads to WhatsApp/CRM | `LEAD_WEBHOOK_URL` → an n8n/Zapier/Make webhook that forwards to WhatsApp or a CRM |
| WhatsApp button in widget | `WHATSAPP_NUMBER` (country code + number, digits only) |
| Smarter but slower replies | `CHAT_EFFORT=medium` (default `low` for fast voice replies) |

## 4. Leads

Leads are saved to `/opt/leadvoice/data/leads.jsonl`, one JSON per line, and POSTed to `LEAD_WEBHOOK_URL` if set.

```bash
curl -H "Authorization: Bearer $(grep ^ADMIN_TOKEN= /opt/leadvoice/.env | cut -d= -f2)" https://chat.example.com/api/leads
```

## 5. Troubleshooting

Ask the user to run these and paste the output. Remind them not to paste `.env` contents.

| Symptom | Check |
|---|---|
| Widget button doesn't appear | Browser devtools console; open `https://DOMAIN/widget.js` directly; mixed content (HTTP widget on HTTPS site) |
| "Origin not allowed" | Add the exact site origin (scheme + host, no path) to `ALLOWED_ORIGINS` |
| "The assistant is unavailable" | `journalctl -u leadvoice -n 50 --no-pager` and look for a `[chat]` line (bad/missing `ANTHROPIC_API_KEY`, no credit) |
| No voice | `curl https://DOMAIN/health` shows `"voice":false` → set `ELEVENLABS_API_KEY`; `[tts] ElevenLabs 401/402` in logs → key or quota problem |
| Mic button missing | Browser lacks speech recognition (e.g. Firefox), so typing still works. Mic blocked means the site isn't on HTTPS |
| Service down | `systemctl status leadvoice`, `curl http://127.0.0.1:3000/health` on the server |
| HTTPS failed | DNS A record must point to the server, port 80 open; re-run `certbot --nginx -d DOMAIN` |

When changing the code, keep Claude replies short and spoken-style (they are read aloud). Keep the `save_lead` tool and the server-side session history: thinking blocks must be passed back unchanged.
