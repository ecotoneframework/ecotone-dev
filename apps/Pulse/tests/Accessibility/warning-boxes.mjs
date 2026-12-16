import {chromium} from 'playwright-core';

const base = (process.argv[2] ?? process.env.PULSE_URL ?? '').replace(/\/$/, '');
if (base === '') {
    console.error('Usage: node warning-boxes.mjs <pulse url>');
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
const open = async (init = null) => {
    const context = await browser.newContext({viewport: {width: 1440, height: 900}});
    await context.addInitScript(() => {
        try {
            const now = new Date();
            localStorage.setItem('ecotone-pulse.intro-seen-on', `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`);
        } catch (error) {}
    });
    if (init !== null) {
        await context.addInitScript(init);
    }

    return {context, page: await context.newPage()};
};
const pageWithANotice = base + '/flow?find=no-such-node-anywhere';
const tap = (page, selector) => page.click(selector, {timeout: 2000}).catch(() => null);
const visible = (page, selector) => page.$eval(selector, (element) => element.checkVisibility()).catch(() => false);

{
    const {context, page} = await open();
    await page.goto(pageWithANotice);
    check('a warning box is shown by default', await visible(page, '.notice[data-find-none]'));
    check('a warning box has a close button', await page.$('.notice[data-find-none] [data-close-box]') !== null);
    await tap(page, '.notice[data-find-none] [data-close-box]');
    check('closing a warning box hides it', !(await visible(page, '.notice[data-find-none]')));
    await page.goto(base + '/');
    check('a page note has a close button', await page.$('.hint [data-close-box]') !== null);
    await tap(page, '.hint [data-close-box]');
    check('closing a page note hides it', !(await visible(page, '.hint')));
    await context.close();
}

{
    const {context, page} = await open();
    await page.goto(pageWithANotice);
    const toggle = await page.$('[data-warning-boxes-toggle]');
    check('the top bar offers a toggle for warning boxes', toggle !== null);
    check('the toggle starts with warning boxes shown', (await toggle?.getAttribute('aria-pressed')) === 'true');
    await tap(page, '[data-warning-boxes-toggle]');
    check('the toggle hides every warning box', !(await visible(page, '.notice[data-find-none]')));
    check('the toggle says the boxes are hidden', (await toggle?.getAttribute('aria-pressed')) === 'false');
    check('the choice is kept in local storage', (await page.evaluate(() => localStorage.getItem('pulse-warning-boxes'))) === 'hidden');
    await page.goto(base + '/');
    check('warning boxes stay hidden on the next page', !(await visible(page, '.hint')));
    check('the next page is hidden from its first paint', (await page.evaluate(() => document.documentElement.dataset.warningBoxes)) === 'hidden');
    await tap(page, '[data-warning-boxes-toggle]');
    check('the toggle shows the warning boxes again', await visible(page, '.hint'));
    check('the choice to show them is kept', (await page.evaluate(() => localStorage.getItem('pulse-warning-boxes'))) === 'shown');
    await context.close();
}

{
    const {context, page} = await open();
    await page.goto(base + '/flow');
    const info = '[data-verdict="info"][data-closable-box]';
    check('an info box is shown by default', await visible(page, info));
    check('an info box has a close button', await page.$(`${info} [data-close-box]`) !== null);
    await tap(page, `${info} [data-close-box]`);
    check('closing an info box hides it', !(await visible(page, info)));
    await page.reload();
    check('a closed info box stays closed after a reload', !(await visible(page, info)));
    check('the toggle says a box is closed', ((await page.$eval('[data-warning-boxes-toggle]', (toggle) => toggle.textContent)) ?? '').includes('1 closed'));
    await tap(page, '[data-warning-boxes-toggle]');
    check('the toggle brings a closed info box back', await visible(page, info));
    check('bringing closed boxes back leaves the other boxes shown', (await page.$eval('[data-warning-boxes-toggle]', (toggle) => toggle.getAttribute('aria-pressed'))) === 'true');
    await page.reload();
    check('a box that was brought back stays shown after a reload', await visible(page, info));
    await page.goto(pageWithANotice);
    await tap(page, '.notice[data-find-none] [data-close-box]');
    await page.reload();
    check('a closed warning box is shown again on the next request', await visible(page, '.notice[data-find-none]'));
    check('a warning box does not offer to close for good', (await page.$eval('.notice[data-find-none] [data-close-box]', (button) => button.getAttribute('aria-label'))) === 'Close this box');
    check('an info box offers to close for good', (await page.$eval('[data-closable-box] [data-close-box]', (button) => button.getAttribute('aria-label')).catch(() => null)) === 'Close this box for good' || await page.$('[data-closable-box]') === null);
    await context.close();
}

{
    const {context, page} = await open(() => {
        Object.defineProperty(window, 'localStorage', {get() { throw new Error('storage blocked'); }});
    });
    await page.goto(pageWithANotice);
    check('without web storage the warning box is still shown', await visible(page, '.notice[data-find-none]'));
    await tap(page, '[data-warning-boxes-toggle]');
    check('without web storage the toggle still hides the boxes for this page', !(await visible(page, '.notice[data-find-none]')));
    await context.close();
}

await browser.close();
if (failures.length > 0) {
    console.error(`${failures.length} check(s) failed`);
    process.exit(1);
}
console.log('every warning box check passed');
