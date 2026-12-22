<?php

namespace App\Http\Controllers;

use App\Services\HujjatPdf\HujjatPdfBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hujjat → PDF bot webhook (POST /api/telegram/hujjat-pdf-webhook) — mantiq HujjatPdfBot da.
 */
class TelegramHujjatPdfController extends Controller
{
    public function webhook(Request $request, HujjatPdfBot $bot): JsonResponse
    {
        $secret = (string) config('services.telegram.hujjat_pdf_bot_secret');

        if ($secret !== '' && ! hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token'))) {
            return response()->json(['ok' => false], 403);
        }

        try {
            $bot->handle($request->all());
        } catch (Throwable $exception) {
            // Telegram xato javobda bir xil update ni qayta-qayta yuboradi — 200 qaytaramiz.
            Log::error('Hujjat PDF bot update failed', [
                'update_id' => $request->input('update_id'),
                'error' => HujjatPdfBot::redact($exception->getMessage()),
            ]);
        }

        return response()->json(['ok' => true]);
    }
}
