/**
 * Admin bus list: Bus Type names in the "All Types" dropdown are plain text.
 *
 * Loads the real script in jsdom.
 *
 * npm install --prefix /tmp/wbtm-attr-check jsdom
 * NODE_PATH=/tmp/wbtm-attr-check/node_modules node tests/bus-list-type-filter.test.cjs
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const name = '&lt;img data-xss-probe src=&quot;data:,&quot;&gt;';
const dom = new JSDOM(`<!doctype html><body><div class="wbtm-fleet">
<input id="wbtmSearchInput"><select id="wbtmTypeFilter"><option value="">All Types</option>
<option value="${name}">${name}</option><option value="AC &amp; Wifi">AC &amp; Wifi</option></select>
<table id="wbtmBusTable"><tbody id="wbtmTableBody"><tr class="wbtm-row" data-type="" data-cats="|AC &amp; Wifi|"><td>Bus</td></tr><tr class="wbtm-row" data-type="" data-cats="|Other|"><td>Bus</td></tr></tbody></table>
<div id="wbtmPageInfo"></div><div id="wbtmPageBtns"></div></div></body>`, { runScripts: 'outside-only' });
const { window } = dom;
const { document } = window;
window.eval(fs.readFileSync(path.join(__dirname, '../assets/admin/wbtm_bus_list.js'), 'utf8'));
document.dispatchEvent(new window.Event('DOMContentLoaded'));

const items = [...document.querySelectorAll('.wbtm-dropdown-option')];
assert.equal(items.length, 3, 'dropdown is built');
assert.equal(document.querySelectorAll('[data-xss-probe]').length, 0, 'stored name became an element');
assert.deepEqual(items.map((i) => i.firstElementChild.textContent), ['All Types', '<img data-xss-probe src="data:,">', 'AC & Wifi']);
for (const item of items) {
	assert.deepEqual([...item.children].map((c) => c.className), ['', 'wbtm-check'], 'label first, check icon second');
	assert.ok(item.querySelector('.wbtm-check svg polyline'), 'check icon is still drawn');
}
items[2].click();
assert.equal(document.getElementById('wbtmTypeFilter').value, 'AC & Wifi');
assert.equal(document.querySelector('.wbtm-dropdown-label').textContent, 'AC & Wifi');
assert.ok(items[2].classList.contains('selected') && !items[0].classList.contains('selected'));
assert.deepEqual([...document.querySelectorAll('.wbtm-row')].map((r) => r.style.display), ['', 'none'], 'the filter still filters');
items[1].click();
assert.equal(document.querySelectorAll('[data-xss-probe]').length, 0, 'selecting the stored name keeps it text');
console.log('bus-list-type-filter.test.cjs: all checks passed');
