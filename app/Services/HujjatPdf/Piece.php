<?php

namespace App\Services\HujjatPdf;

use GdImage;

/**
 * Bitta hujjat bo'lagi: yuborilgan rasm (yoki uning kesilgan qismi) va OCR natijasi.
 */
class Piece
{
    public const PASSPORT = 'passport';

    public const LICENSE = 'license';

    public const TEX_FRONT = 'tex_front';

    public const TEX_BACK = 'tex_back';

    public const OTHER = 'other';

    public string $kind = self::OTHER;

    /** @var list<string> bir nechta OCR varianti matni (birinchisi — tasniflashdagi) */
    public array $texts = [];

    /**
     * @param  int  $source  yuborilgan fayl tartib raqami
     * @param  array{int,int,int,int}  $box  manba rasmdagi o'rni [x, y, w, h]
     */
    public function __construct(
        public GdImage $image,
        public int $source,
        public array $box,
    ) {}

    public function centerY(): float
    {
        return $this->box[1] + $this->box[3] / 2;
    }

    /**
     * Ikki bo'lak manba rasmda bir qatorda turibdimi (vertikal kesishadimi).
     */
    public function sameRowAs(self $other): bool
    {
        if ($this->source !== $other->source) {
            return false;
        }

        $top = max($this->box[1], $other->box[1]);
        $bottom = min($this->box[1] + $this->box[3], $other->box[1] + $other->box[3]);

        return $bottom - $top > min($this->box[3], $other->box[3]) / 2;
    }
}
