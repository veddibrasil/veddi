import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import assert from 'node:assert/strict';
import { isolatedEnvironment, artisan, root } from '../../Support/isolated.mjs';

assert(process.env.TEST_MYSQL_PASSWORD, 'Informe TEST_MYSQL_PASSWORD para o servidor descartável.');
const database = 'veddi_test_' + randomBytes(8).toString('hex');
const isolated = isolatedEnvironment({
    DB_CONNECTION: 'mysql', DB_DATABASE: database, FINANCE_ENABLED: 'true',
    DB_HOST: process.env.TEST_MYSQL_HOST || '127.0.0.1', DB_PORT: process.env.TEST_MYSQL_PORT || '3306',
    DB_USERNAME: process.env.TEST_MYSQL_USER || 'root', DB_PASSWORD: process.env.TEST_MYSQL_PASSWORD,
});
const php = (script, ...args) => execFileSync('php', ['tests/Operational/mysql/' + script + '.php', ...args], {
    cwd: root, env: isolated.env, encoding: 'utf8', timeout: 300000,
});
php('database', 'create', database);
try {
    artisan(isolated, 'migrate', '--force');
    const result = php('finance', process.env.FINANCE_VOLUME || '1000', process.env.FINANCE_BATCH || '100');
    JSON.parse(result);
    mkdirSync(join(root, 'test-results/mysql'), { recursive: true });
    writeFileSync(join(root, 'test-results/mysql/finance.json'), result);
    console.log(result);
} finally {
    php('database', 'drop', database);
}
