<?php

namespace App\Services\HujjatPdf;

use App\Jobs\BuildHujjatPdf;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Hujjat → PDF bot: foydalanuvchi passport, litsenziya va texpasport rasmlarini yuboradi,
 * "✅ PDF qilish" ni bosadi — bot namunadagidek PDF va o'qib olingan ma'lumotlarni qaytaradi:
 * haydovchi F.I.O va passport raqami, firma nomi, moshina(lar) rusumi va raqami.
 */
class HujjatPdfBot
{
    public const BTN_DONE = '✅ PDF qilish';

    public const BTN_CLEAR = '🗑 Tozalash';

    /** Bitta to'plamda eng ko'pi bilan shuncha fayl */
    private const MAX_FILES = 15;

    /** Yuborilgan fayllar shuncha vaqt saqlanadi (soniya) */
    private const STATE_TTL = 86400;

    /** Ishlov berish bundan uzoq davom etmaydi deb hisoblanadi (soniya) */
    private const BUSY_TTL = 600;

    public function __construct(
        private ImageSplitter $splitter,
        private DocumentReader $reader,
        private PdfBuilder $pdfBuilder,
        private Ocr $ocr,
    ) {}

    /**
     * @param  array<string, mixed>  $update  Telegram webhook update
     */
    public function handle(array $update): void
    {
        $message = $update['message'] ?? null;

        if (! is_array($message) || ($message['chat']['type'] ?? null) !== 'private') {
            return;
        }

        $chatId = (int) $message['chat']['id'];
        $text = trim((string) ($message['text'] ?? ''));

        if ($text === '/start' || $text === self::BTN_CLEAR) {
            $this->clear($chatId);
            $this->send($chatId, $text === '/start' ? $this->welcome() : '🗑 Tozalandi. Hujjatlarni qaytadan yuboring.', $this->keyboard());

            return;
        }

        if ($text === self::BTN_DONE || $text === '/pdf') {
            $this->startProcessing($chatId);

            return;
        }

        $file = $this->fileOf($message);

        if ($file === null) {
            $this->send($chatId, isset($message['document'])
                ? '❗ Faqat rasm (jpg, png) yoki PDF fayl qabul qilinadi.'
                : $this->welcome(), $this->keyboard());

            return;
        }

        $count = $this->addFile($chatId, $file);

        if ($count === null) {
            $this->send($chatId, '❗ Bir martada '.self::MAX_FILES." tadan ko'p fayl yuborib bo'lmaydi. «".self::BTN_DONE.'» ni bosing yoki «'.self::BTN_CLEAR.'» qiling.');

            return;
        }

        // Albomdagi har bir rasmga alohida javob yozmaymiz — faqat birinchisiga
        $group = $message['media_group_id'] ?? null;
        if ($group !== null && ! Cache::add("hujjat_pdf:album:$chatId:$group", true, 300)) {
            return;
        }

        $this->send($chatId, ($group !== null ? '📥 Albom qabul qilindi.' : "📥 Qabul qilindi ($count ta fayl).")
            ."\nHammasini yuborib bo'lgach «".self::BTN_DONE.'» ni bosing.', $this->keyboard());
    }

    /**
     * Yuborilgan fayllarni yuklab olib, o'qiydi va PDF ni yuboradi (BuildHujjatPdf job ichida).
     *
     * @param  list<array{file_id: string, type: string}>  $files
     */
    public function process(int $chatId, array $files): void
    {
        $this->api()->post('sendChatAction', ['chat_id' => $chatId, 'action' => 'upload_document']);

        $pieces = [];
        $pdfTexts = [];

        foreach ($files as $i => $file) {
            $path = $this->download($file['file_id']);

            try {
                if ($file['type'] === 'pdf') {
                    $text = trim($this->ocr->pdfText($path));
                    if (mb_strlen($text) > 50) {
                        // Matnli PDF (masalan, elektron litsenziya) — faqat o'qiladi
                        $pdfTexts[] = $text;

                        continue;
                    }
                    $images = $this->ocr->pdfImages($path);
                } else {
                    $images = [ImageSplitter::load($path)];
                }

                foreach ($images as $j => $image) {
                    array_push($pieces, ...$this->splitter->split($image, $i * 10 + $j));
                }
            } finally {
                @unlink($path);
            }
        }

        $result = $this->reader->read($pieces, $pdfTexts);

        if ($result->piecesOf(Piece::PASSPORT) === [] && $result->vehicles === []) {
            $this->send($chatId, "❗ Passport ham, texpasport ham topilmadi.\nRasmlar aniq, to'liq va yorug' tushganini tekshirib, qaytadan yuboring.", $this->keyboard());

            return;
        }

        $pdf = $this->pdfBuilder->build($result);

        $this->api()
            ->attach('document', $pdf, $result->fileName())
            ->post('sendDocument', [
                'chat_id' => $chatId,
                'caption' => $this->summary($result),
                'parse_mode' => 'HTML',
            ])
            ->throw();
    }

    public function sendError(int $chatId): void
    {
        $this->send($chatId, "❌ Xatolik yuz berdi. Iltimos, hujjatlarni qaytadan yuborib ko'ring.", $this->keyboard());
    }

    public static function busyKey(int $chatId): string
    {
        return "hujjat_pdf:busy:$chatId";
    }

    private function startProcessing(int $chatId): void
    {
        $files = Cache::get($this->stateKey($chatId), []);

        if ($files === []) {
            $this->send($chatId, "❗ Hali hujjat yubormadingiz.\n\n".$this->welcome(), $this->keyboard());

            return;
        }

        if (! Cache::add(self::busyKey($chatId), true, self::BUSY_TTL)) {
            $this->send($chatId, '⏳ Oldingi hujjatlar hali tayyorlanmoqda, biroz kuting.');

            return;
        }

        $this->clear($chatId);
        $this->send($chatId, '⏳ '.count($files)." ta fayl o'qilmoqda. Bu bir daqiqagacha vaqt olishi mumkin...", $this->keyboard());

        // Telegram ga darhol 200 qaytadi, ishlov berish javobdan keyin (navbat ishchisi shart emas)
        BuildHujjatPdf::dispatchAfterResponse($chatId, $files);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array{file_id: string, type: string}|null
     */
    private function fileOf(array $message): ?array
    {
        if (! empty($message['photo']) && is_array($message['photo'])) {
            // Telegram bir nechta o'lchamda beradi — oxirgisi eng kattasi
            $photo = end($message['photo']);

            return ['file_id' => (string) $photo['file_id'], 'type' => 'image'];
        }

        $document = $message['document'] ?? null;
        if (is_array($document)) {
            $mime = (string) ($document['mime_type'] ?? '');
            if (str_starts_with($mime, 'image/')) {
                return ['file_id' => (string) $document['file_id'], 'type' => 'image'];
            }
            if ($mime === 'application/pdf') {
                return ['file_id' => (string) $document['file_id'], 'type' => 'pdf'];
            }
        }

        return null;
    }

    /**
     * @param  array{file_id: string, type: string}  $file
     * @return int|null yangi fayllar soni; chegaradan oshsa null
     */
    private function addFile(int $chatId, array $file): ?int
    {
        // Albom rasmlari bir vaqtda (parallel so'rovlarda) keladi — ro'yxatni qulf ostida yangilaymiz
        return Cache::lock("hujjat_pdf:lock:$chatId", 10)->block(5, function () use ($chatId, $file): ?int {
            $files = Cache::get($this->stateKey($chatId), []);
            if (count($files) >= self::MAX_FILES) {
                return null;
            }

            $files[] = $file;
            Cache::put($this->stateKey($chatId), $files, self::STATE_TTL);

            return count($files);
        });
    }

    private function clear(int $chatId): void
    {
        Cache::forget($this->stateKey($chatId));
    }

    private function stateKey(int $chatId): string
    {
        return "hujjat_pdf:files:$chatId";
    }

    /**
     * Faylni Telegram dan vaqtinchalik faylga yuklab oladi.
     */
    private function download(string $fileId): string
    {
        $filePath = $this->api()->get('getFile', ['file_id' => $fileId])->throw()->json('result.file_path');

        if (! is_string($filePath)) {
            throw new RuntimeException("Telegram fayl yo'lini bermadi: $fileId");
        }

        $path = Ocr::tempFile('bin');
        $this->http()
            ->sink($path)
            ->get('https://api.telegram.org/file/bot'.$this->token().'/'.$filePath)
            ->throw();

        return $path;
    }

    private function summary(ReadResult $result): string
    {
        $missing = '❓ <i>aniqlanmadi</i>';
        $value = fn (?string $v) => $v !== null && $v !== '' ? '<code>'.e($v).'</code>' : $missing;
        $warn = false;

        $lines = [];
        $lines[] = '👤 Haydovchi: '.$value($result->driverName);

        $passport = '🪪 Passport: '.$value($result->passportNumber);
        if ($result->passportNumber !== null && ! $result->passportValid) {
            $passport .= ' ⚠️';
            $warn = true;
        }
        $lines[] = $passport;

        $company = '🏢 Firma: '.$value($result->company);
        if ($result->company !== null && ! $result->companyFromLicense) {
            $company .= ' <i>(texpasportdan)</i>';
        }
        $lines[] = $company;

        foreach ($result->sortedVehicles() as $vehicle) {
            $lines[] = '';
            $lines[] = ($vehicle->isTrailer ? '🚚 Pritsep: ' : '🚛 Moshina: ').$value($vehicle->model);
            $lines[] = '🔢 Raqami: '.$value($vehicle->plate);
            $warn = $warn || $vehicle->model === null || $vehicle->plate === null;
        }

        $warn = $warn || $result->driverName === null || $result->passportNumber === null || $result->company === null;

        if ($warn) {
            $lines[] = '';
            $lines[] = "⚠️ <i>Ayrim ma'lumotlar o'qilmadi yoki tasdiqlanmadi — tekshirib oling.</i>";
        }

        return implode("\n", $lines);
    }

    private function welcome(): string
    {
        return "Assalomu alaykum! 👋\n\n"
            ."Quyidagi hujjatlarni rasm (yoki PDF) qilib yuboring:\n"
            ."• haydovchi passporti\n"
            ."• litsenziya\n"
            ."• texpasport (old va orqa tomoni, tyagach va pritsep)\n\n"
            ."Bir rasmda bir nechta hujjat bo'lsa ham bo'ladi. Hammasini yuborib bo'lgach «".self::BTN_DONE.'» ni bosing — '
            .'PDF va o\'qib olingan ma\'lumotlarni yuboraman.';
    }

    /**
     * @return array<string, mixed>
     */
    private function keyboard(): array
    {
        return [
            'keyboard' => [[['text' => self::BTN_DONE]], [['text' => self::BTN_CLEAR]]],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $replyMarkup
     */
    private function send(int $chatId, string $text, ?array $replyMarkup = null): void
    {
        try {
            $this->api()->post('sendMessage', array_filter([
                'chat_id' => $chatId,
                'text' => $text,
                'reply_markup' => $replyMarkup,
            ], static fn (mixed $value): bool => $value !== null))->throw();
        } catch (Throwable $e) {
            Log::warning('Hujjat PDF bot sendMessage failed', ['chat_id' => $chatId, 'error' => self::redact($e->getMessage())]);
        }
    }

    private function api(): PendingRequest
    {
        return $this->http()->baseUrl('https://api.telegram.org/bot'.$this->token().'/');
    }

    /**
     * Serverdan api.telegram.org ga ulanish vaqti-vaqti bilan "Connection timed out" bo'ladi —
     * ulanish xatosida bir necha marta qayta urinamiz (IPv6 yo'q, shuning uchun faqat IPv4).
     */
    private function http(): PendingRequest
    {
        return Http::timeout(60)
            ->connectTimeout(15)
            ->withOptions(['force_ip_resolve' => 'v4'])
            ->retry(4, fn (int $attempt) => $attempt * 2000, fn (Throwable $e) => $e instanceof ConnectionException);
    }

    /**
     * Xato matnidagi bot tokenini yashiradi (loglarga tushmasin).
     */
    public static function redact(string $text): string
    {
        return preg_replace('/bot\d+:[\w-]+/', 'bot***', $text);
    }

    private function token(): string
    {
        return (string) config('services.telegram.hujjat_pdf_bot_token');
    }
}
