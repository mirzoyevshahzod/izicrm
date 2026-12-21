<?php

namespace App\Services\HujjatPdf;

class Vehicle
{
    public ?Piece $front = null;

    public ?Piece $back = null;

    /** 1. Davlat raqam belgisi */
    public ?string $plate = null;

    /** 2. Rusumi / modeli */
    public ?string $model = null;

    /** 4. Egasi */
    public ?string $owner = null;

    /** 10. Turi */
    public ?string $type = null;

    public bool $isTrailer = false;

    /**
     * Model nomining birinchi so'zi: "- MAN TGS 19 400" → "MAN".
     */
    public function brand(): ?string
    {
        if ($this->model === null || ! preg_match('/[A-Z0-9][A-Z0-9\-]*/', $this->model, $m)) {
            return null;
        }

        return $m[0];
    }
}
