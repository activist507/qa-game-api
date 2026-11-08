<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;

class AdminMessageController extends Controller
{
    public function index(): JsonResponse
    {
        $page = ContactMessage::orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (ContactMessage $m) => $this->row($m))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'unread' => ContactMessage::whereNull('read_at')->count(),
        ]);
    }

    public function read(ContactMessage $message): JsonResponse
    {
        if ($message->read_at === null) {
            $message->forceFill(['read_at' => now()])->save();
        }

        return response()->json(['data' => $this->row($message)]);
    }

    private function row(ContactMessage $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'email' => $m->email,
            'message' => $m->message,
            'created_at' => $m->created_at?->toIso8601String(),
            'read' => $m->read_at !== null,
        ];
    }
}
