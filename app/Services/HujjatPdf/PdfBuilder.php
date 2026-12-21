<?php

namespace App\Services\HujjatPdf;

use GdImage;

/**
 * Namunadagi ("bot uchun/40854DBA-MAN.pdf") ko'rinishda A4 landshaft PDF:
 *  1-sahifa: chapda passport, o'ngda texpasportlarning old tomoni;
 *  2-sahifa: texpasportlarning orqa tomoni (old tomonlar tartibida);
 *  keyin: turi aniqlanmagan rasmlar (yo'qolib qolmasin).
 * Litsenziya PDF ga qo'shilmaydi — undan faqat firma nomi olinadi.
 *
 * Har bir sahifa GD da bitta JPEG qilib chiziladi, PDF qo'lda yoziladi — kutubxona kerak emas.
 */
class PdfBuilder
{
    /** A4 landshaft, 200 DPI */
    private const PAGE_W = 2339;

    private const PAGE_H = 1654;

    private const MARGIN = 70;

    private const GAP = 40;

    private const JPEG_QUALITY = 85;

    public function build(ReadResult $result): string
    {
        $pages = [];

        $passports = $result->piecesOf(Piece::PASSPORT);
        $fronts = [];
        $backs = [];
        foreach ($result->vehicles as $vehicle) {
            if ($vehicle->front !== null) {
                $fronts[] = $vehicle->front->image;
            }
            if ($vehicle->back !== null) {
                $backs[] = $vehicle->back->image;
            }
        }

        if ($passports !== [] || $fronts !== []) {
            $page = $this->blankPage();
            $passportImages = array_map(fn (Piece $p) => $p->image, $passports);
            $innerW = self::PAGE_W - 2 * self::MARGIN;
            $innerH = self::PAGE_H - 2 * self::MARGIN;

            if ($passportImages === []) {
                $this->column($page, $fronts, self::MARGIN, self::MARGIN, $innerW, $innerH);
            } elseif ($fronts === []) {
                $this->column($page, $passportImages, self::MARGIN, self::MARGIN, $innerW, $innerH);
            } else {
                $half = (int) (($innerW - self::GAP) / 2);
                $this->column($page, $passportImages, self::MARGIN, self::MARGIN, $half, $innerH);
                $this->column($page, $fronts, self::MARGIN + $half + self::GAP, self::MARGIN, $half, $innerH);
            }
            $pages[] = $page;
        }

        if ($backs !== []) {
            $page = $this->blankPage();
            $innerH = self::PAGE_H - 2 * self::MARGIN;

            if (count($backs) <= 3) {
                // Namunadagidek — o'rtada bitta ustun
                $width = (int) (self::PAGE_W * 0.6);
                $this->column($page, $backs, (int) ((self::PAGE_W - $width) / 2), self::MARGIN, $width, $innerH);
            } else {
                $half = (int) ((self::PAGE_W - 2 * self::MARGIN - self::GAP) / 2);
                $split = (int) ceil(count($backs) / 2);
                $this->column($page, array_slice($backs, 0, $split), self::MARGIN, self::MARGIN, $half, $innerH);
                $this->column($page, array_slice($backs, $split), self::MARGIN + $half + self::GAP, self::MARGIN, $half, $innerH);
            }
            $pages[] = $page;
        }

        foreach ($result->piecesOf(Piece::OTHER) as $piece) {
            $page = $this->blankPage();
            $this->column($page, [$piece->image], self::MARGIN, self::MARGIN, self::PAGE_W - 2 * self::MARGIN, self::PAGE_H - 2 * self::MARGIN);
            $pages[] = $page;
        }

        return $this->pdf($pages);
    }

    private function blankPage(): GdImage
    {
        $page = imagecreatetruecolor(self::PAGE_W, self::PAGE_H);
        imagefill($page, 0, 0, imagecolorallocate($page, 255, 255, 255));

        return $page;
    }

    /**
     * Rasmlarni ustun qilib (ustma-ust) joylaydi: ustun eniga moslab, sig'masa hammasini
     * bir xil kichraytiradi; blok vertikal bo'yicha o'rtada turadi.
     *
     * @param  list<GdImage>  $images
     */
    private function column(GdImage $page, array $images, int $x, int $y, int $w, int $h): void
    {
        if ($images === []) {
            return;
        }

        $gaps = self::GAP * (count($images) - 1);
        $heights = array_map(fn (GdImage $img) => imagesy($img) * $w / imagesx($img), $images);
        $scale = min(1, ($h - $gaps) / array_sum($heights));

        $total = array_sum($heights) * $scale + $gaps;
        $top = $y + ($h - $total) / 2;

        foreach ($images as $i => $image) {
            $dw = (int) round($w * $scale);
            $dh = (int) round($heights[$i] * $scale);
            $dx = (int) round($x + ($w - $dw) / 2);

            imagecopyresampled($page, $image, $dx, (int) round($top), 0, 0, $dw, $dh, imagesx($image), imagesy($image));
            $top += $dh + self::GAP;
        }
    }

    /**
     * Har bir sahifasi bitta JPEG rasmdan iborat eng oddiy PDF.
     *
     * @param  list<GdImage>  $pages
     */
    private function pdf(array $pages): string
    {
        $pageW = 841.89; // A4 landshaft, pt
        $pageH = 595.28;

        $objects = [];
        $pageRefs = [];

        // 1 — katalog, 2 — sahifalar ro'yxati; har sahifa uchun 3 ta obyekt: sahifa, rasm, kontent
        foreach ($pages as $i => $page) {
            $pageId = 3 + $i * 3;
            $imageId = $pageId + 1;
            $contentId = $pageId + 2;
            $pageRefs[] = "$pageId 0 R";

            ob_start();
            imagejpeg($page, null, self::JPEG_QUALITY);
            $jpeg = ob_get_clean();

            $content = sprintf('q %.2F 0 0 %.2F 0 0 cm /Im0 Do Q', $pageW, $pageH);

            $objects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im0 %d 0 R >> >> /Contents %d 0 R >>',
                $pageW, $pageH, $imageId, $contentId,
            );
            $objects[$imageId] = sprintf(
                "<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length %d >>\nstream\n",
                imagesx($page), imagesy($page), strlen($jpeg),
            ).$jpeg."\nendstream";
            $objects[$contentId] = '<< /Length '.strlen($content)." >>\nstream\n".$content."\nendstream";
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $pageRefs).'] /Count '.count($pages).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R >>'."\nstartxref\n$xref\n%%EOF\n";

        return $pdf;
    }
}
