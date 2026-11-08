<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\ContactReceived;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ContactController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'website' => ['nullable', 'string'], // honeypot: real people never see this field
        ]);

        $ok = response()->json(['data' => ['received' => true]], 201);

        // A bot filled the hidden field. Say thanks and keep nothing.
        if (! empty($data['website'])) {
            return $ok;
        }

        $contact = ContactMessage::create([
            'name' => trim($data['name']),
            'email' => $data['email'],
            'message' => trim($data['message']),
            'ip' => $request->ip(),
        ]);

        $to = config('game.contact_to');
        if ($to) {
            try {
                Mail::to($to)->send(new ContactReceived($contact));
            } catch (\Throwable $e) {
                // The message is saved; a mail problem must not make the visitor think it failed.
                Log::warning('Contact notification failed: '.$e->getMessage());
            }
        }

        return $ok;
    }
}
