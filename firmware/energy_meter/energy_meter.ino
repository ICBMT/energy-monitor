/*
 * Energy Monitor - meter firmware for the ESP32 nine-CT board
 * ============================================================
 *
 * The meter measures mains voltage on GPIO4 and up to nine current
 * transformers, and sends the readings straight to the Energy Monitor app
 * over WiFi. No bridge program and no cloud service are involved: the app
 * runs on your computer and the meter posts to it on the local network.
 *
 * What it does
 *   - activates itself once with its claim code and keeps the device token
 *   - creates a channel for every CT that has a pin assigned
 *   - uploads one batch of readings per reporting interval (the interval is
 *     set per device in the panel), with the energy measured since the
 *     previous upload
 *   - runs the commands queued on the device's Commissioning page
 *     (pin table, swap, zero, calibration) and reports what the meter said
 *
 * Before flashing: edit config.h (WiFi, app address, device id, claim code).
 * The Serial Monitor (115200 baud, Newline ending) shows what the meter is
 * doing and accepts the same commands as the panel; type "help".
 *
 * Libraries: only the ones that ship with the ESP32 board package
 * (WiFi, WiFiClientSecure, HTTPClient, Preferences).
 */

#include <Arduino.h>
#include <WiFi.h>
#include <WiFiClientSecure.h>
#include <HTTPClient.h>
#include <Preferences.h>
#include <math.h>
#include <stdio.h>
#include <string.h>
#include <ctype.h>
#include "config.h"

// ---------------------------------------------------------------------------
// Hardware constants (same wiring and calibration as the reference sketch)
// ---------------------------------------------------------------------------
//>>>BEGIN_CFG
// Fixed voltage input; all other approved ADC1 inputs can be assigned to any CT channel.
// Logical CT1..CT9 map to physical GPIOs via the mutable ctPin[] channel -> pin table.
// GPIO4 is fixed for mains voltage and cannot be assigned to a CT.
// GPIO3 is included in the allowed list but should be physically tested last (strapping-pin caution).
const int PIN_V = 4;
const int CT_COUNT = 9;
const int CT_INDEX_MAX = CT_COUNT + 1;

const int ALLOWED_CT_PINS[CT_COUNT] = {1, 2, 3, 5, 6, 7, 8, 9, 10};
const int DEFAULT_CT_PIN[CT_INDEX_MAX] = {0, 1, 2, 3, 5, 6, 7, 8, 9, 10};
int ctPin[CT_INDEX_MAX] = {0, 1, 2, 3, 5, 6, 7, 8, 9, 10};

float aPerMv[CT_INDEX_MAX];
float voltCal = 1.087;
double covOff[CT_INDEX_MAX] = {0};

const double P_DEADBAND = 3.0;          // watts below this are shown as 0
const double V_MIN = 50.0;              // below this the mains is treated as off
const double SIG_K = 4.0;               // a load must be at least this many standard errors above noise
const double SE_TRIM_FIX = 1.4;         // corrects the standard error for the trimmed mean
const bool CT_PRESENCE_BY_DC = true;    // treat a CT input far from mid-rail as "not connected"
const double CT_MEAN_MIN_MV = 1300.0;   // a wired CT input idles near half of 3.3 V
const double CT_MEAN_MAX_MV = 2000.0;
const bool ADC_DUMMY_READ = true;       // discard one read per channel to remove ADC channel-to-channel leakage
const uint32_t WINDOW_US = 200000;      // 200 ms = 10 cycles at 50 Hz
const int WINDOWS = 10;                 // about 2 seconds per measurement

struct Meas {
  float V;                              // mains RMS volts
  float vRmsMv;                         // raw RMS of the voltage input (mV), used for calibration
  float I[CT_INDEX_MAX];                // active current (A) = P / V
  float P[CT_INDEX_MAX];                // real power (W)
  double cov[CT_INDEX_MAX];             // V*I covariance (mV^2), before the zero offset
  double covSE[CT_INDEX_MAX];           // standard error of that covariance
  float meanMv[CT_INDEX_MAX];           // DC level of each CT input
  float rmsMv[CT_INDEX_MAX];            // AC RMS of each CT input
  bool ctConnected[CT_INDEX_MAX];       // DC level looks like a wired CT input
  bool ctLoad[CT_INDEX_MAX];            // a statistically real load was measured
  bool clip;
};
//>>>END_CFG

// ---------------------------------------------------------------------------
// App link
// ---------------------------------------------------------------------------
const char* FIRMWARE_LABEL = "esp32-9ct";
const char* API_PREFIX = "/api/device";

const unsigned long PRINT_INTERVAL = 2000;      // Serial Monitor status line
const unsigned long CFG_INTERVAL = 60000;       // re-read channels and interval from the app
const unsigned long COMMAND_POLL_MS = 5000;     // pick up commands queued in the panel
const unsigned long ACTIVATE_RETRY_MS = 30000;  // while the meter is not activated yet
const unsigned long NET_BACKOFF_MS = 15000;     // pause after the app could not be reached
const unsigned long HTTP_TIMEOUT_MS = 8000;
const unsigned long MAX_INTEGRATION_GAP_MS = 10000;  // a longer gap (unplugged) is not integrated

Preferences prefs;
WiFiClient plainClient;
WiFiClientSecure secureClient;

String serverUrl;     // e.g. http://192.168.1.50:8000
String deviceUuid;
String claimCode;
String deviceToken;

int chId[CT_INDEX_MAX] = {0};            // channel id in the app, 0 = none
bool chEnabled[CT_INDEX_MAX] = {false};  // the panel has this channel enabled
unsigned long intervalMs = 60000;

unsigned long lastPrint = 0;
unsigned long lastSend = 0;
unsigned long lastCfg = 0;
unsigned long lastPoll = 0;
unsigned long lastActivateAttempt = 0;
unsigned long netBackoffUntil = 0;
unsigned long lastMeasureMs = 0;
bool snapshotDirty = false;   // pins or calibration changed; the panel needs a new snapshot
bool channelsDirty = false;   // the set of assigned CTs changed; the app needs a channel sync
bool configRefetching = false;
bool wifiNotConfigured = false;

// Averaged over the reporting interval. A CT is reported when it looked
// connected at least once during the interval.
double sumV = 0;
uint32_t cntV = 0;
double minV = 0, maxV = 0;
double sumP[CT_INDEX_MAX] = {0};
double sumI[CT_INDEX_MAX] = {0};
uint32_t cntI[CT_INDEX_MAX] = {0};
double minI[CT_INDEX_MAX] = {0};
double maxI[CT_INDEX_MAX] = {0};
bool ctSeen[CT_INDEX_MAX] = {false};

// Energy since the last accepted upload, per CT (Wh).
double energyWh[CT_INDEX_MAX] = {0};
double batchEnergy[CT_INDEX_MAX] = {0};   // what the pending batch carries

String pendingBody;          // a batch the app has not accepted yet; retried unchanged
bool hasPending = false;
unsigned long uploadRetryAt = 0;
uint32_t batchSeq = 0;
uint32_t bootCount = 0;       // makes batch ids unique across restarts
bool authWarned = false;
unsigned long lastAuthWarn = 0;

// Lines a command produced. They go to the Serial Monitor and, for commands
// that came from the panel, back to the command log.
const int OUT_MAX = 48;
String outLines[OUT_MAX];
int outCount = 0;

void say(const String& line) {
  Serial.println(line);
  if (outCount < OUT_MAX) outLines[outCount++] = line;
}

bool isAllowedCtPin(int pin) {
  if (pin == PIN_V) return false;
  for (int i = 0; i < CT_COUNT; i++) {
    if (ALLOWED_CT_PINS[i] == pin) return true;
  }
  return false;
}

// A CT takes part in the measurement when it has a pin assigned.
bool isCtActive(int ct) {
  return ct >= 1 && ct <= CT_COUNT && isAllowedCtPin(ctPin[ct]);
}

int findCtByPin(int pin) {
  if (!isAllowedCtPin(pin)) return 0;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (ctPin[ct] == pin) return ct;
  }
  return 0;
}

// ---------------------------------------------------------------------------
// JSON writing helpers
// ---------------------------------------------------------------------------
String jsonEscape(const String& in) {
  String out;
  for (size_t i = 0; i < in.length(); i++) {
    char c = in.charAt(i);
    if (c == '"' || c == '\\') {
      out += '\\';
      out += c;
    } else if (c == '\n') {
      out += "\\n";
    } else if (c == '\r') {
      out += "\\r";
    } else if (c == '\t') {
      out += "\\t";
    } else if ((unsigned char) c >= 0x20) {
      out += c;
    }
  }
  return out;
}

String jsonNum(double value, int decimals) {
  if (!isfinite(value)) return "0";
  return String(value, decimals);
}

String jsonBool(bool value) {
  return value ? "true" : "false";
}

// ---------------------------------------------------------------------------
// Minimal JSON reader for the small documents the app returns
// ---------------------------------------------------------------------------
struct JNode {
  char type = 0;      // 'n' null, 'b' bool, 'd' number, 's' string, 'a' array, 'o' object
  bool b = false;
  double d = 0;
  String s;           // string value
  String key;         // member name, when the node belongs to an object
  int first = -1;     // first child (array items / object members)
  int last = -1;
  int next = -1;      // next sibling
};

const int J_POOL_SIZE = 384;
JNode jPool[J_POOL_SIZE];
int jCount = 0;
int jRoot = -1;

struct JReader {
  const char* s = nullptr;
  int len = 0;
  int pos = 0;
  bool ok = true;

  void ws() {
    while (pos < len) {
      char c = s[pos];
      if (c == ' ' || c == '\t' || c == '\n' || c == '\r') pos++;
      else break;
    }
  }

  int alloc(char type) {
    if (jCount >= J_POOL_SIZE) {
      ok = false;
      return -1;
    }
    int i = jCount++;
    jPool[i] = JNode();
    jPool[i].type = type;
    return i;
  }

  void link(int parent, int child) {
    if (parent < 0 || child < 0) {
      ok = false;
      return;
    }
    if (jPool[parent].first < 0) jPool[parent].first = child;
    else jPool[jPool[parent].last].next = child;
    jPool[parent].last = child;
  }

  unsigned int hex4() {
    unsigned int v = 0;
    for (int i = 0; i < 4 && pos < len; i++) {
      char c = s[pos++];
      v <<= 4;
      if (c >= '0' && c <= '9') v |= (unsigned int) (c - '0');
      else if (c >= 'a' && c <= 'f') v |= (unsigned int) (c - 'a' + 10);
      else if (c >= 'A' && c <= 'F') v |= (unsigned int) (c - 'A' + 10);
      else ok = false;
    }
    return v;
  }

  // s[pos] is the opening quote.
  bool text(String& out) {
    pos++;
    out = "";
    while (pos < len) {
      char c = s[pos++];
      if (c == '"') return true;
      if (c != '\\') {
        out += c;
        continue;
      }
      if (pos >= len) break;
      char e = s[pos++];
      switch (e) {
        case 'n': out += '\n'; break;
        case 't': out += '\t'; break;
        case 'r': out += '\r'; break;
        case 'b': out += '\b'; break;
        case 'f': out += '\f'; break;
        case 'u': {
          unsigned int cp = hex4();
          if (cp < 0x80) {
            out += (char) cp;
          } else if (cp < 0x800) {
            out += (char) (0xC0 | (cp >> 6));
            out += (char) (0x80 | (cp & 0x3F));
          } else {
            out += (char) (0xE0 | (cp >> 12));
            out += (char) (0x80 | ((cp >> 6) & 0x3F));
            out += (char) (0x80 | (cp & 0x3F));
          }
          break;
        }
        default: out += e; break;   // \" \\ \/
      }
    }
    ok = false;
    return false;
  }

  int number() {
    int start = pos;
    while (pos < len) {
      char c = s[pos];
      if ((c >= '0' && c <= '9') || c == '-' || c == '+' || c == '.' || c == 'e' || c == 'E') pos++;
      else break;
    }
    int i = alloc('d');
    if (i < 0) return -1;
    jPool[i].d = String(s + start, (unsigned int) (pos - start)).toDouble();
    return i;
  }

  int object(int depth) {
    int me = alloc('o');
    if (me < 0) return -1;
    pos++;   // {
    ws();
    if (pos < len && s[pos] == '}') {
      pos++;
      return me;
    }
    while (ok) {
      ws();
      if (pos >= len || s[pos] != '"') {
        ok = false;
        break;
      }
      String key;
      if (!text(key)) break;
      ws();
      if (pos >= len || s[pos] != ':') {
        ok = false;
        break;
      }
      pos++;
      int child = value(depth + 1);
      if (child < 0) break;
      jPool[child].key = key;
      link(me, child);
      ws();
      if (pos < len && s[pos] == ',') {
        pos++;
        continue;
      }
      if (pos < len && s[pos] == '}') {
        pos++;
        return me;
      }
      ok = false;
    }
    return -1;
  }

  int array(int depth) {
    int me = alloc('a');
    if (me < 0) return -1;
    pos++;   // [
    ws();
    if (pos < len && s[pos] == ']') {
      pos++;
      return me;
    }
    while (ok) {
      int child = value(depth + 1);
      if (child < 0) break;
      link(me, child);
      ws();
      if (pos < len && s[pos] == ',') {
        pos++;
        continue;
      }
      if (pos < len && s[pos] == ']') {
        pos++;
        return me;
      }
      ok = false;
    }
    return -1;
  }

  int value(int depth) {
    if (!ok || depth > 16) {
      ok = false;
      return -1;
    }
    ws();
    if (pos >= len) {
      ok = false;
      return -1;
    }
    char c = s[pos];
    if (c == '{') return object(depth);
    if (c == '[') return array(depth);
    if (c == '"') {
      int i = alloc('s');
      if (i < 0) return -1;
      if (!text(jPool[i].s)) return -1;
      return i;
    }
    if (c == 't' && pos + 4 <= len && strncmp(s + pos, "true", 4) == 0) {
      pos += 4;
      int i = alloc('b');
      if (i >= 0) jPool[i].b = true;
      return i;
    }
    if (c == 'f' && pos + 5 <= len && strncmp(s + pos, "false", 5) == 0) {
      pos += 5;
      return alloc('b');
    }
    if (c == 'n' && pos + 4 <= len && strncmp(s + pos, "null", 4) == 0) {
      pos += 4;
      return alloc('n');
    }
    if (c == '-' || (c >= '0' && c <= '9')) return number();
    ok = false;
    return -1;
  }
};

// Parses text into the shared pool. Returns false for anything that is not
// one complete JSON document.
bool jsonParse(const String& text) {
  jCount = 0;
  jRoot = -1;
  JReader r;
  r.s = text.c_str();
  r.len = (int) text.length();
  int root = r.value(0);
  if (!r.ok || root < 0) return false;
  r.ws();
  if (r.pos != r.len) return false;
  jRoot = root;
  return true;
}

const JNode* jRootNode() {
  return jRoot >= 0 ? &jPool[jRoot] : nullptr;
}

const JNode* jMember(const JNode* obj, const char* key) {
  if (!obj || obj->type != 'o') return nullptr;
  for (int i = obj->first; i >= 0; i = jPool[i].next) {
    if (jPool[i].key == key) return &jPool[i];
  }
  return nullptr;
}

const JNode* jItem(const JNode* arr, int index) {
  if (!arr || arr->type != 'a') return nullptr;
  int n = 0;
  for (int i = arr->first; i >= 0; i = jPool[i].next, n++) {
    if (n == index) return &jPool[i];
  }
  return nullptr;
}

int jLength(const JNode* arr) {
  if (!arr || arr->type != 'a') return 0;
  int n = 0;
  for (int i = arr->first; i >= 0; i = jPool[i].next) n++;
  return n;
}

String jStr(const JNode* node, const char* fallback = "") {
  return (node && node->type == 's') ? node->s : String(fallback);
}

double jNum(const JNode* node, double fallback = 0) {
  return (node && node->type == 'd') ? node->d : fallback;
}

bool jBool(const JNode* node, bool fallback = false) {
  return (node && node->type == 'b') ? node->b : fallback;
}

// ---------------------------------------------------------------------------
// Settings
// ---------------------------------------------------------------------------
String normalizeServerUrl(String raw) {
  raw.trim();
  if (raw.length() == 0) return raw;
  if (!raw.startsWith("http://") && !raw.startsWith("https://")) raw = "http://" + raw;
  while (raw.endsWith("/")) raw.remove(raw.length() - 1);
  if (raw.endsWith(API_PREFIX)) raw = raw.substring(0, raw.length() - strlen(API_PREFIX));
  return raw;
}

String normalizeClaimCode(String raw) {
  raw.replace(" ", "");
  raw.replace("\t", "");
  raw.toUpperCase();
  return raw;
}

bool isValidUuid(const String& raw) {
  if (raw.length() == 0 || raw.length() > 64) return false;
  for (size_t i = 0; i < raw.length(); i++) {
    char c = raw.charAt(i);
    bool ok = (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') ||
              c == '.' || c == '_' || c == ':' || c == '-';
    if (!ok) return false;
  }
  return true;
}

String apiBase() {
  return serverUrl + API_PREFIX;
}

// ---------------------------------------------------------------------------
// HTTP
// ---------------------------------------------------------------------------
bool netReady() {
  return WiFi.status() == WL_CONNECTED && (long) (millis() - netBackoffUntil) >= 0;
}

void noteNetworkFailure(const String& what) {
  netBackoffUntil = millis() + NET_BACKOFF_MS;
  Serial.println(what + ": cannot reach " + serverUrl + ". Retrying in " + String(NET_BACKOFF_MS / 1000) + " s.");
}

// Returns the HTTP status, or a negative value when the request never
// reached the app.
int httpCall(const char* method, const String& path, const String& body, String& response, bool withToken = true) {
  response = "";
  if (WiFi.status() != WL_CONNECTED) return -1;

  String url = apiBase() + path;
  HTTPClient http;
  bool begun;
  if (url.startsWith("https://")) {
    // Local installs use plain HTTP. With HTTPS the certificate is not
    // checked, so use that only on a network you trust.
    secureClient.setInsecure();
    secureClient.setTimeout(HTTP_TIMEOUT_MS);
    begun = http.begin(secureClient, url);
  } else {
    plainClient.setTimeout(HTTP_TIMEOUT_MS);
    begun = http.begin(plainClient, url);
  }
  if (!begun) return -1;

  http.setTimeout(HTTP_TIMEOUT_MS);
  http.addHeader("Accept", "application/json");
  if (withToken && deviceToken.length() > 0) http.addHeader("X-Device-Token", deviceToken);

  int code;
  if (strcmp(method, "GET") == 0) {
    code = http.GET();
  } else {
    http.addHeader("Content-Type", "application/json");
    code = http.POST(body);
  }
  if (code > 0) response = http.getString();
  http.end();
  return code;
}

// ---------------------------------------------------------------------------
// WiFi
// ---------------------------------------------------------------------------
void connectWiFi() {
  if (String(WIFI_SSID) == "your-wifi-name" || String(WIFI_PASSWORD) == "your-wifi-password") {
    Serial.println("WiFi credentials are still the placeholders from config.h.");
    Serial.println("Edit firmware/energy_meter/config.h (WIFI_SSID, WIFI_PASSWORD, SERVER_URL, CLAIM_CODE) and flash again.");
    Serial.println("The meter keeps measuring, but it cannot send anything yet.");
    wifiNotConfigured = true;
    return;
  }

  WiFi.mode(WIFI_STA);
  WiFi.setSleep(false);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);
  Serial.print("Connecting to WiFi");
  unsigned long started = millis();
  while (WiFi.status() != WL_CONNECTED && millis() - started < 20000) {
    delay(250);
    Serial.print(".");
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    Serial.println("WiFi connected: " + WiFi.localIP().toString() + "  (" + String(WiFi.RSSI()) + " dBm)");
  } else {
    Serial.println("WiFi not connected yet; the meter keeps trying.");
  }
}

// ---------------------------------------------------------------------------
// Activation
// ---------------------------------------------------------------------------
void handleAuthError(const String& payload) {
  if (payload.indexOf("device_released") >= 0) {
    Serial.println("Device released by owner. Restarting to re-activate...");
    prefs.remove("tok");
    deviceToken = "";
    delay(500);
    ESP.restart();
  }

  if (payload.indexOf("invalid_device_token") >= 0) {
    // The stored token no longer works (it was replaced in the panel). Forget
    // it so the meter activates again with its claim code.
    prefs.remove("tok");
    deviceToken = "";
    if (!authWarned || millis() - lastAuthWarn >= 60000) {
      authWarned = true;
      lastAuthWarn = millis();
      Serial.println("The app rejected the stored device token. Activating again with the claim code...");
    }
  }
}

int activateDevice(String& response) {
  String body = "{\"device_uuid\":\"" + jsonEscape(deviceUuid) + "\",\"claim_code\":\"" + jsonEscape(claimCode) + "\"}";
  int code = httpCall("POST", "/activate", body, response, false);
  if (code == 200) {
    String token;
    if (jsonParse(response)) token = jStr(jMember(jRootNode(), "device_token"));
    if (token.length() == 0) return -2;
    deviceToken = token;
    prefs.putString("tok", deviceToken);
  }
  return code;
}

// ---------------------------------------------------------------------------
// Channels and reporting interval
// ---------------------------------------------------------------------------
bool hasAssignedCtWithoutChannel() {
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (isCtActive(ct) && chId[ct] == 0) return true;
  }
  return false;
}

// Asks the app to create a channel for every CT that has a pin. Existing
// channels are left untouched.
bool syncChannels() {
  String body = "{\"ct_inputs\":[";
  bool any = false;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    if (any) body += ",";
    body += String(ct);
    any = true;
  }
  body += "]}";
  if (!any) {
    channelsDirty = false;
    return false;
  }

  String response;
  int code = httpCall("POST", "/channels/sync", body, response);
  if (code == 401) {
    handleAuthError(response);
    return false;
  }
  if (code != 200) {
    if (code <= 0) noteNetworkFailure("Channel sync failed");
    else Serial.println("Channel sync failed (HTTP " + String(code) + "): " + response);
    return false;
  }

  int created = 0;
  if (jsonParse(response)) created = jLength(jMember(jRootNode(), "created"));
  Serial.println(created > 0 ? "Created " + String(created) + " channel(s) in the panel." : "Channels are in sync with the panel.");
  channelsDirty = false;
  return true;
}

bool fetchConfig(bool verbose = false) {
  if (deviceToken.length() == 0) return false;

  String response;
  int code = httpCall("GET", "/config", "", response);
  if (code == 401) {
    handleAuthError(response);
    return false;
  }
  if (code != 200) {
    if (code <= 0) noteNetworkFailure("Config fetch failed");
    else Serial.println("Config fetch failed (HTTP " + String(code) + "): " + response);
    return false;
  }
  if (!jsonParse(response)) {
    Serial.println("Config parse error");
    return false;
  }

  const JNode* config = jMember(jRootNode(), "config");
  if (!config) return false;

  // Token rotation: the app hands over the new token once.
  const JNode* credentials = jMember(config, "device_credentials");
  if (credentials) {
    String newToken = jStr(jMember(credentials, "new_device_token"));
    if (newToken.length() > 0) {
      deviceToken = newToken;
      prefs.putString("tok", deviceToken);
      Serial.println("New device token received and saved.");
      if (configRefetching) return false;
      configRefetching = true;
      bool ok = fetchConfig(verbose);
      configRefetching = false;
      return ok;
    }
  }

  if (jStr(jMember(config, "credentials_status")) == "released") {
    handleAuthError("device_released");
    return false;
  }

  for (int ct = 1; ct <= CT_COUNT; ct++) {
    chId[ct] = 0;
    chEnabled[ct] = false;
  }

  const JNode* channels = jMember(config, "channels");
  for (int i = 0; i < jLength(channels); i++) {
    const JNode* channel = jItem(channels, i);
    int ct = (int) jNum(jMember(channel, "ct_input"), 0);
    int id = (int) jNum(jMember(channel, "id"), 0);
    if (ct < 1 || ct > CT_COUNT || id <= 0) continue;
    chId[ct] = id;
    chEnabled[ct] = jBool(jMember(channel, "enabled"), true);
    if (verbose && isCtActive(ct)) {
      Serial.println("CT" + String(ct) + " (GPIO" + String(ctPin[ct]) + ") -> " + jStr(jMember(channel, "name"), "?") +
                     (chEnabled[ct] ? "" : "  [disabled in the panel]"));
    }
  }

  const JNode* reporting = jMember(config, "reporting");
  long seconds = (long) jNum(jMember(reporting, "measurement_interval_seconds"), 60);
  if (seconds < 10) seconds = 10;
  if (seconds > 3600) seconds = 3600;
  if ((unsigned long) seconds * 1000UL != intervalMs) {
    intervalMs = (unsigned long) seconds * 1000UL;
    Serial.println("Reporting interval: " + String(seconds) + " s");
  }
  prefs.putULong("intv", intervalMs);
  lastCfg = millis();

  if (hasAssignedCtWithoutChannel()) syncChannels();
  return true;
}

// One attempt to fetch the device token. Until that works the meter keeps
// measuring and retrying; the Serial Monitor explains what is missing.
void tryActivate() {
  lastActivateAttempt = millis();

  if (claimCode.length() == 0) {
    Serial.println("No claim code yet. Provision the meter (php artisan devices:provision --uuids=" + deviceUuid + "), then type:  claim <code>");
    return;
  }

  String response;
  int code = activateDevice(response);
  if (code == 200) {
    authWarned = false;
    Serial.println("Activated. Device token saved.");
    syncChannels();
    fetchConfig(true);
    return;
  }
  if (code == 202) {
    Serial.println("Waiting for the meter to be claimed in the panel (Devices > Add device, claim code " + claimCode + ").");
  } else if (code == 403) {
    Serial.println("The app rejected the claim code. Type:  claim <new code>   (regenerate it on the device page)");
  } else if (code == 404) {
    Serial.println("The app does not know this meter. Run in the app folder:  php artisan devices:provision --uuids=" + deviceUuid);
  } else if (code == 409) {
    Serial.println("This meter was activated before. Reveal its device token on the device page and type:  token <token>");
  } else if (code == 429) {
    Serial.println("The app is limiting activation attempts. Trying again in 30 s.");
  } else if (code == -2) {
    Serial.println("The app answered without a device token: " + response);
  } else if (code > 0) {
    Serial.println("Activation failed (HTTP " + String(code) + "): " + response);
  } else {
    Serial.println("Cannot reach " + serverUrl + ". Check that the app runs (php artisan serve --host=0.0.0.0) and that the address is right (type: server <url>).");
  }
}

// ---------------------------------------------------------------------------
// Measurement
// ---------------------------------------------------------------------------
//>>>BEGIN_MEASURE
// Reads one ADC pin. The first read is thrown away: the ESP32 ADC keeps a little charge from
// the previous channel, which leaks the mains waveform into the CT reading and makes watts
// read high. Reading the same pin twice flushes it.
static double readMv(int pin) {
  if (ADC_DUMMY_READ) analogReadMilliVolts(pin);
  return (double)analogReadMilliVolts(pin);
}

// Mean after dropping the lowest and highest value (robust against noise bursts, e.g. from WiFi).
// Sorts the array in place. seOut = standard error of that mean, corrected for the trimming.
static double trimmedMean(double *a, int n, double *seOut) {
  for (int i = 1; i < n; i++) {
    double x = a[i];
    int j = i - 1;
    while (j >= 0 && a[j] > x) { a[j + 1] = a[j]; j--; }
    a[j + 1] = x;
  }
  int lo = (n >= 5) ? 1 : 0;
  int hi = (n >= 5) ? n - 1 : n;
  int cnt = hi - lo;
  double s = 0;
  for (int i = lo; i < hi; i++) s += a[i];
  double mean = s / cnt;
  if (seOut) {
    double ss = 0;
    for (int i = lo; i < hi; i++) ss += (a[i] - mean) * (a[i] - mean);
    *seOut = (cnt > 1) ? sqrt(ss / (cnt - 1) / cnt) * SE_TRIM_FIX : 0;
  }
  return mean;
}

// One call = WINDOWS x 200 ms = about 2 seconds.
// Every active CT is sampled against the same GPIO4 voltage waveform via ctPin[ct].
// Each 200 ms window gives one covariance estimate; the windows are combined with a trimmed mean,
// and their spread gives a standard error, so a "load" is only reported when it is clearly above noise.
void measureAll(Meas &m) {
  static double wVV[WINDOWS];
  static double wVI[CT_INDEX_MAX][WINDOWS];
  static double wII[CT_INDEX_MAX][WINDOWS];
  static double wMean[CT_INDEX_MAX][WINDOWS];
  double voltageLo = 1e9, voltageHi = -1e9;
  int g = 0;

  for (int w = 0; w < WINDOWS; w++) {
    int n = 0;
    double sV = 0, sVV = 0;
    double sI[CT_INDEX_MAX] = {0};
    double sII[CT_INDEX_MAX] = {0};
    double sVI[CT_INDEX_MAX] = {0};

    uint32_t t0 = micros();
    while ((uint32_t)(micros() - t0) < WINDOW_US) {
      double vSample = 0;
      double iSample[CT_INDEX_MAX] = {0};

      // Mirror the scan order on alternate samples so ADC time skew between GPIO4 and each
      // CT cancels out.
      if ((n & 1) == 0) {
        for (int ct = 1; ct <= CT_COUNT; ct++) {
          if (!isCtActive(ct)) continue; // ignore CTs without a pin assigned
          iSample[ct] = readMv(ctPin[ct]);
        }
        vSample = readMv(PIN_V);
      } else {
        vSample = readMv(PIN_V);
        for (int ct = CT_COUNT; ct >= 1; ct--) {
          if (!isCtActive(ct)) continue;
          iSample[ct] = readMv(ctPin[ct]);
        }
      }

      if (vSample < voltageLo) voltageLo = vSample;
      if (vSample > voltageHi) voltageHi = vSample;
      sV += vSample;
      sVV += vSample * vSample;

      for (int ct = 1; ct <= CT_COUNT; ct++) {
        if (!isCtActive(ct)) continue;
        double currentMv = iSample[ct];
        sI[ct] += currentMv;
        sII[ct] += currentMv * currentMv;
        sVI[ct] += vSample * currentMv;
      }
      n++;
      if ((n & 0x7F) == 0) yield();
    }

    if (n < 20) continue;

    double meanV = sV / n;
    wVV[g] = (sVV / n) - (meanV * meanV);
    for (int ct = 1; ct <= CT_COUNT; ct++) {
      if (!isCtActive(ct)) continue;
      double meanI = sI[ct] / n;
      wVI[ct][g] = (sVI[ct] / n) - (meanV * meanI);
      wII[ct][g] = (sII[ct] / n) - (meanI * meanI);
      wMean[ct][g] = meanI;
    }
    g++;
    yield();
  }

  m.V = 0;
  m.vRmsMv = 0;
  m.clip = false;
  for (int ct = 0; ct <= CT_COUNT; ct++) {
    m.I[ct] = 0;
    m.P[ct] = 0;
    m.cov[ct] = 0;
    m.covSE[ct] = 0;
    m.meanMv[ct] = 0;
    m.rmsMv[ct] = 0;
    m.ctConnected[ct] = false;
    m.ctLoad[ct] = false;
  }

  if (g < 5) return;

  double varV = trimmedMean(wVV, g, nullptr);
  if (varV < 0) varV = 0;
  m.vRmsMv = (float)sqrt(varV);
  m.V = (float)(sqrt(varV) * voltCal);

  if (voltageLo < 80 || voltageHi > 3200) m.clip = true;

  if (m.V < V_MIN) {
    m.V = 0;
    return;
  }

  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;

    double se = 0;
    double covariance = trimmedMean(wVI[ct], g, &se);
    double meanLevel = trimmedMean(wMean[ct], g, nullptr);
    double varI = trimmedMean(wII[ct], g, nullptr);
    if (varI < 0) varI = 0;

    m.cov[ct] = covariance;
    m.covSE[ct] = se;
    m.meanMv[ct] = (float)meanLevel;
    m.rmsMv[ct] = (float)sqrt(varI);

    // A wired CT input idles near mid-rail; an unplugged/floating input sits elsewhere.
    bool connected = !CT_PRESENCE_BY_DC ||
                     (meanLevel >= CT_MEAN_MIN_MV && meanLevel <= CT_MEAN_MAX_MV);
    m.ctConnected[ct] = connected;
    if (!connected) continue;

    double delta = fabs(covariance - covOff[ct]);
    double power = delta * voltCal * aPerMv[ct];

    // Only report a load that is clearly above the measurement noise.
    if (delta <= SIG_K * se || power < P_DEADBAND) power = 0;

    m.P[ct] = (float)power;
    m.I[ct] = (float)(power / m.V);
    m.ctLoad[ct] = (power > 0);
  }
}
//>>>END_MEASURE

// Measures and adds the energy of the time since the previous measurement.
// Each reading stands for the time from the end of the previous measurement to
// the end of this one, so back-to-back measurements add up exactly.
void measureAndIntegrate(Meas &m) {
  measureAll(m);

  unsigned long now = millis();
  unsigned long gap = lastMeasureMs == 0 ? 0 : now - lastMeasureMs;
  lastMeasureMs = now;

  if (gap == 0 || gap > MAX_INTEGRATION_GAP_MS || m.V < V_MIN) return;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (isCtActive(ct)) energyWh[ct] += (double) m.P[ct] * (double) gap / 3600000.0;
  }
}

void resetAccumulators() {
  sumV = 0;
  cntV = 0;
  minV = 0;
  maxV = 0;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    sumP[ct] = 0;
    sumI[ct] = 0;
    cntI[ct] = 0;
    minI[ct] = 0;
    maxI[ct] = 0;
    ctSeen[ct] = false;
  }
}

void accumulate(const Meas &m) {
  if (m.V >= V_MIN) {
    if (cntV == 0) {
      minV = m.V;
      maxV = m.V;
    } else {
      if (m.V < minV) minV = m.V;
      if (m.V > maxV) maxV = m.V;
    }
    sumV += m.V;
    cntV++;
  }

  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    if (m.ctConnected[ct]) ctSeen[ct] = true;
    if (m.V < V_MIN) continue;
    if (cntI[ct] == 0) {
      minI[ct] = m.I[ct];
      maxI[ct] = m.I[ct];
    } else {
      if (m.I[ct] < minI[ct]) minI[ct] = m.I[ct];
      if (m.I[ct] > maxI[ct]) maxI[ct] = m.I[ct];
    }
    sumP[ct] += m.P[ct];
    sumI[ct] += m.I[ct];
    cntI[ct]++;
  }
}

// Printed every two seconds, so it is built with printf instead of String to
// keep the heap from fragmenting over months of uptime.
void printStatus(const Meas &m) {
  Serial.printf("V(GPIO%d): %.1f V", PIN_V, m.V);
  bool any = false;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isAllowedCtPin(ctPin[ct])) {
      if (chId[ct] > 0) {
        any = true;
        Serial.printf(" | CT%d(UNASSIGNED)", ct);
      }
      continue;
    }
    any = true;
    Serial.printf(" | CT%d(GPIO%d): ", ct, ctPin[ct]);
    if (m.V < V_MIN) Serial.print("-- no mains --");
    else if (!m.ctConnected[ct]) Serial.printf("NOT CONNECTED (level %.0f mV)", m.meanMv[ct]);
    else if (!m.ctLoad[ct]) Serial.print("0.0 W (no load)");
    else Serial.printf("%.3f A %.1f W", m.I[ct], m.P[ct]);
  }
  if (!any) Serial.print(" | no CTs assigned (type: pin <ct> <gpio>)");
  Serial.println();
  if (m.clip) Serial.println("WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.");
}

// ---------------------------------------------------------------------------
// Commands (Serial Monitor and the panel's Commissioning page)
// ---------------------------------------------------------------------------
void savePinKey(int ct) {
  String key = "pin" + String(ct);
  prefs.putInt(key.c_str(), ctPin[ct]);
}

void pinsChanged() {
  resetAccumulators();
  lastSend = millis();
  snapshotDirty = true;
  channelsDirty = true;
}

// Energy measured on a pin that now feeds another CT input must not be
// reported as that input's energy, so it is dropped when the pin table changes.
void dropEnergy(int ct) {
  energyWh[ct] = 0;
}

void cmdHelp() {
  say("Commands (Newline ending):");
  say("  pins               - show the channel -> pin table");
  say("  pin <ct> <gpio>    - move CT1..CT9 to GPIO 1,2,3,5..10 (0 = unassigned)");
  say("  swap <ctA> <ctB>   - swap the GPIO pins of two CT channels");
  say("  pinreset           - reset the channel -> pin table to defaults");
  say("  ctinfo             - print raw readings of every active CT");
  say("  zero               - store the no-load offset for active CTs (loads OFF)");
  say("  calv <volts>       - calibrate GPIO4 voltage (e.g. calv 230)");
  say("  calp <ct> <watts>  - calibrate a CT against a known load (e.g. calp 1 100)");
  say("  cal                - print calibration and channel table");
  say("  sync               - re-read channels and interval from the app");
  say("  status             - show app address, device id, claim code and token");
  say("  server <url>       - set the app address (e.g. server http://192.168.1.50:8000)");
  say("  claim <code>       - set the claim code printed by devices:provision");
  say("  token <token>      - use this device token (after regenerating it in the panel)");
  say("  uuid <id>          - set the device id provisioned in the app");
  say("  reclaim            - forget the device token and activate again");
  say("  factory            - erase all stored settings and restart");
  say("  reboot             - restart the meter");
}

void cmdStatus() {
  say("App address : " + serverUrl);
  say("Device id   : " + deviceUuid);
  say("Claim code  : " + (claimCode.length() > 0 ? claimCode : String("(not set)")));
  say("Device token: " + (deviceToken.length() > 0 ? String("stored") : String("(not activated)")));
  say("WiFi        : " + (WiFi.status() == WL_CONNECTED ? WiFi.localIP().toString() + "  (" + String(WiFi.RSSI()) + " dBm)" : String("not connected")));
  say("Interval    : " + String(intervalMs / 1000) + " s");
  say("Batch       : " + (hasPending ? String("waiting to be accepted") : String("none pending")));
}

void cmdPins() {
  say("Voltage: GPIO" + String(PIN_V) + " (fixed)");
  say("Allowed CT pins: 1, 2, 3, 5, 6, 7, 8, 9, 10 (0 = unassigned)");
  say("Channel -> Pin table:");
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    String line = "  CT" + String(ct) + " -> ";
    line += isAllowedCtPin(ctPin[ct]) ? "GPIO" + String(ctPin[ct]) : "UNASSIGNED";
    if (chId[ct] > 0) {
      line += " | server channel " + String(chId[ct]);
      if (!chEnabled[ct]) line += " (disabled)";
    } else {
      line += " | not mapped on server";
    }
    if (ctPin[ct] == 3) line += " [strapping pin]";
    say(line);
  }
}

bool cmdPin(int ct, int gpio) {
  if (ct < 1 || ct > CT_COUNT) {
    say("Invalid CT channel " + String(ct) + ". Valid range is 1.." + String(CT_COUNT) + ".");
    return false;
  }
  if (gpio == PIN_V) {
    say("Error: GPIO4 is reserved for voltage and cannot be used for a CT.");
    return false;
  }
  if (gpio != 0 && !isAllowedCtPin(gpio)) {
    say("Error: Invalid CT pin. Allowed pins: 1, 2, 3, 5, 6, 7, 8, 9, 10 (or 0 to unassign).");
    return false;
  }
  if (gpio == 0) {
    ctPin[ct] = 0;
    savePinKey(ct);
    dropEnergy(ct);
    pinsChanged();
    say("CT" + String(ct) + " unassigned (pin 0).");
    return true;
  }
  if (ctPin[ct] == gpio) {
    say("CT" + String(ct) + " is already on GPIO" + String(gpio) + ".");
    return true;
  }

  int previousOwner = findCtByPin(gpio);
  if (previousOwner > 0 && previousOwner != ct) {
    ctPin[previousOwner] = 0;
    savePinKey(previousOwner);
    dropEnergy(previousOwner);
    say("Note: GPIO" + String(gpio) + " was assigned to CT" + String(previousOwner) + "; CT" + String(previousOwner) + " is now unassigned (pin 0).");
  }

  ctPin[ct] = gpio;
  analogSetPinAttenuation(gpio, ADC_11db);
  savePinKey(ct);
  dropEnergy(ct);
  pinsChanged();
  String line = "CT" + String(ct) + " moved to GPIO" + String(gpio);
  if (chId[ct] > 0) line += " (server channel " + String(chId[ct]) + ")";
  say(line + ".");
  say("Tip: run 'zero' (with loads OFF) if the new pin has a different no-load offset.");
  if (gpio == 3) say("Note: GPIO3 is a strapping pin; verify boot/idle behavior.");
  return true;
}

bool cmdSwap(int ctA, int ctB) {
  if (ctA < 1 || ctA > CT_COUNT || ctB < 1 || ctB > CT_COUNT || ctA == ctB) {
    say("Usage: swap <ctA 1-9> <ctB 1-9>");
    return false;
  }
  int tmp = ctPin[ctA];
  ctPin[ctA] = ctPin[ctB];
  ctPin[ctB] = tmp;
  savePinKey(ctA);
  savePinKey(ctB);
  dropEnergy(ctA);
  dropEnergy(ctB);
  pinsChanged();
  String labelA = isAllowedCtPin(ctPin[ctA]) ? ("GPIO" + String(ctPin[ctA])) : "UNASSIGNED";
  String labelB = isAllowedCtPin(ctPin[ctB]) ? ("GPIO" + String(ctPin[ctB])) : "UNASSIGNED";
  say("Swapped: CT" + String(ctA) + " -> " + labelA + ", CT" + String(ctB) + " -> " + labelB);
  return true;
}

void cmdPinreset() {
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (ctPin[ct] != DEFAULT_CT_PIN[ct]) dropEnergy(ct);
    ctPin[ct] = DEFAULT_CT_PIN[ct];
    savePinKey(ct);
  }
  pinsChanged();
  say("Channel -> pin table reset to defaults:");
  cmdPins();
}

void cmdCal() {
  say("Voltage GPIO" + String(PIN_V) + " calibration " + String(voltCal, 4));
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    String pinLabel = isAllowedCtPin(ctPin[ct]) ? ("GPIO" + String(ctPin[ct])) : "UNASSIGNED";
    say("CT" + String(ct) + " " + pinLabel + " | channel " + String(chId[ct]) + " | A/mV " + String(aPerMv[ct], 5) +
        " | zero " + String(covOff[ct], 4));
  }
}

void cmdCtinfo() {
  say("Measuring (about 2 s)...");
  Meas z;
  measureAndIntegrate(z);
  say("V(GPIO" + String(PIN_V) + "): " + String(z.V, 1) + " V (raw " + String(z.vRmsMv, 1) + " mV rms)" + (z.clip ? "  CLIPPING" : ""));
  if (z.V < V_MIN) {
    say("No mains voltage detected.");
    return;
  }
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    say("CT" + String(ct) + " GPIO" + String(ctPin[ct]) + ": level " + String(z.meanMv[ct], 0) + " mV | ac " + String(z.rmsMv[ct], 2) +
        " mV | cov-zero " + String(z.cov[ct] - covOff[ct], 2) + " (noise +/-" + String(z.covSE[ct], 2) + ") | " +
        (z.ctConnected[ct] ? "connected" : "NOT CONNECTED") + " | " + (z.ctLoad[ct] ? "load" : "no load"));
  }
}

bool cmdZero() {
  say("Zeroing CT offsets (about 20 seconds). Keep mains ON and all monitored loads OFF.");
  double acc[CT_INDEX_MAX] = {0};
  int ok = 0;

  for (int r = 0; r < 10; r++) {
    Meas z;
    measureAndIntegrate(z);
    if (z.V >= V_MIN) {
      for (int ct = 1; ct <= CT_COUNT; ct++) {
        if (!isCtActive(ct)) continue;
        acc[ct] += z.cov[ct];
      }
      ok++;
    }
  }

  if (ok == 0) {
    say("No valid GPIO4 mains voltage detected. Zero cancelled.");
    return false;
  }

  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    covOff[ct] = acc[ct] / ok;
    String key = "z" + String(ct);
    prefs.putDouble(key.c_str(), covOff[ct]);
    say("CT" + String(ct) + " GPIO" + String(ctPin[ct]) + " zero offset saved: " + String(covOff[ct], 4));
  }
  say("Zero calibration complete.");
  snapshotDirty = true;
  return true;
}

bool cmdCalv(float target) {
  if (!(target >= 50 && target <= 400)) {
    say("Usage: calv 230   (the real mains volts, from a multimeter)");
    return false;
  }
  double acc = 0;
  int ok = 0;
  for (int r = 0; r < 3; r++) {
    Meas z;
    measureAndIntegrate(z);
    if (z.V >= V_MIN) {
      acc += z.vRmsMv;
      ok++;
    }
  }
  if (ok == 0) {
    say("No mains voltage detected. Cancelled.");
    return false;
  }
  float newCal = (float) (target / (acc / ok));
  if (newCal > 0.01 && newCal < 10.0) {
    voltCal = newCal;
    prefs.putFloat("vCal2", newCal);
    say("Voltage calibration saved: " + String(newCal, 4) + " (now reads " + String(target, 1) + " V)");
    snapshotDirty = true;
    return true;
  }
  say("Calibration value out of range. Check the voltage wiring.");
  return false;
}

bool cmdCalp(int ct, float watts) {
  if (ct < 1 || ct > CT_COUNT || !(watts >= 5 && watts <= 20000)) {
    say("Usage: calp 1 100   (CT number, real watts of the load that is ON)");
    return false;
  }
  if (!isCtActive(ct)) {
    say("CT" + String(ct) + " has no GPIO pin assigned. Use: pin " + String(ct) + " <gpio>");
    return false;
  }

  double acc = 0;
  int ok = 0;
  for (int r = 0; r < 3; r++) {
    Meas z;
    measureAndIntegrate(z);
    if (z.V >= V_MIN && z.ctConnected[ct]) {
      acc += fabs(z.cov[ct] - covOff[ct]);
      ok++;
    }
  }
  if (ok == 0 || (acc / ok) < 1.0) {
    say("No load signal on that CT. Switch the load ON, keep it steady, and run zero first if you have not.");
    return false;
  }
  double newCal = watts / ((acc / ok) * voltCal);
  if (newCal > 0.0001 && newCal < 100.0) {
    aPerMv[ct] = (float) newCal;
    String key = "aCt" + String(ct);
    prefs.putFloat(key.c_str(), (float) newCal);
    say("CT" + String(ct) + " (GPIO" + String(ctPin[ct]) + ") calibration saved: " + String(newCal, 5) + " A/mV (now reads " + String(watts, 1) + " W)");
    snapshotDirty = true;
    return true;
  }
  say("Calibration value out of range. Check the clamp wiring.");
  return false;
}

void setCalibration(int ct, float value) {
  aPerMv[ct] = value;
  String key = "aCt" + String(ct);
  prefs.putFloat(key.c_str(), value);
  String pinLabel = isAllowedCtPin(ctPin[ct]) ? ("GPIO" + String(ctPin[ct])) : "UNASSIGNED";
  say("CT" + String(ct) + " (" + pinLabel + ") calibration saved: " + String(value, 5) + " A/mV");
  snapshotDirty = true;
}

bool setVoltageCalibration(float value) {
  if (!(value > 0.01 && value < 10.0)) {
    say("Invalid voltage calibration. Example: v1.087");
    return false;
  }
  voltCal = value;
  prefs.putFloat("vCal2", value);
  say("GPIO4 voltage calibration saved: " + String(value, 4));
  snapshotDirty = true;
  return true;
}

// ---------------------------------------------------------------------------
// Commissioning snapshot (pin table, calibration, raw readings)
// ---------------------------------------------------------------------------
void postSnapshot(const Meas &m) {
  if (deviceToken.length() == 0 || !netReady()) return;

  String body = "{";
  body += "\"clip\":" + jsonBool(m.clip) + ",";
  body += "\"mains\":" + jsonBool(m.V >= V_MIN) + ",";
  body += "\"firmware\":{\"label\":\"" + jsonEscape(FIRMWARE_LABEL) + "\",\"voltage_pin\":" + String(PIN_V) +
          ",\"ct_count\":" + String(CT_COUNT) + ",\"allowed_pins\":[";
  for (int i = 0; i < CT_COUNT; i++) {
    if (i > 0) body += ",";
    body += String(ALLOWED_CT_PINS[i]);
  }
  body += "]},";

  body += "\"pins\":[";
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (ct > 1) body += ",";
    body += "{\"ct\":" + String(ct) + ",\"pin\":" + String(isAllowedCtPin(ctPin[ct]) ? ctPin[ct] : 0) + "}";
  }
  body += "],";

  body += "\"calibration\":{\"voltage\":" + jsonNum(voltCal, 4) + ",\"channels\":[";
  bool first = true;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    if (!first) body += ",";
    first = false;
    body += "{\"ct\":" + String(ct) + ",\"pin\":" + String(ctPin[ct]) + ",\"a_per_mv\":" + jsonNum(aPerMv[ct], 5) +
            ",\"zero_offset\":" + jsonNum(covOff[ct], 4) + "}";
  }
  body += "]},";

  body += "\"raw\":[";
  first = true;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (!isCtActive(ct)) continue;
    if (!first) body += ",";
    first = false;
    body += "{\"ct\":" + String(ct) + ",\"pin\":" + String(ctPin[ct]) +
            ",\"level_mv\":" + jsonNum(m.meanMv[ct], 0) + ",\"ac_mv\":" + jsonNum(m.rmsMv[ct], 2) +
            ",\"cov_zero\":" + jsonNum(m.cov[ct] - covOff[ct], 2) + ",\"noise\":" + jsonNum(m.covSE[ct], 2) +
            ",\"connected\":" + jsonBool(m.ctConnected[ct]) + ",\"load\":" + jsonBool(m.ctLoad[ct]) + "}";
  }
  body += "]}";

  String response;
  int code = httpCall("POST", "/commissioning", body, response);
  if (code == 401) handleAuthError(response);
  else if (code <= 0) noteNetworkFailure("Snapshot upload failed");
  else if (code != 200) Serial.println("Snapshot rejected (HTTP " + String(code) + "): " + response);
  else snapshotDirty = false;
}

// ---------------------------------------------------------------------------
// Uploads
// ---------------------------------------------------------------------------
String nextBatchId() {
  String shortId = deviceUuid.length() > 12 ? deviceUuid.substring(deviceUuid.length() - 12) : deviceUuid;
  return shortId + "-" + String(bootCount) + "-" + String(millis()) + "-" + String(++batchSeq);
}

// The energy a batch carried is taken out of the running total once the app
// has accepted it.
void settleEnergy() {
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    energyWh[ct] -= batchEnergy[ct];
    if (energyWh[ct] < 1e-9) energyWh[ct] = 0;
    batchEnergy[ct] = 0;
  }
}

void sendHeartbeat() {
  String response;
  int code = httpCall("POST", "/heartbeat", "{}", response);
  if (code == 401) handleAuthError(response);
  else if (code <= 0) noteNetworkFailure("Heartbeat failed");
}

void sendPending() {
  String response;
  int code = httpCall("POST", "/measurements/batch", pendingBody, response);

  if (code == 200 || code == 201) {
    settleEnergy();
    hasPending = false;
    pendingBody = "";
    Serial.println("Uploaded batch " + String(batchSeq) + (code == 200 ? " (already stored)" : ""));
    return;
  }

  if (code == 401) {
    // The energy stays in the running total; the batch is rebuilt once the
    // token works again.
    hasPending = false;
    pendingBody = "";
    handleAuthError(response);
    return;
  }

  if (code == 408 || code == 429 || code >= 500) {
    uploadRetryAt = millis() + NET_BACKOFF_MS;
    Serial.println("Upload failed (HTTP " + String(code) + "); the batch is kept and retried.");
    return;
  }

  if (code > 0) {
    // The app refused the batch (for example a channel was removed). Nothing
    // was stored; the energy stays in the running total for the next batch.
    Serial.println("Upload rejected (HTTP " + String(code) + "): " + response);
    hasPending = false;
    pendingBody = "";
    fetchConfig();
    return;
  }

  uploadRetryAt = millis() + NET_BACKOFF_MS;
  noteNetworkFailure("Upload failed");
}

void uploadIfDue() {
  if (hasPending) {
    if ((long) (millis() - uploadRetryAt) >= 0) sendPending();
    return;
  }
  if (millis() - lastSend < intervalMs) return;
  lastSend = millis();

  bool any = false;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    if (isCtActive(ct) && ctSeen[ct] && cntI[ct] > 0 && chId[ct] > 0 && chEnabled[ct]) any = true;
  }

  if (cntV == 0 || !any) {
    // No mains or nothing to report: a heartbeat keeps the meter "online".
    Serial.println(cntV == 0 ? "No mains voltage this interval; sending a heartbeat."
                             : "No CT readings this interval; sending a heartbeat.");
    sendHeartbeat();
    resetAccumulators();
    return;
  }

  double voltage = sumV / cntV;
  String body = "{";
  body += "\"batch_id\":\"" + nextBatchId() + "\",";
  body += "\"voltage\":" + jsonNum(voltage, 2) + ",";
  body += "\"firmware_version\":\"" + jsonEscape(FIRMWARE_LABEL) + "\",";
  body += "\"wifi_rssi\":" + String((int) WiFi.RSSI()) + ",";
  body += "\"readings\":[";

  int count = 0;
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    batchEnergy[ct] = 0;
    if (!isCtActive(ct) || !ctSeen[ct] || cntI[ct] == 0) continue;
    if (chId[ct] <= 0 || !chEnabled[ct]) {
      Serial.println("CT" + String(ct) + " has no enabled channel in the panel; its reading was skipped.");
      if (chId[ct] <= 0) channelsDirty = true;
      continue;
    }
    if (count > 0) body += ",";
    count++;
    batchEnergy[ct] = energyWh[ct] > 0 ? energyWh[ct] : 0;
    body += "{\"ct_input\":" + String(ct);
    body += ",\"voltage\":" + jsonNum(voltage, 2);
    body += ",\"current\":" + jsonNum(sumI[ct] / cntI[ct], 3);
    body += ",\"power\":" + jsonNum(sumP[ct] / cntI[ct], 2);
    body += ",\"energy_wh\":" + jsonNum(batchEnergy[ct], 4);
    body += ",\"min_voltage\":" + jsonNum(minV, 2);
    body += ",\"max_voltage\":" + jsonNum(maxV, 2);
    body += ",\"min_current\":" + jsonNum(minI[ct], 3);
    body += ",\"max_current\":" + jsonNum(maxI[ct], 3);
    body += "}";
  }
  body += "]}";

  resetAccumulators();

  if (count == 0) {
    sendHeartbeat();
    return;
  }

  pendingBody = body;
  hasPending = true;
  sendPending();
}

// ---------------------------------------------------------------------------
// Commands queued in the panel
// ---------------------------------------------------------------------------
bool runPanelCommand(const String& type, int ct, int gpio, int ctA, int ctB, double volts, double watts) {
  if (type == "pins") {
    cmdPins();
    return true;
  }
  if (type == "cal") {
    cmdCal();
    return true;
  }
  if (type == "ctinfo") {
    cmdCtinfo();
    return true;
  }
  if (type == "pinreset") {
    cmdPinreset();
    return true;
  }
  if (type == "zero") {
    return cmdZero();
  }
  if (type == "pin") {
    return cmdPin(ct, gpio);
  }
  if (type == "swap") {
    return cmdSwap(ctA, ctB);
  }
  if (type == "calv") {
    return cmdCalv((float) volts);
  }
  if (type == "calp") {
    return cmdCalp(ct, (float) watts);
  }
  say("Unsupported command: " + type);
  return false;
}

void pollCommands() {
  lastPoll = millis();

  String response;
  int code = httpCall("GET", "/commands", "", response);
  if (code == 401) {
    handleAuthError(response);
    return;
  }
  if (code != 200) {
    if (code <= 0) noteNetworkFailure("Command poll failed");
    return;
  }
  if (!jsonParse(response)) return;

  const JNode* command = jItem(jMember(jRootNode(), "commands"), 0);
  if (!command) return;

  long id = (long) jNum(jMember(command, "id"), 0);
  String type = jStr(jMember(command, "type"));
  if (id <= 0 || type.length() == 0) return;

  // Read the arguments now: running the command replaces the parsed document.
  const JNode* payload = jMember(command, "payload");
  int ct = (int) jNum(jMember(payload, "ct"), 0);
  int gpio = (int) jNum(jMember(payload, "gpio"), -1);
  int ctA = (int) jNum(jMember(payload, "ct_a"), 0);
  int ctB = (int) jNum(jMember(payload, "ct_b"), 0);
  double volts = jNum(jMember(payload, "volts"), 0);
  double watts = jNum(jMember(payload, "watts"), 0);

  outCount = 0;
  bool ok = runPanelCommand(type, ct, gpio, ctA, ctB, volts, watts);

  Meas m;
  measureAndIntegrate(m);

  String result = "{\"status\":\"" + String(ok ? "completed" : "failed") + "\",\"output\":[";
  for (int i = 0; i < outCount; i++) {
    if (i > 0) result += ",";
    result += "\"" + jsonEscape(outLines[i]) + "\"";
  }
  result += "]";
  if (!ok && outCount > 0) result += ",\"error\":\"" + jsonEscape(outLines[outCount - 1]) + "\"";
  result += "}";

  String resultResponse;
  int resultCode = httpCall("POST", "/commands/" + String(id) + "/result", result, resultResponse);
  if (resultCode == 401) handleAuthError(resultResponse);
  else if (resultCode <= 0) noteNetworkFailure("Could not report the command result");
  else if (resultCode != 200) Serial.println("Could not report the command result (HTTP " + String(resultCode) + "): " + resultResponse);

  postSnapshot(m);
  if (channelsDirty) {
    if (syncChannels()) fetchConfig();
  }
}

// ---------------------------------------------------------------------------
// Serial Monitor
// ---------------------------------------------------------------------------
void handleSerialCommand(const String& input) {
  if (input == "help") { cmdHelp(); return; }
  if (input == "status") { cmdStatus(); return; }
  if (input == "pins") { cmdPins(); return; }
  if (input == "pinreset") { cmdPinreset(); return; }
  if (input == "cal") { cmdCal(); return; }
  if (input == "ctinfo") { cmdCtinfo(); return; }
  if (input == "zero") { cmdZero(); return; }
  if (input == "sync") { say(fetchConfig(true) ? "Config synced." : "Sync failed."); return; }
  if (input == "reboot") { say("Restarting..."); delay(200); ESP.restart(); return; }
  if (input == "reclaim") { say("Device token erased. Restarting to activate again..."); prefs.remove("tok"); delay(200); ESP.restart(); return; }
  if (input == "factory") { say("All stored settings erased. Restarting..."); prefs.clear(); delay(200); ESP.restart(); return; }

  if (input == "pin" || input.startsWith("pin ")) {
    int ct = 0, gpio = -1;
    if (sscanf(input.c_str(), "pin %d %d", &ct, &gpio) != 2) {
      say("Usage: pin <ct 1-9> <gpio 1,2,3,5-10 or 0>");
      return;
    }
    cmdPin(ct, gpio);
    return;
  }

  if (input == "swap" || input.startsWith("swap ")) {
    int ctA = 0, ctB = 0;
    if (sscanf(input.c_str(), "swap %d %d", &ctA, &ctB) != 2) {
      say("Usage: swap <ctA 1-9> <ctB 1-9>");
      return;
    }
    cmdSwap(ctA, ctB);
    return;
  }

  if (input.startsWith("calv ")) {
    cmdCalv(input.substring(5).toFloat());
    return;
  }

  if (input.startsWith("calp ")) {
    int ct = 0;
    float watts = 0;
    if (sscanf(input.c_str(), "calp %d %f", &ct, &watts) != 2) {
      say("Usage: calp 1 100   (CT number, real watts of the load that is ON)");
      return;
    }
    cmdCalp(ct, watts);
    return;
  }

  if (input == "server") { say("App address: " + serverUrl); return; }
  if (input.startsWith("server ")) {
    String raw = input.substring(7);
    raw.trim();
    String normalized = normalizeServerUrl(raw);
    // Needs a scheme and something after it, for example http://192.168.1.50:8000
    int schemeEnd = normalized.indexOf("://");
    if (schemeEnd < 0 || normalized.length() <= (unsigned int) (schemeEnd + 3) || normalized.indexOf(' ') >= 0) {
      say("Usage: server http://192.168.1.50:8000");
      return;
    }
    serverUrl = normalized;
    prefs.putString("srv", serverUrl);
    netBackoffUntil = 0;
    if (serverUrl.indexOf("localhost") >= 0 || serverUrl.indexOf("127.0.0.1") >= 0) {
      say("Note: " + serverUrl + " points at the meter itself. Use the LAN address of the computer that runs the app.");
    }
    say("App address set to " + serverUrl);
    return;
  }

  if (input == "claim") { say("Claim code: " + (claimCode.length() > 0 ? claimCode : String("(not set)"))); return; }
  if (input.startsWith("claim ")) {
    String raw = normalizeClaimCode(input.substring(6));
    if (raw.length() < 6 || raw.length() > 32) {
      say("That does not look like a claim code (10 characters, printed by devices:provision).");
      return;
    }
    claimCode = raw;
    prefs.putString("claim", claimCode);
    lastActivateAttempt = 0;
    say("Claim code set to " + claimCode);
    return;
  }

  if (input == "token") { say(deviceToken.length() > 0 ? "A device token is stored." : "No device token stored."); return; }
  if (input.startsWith("token ")) {
    String raw = input.substring(6);
    raw.trim();
    if (raw.length() < 20) {
      say("That does not look like a device token.");
      return;
    }
    deviceToken = raw;
    prefs.putString("tok", deviceToken);
    netBackoffUntil = 0;
    authWarned = false;
    say("Device token stored.");
    say(fetchConfig(true) ? "The app accepted the token." : "The app did not accept the token.");
    return;
  }

  if (input == "uuid") { say("Device id: " + deviceUuid); return; }
  if (input.startsWith("uuid ")) {
    String raw = input.substring(5);
    raw.trim();
    if (!isValidUuid(raw)) {
      say("A device id may only contain letters, digits and . _ : -");
      return;
    }
    deviceUuid = raw;
    prefs.putString("uuid", deviceUuid);
    say("Device id set to " + deviceUuid + ". Type 'reclaim' to activate with it.");
    return;
  }

  // Manual calibration values (kept from the reference sketch).
  if (input.length() > 1) {
    char type = tolower(input.charAt(0));

    if (type == 'v') {
      int colon = input.indexOf(':');
      float value = 0;
      if (colon > 1) {
        int pin = input.substring(1, colon).toInt();
        value = input.substring(colon + 1).toFloat();
        if (pin != PIN_V) {
          say("Voltage sensor is fixed to GPIO4. Use v4:1.087.");
          return;
        }
      } else {
        value = input.substring(1).toFloat();
      }
      setVoltageCalibration(value);
      return;
    }

    // Explicit form: cN:value, where N is logical CT1..CT9.
    int colon = input.indexOf(':');
    if (colon > 1 && type == 'c') {
      int ct = input.substring(1, colon).toInt();
      float value = input.substring(colon + 1).toFloat();
      if (ct >= 1 && ct <= CT_COUNT && value > 0.0001 && value < 100.0) setCalibration(ct, value);
      else say("Invalid CT calibration. Use c1:0.123 through c9:0.123.");
      return;
    }

    // Legacy syntax: c0.123 = CT1, d0.123 = CT2.
    if (type == 'c' || type == 'd') {
      float value = input.substring(1).toFloat();
      if (value > 0.0001 && value < 100.0) {
        setCalibration(type == 'c' ? 1 : 2, value);
        return;
      }
    }
  }

  say("Unknown command. Type 'help' for a list of commands.");
}

void checkSerialInput() {
  if (!Serial.available()) return;
  String input = Serial.readStringUntil('\n');
  input.trim();
  if (input.length() == 0) return;
  outCount = 0;
  handleSerialCommand(input);
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------
void setup() {
  Serial.begin(115200);
  delay(300);

  // One measurement takes 2 seconds and a request to an app that is not
  // answering can take several more. The loop watchdog (5 seconds by
  // default) must not restart the meter in the middle of that.
  disableLoopWDT();

  analogReadResolution(12);
  analogSetPinAttenuation(PIN_V, ADC_11db);
  for (int i = 0; i < CT_COUNT; i++) {
    analogSetPinAttenuation(ALLOWED_CT_PINS[i], ADC_11db);
  }

  prefs.begin("energy", false);

  // Batch ids must never repeat, not even after the settings were erased:
  // start from a random number when there is no stored counter.
  uint32_t storedBoot = prefs.getUInt("boot", 0);
  bootCount = storedBoot == 0 ? (esp_random() | 1UL) : storedBoot + 1;
  prefs.putUInt("boot", bootCount);

  bool usedPin[16] = {false};
  for (int ct = 1; ct <= CT_COUNT; ct++) {
    aPerMv[ct] = 0.123;   // proven starting calibration for every CT
    String calKey = "aCt" + String(ct);
    aPerMv[ct] = prefs.getFloat(calKey.c_str(), aPerMv[ct]);

    String zeroKey = "z" + String(ct);
    double legacyZero = 0.0;
    if (ct == 1) legacyZero = prefs.getDouble("cv4_1", prefs.getDouble("cov1", 0.0));
    if (ct == 2) legacyZero = prefs.getDouble("cv4_2", prefs.getDouble("cov2", 0.0));
    covOff[ct] = prefs.getDouble(zeroKey.c_str(), legacyZero);

    String pinKey = "pin" + String(ct);
    int savedPin = prefs.getInt(pinKey.c_str(), DEFAULT_CT_PIN[ct]);
    if (savedPin == 0 || isAllowedCtPin(savedPin)) {
      if (savedPin > 0 && usedPin[savedPin]) {
        ctPin[ct] = 0;
      } else {
        ctPin[ct] = savedPin;
        if (savedPin > 0) usedPin[savedPin] = true;
      }
    } else {
      ctPin[ct] = (DEFAULT_CT_PIN[ct] > 0 && !usedPin[DEFAULT_CT_PIN[ct]]) ? DEFAULT_CT_PIN[ct] : 0;
      if (ctPin[ct] > 0) usedPin[ctPin[ct]] = true;
    }
  }

  voltCal = prefs.getFloat("vCal2", prefs.getFloat("v4cal", 1.087));
  deviceToken = prefs.getString("tok", "");
  intervalMs = prefs.getULong("intv", 60000);

  serverUrl = normalizeServerUrl(prefs.getString("srv", SERVER_URL));
  deviceUuid = prefs.getString("uuid", DEVICE_UUID);
  claimCode = normalizeClaimCode(prefs.getString("claim", CLAIM_CODE));

  if (serverUrl.indexOf("localhost") >= 0 || serverUrl.indexOf("127.0.0.1") >= 0) {
    Serial.println("WARNING: " + serverUrl + " points at the meter itself.");
    Serial.println("Use the LAN address of the computer that runs the app, for example http://192.168.1.50:8000");
  }

  connectWiFi();

  if (WiFi.status() == WL_CONNECTED) {
    if (deviceToken.length() > 0) {
      syncChannels();
      fetchConfig(true);
    } else {
      tryActivate();
    }
  }

  lastSend = millis();
  resetAccumulators();

  Serial.println("Energy Monitor meter ready. Type 'help' for commands.");
  cmdStatus();

  if (deviceToken.length() > 0 && netReady()) {
    Meas m;
    measureAndIntegrate(m);
    postSnapshot(m);
  }
}

void loop() {
  checkSerialInput();

  // The meter keeps measuring while the network is down, so no energy is lost.
  Meas m;
  measureAndIntegrate(m);
  accumulate(m);

  if (millis() - lastPrint >= PRINT_INTERVAL) {
    lastPrint = millis();
    printStatus(m);
  }

  if (WiFi.status() != WL_CONNECTED) {
    static unsigned long lastReconnect = 0;
    if (!wifiNotConfigured && millis() - lastReconnect > 10000) {
      lastReconnect = millis();
      Serial.println("WiFi lost, reconnecting...");
      WiFi.reconnect();
    }
    return;
  }

  if (deviceToken.length() == 0) {
    if (netReady() && millis() - lastActivateAttempt >= ACTIVATE_RETRY_MS) tryActivate();
    return;
  }

  if (!netReady()) return;

  if (millis() - lastCfg >= CFG_INTERVAL) fetchConfig();
  if (millis() - lastPoll >= COMMAND_POLL_MS) pollCommands();

  if (channelsDirty) {
    if (syncChannels()) fetchConfig();
  }
  if (snapshotDirty) postSnapshot(m);

  uploadIfDue();
}
