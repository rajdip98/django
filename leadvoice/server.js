// LeadVoice v2 — embeddable AI voice + chat lead-capture widget.
// Claude writes the replies, ElevenLabs speaks them, leads are saved to
// data/leads.jsonl and optionally forwarded to a webhook (n8n, Zapier, Make,
// a WhatsApp notifier, a CRM...).

// A .env file is read when the dotenv package is installed (Run NPM Install); without it the
// settings come from the environment (cPanel → Setup Node.js App → Environment variables).
try {
  await import("dotenv/config");
} catch {
  /* dotenv not installed: fine */
}
import express from "express";
import Anthropic from "@anthropic-ai/sdk";
import { randomUUID, timingSafeEqual } from "node:crypto";
import { mkdirSync, appendFileSync, readFileSync, existsSync } from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const __dirname = path.dirname(fileURLToPath(import.meta.url));

// ---------- configuration ----------
const cfg = {
  port: Number(process.env.PORT || 3000),
  host: process.env.HOST || "127.0.0.1",
  businessName: process.env.BUSINESS_NAME || "Our Company",
  businessInfo: process.env.BUSINESS_INFO || "",
  greeting:
    process.env.GREETING ||
    "Hi! I'm the virtual assistant. How can I help you today?",
  language: process.env.LANGUAGE || "en-US",
  whatsappNumber: (process.env.WHATSAPP_NUMBER || "").replace(/[^\d]/g, ""),
  accentColor: process.env.ACCENT_COLOR || "#4f46e5",
  allowedOrigins: (process.env.ALLOWED_ORIGINS || "")
    .split(",")
    .map((s) => s.trim())
    .filter(Boolean),
  claudeModel: process.env.CHAT_MODEL || "claude-opus-5-5",
  claudeEffort: process.env.CHAT_EFFORT || "low",
  elevenKey: process.env.ELEVENLABS_API_KEY || "",
  elevenVoiceId: process.env.ELEVENLABS_VOICE_ID || "21m00Tcm4TlvDq8ikWAM",
  elevenModelId: process.env.ELEVENLABS_MODEL_ID || "eleven_flash_v2_5",
  leadWebhookUrl: process.env.LEAD_WEBHOOK_URL || "",
  adminToken: process.env.ADMIN_TOKEN || "",
  dataDir: process.env.DATA_DIR || path.join(__dirname, "data"),
  // Said to visitors while the AI cannot answer (no credit, a wrong key, an outage).
  offlineReply:
    process.env.OFFLINE_REPLY ||
    "Sorry, I can't answer just now. Please write to us on the Contact page (/contact.html) and the team will reply within one working day.",
};

mkdirSync(cfg.dataDir, { recursive: true });
const LEADS_FILE = path.join(cfg.dataDir, "leads.jsonl");

const anthropic = new Anthropic(); // reads ANTHROPIC_API_KEY

// When the Claude API refuses for a reason that will not pass by itself (no credit left, a wrong
// key), the assistant rests for a while instead of asking again for every visitor, and says so once.
const REST_MS = 10 * 60 * 1000;
let restingUntil = 0;
function aiProblem(err) {
  const msg = String(err?.message || "");
  if (err instanceof Anthropic.AuthenticationError || err instanceof Anthropic.PermissionDeniedError) return "the API key is missing or wrong";
  if (/credit balance is too low/i.test(msg)) return "the Anthropic account has no credit left (console.anthropic.com → Plans & Billing)";
  return "";
}

// ---------- prompt + tool ----------
const SYSTEM_PROMPT = `You are the friendly website assistant for ${cfg.businessName}. Visitors talk to you through a voice and chat widget on the website.

About the business:
${cfg.businessInfo || "(No details were configured. Answer general questions politely and offer to have a team member follow up.)"}

How to reply:
- Your replies are read aloud by a text-to-speech voice, so write plain spoken sentences: no markdown, lists, emojis, links or code.
- Keep each reply to one to three short sentences, then ask at most one question.
- Reply in the language the visitor uses.
- Only state facts about the business that appear above. If you don't know something, say a team member will follow up.

Your goal is to help, and to capture interested visitors as leads:
- When a visitor shows interest (pricing, booking, a quote, a callback, a demo), ask for their name and the best phone or WhatsApp number, or email.
- As soon as you have a name and at least one way to contact them, call the save_lead tool once, then confirm briefly that the team will be in touch.
- Never invent contact details, and don't ask again for details the visitor already gave.`;

const TOOLS = [
  {
    name: "save_lead",
    description:
      "Save a sales lead once the visitor has given their name and at least one contact method (phone/WhatsApp or email). Call it once per visitor.",
    strict: true,
    input_schema: {
      type: "object",
      additionalProperties: false,
      properties: {
        name: { type: "string", description: "Visitor's name" },
        phone: {
          type: "string",
          description: "Phone or WhatsApp number, as given",
        },
        email: { type: "string", description: "Email address" },
        interest: {
          type: "string",
          description: "What they want (service, product, question)",
        },
        notes: {
          type: "string",
          description: "Anything else useful for the sales team",
        },
      },
      required: ["name"],
    },
  },
];

// ---------- sessions (server-side history, so thinking blocks are passed back unchanged) ----------
const SESSION_TTL_MS = 30 * 60 * 1000;
const MAX_TURNS = 40;
const sessions = new Map(); // id -> { messages, updatedAt, leadSaved, pageUrl }

function getSession(id) {
  let s = id && sessions.get(id);
  if (!s) {
    id = randomUUID();
    s = { messages: [], updatedAt: Date.now(), leadSaved: false, pageUrl: "" };
    sessions.set(id, s);
  }
  s.updatedAt = Date.now();
  return [id, s];
}

setInterval(() => {
  const cutoff = Date.now() - SESSION_TTL_MS;
  for (const [id, s] of sessions) if (s.updatedAt < cutoff) sessions.delete(id);
}, 60 * 1000).unref();

// ---------- simple per-IP rate limit ----------
const hits = new Map();
function rateLimit(limit, windowMs) {
  return (req, res, next) => {
    const key = `${req.path}|${req.ip}`;
    const now = Date.now();
    const h = hits.get(key) || { n: 0, reset: now + windowMs };
    if (now > h.reset) {
      h.n = 0;
      h.reset = now + windowMs;
    }
    h.n++;
    hits.set(key, h);
    if (h.n > limit) return res.status(429).json({ error: "Too many requests" });
    next();
  };
}
setInterval(() => {
  const now = Date.now();
  for (const [k, h] of hits) if (now > h.reset) hits.delete(k);
}, 60 * 1000).unref();

// ---------- leads ----------
async function saveLead(input, session) {
  const lead = {
    id: randomUUID(),
    createdAt: new Date().toISOString(),
    business: cfg.businessName,
    pageUrl: session.pageUrl,
    ...input,
  };
  appendFileSync(LEADS_FILE, JSON.stringify(lead) + "\n");
  console.log(`[lead] saved ${lead.id} (${lead.name})`);
  if (cfg.leadWebhookUrl) {
    fetch(cfg.leadWebhookUrl, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(lead),
      signal: AbortSignal.timeout(10000),
    }).catch((err) => console.error("[lead] webhook failed:", err.message));
  }
  return lead;
}

// ---------- Claude ----------
async function askClaude(session) {
  for (let i = 0; i < 4; i++) {
    const response = await anthropic.beta.messages.create({
      model: cfg.claudeModel,
      max_tokens: 4000,
      system: SYSTEM_PROMPT,
      tools: TOOLS,
      output_config: { effort: cfg.claudeEffort },
      betas: ["server-side-fallback-2026-07-01"],
      fallbacks: "default",
      messages: session.messages,
    });

    if (response.stop_reason === "refusal") {
      // Drop the refused turn so the conversation can continue.
      session.messages.pop();
      return "Sorry, I can't help with that here. Is there anything else I can do for you?";
    }

    session.messages.push({ role: "assistant", content: response.content });

    if (response.stop_reason !== "tool_use") {
      return response.content
        .filter((b) => b.type === "text")
        .map((b) => b.text)
        .join(" ")
        .trim();
    }

    const results = [];
    for (const block of response.content) {
      if (block.type !== "tool_use") continue;
      if (block.name === "save_lead") {
        if (session.leadSaved) {
          results.push({ type: "tool_result", tool_use_id: block.id, content: "Lead was already saved." });
        } else {
          await saveLead(block.input, session);
          session.leadSaved = true;
          results.push({ type: "tool_result", tool_use_id: block.id, content: "Lead saved." });
        }
      } else {
        results.push({ type: "tool_result", tool_use_id: block.id, content: "Unknown tool", is_error: true });
      }
    }
    session.messages.push({ role: "user", content: results });
  }
  return "Thanks! A member of our team will follow up with you shortly.";
}

// ---------- app ----------
const app = express();
app.set("trust proxy", "loopback");
app.disable("x-powered-by");
app.use(express.json({ limit: "32kb" }));

// CORS: the widget runs on your website and calls this server.
app.use((req, res, next) => {
  const origin = req.headers.origin;
  if (origin && (cfg.allowedOrigins.length === 0 || cfg.allowedOrigins.includes(origin))) {
    res.setHeader("Access-Control-Allow-Origin", origin);
    res.setHeader("Vary", "Origin");
    res.setHeader("Access-Control-Allow-Methods", "GET,POST,OPTIONS");
    res.setHeader("Access-Control-Allow-Headers", "Content-Type");
  } else if (origin && req.path.startsWith("/api/")) {
    return res.status(403).json({ error: "Origin not allowed" });
  }
  if (req.method === "OPTIONS") return res.sendStatus(204);
  next();
});

app.use(
  express.static(path.join(__dirname, "public"), {
    maxAge: "5m",
    setHeaders: (res) => res.setHeader("Cross-Origin-Resource-Policy", "cross-origin"),
  })
);

app.get("/health", (_req, res) =>
  res.json({
    ok: true,
    claude: Boolean(process.env.ANTHROPIC_API_KEY) && Date.now() >= restingUntil,
    voice: Boolean(cfg.elevenKey),
    sessions: sessions.size,
  })
);

app.get("/api/config", (_req, res) =>
  res.json({
    businessName: cfg.businessName,
    greeting: cfg.greeting,
    language: cfg.language,
    whatsappNumber: cfg.whatsappNumber,
    accentColor: cfg.accentColor,
    voice: Boolean(cfg.elevenKey),
  })
);

app.post("/api/chat", rateLimit(30, 60 * 1000), async (req, res) => {
  const text = String(req.body?.message || "").trim().slice(0, 1000);
  if (!text) return res.status(400).json({ error: "message is required" });

  const [sessionId, session] = getSession(String(req.body?.sessionId || ""));
  if (req.body?.pageUrl) session.pageUrl = String(req.body.pageUrl).slice(0, 500);
  if (session.messages.length >= MAX_TURNS * 2) {
    return res.json({
      sessionId,
      reply: "We've covered a lot! Please leave your number and our team will call you back.",
    });
  }

  if (Date.now() < restingUntil || !process.env.ANTHROPIC_API_KEY) {
    return res.json({ sessionId, reply: cfg.offlineReply, offline: true });
  }

  session.messages.push({ role: "user", content: text });
  try {
    const reply = await askClaude(session);
    res.json({ sessionId, reply, leadSaved: session.leadSaved });
  } catch (err) {
    // Remove the unanswered user turn so history stays valid.
    while (session.messages.length && session.messages.at(-1).role === "user") session.messages.pop();
    if (err instanceof Anthropic.RateLimitError) {
      console.error("[chat] rate limited by Claude API");
      return res.status(503).json({ error: "Busy, please try again in a moment." });
    }
    const problem = aiProblem(err);
    if (problem) {
      restingUntil = Date.now() + REST_MS;
      console.error(`[chat] the AI cannot answer: ${problem}. Visitors are pointed to the Contact page; trying again in 10 minutes.`);
    } else if (err instanceof Anthropic.APIError) {
      console.error(`[chat] Claude API error ${err.status}: ${String(err.message).slice(0, 300)}`);
    } else {
      console.error("[chat] error:", err?.message || err);
    }
    // A friendly answer (not an error), so the widget shows it to the visitor.
    res.json({ sessionId, reply: cfg.offlineReply, offline: true });
  }
});

app.post("/api/tts", rateLimit(40, 60 * 1000), async (req, res) => {
  if (!cfg.elevenKey) return res.status(503).json({ error: "Voice is not configured" });
  const text = String(req.body?.text || "").trim().slice(0, 1200);
  if (!text) return res.status(400).json({ error: "text is required" });

  try {
    const r = await fetch(
      `https://api.elevenlabs.io/v1/text-to-speech/${encodeURIComponent(cfg.elevenVoiceId)}?output_format=mp3_44100_128`,
      {
        method: "POST",
        headers: {
          "xi-api-key": cfg.elevenKey,
          "Content-Type": "application/json",
          Accept: "audio/mpeg",
        },
        body: JSON.stringify({
          text,
          model_id: cfg.elevenModelId,
          voice_settings: { stability: 0.5, similarity_boost: 0.75 },
        }),
        signal: AbortSignal.timeout(30000),
      }
    );
    if (!r.ok) {
      console.error(`[tts] ElevenLabs ${r.status}: ${(await r.text()).slice(0, 300)}`);
      return res.status(502).json({ error: "Voice generation failed" });
    }
    res.setHeader("Content-Type", "audio/mpeg");
    res.setHeader("Cache-Control", "no-store");
    res.send(Buffer.from(await r.arrayBuffer()));
  } catch (err) {
    console.error("[tts] error:", err.message);
    res.status(502).json({ error: "Voice generation failed" });
  }
});

// Admin: list leads. curl -H "Authorization: Bearer $ADMIN_TOKEN" https://host/api/leads
app.get("/api/leads", (req, res) => {
  const given = Buffer.from((req.headers.authorization || "").replace(/^Bearer\s+/i, ""));
  const want = Buffer.from(cfg.adminToken);
  if (!cfg.adminToken || given.length !== want.length || !timingSafeEqual(given, want)) {
    return res.status(401).json({ error: "Unauthorized" });
  }
  if (!existsSync(LEADS_FILE)) return res.json([]);
  const leads = readFileSync(LEADS_FILE, "utf8")
    .split("\n")
    .filter(Boolean)
    .map((l) => JSON.parse(l))
    .reverse();
  res.json(leads);
});

app.listen(cfg.port, cfg.host, () => {
  console.log(`LeadVoice listening on http://${cfg.host}:${cfg.port}`);
  if (!process.env.ANTHROPIC_API_KEY) console.warn("WARNING: ANTHROPIC_API_KEY is not set");
  if (!cfg.elevenKey) console.warn("WARNING: ELEVENLABS_API_KEY is not set — voice replies disabled");
  if (cfg.allowedOrigins.length === 0)
    console.warn("WARNING: ALLOWED_ORIGINS is empty — any website can use this widget");
});
