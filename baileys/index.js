const path = require("path");
const fs = require("fs");
const https = require("https");

// Load shared Laravel root .env (fallback to local .env if present)
require("dotenv").config({ path: path.resolve(__dirname, "../.env") });
if (fs.existsSync(path.resolve(__dirname, ".env"))) {
  require("dotenv").config({
    path: path.resolve(__dirname, ".env"),
    override: true,
  });
}

const express = require("express");
const qrcode = require("qrcode");
const axios = require("axios");
const pLimit = require("p-limit");
const {
  default: makeWASocket,
  Browsers,
  useMultiFileAuthState,
  fetchLatestBaileysVersion,
  fetchLatestWaWebVersion,
  DisconnectReason,
  downloadMediaMessage,
} = require("@whiskeysockets/baileys");

// Storage directory for incoming WhatsApp media files
const MEDIA_DIR = path.resolve(__dirname, "..", "storage", "app", "public", "whatsapp_media");
function ensureMediaDir(subfolder = "") {
  const target = subfolder ? path.join(MEDIA_DIR, subfolder) : MEDIA_DIR;
  if (!fs.existsSync(target)) {
    fs.mkdirSync(target, { recursive: true });
  }
  return target;
}

// ===== Configuration (Unified with Laravel .env) =====
function resolvePort() {
  if (process.env.BAILEYS_V7_PORT) return Number(process.env.BAILEYS_V7_PORT);
  if (process.env.PORT) return Number(process.env.PORT);
  if (process.env.BAILEYS_V7_API_URL) {
    try {
      const parsed = new URL(process.env.BAILEYS_V7_API_URL);
      if (parsed.port) return Number(parsed.port);
    } catch (_) {}
  }
  return 3000;
}

const PORT = resolvePort();
const HOST = process.env.BAILEYS_V7_HOST || "127.0.0.1";
const API_TOKEN = process.env.BAILEYS_V7_API_KEY || process.env.API_TOKEN || "";
const APP_NAME = process.env.APP_NAME || "WA-Gateway";
const WEBHOOK_URL =
  process.env.BAILEYS_V7_WEBHOOK_URL ||
  process.env.WEBHOOK_URL ||
  (process.env.APP_URL
    ? `${process.env.APP_URL.replace(/\/+$/, "")}/webhook/baileys-v7`
    : null);
const WEBHOOK_INSECURE =
  String(process.env.BAILEYS_V7_WEBHOOK_INSECURE ?? "false") === "true";

const SESSIONS_DIR = path.resolve(
  __dirname,
  process.env.BAILEYS_V7_SESSIONS_DIR || "../storage/app/baileys-sessions"
);
const WEBHOOK_LOG_DIR = path.resolve(
  __dirname,
  process.env.WEBHOOK_LOG_DIR || "../storage/logs/baileys"
);

if (!fs.existsSync(SESSIONS_DIR)) {
  fs.mkdirSync(SESSIONS_DIR, { recursive: true });
}

const httpsAgent = WEBHOOK_INSECURE
  ? new https.Agent({ rejectUnauthorized: false })
  : undefined;

const mask = (s) =>
  typeof s === "string" ? s.replace(/(\d{3})\d+(\d{3})/, "$1******$2") : "";

function isValidSessionId(id) {
  return (
    typeof id === "string" &&
    id.trim().length > 0 &&
    !id.includes("..") &&
    !id.includes("/") &&
    !id.includes("\\")
  );
}

function getSessionPath(id) {
  return path.join(SESSIONS_DIR, id);
}

function formatJid(target) {
  if (typeof target !== "string") return "";
  target = target.trim();
  if (!target) return "";

  // Explicitly ignore / disallow status broadcast and newsletters
  if (
    target === "status@broadcast" ||
    target.endsWith("@broadcast") ||
    target.endsWith("@newsletter")
  ) {
    return "";
  }

  // Already a full WhatsApp JID (personal or group)
  if (target.endsWith("@s.whatsapp.net") || target.endsWith("@g.us")) {
    return target;
  }

  if (target.includes("@")) {
    return target;
  }

  // Group JID without suffix (e.g. 120363025123456789 or 628123456789-1612345678)
  if (target.includes("-") || target.length >= 17) {
    return `${target}@g.us`;
  }

  // Personal phone number: remove non-digits
  const digits = target.replace(/[^0-9]/g, "");
  return `${digits}@s.whatsapp.net`;
}

// ===== Express App =====
const app = express();
app.use(express.json());

// Health endpoint (for PM2 / Laravel monitoring)
app.get("/health", (req, res) => {
  const activeIds = Object.keys(clients);
  const connectedIds = activeIds.filter((id) => Boolean(status[id]));
  res.json({
    status: true,
    service: "wa-gateway-baileys",
    uptime: Math.floor(process.uptime()),
    webhookUrl: WEBHOOK_URL,
    sessionsDir: SESSIONS_DIR,
    activeSessions: activeIds.length,
    connectedSessions: connectedIds.length,
    connectedIds,
  });
});

// Bearer token middleware for /api/*
app.use((req, res, next) => {
  if (req.path.startsWith("/api")) {
    if (!API_TOKEN) {
      return res
        .status(500)
        .json({ status: false, error: "BAILEYS_V7_API_KEY not configured" });
    }
    if (req.headers.authorization !== `Bearer ${API_TOKEN}`) {
      return res.status(401).json({ status: false, error: "Unauthorized" });
    }
  }
  next();
});

const clients = {};
const qrCodes = {};
const status = {};
const accountsInfo = {};
const lastErrors = {};
const reconnectTimers = {};
const retryCounts = {};
const clientGenerations = {};
const sendQueues = {};
const MAX_RECONNECT_RETRIES = Number(process.env.BAILEYS_MAX_RETRIES ?? 5);

let cachedWaVersion = null;
let cachedWaVersionAt = 0;

// ===== Webhook Helper =====
async function sendWebhook(data) {
  if (!WEBHOOK_URL) {
    console.error("Failed to send webhook: WEBHOOK_URL not defined");
    return false;
  }

  const retries = Number(process.env.WEBHOOK_RETRIES ?? 3);
  const baseBackoff = Number(process.env.WEBHOOK_BACKOFF_MS ?? 1000);
  const webhookLogEnabled =
    String(process.env.WEBHOOK_LOG_ENABLED ?? "true") === "true";

  let logFile = null;
  if (webhookLogEnabled) {
    const today = new Date().toISOString().slice(0, 10);
    logFile = path.join(WEBHOOK_LOG_DIR, `webhook-${today}.log`);
    try {
      fs.mkdirSync(WEBHOOK_LOG_DIR, { recursive: true });
    } catch (_) {}
  }

  const entryBase = {
    time: new Date().toISOString(),
    url: WEBHOOK_URL,
    payload: data,
  };

  for (let attempt = 1; attempt <= retries; attempt++) {
    try {
      const res = await axios({
        method: "POST",
        url: WEBHOOK_URL,
        data,
        timeout: 10000,
        httpsAgent,
      });

      if (webhookLogEnabled && logFile) {
        const logEntry = {
          ...entryBase,
          attempt,
          status: res.status,
          responseData: res.data,
        };
        try {
          fs.appendFileSync(logFile, JSON.stringify(logEntry) + "\n");
        } catch (_) {}
      }

      console.log(`Webhook [${data.event}] sent to ${WEBHOOK_URL} (attempt ${attempt})`);
      return true;
    } catch (err) {
      const errMsg = err?.response
        ? `status ${err.response.status}`
        : err?.message;

      if (webhookLogEnabled && logFile) {
        const logEntry = {
          ...entryBase,
          attempt,
          error: errMsg,
        };
        try {
          fs.appendFileSync(logFile, JSON.stringify(logEntry) + "\n");
        } catch (_) {}
      }

      if (attempt < retries) {
        const wait = baseBackoff * Math.pow(2, attempt - 1);
        console.warn(
          `Webhook [${data.event}] failed (attempt ${attempt}), retrying in ${wait}ms:`,
          errMsg
        );
        await new Promise((r) => setTimeout(r, wait));
      } else {
        console.error(
          `Failed to send webhook [${data.event}] after ${retries} attempts:`,
          errMsg
        );
      }
    }
  }
  return false;
}

// ===== Per-Account Send Queue (concurrency 1 + 700ms delay) =====
function ensureQueue(id) {
  if (!sendQueues[id]) {
    const limit = pLimit(1);
    sendQueues[id] = {
      limit,
      lastPromise: Promise.resolve(),
    };
  }
  return sendQueues[id];
}

async function enqueueSend(id, fn) {
  const q = ensureQueue(id);
  const run = q.lastPromise.catch(() => {}).then(() =>
    q.limit(async () => {
      const res = await fn();
      await new Promise((r) => setTimeout(r, 700));
      return res;
    })
  );
  q.lastPromise = run;
  return run;
}

// ===== Baileys Client Lifecycle =====
async function getWaVersion() {
  const sixHoursMs = 6 * 60 * 60 * 1000;
  if (cachedWaVersion && Date.now() - cachedWaVersionAt < sixHoursMs) {
    return cachedWaVersion;
  }

  // Primary: fetch live WhatsApp Web revision directly from web.whatsapp.com/sw.js
  // (avoids 405 Connection Failure when Baileys GitHub Defaults/index.ts lags behind live WA)
  try {
    const waWebResult = await Promise.race([
      fetchLatestWaWebVersion(),
      new Promise((_, reject) =>
        setTimeout(() => reject(new Error("fetchLatestWaWebVersion timeout")), 4000)
      ),
    ]);
    if (waWebResult && waWebResult.isLatest && Array.isArray(waWebResult.version)) {
      cachedWaVersion = waWebResult.version;
      cachedWaVersionAt = Date.now();
      console.log("Resolved live WA Web version:", cachedWaVersion.join("."));
      return cachedWaVersion;
    }
  } catch (e) {
    console.warn("fetchLatestWaWebVersion failed:", e.message);
  }

  // Fallback: fetchLatestBaileysVersion from GitHub
  try {
    const result = await Promise.race([
      fetchLatestBaileysVersion(),
      new Promise((_, reject) =>
        setTimeout(() => reject(new Error("fetchLatestBaileysVersion timeout")), 4000)
      ),
    ]);
    if (result && Array.isArray(result.version)) {
      cachedWaVersion = result.version;
      cachedWaVersionAt = Date.now();
      return cachedWaVersion;
    }
  } catch (e) {
    console.warn("Using default WA version (fetch failed):", e.message);
  }
  return cachedWaVersion || undefined;
}

function clearReconnectTimer(id) {
  if (reconnectTimers[id]) {
    clearTimeout(reconnectTimers[id]);
    delete reconnectTimers[id];
  }
}

function destroyClientSocket(id) {
  clearReconnectTimer(id);
  clientGenerations[id] = (clientGenerations[id] || 0) + 1;
  const oldSock = clients[id];
  if (oldSock) {
    try {
      oldSock.ev?.removeAllListeners?.();
    } catch (_) {}
    try {
      if (typeof oldSock.end === "function") {
        oldSock.end(undefined);
      } else if (oldSock.ws && typeof oldSock.ws.close === "function") {
        oldSock.ws.close();
      }
    } catch (_) {}
    delete clients[id];
  }
  status[id] = false;
  qrCodes[id] = null;
}

async function createClient(id, options = {}) {
  const { reset = false } = options;
  const authPath = getSessionPath(id);

  destroyClientSocket(id);

  if (reset) {
    try {
      if (fs.existsSync(authPath)) {
        fs.rmSync(authPath, { recursive: true, force: true });
      }
    } catch (_) {}
    retryCounts[id] = 0;
    lastErrors[id] = null;
    delete accountsInfo[id];
  }

  if (!fs.existsSync(authPath)) {
    fs.mkdirSync(authPath, { recursive: true });
  }

  const gen = (clientGenerations[id] = (clientGenerations[id] || 0) + 1);
  const { state, saveCreds } = await useMultiFileAuthState(authPath);
  const version = await getWaVersion();

  const socketConfig = {
    auth: state,
    printQRInTerminal: false,
    syncFullHistory: false,
    browser: Browsers.macOS(APP_NAME),
  };
  if (version) {
    socketConfig.version = version;
  }

  const sock = makeWASocket(socketConfig);

  clients[id] = sock;
  status[id] = false;
  qrCodes[id] = null;

  sock.ev.on("connection.update", async (update) => {
    if (clientGenerations[id] !== gen) return;
    const { connection, qr, lastDisconnect } = update;

    if (qr) {
      try {
        retryCounts[id] = 0;
        lastErrors[id] = null;
        const qrBase64 = await qrcode.toDataURL(qr);
        qrCodes[id] = qrBase64;
        console.log(`QR for ${id} ready`);
        await sendWebhook({
          sessionId: id,
          event: "qrcode.updated",
          data: {
            qr: qrBase64,
            status: "qr",
          },
          time: new Date().toISOString(),
        });
      } catch (e) {
        console.error(e);
      }
    }

    if (connection === "open") {
      status[id] = true;
      qrCodes[id] = null;
      retryCounts[id] = 0;
      lastErrors[id] = null;
      try {
        const user = sock.user || {};
        const number = user.id ? user.id.split(":")[0] : "";
        accountsInfo[id] = {
          id,
          number,
          name: user.name || "",
          connectedAt: new Date().toISOString(),
          status: "connected",
        };
        await sendWebhook({
          sessionId: id,
          event: "connection.update",
          data: accountsInfo[id],
          time: new Date().toISOString(),
        });
        console.log(`Account ${id} connected (${mask(number)})`);
      } catch (e) {
        console.error(e);
      }
    }

    if (connection === "close") {
      status[id] = false;
      const hadQr = Boolean(qrCodes[id]);
      const reason =
        lastDisconnect?.error?.output?.statusCode ??
        lastDisconnect?.error?.statusCode ??
        null;
      const reasonMsg =
        lastDisconnect?.error?.message ||
        (reason ? `Status code ${reason}` : "Connection closed");
      lastErrors[id] = reason ? `${reasonMsg} (code ${reason})` : reasonMsg;

      // If WhatsApp rejects client version with 405, clear cached version so next attempt fetches fresh
      if (reason === 405) {
        cachedWaVersion = null;
        cachedWaVersionAt = 0;
      }

      const isQrTimeout =
        hadQr &&
        (reason === DisconnectReason.timedOut ||
          /qr refs/i.test(reasonMsg));
      // Note: Do NOT include DisconnectReason.badSession (500) here because Baileys
      // maps generic stream errors such as "Stream Errored (ack)" to 500 even when
      // session credentials are still completely valid.
      const terminalCredentialReasons = [
        DisconnectReason.loggedOut,           // 401
        DisconnectReason.forbidden,           // 403
        DisconnectReason.multideviceMismatch, // 411
      ];
      const isTerminalCreds = terminalCredentialReasons.includes(reason);
      const isConflict = reason === DisconnectReason.connectionReplaced; // 440

      if (isTerminalCreds) {
        console.log(`Session ${id} logged out/invalid (${lastErrors[id]})`);
        try {
          fs.rmSync(authPath, { recursive: true, force: true });
        } catch (_) {}
        delete clients[id];
        delete status[id];
        delete accountsInfo[id];
        qrCodes[id] = null;
        retryCounts[id] = 0;
        await sendWebhook({
          sessionId: id,
          event: "connection.update",
          data: {
            status: "disconnected",
            reason,
            error: lastErrors[id],
          },
          time: new Date().toISOString(),
        });
      } else if (isConflict || isQrTimeout) {
        console.log(`Session ${id} closed (${lastErrors[id]}), stopping retries`);
        delete clients[id];
        delete status[id];
        qrCodes[id] = null;
        retryCounts[id] = 0;
        await sendWebhook({
          sessionId: id,
          event: "connection.update",
          data: {
            status: "disconnected",
            reason,
            error: lastErrors[id],
          },
          time: new Date().toISOString(),
        });
      } else {
        retryCounts[id] = (retryCounts[id] || 0) + 1;
        if (retryCounts[id] <= MAX_RECONNECT_RETRIES) {
          const delay =
            reason === DisconnectReason.restartRequired
              ? 1000
              : Math.min(2000 * retryCounts[id], 10000);
          console.log(
            `Reconnecting ${id} (attempt ${retryCounts[id]}/${MAX_RECONNECT_RETRIES}, reason: ${reason ?? "unknown"} - ${reasonMsg})...`
          );
          clearReconnectTimer(id);
          reconnectTimers[id] = setTimeout(() => {
            delete reconnectTimers[id];
            if (clientGenerations[id] === gen) {
              createClient(id).catch((err) => {
                console.error(`Reconnect error for ${id}:`, err.message);
              });
            }
          }, delay);
        } else {
          console.error(
            `Session ${id} stopped after ${MAX_RECONNECT_RETRIES} reconnect attempts (${lastErrors[id]})`
          );
          delete clients[id];
          delete status[id];
          qrCodes[id] = null;
          retryCounts[id] = 0;
          await sendWebhook({
            sessionId: id,
            event: "connection.update",
            data: {
              status: "disconnected",
              reason,
              error: lastErrors[id],
            },
            time: new Date().toISOString(),
          });
        }
      }
    }
  });

  // Delivery / read status updates for sent messages
  sock.ev.on("messages.update", async (updates) => {
    try {
      for (const item of updates) {
        if (!item?.key?.id || item?.update?.status == null) continue;
        await sendWebhook({
          sessionId: id,
          event: "messages.update",
          data: {
            messages: {
              id: item.key.id,
              status: item.update.status,
            },
          },
          time: new Date().toISOString(),
        });
      }
    } catch (e) {
      console.error(e);
    }
  });

  // Incoming messages (Personal and Group)
  sock.ev.on("messages.upsert", async ({ messages }) => {
    try {
      const msg = messages[0];
      if (!msg || msg.key.fromMe) return;

      const remoteJid = msg.key.remoteJid || "";

      // Exclude WhatsApp Status / Stories, broadcasts, and newsletters
      if (
        !remoteJid ||
        remoteJid === "status@broadcast" ||
        remoteJid.endsWith("@broadcast") ||
        remoteJid.endsWith("@newsletter")
      ) {
        return;
      }

      const isGroup = remoteJid.endsWith("@g.us");
      const senderJid = isGroup ? (msg.key.participant || remoteJid) : remoteJid;
      const cleanSender = senderJid.replace(/@.*$/, "");
      const senderName = msg.pushName || null;

      // Quoted / in-reply-to message id
      const quotedStanzaId =
        msg.message?.extendedTextMessage?.contextInfo?.stanzaId ||
        msg.message?.imageMessage?.contextInfo?.stanzaId ||
        msg.message?.videoMessage?.contextInfo?.stanzaId ||
        msg.message?.documentMessage?.contextInfo?.stanzaId ||
        null;

      // Try resolving LID to actual phone number if sender is @lid
      let resolvedPn = null;
      if (senderJid && senderJid.endsWith("@lid") && sock.signalRepository?.lidMapping?.getPNForLID) {
        try {
          const res = await sock.signalRepository.lidMapping.getPNForLID([senderJid]);
          if (res && res[0]?.pn) {
            resolvedPn = res[0].pn;
          }
        } catch (_) {}
      }

      // Detect media message type
      let mediaType = null;
      let mediaPath = null;
      let mediaName = null;
      const m = msg.message;
      let mediaMessageObj = null;

      if (m?.imageMessage) {
        mediaType = "image";
        mediaMessageObj = m.imageMessage;
      } else if (m?.documentMessage) {
        mediaType = "document";
        mediaMessageObj = m.documentMessage;
        mediaName = m.documentMessage.fileName || "dokumen";
      } else if (m?.videoMessage) {
        mediaType = "video";
        mediaMessageObj = m.videoMessage;
      } else if (m?.audioMessage) {
        mediaType = "audio";
        mediaMessageObj = m.audioMessage;
      } else if (m?.stickerMessage) {
        mediaType = "sticker";
        mediaMessageObj = m.stickerMessage;
      }

      let text =
        m?.conversation ||
        m?.extendedTextMessage?.text ||
        m?.imageMessage?.caption ||
        m?.videoMessage?.caption ||
        m?.documentMessage?.caption ||
        null;

      // Fallback label if text caption is empty but media is present
      if (!text && mediaType) {
        if (mediaType === "image") text = "[Foto / Gambar]";
        else if (mediaType === "document") text = `[Dokumen: ${mediaName || "File"}]`;
        else if (mediaType === "audio") text = "[Pesan Suara / Audio]";
        else if (mediaType === "video") text = "[Video]";
        else if (mediaType === "sticker") text = "[Stiker]";
      }

      // Ignore non-text, non-media events (e.g. protocol messages)
      if (!text && !mediaType) return;

      // Attempt to download and store media file locally
      if (mediaType && mediaMessageObj) {
        try {
          const buffer = await downloadMediaMessage(
            msg,
            "buffer",
            {},
            {
              logger: { level: "silent", info: () => {}, warn: () => {}, error: () => {}, trace: () => {}, debug: () => {} },
              reuploadRequest: sock.updateMediaMessage,
            }
          );

          if (buffer && buffer.length > 0) {
            const today = new Date().toISOString().slice(0, 7); // e.g. "2026-11"
            const subDir = ensureMediaDir(today);

            // Determine file extension
            let ext = "bin";
            const mime = (mediaMessageObj.mimetype || "").toLowerCase();
            if (mediaType === "image") {
              ext = mime.includes("png") ? "png" : (mime.includes("webp") ? "webp" : "jpg");
            } else if (mediaType === "document") {
              if (mediaName && mediaName.includes(".")) {
                ext = mediaName.split(".").pop().toLowerCase();
              } else if (mime.includes("pdf")) {
                ext = "pdf";
              } else if (mime.includes("word") || mime.includes("docx")) {
                ext = "docx";
              } else if (mime.includes("excel") || mime.includes("xlsx")) {
                ext = "xlsx";
              }
            } else if (mediaType === "audio") {
              ext = mime.includes("mp4") || mime.includes("m4a") ? "m4a" : "ogg";
            } else if (mediaType === "video") {
              ext = "mp4";
            } else if (mediaType === "sticker") {
              ext = "webp";
            }

            const cleanMsgId = (msg.key.id || Date.now().toString()).replace(/[^a-zA-Z0-9_-]/g, "");
            const fileName = `${Date.now()}_${cleanMsgId}.${ext}`;
            const fullFilePath = path.join(subDir, fileName);

            fs.writeFileSync(fullFilePath, buffer);
            mediaPath = `whatsapp_media/${today}/${fileName}`;
            if (!mediaName) {
              mediaName = fileName;
            }
          }
        } catch (downloadErr) {
          console.warn(`[${id}] Failed to download media for message ${msg.key.id}:`, downloadErr.message);
        }
      }

      await sendWebhook({
        sessionId: id,
        event: "messages.upsert",
        data: {
          messages: {
            id: msg.key.id,
            from: remoteJid,
            sender: cleanSender,
            senderJid: senderJid,
            senderName: senderName,
            isGroup: isGroup,
            text,
            status: "received",
            quotedId: quotedStanzaId,
            phoneNumber: resolvedPn ? resolvedPn.replace(/@.*$/, "") : null,
            mediaType: mediaType,
            mediaPath: mediaPath,
            mediaName: mediaName,
          },
        },
        timestamp: msg.messageTimestamp,
      });
    } catch (e) {
      console.error(e);
    }
  });

  sock.ev.on("creds.update", saveCreds);

  return sock;
}

async function ensureClient(id) {
  if (clients[id]) return clients[id];
  return await createClient(id);
}

async function waitForConnectOrQr(id, timeoutMs = 8000) {
  const interval = 250;
  let waited = 0;
  while (waited < timeoutMs) {
    if (status[id] || qrCodes[id]) break;
    if (!clients[id] && !reconnectTimers[id]) break;
    await new Promise((r) => setTimeout(r, interval));
    waited += interval;
  }
}

// Auto-restore saved sessions on startup
async function restoreSavedSessions() {
  if (!fs.existsSync(SESSIONS_DIR)) return;
  const entries = fs.readdirSync(SESSIONS_DIR, { withFileTypes: true });
  for (const entry of entries) {
    if (!entry.isDirectory()) continue;
    const id = entry.name;
    const credsFile = path.join(SESSIONS_DIR, id, "creds.json");
    if (fs.existsSync(credsFile)) {
      console.log(`Restoring saved session: ${id}`);
      try {
        await createClient(id);
        await new Promise((r) => setTimeout(r, 500));
      } catch (e) {
        console.error(`Failed to restore session ${id}:`, e.message);
      }
    }
  }
}

// ===== API Routes =====
app.post("/api/sessions/create", async (req, res) => {
  const { id, reset } = req.body;
  if (!isValidSessionId(id)) {
    return res.status(400).json({ status: false, message: "valid id required" });
  }
  try {
    retryCounts[id] = 0;
    lastErrors[id] = null;
    await createClient(id, { reset: Boolean(reset) });
    await waitForConnectOrQr(id, Number(process.env.SESSION_CREATE_WAIT_MS ?? 6000));

    const connected = Boolean(status[id]);
    const qr = qrCodes[id] || null;
    res.json({
      status: true,
      id,
      connected,
      qr,
      hasQr: Boolean(qr),
      connecting: Boolean(clients[id] || reconnectTimers[id]),
      lastError: lastErrors[id] || null,
      message: connected
        ? `Account ${id} connected.`
        : qr
          ? `QR code for ${id} ready. Scan QR to connect.`
          : `Account ${id} created. Waiting for QR to connect.`,
    });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.get("/api/sessions/:id/validate", async (req, res) => {
  const id = req.params.id;
  if (!isValidSessionId(id)) {
    return res.status(400).json({ status: false, message: "valid id required" });
  }
  try {
    const authPath = getSessionPath(id);
    const sessionExists = fs.existsSync(authPath);
    const isConnected = Boolean(clients[id] && status[id]);
    const isConnecting = Boolean(!isConnected && (clients[id] || reconnectTimers[id]));
    const qr = qrCodes[id] || null;
    const hasCreds =
      sessionExists && fs.existsSync(path.join(authPath, "creds.json"));

    let valid = false;
    let message = "session not found";
    if (isConnected) {
      valid = true;
      message = "connected";
    } else if (qr) {
      valid = true;
      message = "waiting for QR scan";
    } else if (isConnecting) {
      valid = true;
      message = "connecting";
    } else if (hasCreds) {
      valid = true;
      message = "credentials present (not connected)";
    } else if (sessionExists) {
      valid = false;
      message = "session folder exists but no credentials found";
    }

    res.json({
      status: true,
      event: "connection.update",
      data: {
        status: isConnected ? "connected" : isConnecting || qr ? "pending" : "disconnected",
      },
      sessionId: id,
      valid,
      connected: isConnected,
      connecting: isConnecting,
      qr,
      hasQr: Boolean(qr),
      hasCredentials: Boolean(hasCreds),
      lastError: lastErrors[id] || null,
      info: accountsInfo[id] || null,
      message,
    });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.get("/api/sessions/:id/reconnect", async (req, res) => {
  const id = req.params.id;
  if (!isValidSessionId(id)) {
    return res.status(400).json({ status: false, message: "valid id required" });
  }
  try {
    const forceReset =
      req.query.reset === "1" ||
      req.query.reset === "true" ||
      req.query.force === "1";

    if (!forceReset && clients[id] && status[id]) {
      return res.json({
        status: true,
        id,
        connected: true,
        connecting: false,
        qr: null,
        hasQr: false,
        lastError: null,
        message: "already connected",
      });
    }

    // Always tear down stale/stuck socket and start a fresh client
    retryCounts[id] = 0;
    lastErrors[id] = null;
    await createClient(id, { reset: forceReset });

    const timeout = Number(process.env.SESSION_RECONNECT_WAIT_MS ?? 8000);
    await waitForConnectOrQr(id, timeout);

    const connected = Boolean(status[id]);
    const qr = qrCodes[id] || null;
    const connecting = Boolean(!connected && (clients[id] || reconnectTimers[id]));
    const err = lastErrors[id] || null;

    return res.json({
      status: true,
      id,
      connected,
      connecting,
      qr,
      hasQr: Boolean(qr),
      lastError: err,
      message: connected
        ? "reconnected"
        : qr
          ? "QR code ready, please scan"
          : connecting
            ? "reconnect initiated (waiting for QR or connection)"
            : err
              ? `reconnect stopped: ${err}`
              : "reconnect stopped",
    });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.delete("/api/sessions/:id", async (req, res) => {
  const id = req.params.id;
  if (!isValidSessionId(id)) {
    return res.status(400).json({ status: false, message: "valid id required" });
  }
  try {
    const authPath = getSessionPath(id);

    if (clients[id] && status[id] && typeof clients[id].logout === "function") {
      try {
        await clients[id].logout();
      } catch (_) {}
    }

    destroyClientSocket(id);
    delete accountsInfo[id];
    delete lastErrors[id];
    delete retryCounts[id];

    try {
      if (fs.existsSync(authPath)) {
        fs.rmSync(authPath, { recursive: true, force: true });
      }
    } catch (_) {}

    return res.json({ status: true, id, message: "session deleted" });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.get("/api/accounts", (req, res) => {
  try {
    const ids = new Set(Object.keys(clients));
    if (fs.existsSync(SESSIONS_DIR)) {
      for (const entry of fs.readdirSync(SESSIONS_DIR, { withFileTypes: true })) {
        if (entry.isDirectory()) ids.add(entry.name);
      }
    }
    const list = Array.from(ids).map((id) => ({
      id,
      name: accountsInfo[id]?.name || id,
      number: accountsInfo[id]?.number ? mask(accountsInfo[id].number) : "",
      status: status[id] ? "online" : "offline",
      connectedAt: accountsInfo[id]?.connectedAt || null,
    }));
    res.json({ status: true, data: list });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.post("/api/message/send", async (req, res) => {
  const { id, number, message } = req.body;
  if (!isValidSessionId(id) || !number || !message) {
    return res
      .status(400)
      .json({ status: false, message: "id, number, message required" });
  }

  if (!clients[id] || !status[id]) {
    const authPath = getSessionPath(id);
    const hasCreds = fs.existsSync(path.join(authPath, "creds.json"));
    if (!hasCreds) {
      return res
        .status(503)
        .json({ status: false, message: `Account ${id} not connected` });
    }

    try {
      await ensureClient(id);
      const timeout = Number(process.env.SEND_WAIT_FOR_RECONNECT_MS ?? 8000);
      const interval = 500;
      let waited = 0;
      while (waited < timeout) {
        if (status[id]) break;
        await new Promise((r) => setTimeout(r, interval));
        waited += interval;
      }
      if (!status[id]) {
        return res.status(503).json({
          status: false,
          message: `Account ${id} not connected after reconnect attempt`,
        });
      }
    } catch (e) {
      return res.status(500).json({ status: false, message: e.toString() });
    }
  }

  const targetJid = formatJid(number);
  if (!targetJid) {
    return res
      .status(400)
      .json({ status: false, message: "Invalid target number or group JID" });
  }

  try {
    const sent = await enqueueSend(id, async () => {
      return clients[id].sendMessage(targetJid, {
        text: message,
      });
    });
    res.json({
      status: true,
      message: "Message sent",
      targetJid,
      key: sent?.key || null,
    });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

// Fetch all participating groups for a session
app.get("/api/groups/:id", async (req, res) => {
  const { id } = req.params;
  if (!isValidSessionId(id)) {
    return res.status(400).json({ status: false, message: "Invalid session id" });
  }

  if (!clients[id] || !status[id]) {
    return res
      .status(503)
      .json({ status: false, message: `Account ${id} not connected` });
  }

  try {
    const groupData = await clients[id].groupFetchAllParticipating();
    const groups = Object.values(groupData)
      .filter((g) => g && g.id && g.id.endsWith("@g.us") && !g.id.includes("broadcast"))
      .map((g) => ({
      id: g.id,
      subject: g.subject || "(Tanpa Nama)",
      creation: g.creation || 0,
      owner: g.owner || null,
      participantsCount: Array.isArray(g.participants) ? g.participants.length : 0,
      desc: typeof g.desc === "string" ? g.desc : null,
    }));

    groups.sort((a, b) => (a.subject || "").localeCompare(b.subject || ""));

    res.json({
      status: true,
      count: groups.length,
      groups,
    });
  } catch (e) {
    res.status(500).json({ status: false, message: e.toString() });
  }
});

app.post("/api/broadcast", async (req, res) => {
  const { id, numbers, message } = req.body;
  if (!isValidSessionId(id) || !Array.isArray(numbers) || !message) {
    return res
      .status(400)
      .json({ status: false, message: "id, numbers[], message required" });
  }
  if (!clients[id] || !status[id]) {
    return res
      .status(503)
      .json({ status: false, message: `Account ${id} not connected` });
  }

  let success = 0;
  let fail = 0;
  for (const no of numbers) {
    const target = formatJid(no);
    if (!target) {
      fail++;
      continue;
    }
    try {
      await enqueueSend(id, async () =>
        clients[id].sendMessage(target, { text: message })
      );
      success++;
    } catch (_) {
      fail++;
    }
  }
  res.json({ status: true, success, fail });
});

app.get("/api/webhook/test", async (req, res) => {
  const ok = await sendWebhook({
    event: "webhook.test",
    data: { message: "This is a test webhook from wa-gateway-baileys" },
    time: new Date().toISOString(),
  });
  return res.json({
    success: ok,
    message: ok ? "Webhook delivered" : "Webhook delivery failed",
  });
});

// ===== Start Server & Graceful Shutdown =====
const server = app.listen(PORT, HOST, () => {
  console.log(`WA-Gateway Baileys v7 running on http://${HOST}:${PORT}`);
  console.log(`Webhook target : ${WEBHOOK_URL || "(not configured)"}`);
  console.log(`Sessions dir   : ${SESSIONS_DIR}`);
  restoreSavedSessions();
});

function shutdown(signal) {
  console.log(`Received ${signal}, shutting down gracefully...`);
  try {
    if (typeof server.closeAllConnections === "function") {
      server.closeAllConnections();
    }
  } catch (_) {}
  server.close(() => {
    process.exit(0);
  });
  setTimeout(() => process.exit(0), 1500).unref();
}

process.on("SIGINT", () => shutdown("SIGINT"));
process.on("SIGTERM", () => shutdown("SIGTERM"));
