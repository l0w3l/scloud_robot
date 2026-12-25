import { spawn } from 'node:child_process';
import fs from 'node:fs';
import fsp from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';
import { chromium } from 'playwright-core';
import {
    authCookieCount,
    filterYoutubeCookies,
    hasAuthCookies,
    toNetscapeCookies,
} from './cookies.mjs';

const env = process.env;
const cookiesFile = env.COOKIES_FILE || '/var/www/html/storage/app/cookies.txt';
const config = {
    cookiesFile,
    statusFile: env.STATUS_FILE || path.join(path.dirname(cookiesFile), 'youtube-cookies-status.json'),
    profileDir: env.PROFILE_DIR || '/profile',
    refreshIntervalSeconds: Math.max(60, Number.parseInt(env.REFRESH_INTERVAL || '3600', 10) || 3600),
    loginPollSeconds: Math.max(5, Number.parseInt(env.LOGIN_POLL || '15', 10) || 15),
    cdpPort: Math.max(1024, Number.parseInt(env.CDP_PORT || '9222', 10) || 9222),
    display: env.DISPLAY || ':99',
    youtubeUrl: env.YOUTUBE_URL || 'https://www.youtube.com/',
};

let child = null;
let browser = null;
let browserMode = null;
let managedPage = null;
let stopping = false;
let loggedIn = false;
let nextRefreshAt = 0;
let lastLoginHintAt = 0;
const expectedStops = new WeakSet();

const status = {
    state: 'starting',
    logged_in: false,
    cookies_file: config.cookiesFile,
    cookie_count: 0,
    auth_cookie_count: 0,
    last_attempt_at: null,
    last_success_at: null,
    next_refresh_at: null,
    last_error: null,
    updated_at: null,
};

function log(message) {
    console.log(`[youtube-cookies ${new Date().toISOString()}] ${message}`);
}

function logError(message, error) {
    const detail = error instanceof Error ? error.message : String(error);
    console.error(`[youtube-cookies ${new Date().toISOString()}] ${message}: ${detail}`);
}

function sleep(milliseconds) {
    return new Promise((resolve) => {
        const deadline = Date.now() + milliseconds;
        const timer = setInterval(() => {
            if (stopping || Date.now() >= deadline) {
                clearInterval(timer);
                resolve();
            }
        }, Math.min(500, Math.max(50, milliseconds)));
    });
}

async function writeAtomic(target, contents, mode) {
    const directory = path.dirname(target);
    await fsp.mkdir(directory, { recursive: true });
    const temporary = path.join(
        directory,
        `.${path.basename(target)}.tmp-${process.pid}-${Date.now()}-${Math.random().toString(16).slice(2)}`,
    );
    const handle = await fsp.open(temporary, 'w', mode);
    try {
        await handle.writeFile(contents, 'utf8');
        await handle.sync();
    } finally {
        await handle.close();
    }
    await fsp.chmod(temporary, mode);
    await fsp.rename(temporary, target);
}

async function persistStatus(patch = {}) {
    Object.assign(status, patch, { updated_at: new Date().toISOString() });
    try {
        await writeAtomic(config.statusFile, `${JSON.stringify(status, null, 2)}\n`, 0o644);
    } catch (error) {
        logError('Unable to write cookie refresher status', error);
    }
}

async function loadPreviousStatus() {
    try {
        const previous = JSON.parse(await fsp.readFile(config.statusFile, 'utf8'));
        if (typeof previous.last_success_at === 'string') {
            status.last_success_at = previous.last_success_at;
        }
    } catch {
        // First run or unreadable status file.
    }
}

function headlessShellPath() {
    const root = process.env.PLAYWRIGHT_BROWSERS_PATH || '/ms-playwright';

    try {
        const directories = fs.readdirSync(root, { withFileTypes: true })
            .filter((entry) => entry.isDirectory() && entry.name.startsWith('chromium_headless_shell-'))
            .map((entry) => entry.name)
            .sort()
            .reverse();

        for (const directory of directories) {
            const directoryPath = path.join(root, directory);
            const subdirectories = fs.readdirSync(directoryPath, { withFileTypes: true })
                .filter((entry) => entry.isDirectory());

            for (const subdirectory of subdirectories) {
                for (const binary of ['chrome-headless-shell', 'headless_shell']) {
                    const candidate = path.join(directoryPath, subdirectory.name, binary);
                    if (fs.existsSync(candidate)) {
                        return candidate;
                    }
                }
            }
        }
    } catch {
        // Fall back to the full Chromium build.
    }

    return null;
}

function browserExecutable(mode) {
    if (mode === 'headful') {
        return chromium.executablePath();
    }

    return headlessShellPath() ?? chromium.executablePath();
}

function chromiumArguments(mode) {
    // Keep memory low on small servers without changing the persistent profile
    // or the exported cookie jar: fewer renderer/helper processes, modest V8 heap,
    // no spare renderer or background update services.
    const args = [
        '--no-sandbox',
        '--disable-setuid-sandbox',
        '--no-zygote',
        `--user-data-dir=${config.profileDir}`,
        '--no-first-run',
        '--no-default-browser-check',
        '--password-store=basic',
        '--disable-dev-shm-usage',
        '--disable-gpu',
        '--disable-software-rasterizer',
        '--in-process-gpu',
        '--disable-extensions',
        '--disable-component-update',
        '--disable-sync',
        '--disable-default-apps',
        '--disable-features=Translate,MediaRouter,OptimizationHints,'
            + 'AutofillServerCommunication,InterestFeedContentSuggestions,'
            + 'CalculateNativeWinOcclusion,BackForwardCache,SpareRendererForSitePerProcess,'
            + 'AudioServiceOutOfProcess',
        '--renderer-process-limit=1',
        '--js-flags=--max-old-space-size=192',
        '--disk-cache-size=67108864',
        '--media-cache-size=16777216',
        '--mute-audio',
        `--remote-debugging-port=${config.cdpPort}`,
        '--remote-allow-origins=*',
        '--lang=en-US',
    ];

    if (mode === 'headful') {
        args.push('--window-size=1024,768', '--window-position=0,0', config.youtubeUrl);
    } else {
        // If the headless shell is unavailable, run full Chromium in new headless mode.
        if (browserExecutable('headless') === chromium.executablePath()) {
            args.push('--headless=new');
        }
        // Stay idle on about:blank until the next refresh cycle.
        args.push('about:blank');
    }

    return args;
}

async function waitForCdp(timeoutMilliseconds = 30_000) {
    const deadline = Date.now() + timeoutMilliseconds;
    let lastError = null;

    while (Date.now() < deadline) {
        if (stopping) {
            throw new Error('Shutting down');
        }
        if (child && child.exitCode !== null) {
            throw new Error(`Chromium exited before CDP became available (code ${child.exitCode})`);
        }
        try {
            const response = await fetch(`http://127.0.0.1:${config.cdpPort}/json/version`);
            if (response.ok) {
                return;
            }
            lastError = new Error(`CDP HTTP ${response.status}`);
        } catch (error) {
            lastError = error;
        }
        await sleep(500);
    }

    throw new Error(`Timed out waiting for Chromium CDP: ${lastError instanceof Error ? lastError.message : lastError}`);
}

async function stopChild() {
    if (!child || child.exitCode !== null) {
        return;
    }

    const oldChild = child;
    expectedStops.add(oldChild);
    try {
        oldChild.kill('SIGTERM');
    } catch {
        // Ignore.
    }
    await Promise.race([
        new Promise((resolve) => oldChild.once('exit', resolve)),
        new Promise((resolve) => setTimeout(resolve, 3000)),
    ]);
    if (oldChild.exitCode === null) {
        try {
            oldChild.kill('SIGKILL');
        } catch {
            // Ignore.
        }
        await new Promise((resolve) => setTimeout(resolve, 250));
    }
}

async function launchBrowser(mode) {
    await stopChild();
    browser = null;
    browserMode = mode;
    managedPage = null;

    const executable = browserExecutable(mode);
    log(`Launching Chromium in ${mode} mode (${executable})`);

    const chromiumLog = fs.openSync('/tmp/chromium.log', 'w');
    const spawnedChild = spawn(executable, chromiumArguments(mode), {
        env: { ...process.env, DISPLAY: config.display },
        stdio: ['ignore', chromiumLog, chromiumLog],
    });
    fs.closeSync(chromiumLog);
    child = spawnedChild;
    spawnedChild.on('exit', (code, signal) => {
        if (!stopping && !expectedStops.has(spawnedChild) && (code !== 0 || signal)) {
            log(`Chromium exited (code=${code ?? 'null'}, signal=${signal ?? 'null'})`);
        }
        if (child === spawnedChild) {
            child = null;
            browser = null;
            managedPage = null;
        }
    });

    await waitForCdp();
    browser = await chromium.connectOverCDP(`http://127.0.0.1:${config.cdpPort}`);
    log('Connected to Chromium via CDP');
}

async function ensureBrowser(mode = browserMode ?? 'headless') {
    if (browserMode !== mode) {
        await stopChild();
        browser = null;
        managedPage = null;
    }

    if (browser && browser.isConnected() && browserMode === mode) {
        return browser;
    }

    if (browserMode === mode && child && child.exitCode === null) {
        try {
            browser = await chromium.connectOverCDP(`http://127.0.0.1:${config.cdpPort}`);
            log('Reconnected to Chromium via CDP');

            return browser;
        } catch {
            // Fall through and restart Chromium.
        }
    }

    await launchBrowser(mode);

    return browser;
}

async function getContext(currentBrowser) {
    const contexts = currentBrowser.contexts();
    if (contexts.length === 0) {
        throw new Error('Chromium has no browser context');
    }

    return contexts[0];
}

async function getManagedPage(context) {
    if (managedPage && !managedPage.isClosed()) {
        return managedPage;
    }

    const pages = context.pages();
    managedPage = pages.find((page) => {
        const url = page.url();

        return url.startsWith('http://') || url.startsWith('https://') || url.startsWith('about:');
    }) ?? pages[0] ?? await context.newPage();

    return managedPage;
}

async function readYoutubeCookies(context) {
    return filterYoutubeCookies(await context.cookies());
}

async function ensureLoginPage(context) {
    const page = await getManagedPage(context);

    try {
        const url = page.url();
        if (url === '' || url === 'about:blank' || url.startsWith('chrome://newtab')) {
            await page.goto(config.youtubeUrl, { waitUntil: 'domcontentloaded', timeout: 30_000 });
        }
    } catch (error) {
        logError('Unable to open YouTube login page', error);
    }
}

async function exportCookies(context) {
    const page = await getManagedPage(context);

    try {
        await page.goto(config.youtubeUrl, { waitUntil: 'domcontentloaded', timeout: 30_000 });
    } catch (error) {
        logError('YouTube page load failed during refresh; using the live cookie jar', error);
    }

    await sleep(1500);

    const nowSeconds = Math.floor(Date.now() / 1000);
    const cookies = await readYoutubeCookies(context);

    if (!hasAuthCookies(cookies, nowSeconds)) {
        throw new Error('YouTube session is not signed in; keeping the previous cookies file');
    }

    const netscape = toNetscapeCookies(cookies, nowSeconds);
    await writeAtomic(config.cookiesFile, netscape, 0o600);

    // Park the browser on a blank page so the exported snapshot is not rotated
    // by an active YouTube tab between refresh cycles.
    try {
        await page.goto('about:blank', { waitUntil: 'commit', timeout: 5_000 });
    } catch {
        // Non-fatal: the next refresh still reads the live browser cookie jar.
    }

    return {
        cookieCount: cookies.length,
        authCount: authCookieCount(cookies, nowSeconds),
    };
}

async function refresh(context) {
    const previousLoggedIn = loggedIn;
    const now = new Date();

    await persistStatus({
        state: 'refreshing',
        last_attempt_at: now.toISOString(),
    });

    try {
        const result = await exportCookies(context);
        const successAt = new Date();
        nextRefreshAt = Date.now() + config.refreshIntervalSeconds * 1000;
        loggedIn = true;
        await persistStatus({
            state: 'active',
            logged_in: true,
            cookie_count: result.cookieCount,
            auth_cookie_count: result.authCount,
            last_success_at: successAt.toISOString(),
            next_refresh_at: new Date(nextRefreshAt).toISOString(),
            last_error: null,
        });
        log(
            `Exported ${result.cookieCount} YouTube cookies (${result.authCount} auth cookies) to ${config.cookiesFile}; `
            + `next refresh at ${new Date(nextRefreshAt).toISOString()}`,
        );
        if (!previousLoggedIn) {
            log('YouTube login detected; no further manual action is needed until Google asks to sign in again.');
        }

        return config.refreshIntervalSeconds;
    } catch (error) {
        const message = error instanceof Error ? error.message : String(error);
        loggedIn = false;
        nextRefreshAt = 0;
        await persistStatus({
            state: 'waiting_for_login',
            logged_in: false,
            next_refresh_at: null,
            last_error: message,
        });
        logError('Cookie refresh failed', error);

        return config.loginPollSeconds;
    }
}

async function tick() {
    let currentBrowser = await ensureBrowser();
    let context = await getContext(currentBrowser);
    const nowSeconds = Math.floor(Date.now() / 1000);
    let cookies = await context.cookies();
    let youtubeCookies = filterYoutubeCookies(cookies, nowSeconds);
    let signedIn = hasAuthCookies(youtubeCookies, nowSeconds);

    if (!signedIn) {
        if (loggedIn) {
            log('YouTube session is no longer signed in; keeping the previous cookies file intact.');
        }
        loggedIn = false;
        nextRefreshAt = 0;

        if (browserMode !== 'headful') {
            log('Switching to headful Chromium so you can sign in through noVNC');
            currentBrowser = await ensureBrowser('headful');
            context = await getContext(currentBrowser);
            cookies = await context.cookies();
            youtubeCookies = filterYoutubeCookies(cookies, nowSeconds);
            signedIn = hasAuthCookies(youtubeCookies, nowSeconds);
        }

        if (!signedIn) {
            await ensureLoginPage(context);
            await persistStatus({
                state: 'waiting_for_login',
                logged_in: false,
                cookie_count: youtubeCookies.length,
                auth_cookie_count: 0,
                next_refresh_at: null,
                last_error: null,
            });

            const now = Date.now();
            if (now - lastLoginHintAt >= 300_000) {
                lastLoginHintAt = now;
                log(
                    'Not signed in to YouTube. Open the noVNC URL from the README (SSH tunnel to 127.0.0.1:6080), '
                    + 'sign in with the dedicated/burner Google account, then leave the page open.',
                );
            }

            return config.loginPollSeconds;
        }
    }

    if (!loggedIn || Date.now() >= nextRefreshAt) {
        const delay = await refresh(context);

        if (loggedIn) {
            if (browserMode === 'headful') {
                log('YouTube login confirmed; switching to low-memory headless Chromium');
                await ensureBrowser('headless');
            } else {
                // The YouTube page keeps a large renderer heap allocated even after
                // navigating to about:blank. A fresh headless shell on the same
                // persistent profile releases it while keeping the exported snapshot.
                log('Recycling headless Chromium to release renderer memory');
                await launchBrowser('headless');
            }
        }

        return delay;
    }

    if (browserMode === 'headful') {
        await ensureBrowser('headless');

        return 1;
    }

    const remainingSeconds = Math.max(1, Math.ceil((nextRefreshAt - Date.now()) / 1000));

    return Math.min(60, remainingSeconds);
}

async function shutdown() {
    stopping = true;
    log('Shutting down');

    if (browser && browser.isConnected()) {
        try {
            await Promise.race([
                browser.close(),
                new Promise((resolve) => setTimeout(resolve, 3000)),
            ]);
        } catch {
            // Ignore.
        }
    }

    await stopChild();
}

async function main() {
    fs.mkdirSync(path.dirname(config.cookiesFile), { recursive: true });
    fs.mkdirSync(config.profileDir, { recursive: true });
    await loadPreviousStatus();
    await persistStatus({ state: 'starting' });

    log(
        `Started: cookies=${config.cookiesFile}, profile=${config.profileDir}, `
        + `refresh=${config.refreshIntervalSeconds}s, cdpPort=${config.cdpPort}`,
    );

    process.on('SIGTERM', () => {
        stopping = true;
    });
    process.on('SIGINT', () => {
        stopping = true;
    });

    while (!stopping) {
        let sleepSeconds = config.loginPollSeconds;
        try {
            sleepSeconds = await tick();
        } catch (error) {
            logError('Refresher loop error', error);
            await persistStatus({
                state: 'error',
                logged_in: false,
                last_error: error instanceof Error ? error.message : String(error),
            });
            sleepSeconds = Math.min(60, config.loginPollSeconds * 2);
        }

        if (stopping) {
            break;
        }

        await sleep(Math.max(1, sleepSeconds) * 1000);
    }

    await shutdown();
}

main().catch(async (error) => {
    logError('Fatal error', error);
    await persistStatus({
        state: 'error',
        last_error: error instanceof Error ? error.message : String(error),
    }).catch(() => {});
    await shutdown();
    process.exitCode = 1;
});
