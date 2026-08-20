<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\AI\GeminiProvider;
use Illuminate\Http\Request;

/**
 * Gemini is configured exclusively from inside the application.
 * The secret key is stored in storage/app/gemini.key and is never returned
 * to the browser, written to .env, hardcoded in source code, or logged.
 */
class SettingsController extends Controller
{
    public function geminiKeyStatus()
    {
        return response()->json([
            'configured' => $this->hasGeminiKey(),
        ]);
    }


    public function geminiHealth(GeminiProvider $gemini)
    {
        return response()->json($gemini->probe());
    }

    public function updateGeminiKey(Request $request)
    {
        $validated = $request->validate([
            'api_key' => ['required', 'string', 'max:200'],
        ]);

        $key = trim($validated['api_key']);
        $this->writeRuntimeGeminiKey($key);

        return response()->json(['configured' => true]);
    }

    private function hasGeminiKey(): bool
    {
        $runtime = storage_path('app/gemini.key');
        return is_file($runtime) && trim((string) @file_get_contents($runtime)) !== '';
    }

    private function writeRuntimeGeminiKey(string $value): void
    {
        $path = storage_path('app/gemini.key');
        $directory = dirname($path);

        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            abort(response()->json(['message' => 'تعذر إنشاء مجلد إعدادات Gemini'], 500));
        }

        if (file_put_contents($path, $value, LOCK_EX) === false) {
            abort(response()->json(['message' => 'تعذر حفظ مفتاح Gemini داخل التطبيق'], 500));
        }

        @chmod($path, 0600);
    }
}
