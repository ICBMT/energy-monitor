#pragma once

/*
 * Meter settings. Edit the four values below, then flash the sketch
 * (Arduino IDE: open energy_meter.ino, select your ESP32 board, Upload).
 *
 * The same values can be changed later from the Serial Monitor (115200 baud,
 * Newline ending) without flashing again:
 *
 *   server http://192.168.1.50:8000
 *   claim  ABCDEFGHJK
 *   uuid   esp32-meter-0001
 *   token  <device token>
 */

// ---- WiFi -------------------------------------------------------------
#define WIFI_SSID "your-wifi-name"
#define WIFI_PASSWORD "your-wifi-password"

// ---- App --------------------------------------------------------------
// Address of the Energy Monitor app on your computer. Start the app in its
// folder with
//
//   php artisan serve --host=0.0.0.0 --port=8000
//
// and use the LAN address of that computer (192.168.x.x / 10.x.x.x), never
// "localhost": the ESP32 is a separate device on your network.
#define SERVER_URL "http://192.168.1.50:8000"

// ---- Meter identity ---------------------------------------------------
// Provision the meter with exactly this id (run it in the app folder):
//
//   php artisan devices:provision --uuids=esp32-meter-0001
//
// The command prints the claim code. The same code is used once in the panel
// (Devices > Add device) to claim the meter.
#define DEVICE_UUID "esp32-meter-0001"
#define CLAIM_CODE "ABCDEFGHJK"
