<?php

namespace App\Services\HujjatPdf;

use GdImage;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Tesseract OCR (serverda `apt install tesseract-ocr` bo'lishi kerak) va pdftotext/pdftoppm
 * (`poppler-utils`) ustidagi yupqa o'ram.
 */
class Ocr
{
    /** Rasmni tayyorlash usullari: har biri boshqa maydonlarni yaxshiroq o'qiydi */
    public const RAW = 'raw';

    public const GRAY = 'gray';

    public const BINARY = 'binary';

    /** Eni shundan kichik rasm RAW rejimda ham 2 barobar kattalashtiriladi (px) */
    private const MIN_WIDTH = 600;

    /** Kattalashtirilgan rasm eni shundan oshmaydi (px) */
    private const MAX_WIDTH = 3000;

    /** Oq-qora rejimda shundan to'q piksellar qora bo'ladi (texpasportning ko'k fonini o'chiradi) */
    private const BINARY_THRESHOLD = 140;

    private ?string $languages = null;

    /**
     * @param  string|null  $whitelist  faqat shu belgilar tanilsin (MRZ uchun)
     */
    public function text(GdImage $image, string $mode = self::RAW, ?int $psm = null, ?string $whitelist = null): string
    {
        // Sinovda: oq-qora rasmda ustunli o'qish (psm 4), qolganida bir blok (psm 6) yaxshi chiqdi
        $psm ??= $mode === self::BINARY ? 4 : 6;

        $file = $this->tempFile('png');

        try {
            imagepng($this->prepare($image, $mode), $file);

            $command = [$this->binary(), $file, 'stdout', '-l', $whitelist ? 'eng' : $this->languages(), '--psm', (string) $psm];
            if ($whitelist !== null) {
                array_push($command, '-c', 'tessedit_char_whitelist='.$whitelist);
            }

            $result = Process::timeout(60)->run($command);

            if (! $result->successful()) {
                throw new RuntimeException('Tesseract xatosi: '.trim($result->errorOutput()));
            }

            return $result->output();
        } finally {
            @unlink($file);
        }
    }

    /**
     * PDF ichidagi matn (matnli PDF bo'lsa). Skan qilingan PDF uchun bo'sh qaytadi.
     */
    public function pdfText(string $path): string
    {
        $result = Process::timeout(60)->run(['pdftotext', '-layout', '-l', '3', $path, '-']);

        return $result->successful() ? $result->output() : '';
    }

    /**
     * PDF sahifalarini rasmga aylantiradi (skan qilingan PDF uchun).
     *
     * @return list<GdImage>
     */
    public function pdfImages(string $path, int $maxPages = 3): array
    {
        $prefix = $this->tempFile('');

        $result = Process::timeout(120)->run(['pdftoppm', '-r', '150', '-jpeg', '-l', (string) $maxPages, $path, $prefix]);
        if (! $result->successful()) {
            throw new RuntimeException("PDF ni rasmga aylantirib bo'lmadi: ".trim($result->errorOutput()));
        }

        $images = [];
        $files = glob($prefix.'*.jpg') ?: [];
        sort($files, SORT_NATURAL);
        foreach ($files as $file) {
            $images[] = ImageSplitter::load($file);
            @unlink($file);
        }

        return $images;
    }

    private function prepare(GdImage $image, string $mode): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);

        // Asl o'lchamni cho'zish (masalan 1000px gacha) OCR ni yomonlashtirdi — faqat 2 barobar
        $target = $mode === self::RAW && $w >= self::MIN_WIDTH ? $w : min($w * 2, self::MAX_WIDTH);

        $copy = $target !== $w
            ? imagescale($image, $target, (int) round($h * $target / $w), IMG_BICUBIC)
            : imagecrop($image, ['x' => 0, 'y' => 0, 'width' => $w, 'height' => $h]);

        if ($mode === self::RAW) {
            return $copy;
        }

        imagefilter($copy, IMG_FILTER_GRAYSCALE);

        if ($mode === self::BINARY) {
            $this->threshold($copy);
        }

        return $copy;
    }

    private function threshold(GdImage $image): void
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $black = imagecolorallocate($image, 0, 0, 0);
        $white = imagecolorallocate($image, 255, 255, 255);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                // Kulrang rasmda R = G = B
                imagesetpixel($image, $x, $y, (imagecolorat($image, $x, $y) & 0xFF) < self::BINARY_THRESHOLD ? $black : $white);
            }
        }
    }

    /**
     * eng har doim; rus tili o'rnatilgan bo'lsa (tesseract-ocr-rus) u ham — kirillcha litsenziyalar uchun.
     */
    private function languages(): string
    {
        if ($this->languages === null) {
            $result = Process::timeout(15)->run([$this->binary(), '--list-langs']);
            $available = preg_split('/\s+/', $result->output().$result->errorOutput()) ?: [];
            $this->languages = in_array('rus', $available, true) ? 'eng+rus' : 'eng';
        }

        return $this->languages;
    }

    private function binary(): string
    {
        return (string) config('services.tesseract.path', 'tesseract');
    }

    /**
     * Vaqtinchalik fayl yo'li — storage ichida (ISPmanager da open_basedir /tmp ni yopgan bo'lishi mumkin).
     */
    public static function tempFile(string $extension): string
    {
        $dir = storage_path('app/hujjat-pdf-tmp');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $base = $dir.'/'.bin2hex(random_bytes(8));

        return $extension === '' ? $base : $base.'.'.$extension;
    }
}
