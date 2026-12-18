import {chromium} from 'playwright-core';

const base = (process.argv[2] ?? process.env.PULSE_URL ?? '').replace(/\/$/, '');
if (base === '') {
    console.error('Usage: node core-view.mjs <pulse url>   (a Pulse with at least two services that answered). Set CHROME_PATH when Chrome is not /usr/bin/google-chrome.');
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
const context = await browser.newContext({viewport: {width: 1440, height: 900}});
const page = await context.newPage();
const box = (selector) => page.$eval(selector, (element) => { const rect = element.getBoundingClientRect(); return {top: rect.top, bottom: rect.bottom, left: rect.left, width: rect.width, height: rect.height, scrollY: window.scrollY}; }).catch(() => null);
const graphInView = async () => {
    const view = await box('[data-diagram-view]');

    const whole = await page.$eval('[data-diagram-stage]', (stage) => stage.getBoundingClientRect().height).catch(() => 0);

    return view !== null && view.scrollY === 0 && view.top >= 0 && view.top < 450 && (Math.min(view.bottom, 900) - view.top >= 400 || view.bottom <= 900 && view.height >= Math.min(whole, 140));
};
const follow = async (selector) => {
    await Promise.all([page.waitForNavigation({waitUntil: 'networkidle'}), page.click(selector)]);
};
const open = async (menu) => {
    if (!(await page.$eval(menu, (details) => details.open))) {
        await page.click(`${menu} > summary`);
    }
};

await page.goto(base + '/flow?view=detail', {waitUntil: 'networkidle'});
check('the flow graph is in view without scrolling', await graphInView());
check('the options of the flow graph are one bar joined to the graph', await page.$('[data-view-bar] + [data-diagram], [data-view-bar] + .graph-tools') !== null || await page.$('[data-view-bar]') !== null && (await box('[data-view-bar]')).bottom <= (await box('[data-diagram-view]')).top + 60);
check('services and scope are one control', (await page.$$('[data-view-services]')).length === 1 && await page.$('[data-scope-filter] select') === null && await page.$('[data-flow-services]') === null);
const aloneLink = await box('[data-graph-alone]');
const viewBox = await box('[data-diagram-view]');
check('the graph itself offers to open alone in a new window', aloneLink !== null && aloneLink.top >= viewBox.top - 4 && aloneLink.bottom <= viewBox.bottom && (await page.$eval('[data-graph-alone]', (link) => link.target)) === '_blank');
check('the zoom buttons sit over the graph', await page.$eval('.graph-tools', (tools) => { const view = document.querySelector('[data-diagram-view]').getBoundingClientRect(); const rect = tools.getBoundingClientRect(); return rect.top >= view.top - 1 && rect.bottom <= view.bottom + 1; }).catch(() => false));

await follow('[data-show-channels]');
check('the graph is in view after showing channels', await graphInView());
await follow('[data-hide-channels]');
await follow('[data-show-queries]');
check('the graph is in view after showing queries', await graphInView());
await follow('[data-hide-queries]');
await open('[data-view-services]');
await follow('[data-view-services] a[data-service-choice]');
if (await page.isVisible('[data-start-points]')) {
    check('a large service starts with paths to follow', await page.isVisible('.starts a') && !await page.isVisible('[data-diagram-view]'));
    await open('.full-graph');
    await page.waitForSelector('.diagram-ready');
}
check('a service graph can be explored', await page.isVisible('[data-diagram-view]'));
await page.goto(base + '/flow?view=detail', {waitUntil: 'networkidle'});
await follow('[data-diagram-stage] a[data-diagram-node], [data-diagram-stage] a[data-diagram-main]');
check('the graph is in view after following a node', await graphInView());
const opened = await page.evaluate(() => {
    const view = document.querySelector('[data-diagram-view]').getBoundingClientRect();
    const inside = (element) => { const rect = element.getBoundingClientRect(); return rect.left >= view.left - 1 && rect.right <= view.right + 1 && rect.top >= view.top - 1 && rect.bottom <= view.bottom + 1; };
    const scaleOf = document.querySelector('[data-diagram-stage]').style.transform.match(/scale\(([\d.]+)\)/);
    const followed = document.querySelector('[data-diagram-node][data-focused]');
    const labels = [...document.querySelectorAll('.diagram-arrows .da-label')];

    return {
        scale: Number(scaleOf?.[1] ?? 0),
        compact: document.querySelector('[data-diagram].diagram-compact') !== null,
        arrivals: [...document.querySelectorAll('[data-diagram-edge]')].filter((edge) => edge.dataset.label !== '').every((edge) => document.querySelector(`[data-diagram-node="${edge.dataset.to}"] [data-diagram-arrives]`)?.textContent.includes(edge.dataset.label) === true),
        everyNodeInside: [...document.querySelectorAll('[data-diagram-node]:not([hidden])')].every(inside),
        clippedNodes: [...document.querySelectorAll('[data-diagram-node]:not([hidden])')].filter((node) => [...node.querySelectorAll('.dn-kind, .dn-label, .dn-secondary, .dn-owner-line')].some((line) => line.getBoundingClientRect().right > node.getBoundingClientRect().right + 1)).length,
        followedInside: followed === null || inside(followed),
        labels: labels.every((label) => { const back = label.querySelector('rect')?.getBoundingClientRect(); const text = label.querySelector('text')?.getBoundingClientRect(); return back !== undefined && text !== undefined && back.left <= text.left && back.right >= text.right; }),
        outsideSaid: [...document.querySelectorAll('[data-graph-outside]:not([hidden])')].reduce((sum, button) => sum + Number(button.textContent.match(/\d+/)[0]), 0),
        outsideReal: [...document.querySelectorAll('[data-diagram-node]:not([hidden])')].filter((node) => { const rect = node.getBoundingClientRect(); const centre = rect.left + rect.width / 2; return centre < view.left || centre > view.right; }).length,
        mapShown: document.querySelector('[data-graph-map]:not([hidden])') !== null,
        cropped: document.querySelector('[data-diagram-stage]').getBoundingClientRect().width > view.width + 1 || document.querySelector('[data-diagram-stage]').getBoundingClientRect().height > view.height + 1,
        crossedNodes: [...document.querySelectorAll('[data-diagram-node]')].filter((node) => labels.some((label) => { const a = label.getBoundingClientRect(); const b = node.getBoundingClientRect(); return a.left < b.right && a.right > b.left && a.top < b.bottom && a.bottom > b.top; })).length,
    };
});
check('a followed node opens at a readable size', opened.scale >= (opened.compact ? 0.76 : 0.8));
check('a followed path that is not cropped has every node in view', opened.cropped || opened.everyNodeInside);
check('no node of a followed path cuts its text off', opened.clippedNodes === 0);
check('a compact path names every labelled arrow on the node it arrives at', !opened.compact || opened.arrivals);
check('a followed node opens inside the view', opened.followedInside);
check('a followed path says how many of its nodes are left and right of the view', opened.outsideSaid === opened.outsideReal);
check('a followed path larger than the view shows a map of the whole path', opened.mapShown === opened.cropped);
check('every arrow label has a background', opened.labels);
check('no arrow label covers a node', opened.crossedNodes === 0);

await page.goto(base + '/flow?view=detail', {waitUntil: 'networkidle'});
await page.click('.graph-tools button[aria-label="Zoom in"]');
await page.evaluate(() => window.scrollTo(0, 120));
const zoomBefore = await page.$eval('[data-diagram-stage]', (stage) => stage.style.transform);
await follow('[data-show-channels]');
check('the scroll position is kept after changing an option', Math.abs((await page.evaluate(() => window.scrollY)) - 120) <= 2);
check('the zoom is kept after changing an option', (await page.$eval('[data-diagram-stage]', (stage) => stage.style.transform)).split('scale')[1] === zoomBefore.split('scale')[1]);

await page.goto(base + '/flow?view=detail&channels=show', {waitUntil: 'networkidle'});
check('every service with its channels is laid out as a graph, not listed', await page.$eval('[data-diagram]', (diagram) => diagram.classList.contains('diagram-ready') && diagram.querySelector('svg.diagram-arrows') !== null).catch(() => false));

await page.goto(base + '/flow/graph?view=detail', {waitUntil: 'networkidle'});
const alone = await box('[data-diagram-view]');
check('the graph alone fills the window', alone !== null && alone.top <= 2 && alone.left <= 2 && alone.width >= 1436 && alone.height >= 880);
check('the graph alone needs no scrolling', await page.evaluate(() => document.documentElement.scrollHeight <= window.innerHeight + 1));
check('the controls of the graph alone sit over it', await page.$eval('[data-graph-overlay]', (overlay) => getComputedStyle(overlay).position !== 'static').catch(() => false));

const pages = {
    '/catalogue': '[data-catalogue-service]',
    '/traces': 'table.flow-types',
    '/dead-letters': '[data-dead-letter-core]',
    '/dead-letters?view=groups': '[data-dead-letter-core]',
};
for (const [path, core] of Object.entries(pages)) {
    await page.goto(base + path, {waitUntil: 'networkidle'});
    const first = await box(core);
    check(`${path}: what the page is for starts in the upper half of the window`, first !== null && first.top < 380);
    check(`${path}: its options are one bar`, (await page.$$('[data-view-bar]')).length === 1);
    if (path === '/traces' && await page.isVisible('[data-flow-filter]')) {
        const rows = page.locator('tr[data-flow-type]');
        const last = await rows.last().getAttribute('data-flow-type');
        await page.fill('[data-flow-filter]', last);
        check('filtering includes flows inside collapsed lists', await rows.last().isVisible());
        await page.fill('[data-flow-filter]', 'no-such-flow-anywhere');
        check('an unmatched filter reports zero flow types', await page.innerText('[data-flow-count]') === '0 flow types' && !await page.isVisible('tr[data-flow-type]:visible'));
        await page.fill('[data-flow-filter]', '');
        await page.check('[data-errors-only]');
        check('error filter only shows flows with errors', await page.locator('tr[data-flow-type]:visible [data-stat="runsWithErrors"]').evaluateAll(cells => cells.every(cell => Number(cell.textContent) > 0)));
    }
    if (path === '/dead-letters?view=groups' && await page.$('[data-group-messages]')) {
        await open('[data-group-messages]');
        await page.check('[data-group-messages] input[type="checkbox"]');
        check('selecting one message offers actions for one', await page.innerText('[data-selection-bar] .count') === '1 selected');
        await page.click('[data-clear-selection]');
        check('clearing the selection hides its actions', !await page.isVisible('[data-selection-bar]'));
    }
}
const service = await page.$eval('[data-nav-service]', (link) => link.dataset.navService);
for (const [path, core] of Object.entries({[`/services/${service}/projections`]: '[data-projections-core]', [`/services/${service}/message-groups`]: '[data-message-groups-core]', [`/flow/compare?service=${service}`]: '[data-compare-graph] [data-diagram-view]'})) {
    await page.goto(base + path, {waitUntil: 'networkidle'});
    const first = await box(core);
    check(`${path}: what the page is for starts in the upper half of the window`, first !== null && first.top < 450);
}

if (process.env.PULSE_TRACE_ID) {
    await page.goto(base + '/traces/trace/' + encodeURIComponent(process.env.PULSE_TRACE_ID));
    await page.waitForSelector('[data-step-picker] select');
    await page.selectOption('[data-step-picker] select', {index: 1});
    check('the step picker opens the matching panel', await page.locator('.span-panel.open').getAttribute('id') === await page.inputValue('[data-step-picker] select'));
    await page.click('[data-zoom="reset"]');
    const range = page.locator('[data-flame-range]');
    for (let i = 0; i < 40 && !(await range.innerText()).includes('µs'); i++) {
        await page.click('[data-zoom="in"]');
    }
    check('sub-millisecond zoom rounds both endpoints', /^Showing \d+ µs – \d+ µs/.test(await range.innerText()));
}

await browser.close();
if (failures.length > 0) {
    console.error(`${failures.length} check(s) failed`);
    process.exit(1);
}
console.log('every core view check passed');
