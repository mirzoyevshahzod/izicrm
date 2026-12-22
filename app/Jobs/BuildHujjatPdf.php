<?php

namespace App\Jobs;

use App\Services\HujjatPdf\HujjatPdfBot;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hujjat → PDF botida yuborilgan fayllarni o'qib, PDF yasaydi. Webhook javobidan keyin
 * (dispatchAfterResponse) ishlaydi — Telegram kutib qolmaydi, navbat ishchisi ham kerak emas.
 */
class BuildHujjatPdf
{
    use Dispatchable;

    /**
     * @param  list<array{file_id: string, type: string}>  $files
     */
    public function __construct(
        public int $chatId,
        public array $files,
    ) {}

    public function handle(HujjatPdfBot $bot): void
    {
        // OCR bir necha o'n soniya davom etadi — PHP ning standart 30 soniyasi yetmaydi
        @set_time_limit(300);

        try {
            $bot->process($this->chatId, $this->files);
        } catch (Throwable $e) {
            Log::error('Hujjat PDF bot processing failed', [
                'chat_id' => $this->chatId,
                'error' => HujjatPdfBot::redact($e->getMessage()),
                'trace' => HujjatPdfBot::redact($e->getTraceAsString()),
            ]);
            $bot->sendError($this->chatId);
        } finally {
            Cache::forget(HujjatPdfBot::busyKey($this->chatId));
        }
    }
}
