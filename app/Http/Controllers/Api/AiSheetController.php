<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiConversationMemory;
use App\Models\AiKnowledgeSheet;
use App\Models\FacebookInboxEvent;
use Illuminate\Http\Request;

class AiSheetController extends Controller
{
    /** Active knowledge sheet for the n8n matching/routing step. */
    public function sheet(Request $request)
    {
        $business = (int) $request->attributes->get('business_id');
        $sheet = AiKnowledgeSheet::activeFor($business);
        if (! $sheet) {
            return response()->json(['version' => null, 'sheet' => null]);
        }

        return response()->json([
            'version' => $sheet->version,
            'source' => $sheet->source,
            'updated_at' => optional($sheet->updated_at)->toIso8601String(),
            'sheet' => $sheet->payload,
        ]);
    }

    /** Recent conversation memory for the customer behind one event. */
    public function context(Request $request)
    {
        $data = $request->validate(['event_id' => 'required|integer', 'limit' => 'nullable|integer|min:1|max:30']);
        $business = (int) $request->attributes->get('business_id');
        $event = FacebookInboxEvent::where('business_id', $business)->whereKey($data['event_id'])->firstOrFail();
        if (! $event->sender_hash) {
            return response()->json(['memory' => []]);
        }

        $memory = AiConversationMemory::where('business_id', $business)
            ->where('page_id', $event->page_id)
            ->where('sender_hash', $event->sender_hash)
            ->orderByDesc('id')->limit((int) ($data['limit'] ?? 20))->get()->reverse()
            ->map(fn ($m) => [
                'id' => $m->id, 'direction' => $m->direction, 'kind' => $m->kind,
                'text' => $m->text, 'intent' => $m->intent,
                'matched_product' => $m->matched_product, 'match_score' => $m->match_score,
                'slots' => $m->slots, 'outcome' => $m->outcome,
                'at' => optional($m->created_at)->toIso8601String(),
            ])->values();

        return response()->json(['memory' => $memory]);
    }

    /**
     * Human correction = learning signal. Stored on the memory row; the
     * ai-sheet:learn command proposes alias/FAQ updates from corrections for
     * owner approval. Nothing is auto-applied to the sheet.
     */
    public function correction(Request $request, int $id)
    {
        $data = $request->validate([
            'correction' => 'required|string|max:2000',
            'corrected_product' => 'nullable|string|max:255',
            'corrected_intent' => 'nullable|string|max:48',
        ]);
        $business = (int) $request->attributes->get('business_id');
        $memory = AiConversationMemory::where('business_id', $business)->whereKey($id)->firstOrFail();
        $memory->update([
            'human_correction' => $data['correction'],
            'matched_product' => $data['corrected_product'] ?? $memory->matched_product,
            'intent' => $data['corrected_intent'] ?? $memory->intent,
            'outcome' => 'corrected',
        ]);

        return response()->json(['id' => $memory->id, 'outcome' => 'corrected']);
    }
}
