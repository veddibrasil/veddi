import { spawn, execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { randomBytes } from 'node:crypto';
import assert from 'node:assert/strict';
import { isolatedEnvironment, artisan, root } from '../../Support/isolated.mjs';

// Explicit test credentials only. Never use the developer's application environment.
assert(process.env.TEST_MYSQL_PASSWORD, 'Set TEST_MYSQL_PASSWORD for a disposable MySQL server.');
const database = `veddi_test_${randomBytes(8).toString('hex')}`;
const isolated = isolatedEnvironment({
    DB_CONNECTION: 'mysql', DB_DATABASE: database,
    DB_HOST: process.env.TEST_MYSQL_HOST || '127.0.0.1', DB_PORT: process.env.TEST_MYSQL_PORT || '3306',
    DB_USERNAME: process.env.TEST_MYSQL_USER || 'root', DB_PASSWORD: process.env.TEST_MYSQL_PASSWORD,
});
const output = join(root, 'test-results/mysql');
mkdirSync(output, { recursive: true });
const php = (file, ...args) => execFileSync('php', [`tests/Operational/mysql/${file}.php`, ...args], {
    cwd: root, env: isolated.env, encoding: 'utf8', timeout: 180_000,
});
const created = [];
const evidence = { engine: 'MySQL', scenarios: {} };
try {
    php('database', 'create', database); created.push(database);
    artisan(isolated, 'migrate', '--force');
    const preparation = php('prepare');
    writeFileSync(join(output, 'prepare.log'), preparation);
    assert(existsSync(join(isolated.directory, 'fixtures.json')), 'MySQL fixtures failed to initialize.');
    for (const scenario of ['stock', 'terminal', 'balance']) {
        const processes = [0, 1].map(actor => {
            const child = spawn('php', ['tests/Operational/mysql/race.php', scenario, String(actor)], { cwd: root, env: isolated.env });
            let stdout = '', stderr = '';
            child.stdout.on('data', data => stdout += data);
            child.stderr.on('data', data => stderr += data);
            const result = new Promise((resolve, reject) => {
                child.once('error', reject);
                child.once('close', code => {
                    try {
                        assert.equal(code, 0, `${scenario}: ${stdout}\n${stderr}`);
                        resolve(JSON.parse(stdout));
                    } catch (error) { reject(new Error(`${scenario}: ${stdout}\n${stderr}\n${error.message}`)); }
                });
            });
            // Attach a handler immediately; failures may arrive before both barriers are ready.
            result.catch(() => {});
            return { child, result };
        });
        try {
            const deadline = Date.now() + 25_000;
            while (![0, 1].every(actor => existsSync(join(isolated.directory, `${scenario}.ready-${actor}`)))) {
                if (Date.now() > deadline || processes.some(({ child }) => child.exitCode !== null)) throw new Error(`${scenario}: workers did not reach barrier`);
                await new Promise(resolve => setTimeout(resolve, 20));
            }
            writeFileSync(join(isolated.directory, `${scenario}.go`), 'go');
            const results = await Promise.all(processes.map(({ result }) => result));
            assert.deepEqual(results.map(result => result.result).sort(), ['accepted', 'rejected'], scenario);
            evidence.scenarios[scenario] = results;
            console.log(`PASS ${scenario}: one accepted, one rejected across separate PHP processes.`);
        } finally {
            for (const { child } of processes) if (child.exitCode === null) child.kill('SIGTERM');
        }
    }
    evidence.invariants = JSON.parse(php('assert'));
    const quote = value => `"${String(value).replaceAll('\\', '\\\\').replaceAll('"', '\\"')}"`;
    const credentials = join(isolated.directory, 'mysql.cnf');
    writeFileSync(credentials, `[client]\nhost=${quote(isolated.values.DB_HOST)}\nport=${isolated.values.DB_PORT}\nuser=${quote(isolated.values.DB_USERNAME)}\npassword=${quote(isolated.values.DB_PASSWORD)}\nprotocol=tcp\n`, { mode: 0o600 });
    const before = JSON.parse(php('database', 'digest', database));
    const clientEnvironment = { ...isolated.env, MYSQL_TEST_LOGIN_FILE: join(isolated.directory, 'unused-login.cnf') };
    const backup = execFileSync('mysqldump', [`--defaults-file=${credentials}`, '--single-transaction', '--skip-lock-tables', '--skip-comments', '--hex-blob', '--no-tablespaces', database], { env: clientEnvironment, maxBuffer: 64 * 1024 * 1024 });
    writeFileSync(join(isolated.directory, 'backup.sql'), backup, { mode: 0o600 });
    php('database', 'create', `${database}_restore`); created.push(`${database}_restore`);
    execFileSync('mysql', [`--defaults-file=${credentials}`, `${database}_restore`], { env: clientEnvironment, input: backup, maxBuffer: 64 * 1024 * 1024 });
    const restored = JSON.parse(php('database', 'digest', `${database}_restore`));
    assert.deepEqual(restored, before, 'Every restored table must have identical rows and content.');
    evidence.restore = { tables: Object.keys(before).length, rows: Object.values(before).reduce((sum, table) => sum + table.rows, 0), verified: true };
    console.log(`PASS restore: ${evidence.restore.tables} tables, ${evidence.restore.rows} rows, identical SHA-256 per table.`);
} finally {
    writeFileSync(join(output, 'evidence.json'), JSON.stringify(evidence, null, 2));
    for (const name of created.reverse()) php('database', 'drop', name);
    console.log(`Evidence: ${output}. Disposable backup: ${isolated.directory}`);
}
