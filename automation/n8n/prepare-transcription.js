const media = $('Prepare media').first().json;
const item = $input.first();
const binary = item.binary?.data;
const fail = (reason) => [{json: {media_ready: false, media_failure_reason: reason}}];
if (!binary) return fail('Voice note could not be downloaded before its link expired.');
const size = Number(binary.fileSize || 0);
// Cap well below provider limits: a customer voice note is seconds long;
// anything bigger is not a voice question we should pay to transcribe.
if (size > 10 * 1024 * 1024) return fail('Voice note is too large to transcribe automatically.');
const mime = String(binary.mimeType || '').toLowerCase();
const byMime = {'audio/mp4':'m4a','audio/x-m4a':'m4a','audio/mpeg':'mp3','audio/ogg':'ogg','audio/opus':'ogg','audio/wav':'wav','audio/x-wav':'wav','audio/webm':'webm','audio/aac':'aac','audio/flac':'flac'};
let format = byMime[mime] || '';
if (!format) {
  const ext = String(binary.fileExtension || media.audio_url || '').toLowerCase().match(/\.(m4a|mp3|ogg|opus|wav|webm|aac|flac|mp4)(?:\?|$)/);
  format = ext ? (ext[1] === 'mp4' ? 'm4a' : ext[1] === 'opus' ? 'ogg' : ext[1]) : '';
}
if (!format) return fail('Voice note format is not supported for transcription.');
const buffer = await this.helpers.getBinaryDataBuffer(0, 'data');
if (!buffer || buffer.length === 0 || buffer.length > 10 * 1024 * 1024) return fail('Voice note could not be read for transcription.');
return [{json: {
  media_ready: true,
  transcription_request: {
    model: media.transcription_model || 'openai/whisper-1',
    input_audio: {data: buffer.toString('base64'), format},
    // Context only (not instructions): customers speak Bangla/Banglish.
    // Language is left to auto-detection so English notes still work.
    prompt: 'Bangla, Banglish or English customer voice note for a clothing shop. Words may include: jubba, panjabi, hijab, nikab, dam koto, size, colour, delivery, order.',
    temperature: 0,
  },
}}];
