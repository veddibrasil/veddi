import { spawn, execFileSync } from 'node:child_process';
import { createWriteStream, mkdirSync, existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { join } from 'node:path';
import assert from 'node:assert/strict';
import { isolatedEnvironment, artisan, root } from '../../Support/isolated.mjs';

const portServer = createServer();
await new Promise(resolve => portServer.listen(0, '127.0.0.1', resolve));
const port = portServer.address().port;
await new Promise(resolve => portServer.close(resolve));
const isolated = isolatedEnvironment({ APP_URL: `http://127.0.0.1:${port}` });
const output = join(root, 'test-results/pdv');
mkdirSync(output, { recursive: true });
const children = [];
const php = file => execFileSync('php', [`tests/Browser/pdv/${file}.php`], { cwd: root, env: isolated.env, encoding: 'utf8', timeout: 30_000 });
const state = () => JSON.parse(php('state'));
const workerArgs = ['tests/Browser/layout/artisan.php', 'queue:work', '--queue=critical,default,whatsapp,low,marketing', '--sleep=1', '--tries=1', '--timeout=30'];
const start = (args, name, env = isolated.env) => {
    const child = spawn('php', args, { cwd: root, env, stdio: ['ignore', 'pipe', 'pipe'], detached: true });
    const log = createWriteStream(join(output, `${name}.log`));
    child.stdout.pipe(log); child.stderr.pipe(log);
    children.push(child);
    return child;
};
try {
    console.log('Preparing disposable PDV database. External HTTP is blocked.');
    artisan(isolated, 'migrate', '--force');
    execFileSync('php', ['tests/Browser/pdv/prepare.php'], { cwd: root, env: isolated.env, stdio: 'inherit' });
    if (!existsSync(join(isolated.directory, 'seed.ready'))) throw new Error('PDV fixtures failed to initialize.');
    start(['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/Browser/pdv/router.php'], 'server', { ...isolated.env, PHP_CLI_SERVER_WORKERS: '4' });
    for (const phase of ['initial', 'restarted']) {
        php('probe');
        const before = state();
        assert.equal(before.queued_jobs, 5, 'Probes must remain queued while the worker is stopped.');
        assert(Object.values(before.workers).every(value => value === null));
        const worker = start(workerArgs, `worker-${phase}`);
        const deadline = Date.now() + 30_000;
        while (Object.values(state().workers).some(value => value === null)) {
            if (Date.now() > deadline || worker.exitCode !== null) throw new Error(`Worker ${phase} did not process every queue.`);
            await new Promise(resolve => setTimeout(resolve, 100));
        }
        console.log(`PASS worker ${phase}: queued probes processed on all five queues.`);
        if (phase === 'initial') {
            const stopped = new Promise(resolve => worker.once('close', resolve));
            process.kill(-worker.pid, 'SIGTERM');
            await stopped;
        }
    }
    let ready = false;
    for (let attempt = 0; attempt < 100; attempt++) {
        try { ready = (await fetch(`${isolated.values.APP_URL}/health`)).ok; } catch {}
        if (ready) break;
        if (children.some(child => child.exitCode !== null)) throw new Error('PHP server or worker exited. Inspect test-results/pdv.');
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    if (!ready) throw new Error('Isolated server did not become healthy.');
    const browser = spawn(process.execPath, ['node_modules/@playwright/test/cli.js', 'test', '--config=tests/Browser/pdv/playwright.config.mjs'], {
        cwd: root, env: { ...isolated.env, PDV_TEST_URL: isolated.values.APP_URL, CI: process.env.CI || '' }, stdio: 'inherit',
    });
    await new Promise((resolve, reject) => {
        browser.once('error', reject);
        browser.once('close', code => code === 0 ? resolve() : reject(new Error(`PDV browser regression failed (${code}).`)));
    });
} finally {
    for (const child of children) {
        if (child.exitCode === null) {
            try { process.kill(-child.pid, 'SIGTERM'); } catch {}
        }
    }
    console.log(`PDV evidence: ${output}. Disposable state: ${isolated.directory}`);
}
