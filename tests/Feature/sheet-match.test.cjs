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

// Misspelled product name -> direct with clear match.
const lux = route('al arob luks er dam koto');
assert.strictEqual(lux.action, 'direct');
assert.strictEqual(lux.matches[0].product.canonical_name, 'Al Arab Lux');

// Comment on a product post: caption text identifies the product, so a
// generic "dam koto" comment answers that product instead of screenshot ask.
const comment = route('dam koto Al Arab Lux premium jubba', { hasContext: true });
assert.strictEqual(comment.action, 'direct');
assert.strictEqual(comment.matches[0].product.canonical_name, 'Al Arab Lux');

// Sensitive intents always hand over.
assert.strictEqual(route('complaint refund chai').action, 'handover');
assert.strictEqual(route('order korte chai').action, 'handover');

// Unknown -> conversation continues collecting details.
assert.strictEqual(route('xyzabc').action, 'continue');

console.log('sheet-match tests passed');
