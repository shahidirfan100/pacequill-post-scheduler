const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const { inspect, responsive } = require('./browser-diagnostics.cjs');

const baseURL = 'http://127.0.0.1:8090';
const settings = '/wp-admin/options-general.php?page=pacequill-post-scheduler';
const password = 'pacequill-test';
// WordPress 5.3.21 bundles a jQuery unload handler retired by modern Chrome.
// Record this core-only diagnostic rather than patching the tested WordPress version.
const coreUnload = entry => {
    if (entry.message !== 'Permissions policy violation: unload is not allowed in this document.') return false;
    try {
        const url = new URL(entry.url);
        return url.origin === baseURL && url.pathname === '/wp-admin/load-scripts.php' &&
            url.searchParams.get('ver') === '5.3.21' &&
            url.searchParams.get('load[chunk_0]') === 'jquery-core,jquery-migrate,utils';
    } catch { return false; }
};

async function login(page, user, destination) {
    await page.goto('/wp-login.php?redirect_to=' + encodeURIComponent(baseURL + destination));
    await page.fill('#user_login', user);
    await page.fill('#user_pass', password);
    const [response] = await Promise.all([
        page.waitForResponse(res => res.request().isNavigationRequest() && res.url() === baseURL + destination),
        page.click('#wp-submit'),
    ]);
    await page.waitForLoadState('load');
    return response;
}

(async () => {
    const browser = await chromium.launch({ channel: 'chrome' });
    try {
        const context = await browser.newContext({ baseURL, viewport: { width: 1440, height: 900 } });
        await inspect(context, 'pacequill-admin', async ({ measure, responses }) => {
            const page = await context.newPage();
            page.setDefaultTimeout(30000);
            assert.equal((await login(page, 'qa', settings)).status(), 200);
            await page.locator('.pacequill-enhanced').waitFor();
            assert.equal(await page.locator('[name=pacequill_batch]').getAttribute('aria-labelledby') !== null, true);
            await measure(page, 'settings');
            await responsive(page, '.pacequill', 'pacequill-settings');
            const input = page.locator('[name=pacequill_batch]');
            await input.focus();
            assert.equal(await input.evaluate(el => document.activeElement === el), true);
            await input.fill('3');
            await Promise.all([
                page.waitForNavigation({ waitUntil: 'load' }),
                page.locator('[name=pacequill_update_options]').click(),
            ]);
            assert.equal(await page.locator('[name=pacequill_batch]').inputValue(), '3');
            await page.goto(settings);
            assert.equal(await page.locator('[name=pacequill_batch]').inputValue(), '3');

            const invalid = await context.request.post(settings, {
                form: { pacequill_update_options: '1', pacequill_batch: '99', pacequill_nonce: 'invalid' },
                maxRedirects: 0,
            });
            // WordPress can already have sent admin headers before the settings callback runs.
            assert.ok([200, 403].includes(invalid.status()), 'Unexpected nonce denial status: ' + invalid.status());
            assert.match(await invalid.text(), /The link you followed has expired/);
            await page.goto(settings);
            assert.equal(await page.locator('[name=pacequill_batch]').inputValue(), '3');

            if (await page.locator('[name=pacequill_disable_scheduler]').count()) {
                await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('[name=pacequill_disable_scheduler]').click()]);
            }
            await page.locator('[name=pacequill_enable_scheduler]').waitFor();
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('[name=pacequill_enable_scheduler]').click()]);
            await page.locator('[name=pacequill_disable_scheduler]').waitFor();
            await Promise.all([page.waitForNavigation({ waitUntil: 'load' }), page.locator('[name=pacequill_disable_scheduler]').click()]);
            await page.locator('[name=pacequill_enable_scheduler]').waitFor();
            await measure(page, 'disabled-after-roundtrip');
            const start = responses.length;
            const post = process.env.BROWSER_PUBLIC_POST_ID;
            assert.match(post || '', /^\d+$/);
            const front = await page.goto('/?p=' + post);
            assert.equal(front.status(), 200);
            await measure(page, 'front-page');
            assert.ok(!responses.slice(start).some(r => r.url.includes('/wp-content/plugins/pacequill-post-scheduler/')), 'Admin-only assets appeared on the front end');
        }, () => false, coreUnload);
        const readOnly = await browser.newContext({ baseURL, viewport: { width: 390, height: 844 } });
        await inspect(readOnly, 'pacequill-subscriber', async () => {
            const page = await readOnly.newPage();
            assert.equal((await login(page, 'browser-subscriber', settings)).status(), 403);
            assert.equal(await page.locator('.pacequill').count(), 0);
        }, entry => entry.method === 'GET' && entry.url === baseURL + settings && entry.status === 403, coreUnload);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
