// Opens every page of both editions in Chrome at phone size and fails when
// something is cut off, when a table is wider than the screen on a page that
// is not listed in mobile-wide-tables.json, or when a page's script breaks.
//
//   npm run check:mobile                 all pages
//   npm run check:mobile -- payments     pages whose name contains a word
//
// Screenshots: storage/framework/testing/phone/shots. CHROME_PATH names
// another Chrome. Spec: product/mobile.md §8.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const OUT = path.join(ROOT, 'storage/framework/testing/phone');
/** 340 is a 360 px phone with room for fonts wider than ours. */
const WIDTHS = [390, 340];
const HEIGHT = 844;
const EDITIONS = ['business', 'household'];
const words = process.argv.slice(2);
/** Pages whose tables are still wider than a phone. Only ever gets shorter. */
const WIDE = new Set(
    JSON.parse(
        fs.readFileSync(new URL('mobile-wide-tables.json', import.meta.url)),
    ),
);

function run(command, args, env = {}) {
    return new Promise((resolve, reject) => {
        const child = spawn(command, args, {
            cwd: ROOT,
            env: { ...process.env, ...env },
        });
        let said = '';
        child.stdout.on('data', (d) => (said += d));
        child.stderr.on('data', (d) => (said += d));
        child.on('error', reject);
        child.on('close', (code) =>
            code === 0
                ? resolve()
                : reject(
                      new Error(`${command} ${args.join(' ')} failed\n${said}`),
                  ),
        );
    });
}

function chromePath() {
    const found = [
        process.env.CHROME_PATH,
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
    ].find((p) => p && fs.existsSync(p));
    if (!found) {
        throw new Error('Chrome not found. Set CHROME_PATH.');
    }
    return found;
}

const TYPES = {
    '.js': 'text/javascript',
    '.css': 'text/css',
    '.woff2': 'font/woff2',
    '.svg': 'image/svg+xml',
    '.json': 'application/json',
};

/** The saved pages under /page/{name}, the build under /build. */
function serve(pages) {
    const server = http.createServer((request, response) => {
        const url = decodeURIComponent(
            new URL(request.url, 'http://localhost').pathname,
        );
        const page = pages[url.replace('/page/', '')];
        const file = path.join(OUT, path.normalize(url));
        if (page) {
            response.setHeader('Content-Type', 'text/html; charset=utf-8');
            response.end(page);
        } else if (
            url.startsWith('/build/') &&
            file.startsWith(path.join(OUT, 'build') + path.sep) &&
            fs.existsSync(file)
        ) {
            response.setHeader(
                'Content-Type',
                TYPES[path.extname(file)] ?? 'application/octet-stream',
            );
            fs.createReadStream(file).pipe(response);
        } else {
            response.statusCode = 404;
            response.end();
        }
    });
    return new Promise((resolve) =>
        server.listen(0, '127.0.0.1', () => resolve(server)),
    );
}

/** A small client for Chrome's own protocol, so no browser package is needed. */
async function openChrome() {
    const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'onse-phone-'));
    const child = spawn(
        chromePath(),
        [
            '--headless=new',
            '--remote-debugging-port=0',
            '--no-first-run',
            '--hide-scrollbars',
            `--user-data-dir=${profile}`,
            'about:blank',
        ],
        { stdio: ['ignore', 'ignore', 'pipe'] },
    );
    const address = await new Promise((resolve, reject) => {
        let said = '';
        child.stderr.on('data', (d) => {
            said += d;
            const found = said.match(/ws:\/\/\S+/);
            if (found) {
                resolve(found[0]);
            }
        });
        child.on('error', reject);
        child.on('close', () =>
            reject(new Error(`Chrome did not start\n${said}`)),
        );
    });
    const socket = new WebSocket(address);
    await new Promise((resolve, reject) => {
        socket.onopen = resolve;
        socket.onerror = () => reject(new Error('No connection to Chrome'));
    });
    let last = 0;
    const waiting = new Map();
    const listeners = [];
    socket.onmessage = (event) => {
        const message = JSON.parse(event.data);
        if (!message.id) {
            listeners.forEach((l) => l(message));
            return;
        }
        const { resolve, reject } = waiting.get(message.id);
        waiting.delete(message.id);
        if (message.error) {
            reject(new Error(message.error.message));
        } else {
            resolve(message.result);
        }
    };
    const fail = (why) => {
        waiting.forEach(({ reject }) => reject(new Error(why)));
        waiting.clear();
    };
    socket.onclose = () => fail('Chrome is gone');
    return {
        listeners,
        send: (method, params = {}, sessionId) =>
            new Promise((resolve, reject) => {
                const id = ++last;
                const late = setTimeout(() => {
                    waiting.delete(id);
                    reject(new Error(`${method}: no answer in 30 seconds`));
                }, 30_000);
                const done = (then) => (value) => {
                    clearTimeout(late);
                    then(value);
                };
                waiting.set(id, {
                    resolve: done(resolve),
                    reject: done(reject),
                });
                socket.send(JSON.stringify({ id, method, params, sessionId }));
            }),
        close: async () => {
            if (child.exitCode === null && child.signalCode === null) {
                const gone = new Promise((r) => child.on('close', r));
                child.kill('SIGKILL');
                await gone;
            }
            fs.rmSync(profile, { recursive: true, force: true, maxRetries: 5 });
        },
    };
}

/** Runs in the page. */
function look(width) {
    const shown = (e) => {
        const r = e.getBoundingClientRect();
        const s = getComputedStyle(e);
        return r.width > 1 && r.height > 1 && s.visibility !== 'hidden';
    };
    const scrolls = (e) =>
        ['auto', 'scroll'].includes(getComputedStyle(e).overflowX);
    const reachable = (e) => {
        for (let p = e; p; p = p.parentElement) {
            if (scrolls(p) && p.scrollWidth > p.clientWidth) {
                return true;
            }
        }
        return false;
    };
    /** Shortened with an ellipsis on purpose, inside the screen. */
    const truncated = (e) => {
        for (let p = e; p; p = p.parentElement) {
            if (getComputedStyle(p).textOverflow === 'ellipsis') {
                const r = p.getBoundingClientRect();
                return r.right <= width + 1 && r.left >= -1;
            }
        }
        return false;
    };
    const cut = new Set();
    const tables = new Set();
    const small = new Set();
    for (const e of document.querySelectorAll('body *')) {
        if (!shown(e) || e.closest('.sr-only, [data-slot=sidebar]')) {
            continue;
        }
        // Its own text too: a label may run out while the icon beside it fits.
        const boxes = e.children.length ? [] : [e.getBoundingClientRect()];
        for (const node of e.childNodes) {
            if (node.nodeType === Node.TEXT_NODE && node.data.trim()) {
                const range = document.createRange();
                range.selectNodeContents(node);
                boxes.push(...range.getClientRects());
            }
        }
        if (
            boxes.some(
                (b) => b.width > 1 && (b.right > width + 1 || b.left < -1),
            ) &&
            !truncated(e) &&
            !reachable(e)
        ) {
            const named = e.closest('a, button, td, th') ?? e;
            cut.add((named.textContent || e.tagName).trim().slice(0, 40));
        }
        // The app's own controls; links inside text are as high as the text.
        if (
            e.matches(
                'button:not([role=checkbox], [role=switch]), select, input:not([type=checkbox], [type=radio], [type=hidden])',
            ) &&
            e.getBoundingClientRect().height < 40
        ) {
            small.add(
                (
                    e.textContent ||
                    e.getAttribute('aria-label') ||
                    e.getAttribute('type') ||
                    e.tagName
                )
                    .trim()
                    .slice(0, 40),
            );
        }
        if (
            e.querySelector(':scope > table') &&
            scrolls(e) &&
            e.scrollWidth > e.clientWidth + 1
        ) {
            tables.add(e.scrollWidth);
        }
    }
    return {
        cut: [...cut],
        tables: [...tables],
        small: [...small],
        page: document.documentElement.scrollWidth,
        height: document.documentElement.scrollHeight,
    };
}

async function visit(chrome, base, names) {
    const results = [];
    const queue = names.flatMap((name) => WIDTHS.map((w) => [name, w]));
    const worker = async () => {
        const { targetId } = await chrome.send('Target.createTarget', {
            url: 'about:blank',
        });
        const { sessionId } = await chrome.send('Target.attachToTarget', {
            targetId,
            flatten: true,
        });
        const send = (method, params) => chrome.send(method, params, sessionId);
        const evaluate = async (expression) =>
            (
                await send('Runtime.evaluate', {
                    expression,
                    returnByValue: true,
                    awaitPromise: true,
                })
            ).result.value;
        let errors = [];
        chrome.listeners.push((m) => {
            if (
                m.sessionId === sessionId &&
                m.method === 'Runtime.exceptionThrown'
            ) {
                const d = m.params.exceptionDetails;
                errors.push(
                    (d.exception?.description ?? d.text).split('\n')[0],
                );
            }
        });
        await send('Page.enable');
        await send('Runtime.enable');
        await send('Emulation.setTouchEmulationEnabled', { enabled: true });
        while (queue.length) {
            const [name, width] = queue.shift();
            try {
                await send('Page.navigate', { url: 'about:blank' });
                errors = [];
                await send('Emulation.setDeviceMetricsOverride', {
                    width,
                    height: HEIGHT,
                    deviceScaleFactor: 1,
                    mobile: true,
                });
                await send('Page.navigate', { url: `${base}/page/${name}` });
                let ready = false;
                for (let i = 0; i < 150 && !ready; i++) {
                    await new Promise((r) => setTimeout(r, 100));
                    ready = await evaluate(
                        "document.readyState === 'complete' && (document.querySelector('#app')?.innerText.length ?? 0) > 20",
                    );
                }
                await evaluate('document.fonts.ready.then(() => true)');
                // Charts measure themselves after the first paint.
                await new Promise((r) => setTimeout(r, 200));
                const seen = await evaluate(`(${look.toString()})(${width})`);
                const shot = await send('Page.captureScreenshot', {
                    format: 'jpeg',
                    quality: 70,
                    captureBeyondViewport: true,
                    clip: {
                        x: 0,
                        y: 0,
                        width,
                        height: Math.min(seen.height, 2000),
                        scale: 1,
                    },
                });
                fs.writeFileSync(
                    path.join(OUT, 'shots', `${name}.${width}.jpg`),
                    Buffer.from(shot.data, 'base64'),
                );
                results.push({ name, width, ready, errors, ...seen });
            } catch (e) {
                throw new Error(`${name} at ${width} px: ${e.message}`, {
                    cause: e,
                });
            }
        }
    };
    await Promise.all(Array.from({ length: 4 }, worker));
    return results;
}

fs.rmSync(path.join(OUT, 'shots'), { recursive: true, force: true });
fs.mkdirSync(path.join(OUT, 'shots'), { recursive: true });
// A checkout without built files needs the build before the pages name them.
await run('npx', [
    'vp',
    'build',
    '--outDir',
    path.join(OUT, 'build'),
    '--emptyOutDir',
]);
const saved = () =>
    fs
        .readdirSync(OUT)
        .filter((f) => f.endsWith('.json'))
        .map((f) => path.join(OUT, f));
saved().forEach((f) => fs.rmSync(f));
await Promise.all(
    EDITIONS.map((edition) => {
        const test = edition[0].toUpperCase() + edition.slice(1);
        return run(
            'php',
            ['artisan', 'test', `tests/Mobile/${test}PagesTest.php`],
            {
                DB_CONNECTION: 'sqlite',
                DB_DATABASE: ':memory:',
            },
        );
    }),
);
const pages = Object.assign(
    {},
    ...saved().map((f) => JSON.parse(fs.readFileSync(f, 'utf8'))),
);
const names = Object.keys(pages).filter(
    (n) => words.length === 0 || words.some((w) => n.includes(w)),
);
if (names.length === 0) {
    throw new Error('No page has such a name.');
}

const server = await serve(pages);
const chrome = await openChrome();
let results;
try {
    results = await visit(
        chrome,
        `http://127.0.0.1:${server.address().port}`,
        names,
    );
} finally {
    await chrome.close();
    server.close();
}

const problems = [];
for (const r of results) {
    const at = `${r.name} at ${r.width} px`;
    if (!r.ready) {
        problems.push(`${at}: did not open`);
    }
    r.errors.forEach((e) => problems.push(`${at}: ${e}`));
    if (r.cut.length) {
        problems.push(`${at}: cut off: ${r.cut.slice(0, 5).join(' | ')}`);
    }
    if (r.small.length) {
        problems.push(
            `${at}: too small for a finger: ${r.small.slice(0, 5).join(' | ')}`,
        );
    }
    if (r.page > r.width) {
        problems.push(`${at}: the whole page is ${r.page} px wide`);
    }
    if (r.tables.length && !WIDE.has(r.name)) {
        problems.push(`${at}: a table is ${Math.max(...r.tables)} px wide`);
    }
}
const fits = [...WIDE].filter(
    (n) =>
        names.includes(n) &&
        !results.some((r) => r.name === n && r.tables.length),
);
console.log(`${names.length} pages at ${WIDTHS.join(' and ')} px.`);
if (fits.length) {
    console.log(
        `Fit now, take them off mobile-wide-tables.json: ${fits.join(', ')}`,
    );
}
if (problems.length) {
    console.error(problems.sort().join('\n'));
    process.exitCode = 1;
}
