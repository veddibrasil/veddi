// Sobe app isolada (sqlite descartável, Asaas falso, HTTP externo bloqueado) e entrega { base, act, stop }.
import { spawn, execFileSync } from 'node:child_process';
import { createServer } from 'node:net';
import { mkdirSync, createWriteStream } from 'node:fs';
import { join } from 'node:path';
import { isolatedEnvironment, artisan, root } from '../../Support/isolated.mjs';

export async function boot() {
    const probe = createServer();
    await new Promise(r => probe.listen(0, '127.0.0.1', r));
    const port = probe.address().port;
    await new Promise(r => probe.close(r));
    const isolated = isolatedEnvironment({
        APP_URL: `http://127.0.0.1:${port}`, FINANCE_ENABLED: 'true', QUEUE_CONNECTION: 'sync',
    });
    const out = join(root, 'test-results/finance');
    mkdirSync(out, { recursive: true });
    artisan(isolated, 'migrate', '--force');
    execFileSync('php', ['tests/Browser/finance/prepare.php'], { cwd: root, env: isolated.env, stdio: 'inherit' });
    const server = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/Browser/finance/router.php'], {
        cwd: root, env: { ...isolated.env, PHP_CLI_SERVER_WORKERS: '4' }, stdio: ['ignore', 'pipe', 'pipe'], detached: true,
    });
    const log = createWriteStream(join(out, 'server.log'));
    server.stdout.pipe(log); server.stderr.pipe(log);
    for (let i = 0; i < 100; i++) {
        try { if ((await fetch(`${isolated.values.APP_URL}/health`)).status < 500) break; } catch {}
        await new Promise(r => setTimeout(r, 150));
    }
    const act = (...args) => execFileSync('php', ['tests/Browser/finance/act.php', ...args], { cwd: root, env: isolated.env, encoding: 'utf8', timeout: 60_000 }).trim();
    const stop = () => { try { process.kill(-server.pid, 'SIGTERM'); } catch {} };
    return { base: isolated.values.APP_URL, act, stop, out, dir: isolated.directory };
}

export function scenario(page, problems, out, profile = 'admin') {
    return async (name, run) => {
        let active = page;
        let role = profile;
        const before = problems.length;
        try {
            await run((target, user) => { active = target; role = user; });
            if (problems.length > before) throw new Error(problems[before]);
            console.log('PASS', role, name);
        } catch (error) {
            const label = role + '-' + name;
            const message = label + ': ' + error.message.replace(/\s+/g, ' ').slice(0, 600);
            console.error('FAIL', message);
            problems.push(message);
            await active.screenshot({ path: join(out, 'fail-' + label.replace(/\W+/g, '-') + '.png'), fullPage: true }).catch(() => {});
        }
    };
}
