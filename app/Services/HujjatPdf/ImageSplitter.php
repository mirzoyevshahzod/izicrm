<?php

namespace App\Services\HujjatPdf;

use GdImage;
use RuntimeException;

/**
 * Bitta rasmdagi bir nechta hujjatni (masalan, oq fonga terilgan 4 ta texpasport kartasi)
 * oq oraliqlar bo'yicha alohida bo'laklarga ajratadi (XY-cut).
 * Oddiy telefon surati (oq oraliq yo'q) bitta bo'lak bo'lib qaytadi.
 */
class ImageSplitter
{
    /** Tahlil uchun kichraytirilgan rasm eni/bo'yi (px) */
    private const ANALYSIS_SIZE = 400;

    /** Piksel "fon" hisoblanadi: R, G, B ning eng kichigi shundan katta */
    private const WHITE_MIN = 235;

    /** Qator/ustun "bo'sh": undagi fon piksellari ulushi */
    private const GAP_RATIO = 0.985;

    /** Oraliq kamida shuncha (tahlil px) bo'lsa bo'linadi */
    private const MIN_GAP = 3;

    /** Bo'lak butun rasmning shu ulushidan kichik bo'lsa tashlanadi */
    private const MIN_PIECE_AREA = 0.04;

    /**
     * @return list<Piece> bo'laklar o'qish tartibida (yuqoridan pastga, chapdan o'ngga)
     */
    public function split(GdImage $image, int $source): array
    {
        $w = imagesx($image);
        $h = imagesy($image);

        $scale = min(1, self::ANALYSIS_SIZE / max($w, $h));
        $sw = max(1, (int) round($w * $scale));
        $sh = max(1, (int) round($h * $scale));

        $small = imagecreatetruecolor($sw, $sh);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $sw, $sh, $w, $h);

        $mask = [];
        for ($y = 0; $y < $sh; $y++) {
            $row = [];
            for ($x = 0; $x < $sw; $x++) {
                $c = imagecolorat($small, $x, $y);
                $row[] = min(($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF) > self::WHITE_MIN;
            }
            $mask[] = $row;
        }

        $boxes = [];
        $this->cut($mask, [0, 0, $sw, $sh], true, 0, $boxes);

        $minArea = $sw * $sh * self::MIN_PIECE_AREA;
        $boxes = array_values(array_filter($boxes, fn ($b) => $minArea <= $b[2] * $b[3]));

        if (count($boxes) <= 1) {
            return [new Piece($image, $source, [0, 0, $w, $h])];
        }

        $pieces = [];
        foreach ($boxes as [$bx, $by, $bw, $bh]) {
            // Kesishda chetdan 1 tahlil-px zaxira qoldiramiz, lekin rasm chegarasidan chiqmaymiz
            $x0 = max(0, (int) floor(($bx - 1) / $scale));
            $y0 = max(0, (int) floor(($by - 1) / $scale));
            $x1 = min($w, (int) ceil(($bx + $bw + 1) / $scale));
            $y1 = min($h, (int) ceil(($by + $bh + 1) / $scale));
            $box = [$x0, $y0, $x1 - $x0, $y1 - $y0];
            $pieces[] = new Piece(
                imagecrop($image, ['x' => $x0, 'y' => $y0, 'width' => $box[2], 'height' => $box[3]]),
                $source,
                $box,
            );
        }

        return $pieces;
    }

    public static function load(string $path): GdImage
    {
        $data = file_get_contents($path);
        $image = $data === false ? false : @imagecreatefromstring($data);

        if (! $image instanceof GdImage) {
            throw new RuntimeException("Rasmni o'qib bo'lmadi: $path");
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /**
     * @param  list<list<bool>>  $mask
     * @param  array{int,int,int,int}  $box  [x, y, w, h]
     * @param  list<array{int,int,int,int}>  $out
     */
    private function cut(array $mask, array $box, bool $horizontal, int $depth, array &$out): void
    {
        $box = $this->trim($mask, $box);
        if ($box === null) {
            return;
        }

        $segments = $this->segments($mask, $box, $horizontal);

        if (count($segments) > 1) {
            foreach ($segments as $segment) {
                $this->cut($mask, $segment, ! $horizontal, $depth + 1, $out);
            }

            return;
        }

        // Bu yo'nalishda bo'linmadi — ikkinchi yo'nalishni bir marta sinab ko'ramiz
        if ($depth < 6) {
            $other = $this->segments($mask, $box, ! $horizontal);
            if (count($other) > 1) {
                foreach ($other as $segment) {
                    $this->cut($mask, $segment, $horizontal, $depth + 1, $out);
                }

                return;
            }
        }

        $out[] = $box;
    }

    /**
     * Qutini oq oraliqlar bo'yicha bo'laklarga ajratadi.
     *
     * @return list<array{int,int,int,int}>
     */
    private function segments(array $mask, array $box, bool $horizontal): array
    {
        [$x, $y, $w, $h] = $box;
        $length = $horizontal ? $h : $w;

        $gap = [];
        for ($i = 0; $i < $length; $i++) {
            $gap[] = $this->isGapLine($mask, $box, $horizontal, $i);
        }

        $segments = [];
        $start = null;
        $gapRun = 0;
        for ($i = 0; $i <= $length; $i++) {
            $isGap = $i === $length || $gap[$i];
            if (! $isGap) {
                if ($start === null) {
                    $start = $i;
                }
                $gapRun = 0;

                continue;
            }

            $gapRun++;
            if ($start !== null && ($gapRun >= self::MIN_GAP || $i === $length)) {
                $end = $i - $gapRun + 1; // birinchi oraliq qatori
                $segments[] = $horizontal
                    ? [$x, $y + $start, $w, $end - $start]
                    : [$x + $start, $y, $end - $start, $h];
                $start = null;
            }
        }

        return $segments;
    }

    private function isGapLine(array $mask, array $box, bool $horizontal, int $i): bool
    {
        [$x, $y, $w, $h] = $box;
        $white = 0;
        $total = $horizontal ? $w : $h;

        for ($j = 0; $j < $total; $j++) {
            if ($horizontal ? $mask[$y + $i][$x + $j] : $mask[$y + $j][$x + $i]) {
                $white++;
            }
        }

        return $total > 0 && $white / $total >= self::GAP_RATIO;
    }

    /**
     * Qutining chetlaridagi oq qatorlarni kesib tashlaydi.
     */
    private function trim(array $mask, array $box): ?array
    {
        [$x, $y, $w, $h] = $box;

        $top = 0;
        while ($top < $h && $this->isGapLine($mask, $box, true, $top)) {
            $top++;
        }
        if ($top === $h) {
            return null;
        }
        $bottom = $h - 1;
        while ($bottom > $top && $this->isGapLine($mask, $box, true, $bottom)) {
            $bottom--;
        }

        $left = 0;
        while ($left < $w && $this->isGapLine($mask, $box, false, $left)) {
            $left++;
        }
        $right = $w - 1;
        while ($right > $left && $this->isGapLine($mask, $box, false, $right)) {
            $right--;
        }

        return [$x + $left, $y + $top, $right - $left + 1, $bottom - $top + 1];
    }
}
