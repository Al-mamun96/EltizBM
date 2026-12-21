<?php

namespace App\Http\Controllers;

use App\Services\FacebookReplySender;
use Illuminate\Http\Request;

class FacebookReplyController extends Controller
{
    public function send(Request $request, int $id, FacebookReplySender $sender)
    {
        $data = $request->validate([
            'reply' => 'required|string|max:2000',
            // Comment events only. Default keeps the historical behaviour:
            // the approved text is posted as a public comment reply.
            'delivery' => 'nullable|in:public,private_dm',
            'public_confirmation' => 'nullable|string|max:500',
        ]);
        $confirmation = null;
        if (($data['delivery'] ?? 'public') === 'private_dm') {
            $confirmation = $data['public_confirmation']
                ?? 'Details have been sent to your inbox. / বিস্তারিত আপনার ইনবক্সে পাঠানো হয়েছে।';
        }
        $result = $sender->send($request->user()->business_id, $id, $data['reply'], $request->user()->id, 'human', $confirmation);

        return redirect()->route('settings.facebook.inbox')->with($result->status === 'sent' ? 'success' : 'error', $result->status === 'sent' ? 'Reply sent to Facebook.' : $result->note);
    }
}
