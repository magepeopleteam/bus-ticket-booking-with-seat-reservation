/*
 * Admin price fields must keep a decimal point the user types.
 *
 * The .wbtm_price_validation handler rewrote the field on every keyup. While a number input
 * shows "9." the browser reports its value as "9", so writing that back deleted the dot and
 * a 9.99 fare was saved as 999 (12.5 became 512). It now cleans the value on change only.
 *
 * Needs a real browser: jsdom does not emulate how a number input reports a half-typed value.
 *   npm install --prefix /tmp/wbtm-price-qa playwright-core --ignore-scripts
 *   NODE_PATH=/tmp/wbtm-price-qa/node_modules CHROME_PATH=/usr/bin/google-chrome \
 *     node --test tests/admin-price-decimal-input.test.cjs
 */
const { test, before, after } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright-core');

const plugin = path.resolve(__dirname, '..');
const jquery = process.env.WBTM_JQUERY || path.resolve(plugin, '../../../wp-includes/js/jquery/jquery.min.js');
const globalJs = path.join(plugin, 'mp_global/assets/mp_style/wbtm_plugin_global.js');

// The three admin fields that carry the class: ticket price, extra service price, seat price increase.
const html = `<!doctype html><body><div class="wbtm_style">
	<input id="ticket" type="number" pattern="[0-9]*" step="0.01" class="formControl wbtm_price_validation">
	<input id="extra" type="number" pattern="[0-9]*" step="0.01" class="formControl wbtm_price_validation">
	<input id="percent" type="number" pattern="[0-9]*" step="1" class="formControl wbtm_price_validation">
</div></body>`;

let browser;
let page;

before(async () => {
	browser = await chromium.launch({ executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome' });
	page = await browser.newPage();
	await page.setContent(html);
	await page.addScriptTag({ content: fs.readFileSync(jquery, 'utf8') });
	await page.addScriptTag({ content: fs.readFileSync(globalJs, 'utf8') });
});

after(async () => {
	await browser?.close();
});

async function typeInto(id, text) {
	await page.fill(`#${id}`, '');
	await page.click(`#${id}`);
	await page.keyboard.type(text, { delay: 20 });
	await page.keyboard.press('Tab'); // blur fires change, so the cleanup runs as on save
	return page.$eval(`#${id}`, (el) => el.value);
}

test('a typed decimal ticket price keeps its decimal point', async () => {
	assert.equal(await typeInto('ticket', '9.99'), '9.99');
	assert.equal(await typeInto('ticket', '12.5'), '12.5');
	assert.equal(await typeInto('ticket', '0.75'), '0.75');
});

test('a typed decimal extra service price keeps its decimal point', async () => {
	assert.equal(await typeInto('extra', '4.25'), '4.25');
});

test('whole-number prices are unchanged', async () => {
	assert.equal(await typeInto('ticket', '100'), '100');
	assert.equal(await typeInto('percent', '15'), '15');
});

test('a pasted decimal price is kept', async () => {
	await page.fill('#ticket', '12.50');
	await page.keyboard.press('Tab');
	assert.equal(await page.$eval('#ticket', (el) => el.value), '12.50');
});

test('letters still cannot be entered', async () => {
	assert.equal(await typeInto('ticket', '1a2b.5'), '12.5');
});

test('the handler is still bound to change', async () => {
	await page.$eval('#extra', (el) => {
		el.type = 'text'; // simulate a caller that uses the class on a text field
		el.value = '7.5abc';
		el.dispatchEvent(new Event('change', { bubbles: true }));
	});
	assert.equal(await page.$eval('#extra', (el) => el.value), '7.5');
});
