const { chromium } = require('playwright');
const assert = require('node:assert/strict');
const { randomInt } = require('node:crypto');

const baseURL = process.env.KADA_BROWSER_URL || 'http://127.0.0.1:8783';
assert.match(baseURL, /^http:\/\/127\.0\.0\.1:\d+$/);

async function run() {
    const browser = await chromium.launch({ executablePath: process.env.KADA_BROWSER_EXECUTABLE });
    try {
        const context = await browser.newContext({ baseURL, locale: 'fa-IR', acceptDownloads: true });
        context.setDefaultTimeout(15000);
        const errors = [];
        context.on('page', page => {
            page.on('pageerror', error => errors.push(error.name));
            page.on('response', response => {
                if (response.status() >= 500) errors.push(`Server error ${response.status()}`);
            });
        });
        const page = await context.newPage();
        const test = name => page.locator(`[data-test="${name}"]`);
        const field = name => page.locator(`main [wire\\:model="${name}"]`);
        const save = () => page.locator('main form[wire\\:submit="save"] button[type="submit"]').click();
        const waitForBackup = async name => {
            const outcome = test(name).or(test('backup-failed')).first();
            await outcome.waitFor({ timeout: 30000 });
            assert.equal(await outcome.getAttribute('data-test'), name, `Backup operation failed before ${name}`);
            return outcome;
        };

        await page.goto('/register');
        await test('register-name').fill('آزمون مرورگر');
        await test('register-phone').fill(`09${randomInt(100000000, 1000000000)}`);
        await test('register-user-button').click();
        const otp = await test('otp-exposed-code').locator('[dir="ltr"]').innerText();
        await test('otp-code').fill(otp.trim());
        await test('verify-otp-button').click();
        await page.waitForURL('**/khoneh');
        assert.equal(await page.locator('html').getAttribute('dir'), 'rtl');
        const home = page.url();
        console.log('OTP registration and workspace opened');

        await page.locator('main a[href$="/b/no"]').first().click();
        await field('name').fill('پرونده‌های نمونه');
        await save();
        await page.waitForURL(/\/b\/[0-9a-f-]{36}$/i);
        const project = page.url();
        await page.locator('main a[href$="/y/no"]').first().click();
        await field('title').fill('رکورد آزمایشی');
        await field('rows.0.key').fill('city');
        await field('rows.0.value').fill('تبریز');
        await save();
        await page.locator('[wire\\:click="continueAfterSave"]').click();
        await page.waitForURL('**/y');
        await page.locator('main a').filter({ hasText: 'رکورد آزمایشی' }).first().click();
        await page.waitForURL(/\/y\/[0-9a-f-]{36}$/i);
        await page.locator('main').getByText('تبریز', { exact: true }).first().waitFor();
        const record = page.url();
        console.log('Project and record created');

        const observer = await context.newPage();
        const ready = observer.waitForResponse(response => response.url() === `${project}/realtime` && response.ok());
        await observer.goto(project);
        await ready;
        await observer.locator('main').getByText('رکورد آزمایشی', { exact: true }).first().waitFor();
        await page.locator(`main a[href="${record}/v"]`).click();
        await field('title').fill('رکورد ویرایش‌شده');
        await save();
        await page.waitForURL(record);
        await test('record-history').getByText('رکورد آزمایشی', { exact: true }).first().waitFor();
        await observer.bringToFront();
        // The default polling fallback takes up to 25s when no socket is configured.
        await observer.locator('main').getByText('رکورد ویرایش‌شده', { exact: true }).first().waitFor({ timeout: 35000 });
        await observer.close();
        await page.bringToFront();
        console.log('Record edit, history and cross-tab polling verified');

        await page.goto(home);
        await page.locator('main a[href$="/backups"]').first().click();
        await test('backup-create').click();
        const link = await waitForBackup('backup-download');
        const [download] = await Promise.all([page.waitForEvent('download'), link.click()]);
        assert.match(download.suggestedFilename(), /^kada-.*\.kada$/);
        await page.locator('input[name="archive"]').setInputFiles(await download.path());
        await page.locator('form[enctype="multipart/form-data"] input[name="confirm"]').check();
        await test('backup-restore').click();
        await (await waitForBackup('backup-open')).click();
        await page.waitForURL('**/khoneh');
        assert.notEqual(page.url(), home);
        await page.locator('main a').filter({ hasText: 'پرونده‌های نمونه' }).first().click();
        await page.locator('main').getByText('رکورد ویرایش‌شده', { exact: true }).first().waitFor();
        assert.notEqual(page.url(), project);
        assert.deepEqual(errors, []);
        console.log('Encrypted download and recovery into a distinct workspace verified');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
});
