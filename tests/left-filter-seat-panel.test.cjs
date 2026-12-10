/*
 * A departure the result filter hid and later shows again must still open its seat plan.
 *
 * filterBuses() hides a card together with the .wbtm_bus_details panel after it. It used to
 * show only the card again, so the panel kept an inline display:none and "Book Seat" loaded
 * the seat plan into a panel nobody could see (reported after changing a boat type / time /
 * name filter, or pressing Reset).
 *
 * npm install --prefix /tmp/wbtm-filter-qa jsdom@26 --ignore-scripts
 * NODE_PATH=/tmp/wbtm-filter-qa/node_modules node --test tests/left-filter-seat-panel.test.cjs
 */
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const plugin = path.resolve(__dirname, '..');
const jquery = path.resolve(plugin, '../../../wp-includes/js/jquery/jquery.min.js');

const card = (id, type, time) => `
	<div class="wbtm-bus-list wtbm_bus_counter wbtm_bus_search_journey_start" data-bus-id="${id}" data-bp-time="2026-12-26 ${time}">
		<input type="hidden" name="wbtm_bus_name" value="Boat ${id}" />
		<input type="hidden" name="wbtm_bus_type" value="${type}" />
	</div>
	<div class="wbtm_bus_details mT_xs" data-row_id="${id}"></div>`;

async function page() {
	const dom = new JSDOM(`<!doctype html><body>
		<div class="wbtm-filter-card">
			<label><input type="checkbox" class="filter-checkbox" data-filter="wbtm_bus_type" value="Ferry"></label>
			<label><input type="checkbox" class="filter-checkbox" data-filter="wbtm_bus_type" value="Speedboat"></label>
			<label><input type="checkbox" class="filter-checkbox" data-filter="wbtm_departure_time" value="6-12"></label>
			<span class="wbtm-filter-reset-btn wbtm_reset_filter-checkbox">Reset</span>
		</div>
		<div class="wbtm_bus_list_area">${card(101, 'Ferry', '07:30')}${card(102, 'Speedboat', '10:15')}${card(103, 'Ferry', '13:00')}</div>
	</body>`, { runScripts: 'outside-only' });
	dom.window.eval(fs.readFileSync(jquery, 'utf8'));
	dom.window.eval(fs.readFileSync(path.join(plugin, 'assets/global/wbtm_bus_left_filter.js'), 'utf8'));
	const $ = dom.window.jQuery;
	$.fx.off = true;
	// The plugin binds its handlers in $(document).ready(), which jQuery 3 runs
	// asynchronously; a ready callback queued after it runs once they exist.
	await new Promise((resolve) => $(resolve));
	return {
		$,
		tick: (value, on = true) => $(`.filter-checkbox[value="${value}"]`).prop('checked', on).trigger('change'),
		reset: () => $('.wbtm_reset_filter-checkbox').trigger('click'),
		cardHidden: (id) => $(`.wtbm_bus_counter[data-bus-id="${id}"]`)[0].style.display === 'none',
		panelHidden: (id) => $(`.wbtm_bus_details[data-row_id="${id}"]`)[0].style.display === 'none',
	};
}

test('a filtered-out departure is bookable again after Reset', async () => {
	const ui = await page();
	ui.tick('Speedboat');
	assert.ok(ui.cardHidden(101) && ui.panelHidden(101), 'ferry and its panel hidden while only speedboats are shown');
	ui.reset();
	assert.ok(!ui.cardHidden(101), 'ferry card back');
	assert.ok(!ui.panelHidden(101), 'ferry seat panel back, so Book Seat can show the seat plan');
	assert.equal(ui.$('.wbtm_bus_details[data-row_id="101"]').attr('style'), '', 'inline display cleared, stylesheet decides');
});

test('switching from one boat type to another restores the newly shown panels', async () => {
	const ui = await page();
	ui.tick('Speedboat');
	ui.tick('Speedboat', false);
	ui.tick('Ferry');
	for (const id of [101, 103]) {
		assert.ok(!ui.cardHidden(id) && !ui.panelHidden(id), `ferry ${id} card and panel shown`);
	}
	assert.ok(ui.cardHidden(102) && ui.panelHidden(102), 'speedboat card and panel still hidden');
});

test('departure time filter keeps panels in step with their cards', async () => {
	const ui = await page();
	ui.tick('6-12');
	assert.ok(ui.cardHidden(103) && ui.panelHidden(103), '13:00 departure hidden with its panel');
	ui.tick('6-12', false);
	assert.ok(!ui.cardHidden(103) && !ui.panelHidden(103), '13:00 departure and panel back');
});

test('a panel that was never filtered keeps no inline style', async () => {
	const ui = await page();
	ui.tick('Ferry');
	assert.equal(ui.$('.wbtm_bus_details[data-row_id="101"]').attr('style'), undefined, 'untouched panel not given a style attribute');
});
