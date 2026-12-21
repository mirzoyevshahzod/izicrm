<?php

namespace App\Services\HujjatPdf;

class ReadResult
{
    /** @var list<Piece> */
    public array $pieces = [];

    /** @var list<Vehicle> yuborilgan tartibda */
    public array $vehicles = [];

    /** Familiya Ism Otasining ismi */
    public ?string $driverName = null;

    public ?string $passportNumber = null;

    /** Passport raqami MRZ nazorat raqami bilan tasdiqlandimi */
    public bool $passportValid = false;

    public ?string $company = null;

    /** Firma nomi litsenziyadan olindimi (aks holda texpasportdagi egasidan) */
    public bool $companyFromLicense = false;

    /**
     * Avval tyagach(lar), keyin tirkama(lar).
     *
     * @return list<Vehicle>
     */
    public function sortedVehicles(): array
    {
        $vehicles = $this->vehicles;
        usort($vehicles, fn (Vehicle $a, Vehicle $b) => $a->isTrailer <=> $b->isTrailer);

        return $vehicles;
    }

    /**
     * @return list<Piece>
     */
    public function piecesOf(string $kind): array
    {
        return array_values(array_filter($this->pieces, fn (Piece $p) => $p->kind === $kind));
    }

    /**
     * Namunadagidek: "40854DBA-MAN.pdf".
     */
    public function fileName(): string
    {
        foreach ($this->sortedVehicles() as $vehicle) {
            if ($vehicle->plate !== null) {
                $brand = $vehicle->brand();

                return $vehicle->plate.($brand ? '-'.$brand : '').'.pdf';
            }
        }

        return 'hujjatlar.pdf';
    }
}
