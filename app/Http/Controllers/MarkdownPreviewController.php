<?php

namespace App\Http\Controllers;

use App\Support\Markdown;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class MarkdownPreviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('teach');

        $content = $request->validate(['content' => ['nullable', 'string', 'max:50000']])['content'] ?? null;

        return response()->json(['html' => Markdown::toSafeHtml($content) ?? '']);
    }
}
