import { mkdtempSync, mkdirSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { randomBytes } from 'node:crypto';
import { execFileSync } from 'node:child_process';

export const root = resolve(import.meta.dirname, '../..');

// Only this generated environment reaches PHP. Never inherit the project's .env or shell credentials.
export function isolatedEnvironment(overrides = {}) {
    const directory = mkdtempSync(join(tmpdir(), 'veddi-operational-'));
    for (const path of ['app/public', 'logs', 'framework/cache/data', 'framework/sessions', 'framework/views']) {
        mkdirSync(join(directory, 'storage', path), { recursive: true });
    }
    writeFileSync(join(directory, 'database.sqlite'), '');
    const values = {
        APP_ENV: 'local', APP_DEBUG: 'true', APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
        APP_URL: 'http://127.0.0.1:8779', APP_LOCALE: 'pt_BR', APP_TIMEZONE: 'America/Sao_Paulo',
        BCRYPT_ROUNDS: '4', DB_CONNECTION: 'sqlite', DB_DATABASE: join(directory, 'database.sqlite'),
        SESSION_DRIVER: 'file', SESSION_ENCRYPT: 'true', CACHE_STORE: 'file', QUEUE_CONNECTION: 'database',
        BROADCAST_CONNECTION: 'log', MAIL_MAILER: 'array', LOG_CHANNEL: 'single', NIGHTWATCH_ENABLED: 'false',
        CONNECTTEF_BASE_URL: 'http://connecttef.invalid', CONNECTTEF_API_KEY: 'isolated-test',
        CONNECTTEF_WEBHOOK_TOKEN: 'isolated-webhook', PDV_TAB_PAYMENTS_ENABLED: 'true',
        ASAAS_API_KEY: 'isolated-test', ASAAS_WEBHOOK_TOKEN: 'isolated-webhook', ASAAS_SANDBOX: 'true',
        STOCK_ENABLED: 'true', STOCK_GTIN_LOOKUP_ENABLED: 'false', OPERATIONS_MONITOR_ENABLED: 'false',
        ...overrides,
    };
    const quote = value => JSON.stringify(String(value));
    writeFileSync(join(directory, '.env.e2e'), Object.entries(values).map(([key, value]) => `${key}=${quote(value)}`).join('\n'), { mode: 0o600 });
    const env = { PATH: process.env.PATH, HOME: process.env.HOME, TMPDIR: tmpdir(), SC: directory };
    return { directory, env, values };
}

export function artisan(isolated, ...args) {
    return execFileSync('php', ['tests/Browser/layout/artisan.php', ...args], {
        cwd: root, env: isolated.env, encoding: 'utf8', timeout: 180_000,
    });
}
