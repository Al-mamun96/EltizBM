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

// Routing: direct (Gemma drafts, ERP guard sends), clarify/continue/
// screenshot (deterministic safe text, direct), handover (human).
function route({ text, sheet, hasImage, hasContext }) {
  const intent = detectIntent(text, sheet);
  const matches = matchSheet(text, sheet);
  const top = matches[0], runner = matches[1];
  const clear = top && top.score >= 0.85 && (!runner || top.score - runner.score >= 0.08);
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
  module.exports = { normText, phonetic, tokensOf, tokenSim, matchSheet, detectIntent, route, SCREENSHOT_REPLY };
}
