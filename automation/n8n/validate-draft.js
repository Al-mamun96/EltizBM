const p = $('Prepare draft request').first().json;
let result = {decision:'handover',draft:'',reason:'AI unavailable or returned an invalid answer.',confidence:0};
if (p.media_failed) result.reason = p.media_failure_reason || 'Customer media could not be read automatically.';
try {
 const response = $input.first().json;
 if (response.error) result.reason = 'AI provider could not complete the request. Please review manually.';
 if (response.choices?.[0]?.finish_reason === 'length') result.reason = 'AI output was truncated. Please review manually.';
 const content = response.choices?.[0]?.message?.content;
 if (typeof content !== 'string' || response.error || response.choices?.[0]?.finish_reason === 'length') throw new Error('Incomplete AI response');
 const cleaned = content.trim().replace(/^```(?:json)?\s*([\s\S]*?)\s*```$/i, '$1');
 const data = JSON.parse(cleaned);
 if (['review','handover'].includes(data.decision) && typeof data.draft==='string' && typeof data.reason==='string' && data.reason.trim() && typeof data.confidence==='number' && Number.isFinite(data.confidence) && data.confidence>=0 && data.confidence<=1) {
   result={decision:data.decision,draft:data.draft.slice(0,2000),reason:data.reason.slice(0,500),confidence:data.confidence};
   if (!p.product_verified || data.confidence<0.85 || !data.draft.trim()) {
     result.decision='handover';
     if (!p.product_verified) result.reason='Product context needs human confirmation. '+result.reason;
   }
 }
} catch (_) {}
if (p.media_failed) { result.decision='handover'; result.draft=''; result.confidence=0; result.reason=p.media_failure_reason || 'Customer media could not be read automatically.'; }
// Never leave an unmapped/unclear event stuck with an empty draft: when the
// AI failed, was truncated, or the product is unverified and no draft came
// back, hand the human a safe clarifying question to approve instead. It
// asks which product (name/photo/screenshot) plus colour/size and invents
// no price, stock or policy. Media failures stay empty (human reads media).
if (!p.media_failed && !result.draft.trim()) {
  result.decision='handover';
  result.draft = p.product_verified && p.product_name
    ? 'আসসালামু আলাইকুম! '+p.product_name+' সম্পর্কে বিস্তারিত জানাতে আপনার পছন্দের কালার ও সাইজটি জানাবেন কি?'
    : 'আসসালামু আলাইকুম! আপনি কোন প্রোডাক্টটির কথা বলছেন, অনুগ্রহ করে প্রোডাক্টের নাম অথবা ছবি/স্ক্রিনশট পাঠাবেন কি? সাথে পছন্দের কালার ও সাইজ জানালে আমরা বিস্তারিত জানাতে পারব।';
  result.reason=(result.reason+' Safe clarifying draft added for human approval.').trim();
}
result.reason=result.reason.slice(0,500);
return [{json:{event_id:p.event_id,lease_token:p.lease_token,media_transcript:p.media_transcript || '',...result}}];
