// Spelling-tolerant sheet matching + intent routing for direct replies.
// Pure functions: unit-tested with node, concatenated into the n8n
// "Prepare draft request" code node by build-local-workflow.cjs.
const normText = s => String(s || '').toLowerCase().replace(/[^\p{L}\p{M}\p{N}]+/gu, ' ').trim();
const phonetic = t => t
  .replace(/ph/g, 'f').replace(/sh/g, 's').replace(/ch/g, 'c')
  .replace(/bh/g, 'b').replace(/dh/g, 'd').replace(/gh/g, 'g').replace(/kh/g, 'k').replace(/jh/g, 'j').replace(/th/g, 't')
  .replace(/q/g, 'k').replace(/x/g, 'ks').replace(/z/g, 'j').replace(/v/g, 'b').replace(/y/g, 'i')
  .replace(/ee/g, 'e').replace(/oo/g, 'o').replace(/aa/g, 'a').replace(/ou/g, 'u')
  .replace(/(.)\1+/g, '$1').replace(/h$/, '');
const tokensOf = s => normText(s).split(' ').filter(t => t.length >= 2).map(phonetic);
const editDistance = (a, b) => {
  if (Math.abs(a.length - b.length) > 3) return 99;
  let prev = Array.from({ length: b.length + 1 }, (_, i) => i);
  for (let i = 1; i <= a.length; i++) {
    const cur = [i];
    for (let j = 1; j <= b.length; j++) cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
    prev = cur;
  }
  return prev[b.length];
};
const tokenSim = (a, b) => {
  if (a === b) return 1;
  const min = Math.min(a.length, b.length), max = Math.max(a.length, b.length);
  if (min >= 3 && (a.startsWith(b) || b.startsWith(a))) return 0.72 + 0.28 * (min / max);
  const d = editDistance(a, b);
  let sim = 1 - d / max;
  if (d === 1 && max >= 4) sim = Math.max(sim, 0.8);
  if (d === 2 && max >= 7) sim = Math.max(sim, 0.7);
  const skeleton = t => t.replace(/[aeiou]/g, '');
  if (skeleton(a).length >= 3 && skeleton(a) === skeleton(b)) sim = Math.max(sim, 0.82);
  return sim;
};
const splitList = v => Array.isArray(v) ? v : String(v || '').split(/[,;]/).map(s => s.trim()).filter(Boolean);

function matchSheet(text, sheet) {
  const textTokens = [...new Set(tokensOf(text))];
  const joined = textTokens.join('');
  const scored = (sheet?.products || []).map(p => {
    const names = [p.canonical_name, ...splitList(p.aliases_banglish), ...splitList(p.aliases_bangla), ...splitList(p.misspellings)];
    let best = 0;
    const generic = new Set(['jubba', 'panjabi', 'katua', 'koti', 'pajama', 'borka', 'hijab', 'premium', 'classic', 'lux', 'elite', 'arabian', 'set', 'combo', 'piece', 'collection', 'new', 'জুব্বা', 'পাঞ্জাবি', 'কাতুয়া', 'কটি', 'পাজামা', 'বোরকা', 'হিজাব', 'আরব', 'লাক্স', 'এলিট', 'ক্লাসিক', 'প্রিমিয়াম'].map(phonetic));
    for (const name of names) {
      const nameTokens = tokensOf(name).filter(t => !['al', 'el', 'the'].includes(t));
      if (!nameTokens.length) continue;
      let score = nameTokens.reduce((sum, t) => sum + Math.max(0, ...textTokens.map(x => tokenSim(t, x))), 0) / nameTokens.length;
      // Generic category words alone never verify a product: a distinctive
      // name token must match, otherwise cap below the direct threshold.
      const distinctive = nameTokens.filter(t => !generic.has(t) && t.length >= 3);
      if (!distinctive.length && name !== p.canonical_name) continue;
      if (nameTokens.length < 2 && name !== p.canonical_name) continue;
      if (distinctive.length) {
        const distinctiveBest = Math.max(...distinctive.map(t => Math.max(0, ...textTokens.map(x => tokenSim(t, x)))));
        if (distinctiveBest < 0.8) score = Math.min(score, 0.6);
      }
      best = Math.max(best, score);
      const joinedName = nameTokens.join('');
      if (joinedName.length >= 5 && joined.includes(joinedName)) best = Math.max(best, 0.97);
    }
    return { product: p, score: Math.round(best * 100) / 100 };
  }).filter(x => x.score >= 0.5).sort((a, b) => b.score - a.score);
  return scored.slice(0, 3);
}

function detectIntent(text, sheet) {
  const norm = ' ' + normText(text) + ' ';
  const has = words => words.some(w => norm.includes(' ' + normText(w) + ' ') || normText(text) === normText(w));
  const priceWords = [...(sheet?.price_keywords?.banglish || []), ...(sheet?.price_keywords?.bangla || []), ...(sheet?.price_keywords?.english || [])];
  if (has(['complaint', 'ovijog', 'অভিযোগ', 'refund', 'ferot', 'ফেরত', 'problem', 'somossa', 'সমস্যা', 'kharap', 'খারাপ', 'wrong', 'vul product'])) return 'complaint';
  if (has(['payment', 'bkash', 'nagad', 'rocket', 'advance', 'baki', 'বিকাশ', 'নগদ', 'পেমেন্ট'])) return 'payment';
  if (has(['order korte chai', 'order korbo', 'order dibo', 'nibo', 'kinbo', 'অর্ডার করব', 'অর্ডার করতে চাই', 'নিব', 'কিনব'])) return 'order';
  if (has(['delivery', 'delivary', 'charge', 'courier', 'ডেলিভারি', 'চার্জ', 'কুরিয়ার', 'pathaben', 'পাঠাবেন'])) return 'delivery';
  if (has(['stock', 'ache ki', 'ase ki', 'available', 'আছে কি', 'আছে', 'pawa jabe', 'পাওয়া যাবে'])) return 'stock';
  if (has(['size', 'saij', 'সাইজ', 'map', 'মাপ'])) return 'size';
  if (has(priceWords) || has(['dam', 'price', 'koto', 'kto', 'kt', 'kot', 'kto taka', 'dam kto', 'price kto', 'দাম', 'কত'])) return 'price';
  return 'unknown';
}

const SCREENSHOT_REPLY = 'আসসালামু আলাইকুম, কোন প্রোডাক্টটির দাম জানতে চাচ্ছেন? অনুগ্রহ করে ওই প্রোডাক্টের স্ক্রিনশট বা ছবি পাঠান, আমি দাম ও সাইজ জানিয়ে দিচ্ছি।';

// --- Fast path: deterministic template replies, no Gemma call. ----------
// Simple intents answered from sheet + live ERP catalog rows in <1s.
// Anything ambiguous returns null and falls through to Gemma/handover.
// Every number quoted comes from sheet/FAQ/live ERP, so the ERP number
// validator (AiDirectReplyGuard) still passes.
const faqAnswer = (sheet, topic) => {
  const row = (sheet?.faq || []).find(f => f.topic === topic);
  return row && row.answer_bn && !/NEEDS_OWNER_DATA/i.test(row.answer_bn) ? String(row.answer_bn).trim() : '';
};
const bnNum = n => Number(n).toLocaleString('en-IN');
// Single authoritative price: live ERP rows win; sheet only when it lists
// exactly one price. Multi-price (size/volume tiers) -> null (Gemma/human).
function singlePrice(product, liveRows) {
  const live = [...new Set((liveRows || []).flatMap(r => [r.price, r.current_price, ...(r.variants || []).map(v => v.price)])
    .map(Number).filter(v => Number.isFinite(v) && v > 0))];
  if (live.length === 1) return live[0];
  if (live.length > 1) return null;
  const sheetPrices = splitList(product?.all_erp_prices).map(Number).filter(v => v > 0);
  if (sheetPrices.length === 1) return sheetPrices[0];
  const p = Number(product?.price_bdt);
  return sheetPrices.length === 0 && p > 0 ? p : null;
}
const isCodQuestion = text => {
  const norm = ' ' + normText(text) + ' ';
  const has = words => words.some(w => norm.includes(' ' + normText(w) + ' '));
  return has(['cod', 'cash on delivery', 'cash on delivary', 'kash on delivery', 'ক্যাশ অন ডেলিভারি', 'পণ্য হাতে পেয়ে', 'hate peye taka', 'hate pele taka'])
    && !has(['bkash', 'nagad', 'rocket', 'advance', 'বিকাশ', 'নগদ', 'অগ্রিম']);
};
// Returns {reply, intent, confidence} or null. clearTop = verified match.
function fastReply({ text, sheet, intent, clearTop, liveRows }) {
  const product = clearTop?.product || null;
  const price = product ? singlePrice(product, liveRows) : null;
  if (isCodQuestion(text)) {
    const cod = faqAnswer(sheet, 'payment_cod');
    if (cod) return { intent: 'faq', confidence: 0.95, reply: 'আসসালামু আলাইকুম, ' + cod + '।' };
    return null;
  }
  if (intent === 'delivery') {
    const inside = faqAnswer(sheet, 'delivery_charge_inside_dhaka');
    const outside = faqAnswer(sheet, 'delivery_charge_outside_dhaka');
    if (!inside || !outside) return null;
    let reply = 'আসসালামু আলাইকুম, ' + inside + '। ' + outside + '।';
    if (product && price) reply += ' ' + product.canonical_name + ' এর দাম ' + bnNum(price) + ' টাকা।';
    return { intent: 'delivery', confidence: 0.95, reply };
  }
  if (!product) return null;
  if (intent === 'price') {
    if (!price) return null; // tiered/unknown price: never guess
    const sizes = splitList(product.sizes);
    let reply = 'আসসালামু আলাইকুম, ' + product.canonical_name + ' এর দাম ' + bnNum(price) + ' টাকা।';
    if (sizes.length) reply += ' সাইজ পাওয়া যায়: ' + sizes.join(', ') + '।';
    const colors = splitList(product.colors);
    if (colors.length) reply += ' কালার: ' + colors.join(', ') + '।';
    return { intent: 'price', confidence: 0.95, reply };
  }
  if (intent === 'size') {
    // A specific size in the question ("54/21 ache?") is a stock question:
    // live availability stays with Gemma + live rows, not a template.
    if (/\d+\s*\/\s*\d+/.test(String(text || ''))) return null;
    const row = (sheet?.size_data || []).find(s => s.canonical_name === product.canonical_name);
    const sizes = splitList(row?.available_sizes || product.sizes);
    if (!sizes.length) return null;
    let reply = 'আসসালামু আলাইকুম, ' + product.canonical_name + ' এর সাইজ হয়: ' + sizes.join(', ') + (sizes.length <= 12 ? ' (' + sizes.length + 'টি সাইজ)' : '') + '।';
    if (row?.size_format_meaning && !/no size/i.test(row.size_format_meaning)) reply += ' ' + row.size_format_meaning + '।';
    if (price) reply += ' দাম ' + bnNum(price) + ' টাকা।';
    return { intent: 'size', confidence: 0.95, reply };
  }
  return null;
}

// Routing: fast (deterministic template, no Gemma), direct (Gemma drafts,
// ERP guard sends), clarify/continue/screenshot (deterministic safe text,
// direct), handover (human). Image/voice events never take the fast path:
// the product must be read from the media first.
function route({ text, sheet, hasImage, hasAudio, hasContext, liveRows }) {
  const intent = detectIntent(text, sheet);
  const matches = matchSheet(text, sheet);
  const top = matches[0], runner = matches[1];
  const clear = top && top.score >= 0.85 && (!runner || top.score - runner.score >= 0.08);
  if (!hasImage && !hasAudio && intent !== 'complaint' && intent !== 'order') {
    const fast = fastReply({ text, sheet, intent, clearTop: clear ? top : null, liveRows });
    if (fast) return { action: 'fast', intent: fast.intent, matches, reply: fast.reply, confidence: fast.confidence, reason: 'Deterministic fast-path template from sheet/live ERP; no model call.' };
  }
  if (['complaint', 'payment', 'order'].includes(intent)) {
    return { action: 'handover', intent, matches, reason: 'Sensitive intent always goes to a human.' };
  }
  if (intent === 'price' && !clear && !hasImage && !hasContext) {
    return { action: 'screenshot_ask', intent: 'screenshot_ask', matches, reply: SCREENSHOT_REPLY, confidence: 0.95, reason: 'Generic price question with no product identified.' };
  }
  if (clear) return { action: 'direct', intent: intent === 'unknown' ? 'faq' : intent, matches, reason: 'Clear sheet match.' };
  if (top && top.score >= 0.6) {
    const options = matches.map(m => m.product.canonical_name).join(', ');
    return { action: 'clarify', intent: 'clarify', matches, confidence: 0.9,
      reply: 'আসসালামু আলাইকুম, আপনি কি এই প্রোডাক্টগুলোর কোনোটির কথা বলছেন: ' + options + '? অনুগ্রহ করে নামটি নিশ্চিত করুন অথবা ছবি/স্ক্রিনশট পাঠান।',
      reason: 'Ambiguous sheet match.' };
  }
  if (hasImage || hasContext) return { action: 'direct', intent: intent === 'unknown' ? 'faq' : intent, matches, reason: 'Image/context may identify the product; model decides, guard validates.' };
  return { action: 'continue', intent: 'continue', matches, confidence: 0.9,
    reply: 'আসসালামু আলাইকুম, আপনাকে সঠিক তথ্য দিতে একটু জানাবেন কি — আপনি কোন ধরনের প্রোডাক্ট খুঁজছেন (পাঞ্জাবি, জুব্বা, নাকি অন্য কিছু)? পছন্দের কালার, সাইজ আর বাজেট জানালে আমি মিলিয়ে জানিয়ে দিচ্ছি।',
    reason: 'No sheet match; collect details to continue the conversation.' };
}

if (typeof module !== 'undefined' && module.exports) {
  module.exports = { normText, phonetic, tokensOf, tokenSim, matchSheet, detectIntent, route, fastReply, singlePrice, isCodQuestion, SCREENSHOT_REPLY };
}
