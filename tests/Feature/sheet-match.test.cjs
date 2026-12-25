const assert = require('node:assert');
const m = require('../../automation/n8n/sheet-match.cjs');
const sheet = require('../../database/data/ai-reply-sheet.json');
const route = (text, extra = {}) => m.route({ text, sheet, hasImage: false, hasContext: false, ...extra });

// Generic price, no product -> screenshot ask, never a guessed price.
assert.strictEqual(route('price koto').action, 'screenshot_ask');
assert.strictEqual(route('dam koto vai').action, 'screenshot_ask');
assert.strictEqual(route('দাম কত').action, 'screenshot_ask');
assert.ok(!/\d/.test(route('price koto').reply));
assert.strictEqual(route('dam kto?').action, 'screenshot_ask');
assert.strictEqual(route('kto').action, 'screenshot_ask');

// Misspelled product name -> fast template with clear match.
const lux = route('al arob luks er dam koto');
assert.strictEqual(lux.action, 'fast');
assert.strictEqual(lux.matches[0].product.canonical_name, 'Al Arab Lux');

// Comment on a product post: caption text identifies the product, so a
// generic "dam koto" comment answers that product instead of screenshot ask.
const comment = route('dam koto Al Arab Lux premium jubba', { hasContext: true });
assert.strictEqual(comment.action, 'fast');
assert.strictEqual(comment.matches[0].product.canonical_name, 'Al Arab Lux');

// Sensitive intents always hand over.
assert.strictEqual(route('complaint refund chai').action, 'handover');
assert.strictEqual(route('order korte chai').action, 'handover');

// Unknown -> conversation continues collecting details.
assert.strictEqual(route('xyzabc').action, 'continue');

// Fast path: deterministic templates, no Gemma.
const luxPrice = route('al arob luks er dam kto');
assert.strictEqual(luxPrice.action, 'fast');
assert.strictEqual(luxPrice.intent, 'price');
assert.ok(luxPrice.reply.includes('2,350'), luxPrice.reply);
const luxSize = route('Al Arab Lux size ki ki hoy');
assert.strictEqual(luxSize.action, 'fast');
assert.strictEqual(luxSize.intent, 'size');
assert.ok(luxSize.reply.includes('54/21'), luxSize.reply);
// Specific-size stock question stays off the template path.
assert.notStrictEqual(route('Al Arab Lux 54/21 size ache ki').action, 'fast');
// Delivery charges without a product still fast-answer from FAQ.
const del = route('delivery charge koto');
assert.strictEqual(del.action, 'fast');
assert.ok(del.reply.includes('৮০') && del.reply.includes('১২০'), del.reply);
const delMisspell = route('delivary charg kto');
assert.strictEqual(delMisspell.action, 'fast');
// COD fast, but bkash/advance payment stays handover.
assert.strictEqual(route('cash on delivery ache ki').action, 'fast');
assert.strictEqual(route('cod hobe?').action, 'fast');
assert.strictEqual(route('bkash e payment korbo').action, 'handover');
// Tiered-price product never gets a guessed template price.
const attar = route('sahi oudh dam koto');
assert.notStrictEqual(attar.action, 'fast');
// Image/voice never fast-path (product must be read from media first).
assert.notStrictEqual(route('Al Arab Lux dam koto', { hasImage: true }).action, 'fast');
assert.notStrictEqual(route('Al Arab Lux dam koto', { hasAudio: true }).action, 'fast');
// Live ERP price wins over sheet price.
const live = m.route({ text: 'Al Arab Lux dam koto', sheet, hasImage: false, hasContext: false, liveRows: [{ price: 2400, variants: [] }] });
assert.strictEqual(live.action, 'fast');
assert.ok(live.reply.includes('2,400'), live.reply);

console.log('sheet-match tests passed');
