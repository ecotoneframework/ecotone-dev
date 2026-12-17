import {chromium} from 'playwright-core';

const base = (process.argv[2] ?? process.env.PULSE_URL ?? '').replace(/\/$/, '');
if (base === '') {
    console.error('Usage: node intro.mjs <pulse url>');
    process.exit(2);
}

const browser = await chromium.launch({executablePath: process.env.CHROME_PATH ?? '/usr/bin/google-chrome', args: ['--no-sandbox']});
const failures = [];
const check = (name, condition) => {
    console.log(`${condition ? 'ok  ' : 'FAIL'} ${name}`);
    if (!condition) {
        failures.push(name);
    }
};
for (const javaScriptEnabled of [true, false]) {
    const page = await browser.newPage({javaScriptEnabled});
    await page.goto(base + '/');
    check('first visit opens directly on the dashboard', await page.isVisible('[data-shortcuts]') && !await page.isVisible('[data-intro]'));
    check('the header logo stays on the page', await page.isVisible('header.topbar a.brand svg'));
    for (const path of ['/flow', '/traces', '/dead-letters', '/service-map']) {
        await page.click('[data-shortcuts] a[href="' + path + '"]');
        check('opens ' + path + ' with JavaScript ' + javaScriptEnabled, new URL(page.url()).pathname === path && await page.isVisible('main h1'));
        await page.goBack();
    }
    await page.close();
}
await browser.close();
process.exitCode = failures.length ? 1 : 0;
