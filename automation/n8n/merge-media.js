const media = $('Prepare media').first().json;
const input = $input.first().json || {};
let effectiveText = String(media.caption || '');
let mediaSummary = '';
let transcript = '';
let failed = Boolean(media.media_failed);
let failureReason = String(media.media_failure_reason || '');
const parseJson = (content) => {
  if (typeof content !== 'string') return null;
  try { return JSON.parse(content.trim().replace(/^```(?:json)?\s*([\s\S]*?)\s*```$/i, '$1')); } catch (_) { return null; }
};
if (!failed && media.media_kind === 'image') {
  const data = input.error ? null : parseJson(input.choices?.[0]?.message?.content);
  if (!data || typeof data.visible_text !== 'string' || typeof data.product_description !== 'string' || typeof data.intent !== 'string') {
    failed = true;
    failureReason = 'Customer image/screenshot could not be read automatically.';
  } else {
    const visible = data.visible_text.slice(0, 2000);
    const description = data.product_description.slice(0, 500);
    const intent = data.intent.slice(0, 500);
    mediaSummary = ('Image: ' + description + (visible ? ' | Visible text: ' + visible : '') + (intent ? ' | Intent: ' + intent : '')).slice(0, 1000);
    effectiveText = [effectiveText, visible, intent, description].filter(Boolean).join('\n').slice(0, 8000);
  }
}
if (!failed && media.media_kind === 'audio') {
  // Input is either the transcription response or the not-ready marker
  // from Prepare transcription.
  if (input.media_ready === false) {
    failed = true;
    failureReason = String(input.media_failure_reason || 'Voice note could not be transcribed.');
  } else if (input.error || typeof input.text !== 'string' || !input.text.trim()) {
    failed = true;
    failureReason = 'Voice note could not be transcribed automatically.';
  } else {
    transcript = input.text.trim().slice(0, 2000);
    mediaSummary = ('Voice note transcript: ' + transcript).slice(0, 1000);
    effectiveText = [effectiveText, transcript].filter(Boolean).join('\n').slice(0, 8000);
  }
}
return [{json: {
  media_kind: media.media_kind,
  effective_text: effectiveText,
  media_summary: mediaSummary,
  media_transcript: transcript,
  media_failed: failed,
  media_failure_reason: failureReason.slice(0, 500),
  image_url: media.image_url || '',
  has_image: Boolean(media.has_image),
  unsupported_attachment: Boolean(media.unsupported_attachment),
}}];
