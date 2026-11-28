import fs from 'node:fs';
import path from 'node:path';

const root = process.cwd();
const envPath = path.join(root, '.env');
const configPath = path.join(root, 'capacitor.config.json');

function readEnv(key) {
  if (process.env[key]) {
    return process.env[key];
  }
  if (!fs.existsSync(envPath)) {
    return undefined;
  }
  for (const line of fs.readFileSync(envPath, 'utf8').split(/\r?\n/)) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) {
      continue;
    }
    const idx = trimmed.indexOf('=');
    if (idx <= 0) {
      continue;
    }
    if (trimmed.slice(0, idx).trim() === key) {
      return trimmed.slice(idx + 1).trim().replace(/^["']|["']$/g, '');
    }
  }
  return undefined;
}

const rawUrl = readEnv('CAPACITOR_SERVER_URL') || readEnv('APP_URL') || 'https://deacons-school-system.onrender.com';
const serverUrl = rawUrl.replace(/\/+$/, '');
let host = 'deacons-school-system.onrender.com';
try {
  host = new URL(serverUrl).hostname;
} catch {
  // Keep default host
}

const config = JSON.parse(fs.readFileSync(configPath, 'utf8'));
config.server = {
  ...config.server,
  url: serverUrl,
  cleartext: serverUrl.startsWith('http://'),
  allowNavigation: Array.from(new Set([host, '*.onrender.com'])),
};

fs.writeFileSync(configPath, JSON.stringify(config, null, 2) + '\n', 'utf8');
console.log(`Updated capacitor.config.json server.url -> ${serverUrl}`);
