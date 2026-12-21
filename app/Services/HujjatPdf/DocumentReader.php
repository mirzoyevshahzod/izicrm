<?php

namespace App\Services\HujjatPdf;

/**
 * Bo'laklarni OCR qiladi, turini aniqlaydi (passport / litsenziya / texpasport old-orqa),
 * kerak bo'lsa aylantiradi va kerakli maydonlarni ajratib oladi.
 */
class DocumentReader
{
    /** Har bir hujjat turini taniydigan so'zlar (OCR matni katta harfga o'tkazilgan) */
    private const KEYWORDS = [
        Piece::PASSPORT => [
            'P<UZB', 'I<UZB', 'PASPORT', 'PASSPORT', 'FAMILIYASI', 'SURNAME', 'GIVEN NAME', 'OTASINING',
            "FATHER'S", 'FUQAROLIGI', 'NATIONALITY', 'DATE OF BIRTH', 'PLACE OF BIRTH', 'DATE OF EXPIRY', 'HOLDER',
        ],
        Piece::TEX_FRONT => [
            'DAVLAT RAQAM', 'STATE NUMBER', 'RUSUMI', 'MODELI', 'MAKE/MODEL', 'RANGI', 'COLOUR', 'EGASI', 'OWNER',
            'MANZILI', 'BOSHQARMASI', 'VEHICLE LICENCE', 'GUVOHNOMA', 'AVTOMOTOTRANSPORT', 'JSH SHIR',
        ],
        Piece::TEX_BACK => [
            'ISHLAB CHIQARILGAN', 'MANUFACTURE', 'KUZOV', 'SHASSI', 'VAZNI', 'YUKSIZ', 'DVIGATEL', 'QUVVATI',
            'YONILG', 'TIRADIGAN', 'TURADIGAN', 'ALOHIDA BELGILAR', 'SPECIAL MARKS', 'MAXIMUM MASS', 'ENGINE',
            'RAKAMSIZ', 'РАКАМСИЗ', 'DIZEL', 'BENZIN', 'METAN', 'PROPAN', 'TIRKAMA', 'YUK UTIR', 'TORTUVCHI', 'SHATAK',
        ],
        Piece::LICENSE => [
            'LITSENZIYA', 'LITSENZIAT', 'LICENSE', 'ЛИЦЕНЗИЯ', 'ЛИЦЕНЗИАТ', 'ЛИЦЕНЗИЯСИ', 'FAOLIYAT TURI',
            'ФАОЛИЯТ', 'ДЕЯТЕЛЬНОСТ', 'TASHISH', 'ТАШИШ', 'ПЕРЕВОЗ', 'REESTR', 'РЕЕСТР',
        ],
    ];

    /** Shuncha kalit so'z topilsa, aylantirib ko'rishga hojat yo'q */
    private const CONFIDENT_SCORE = 3;

    private const TRAILER_WORDS = ['TIRKAMA', 'PRITSEP', 'PRICEP', 'ПРИЦЕП', 'ТИРКАМА'];

    private const TRAILER_BRANDS = [
        'SCHMITZ', 'KRONE', 'KOGEL', 'KÖGEL', 'WIELTON', 'SCHWARZMULLER', 'SCHWARZMÜLLER', 'TIRSAN', 'CHEREAU',
        'LAMBERET', 'KASSBOHRER', 'FLIEGL', 'GRUNWALD', 'SAMRO', 'NEFAZ', 'TONAR', 'MAZ-9', 'GREAT DANE', 'ZORZI',
    ];

    /** Qiymatdan tashlab yuboriladigan o'ng ustundagi viloyatlar ro'yxati so'zlari */
    private const NOISE_WORDS = [
        'VILOYATI', 'SHAHRI', 'RESPUBLIKASI', "QORAQALPOG'ISTON", 'ANDIJON', 'BUXORO', 'JIZZAX', 'QASHQADARYO',
        'NAVOIY', 'NAMANGAN', 'SAMARQAND', 'SIRDARYO', 'SURXONDARYO', 'TOSHKENT', "FARG'ONA", 'XORAZM',
    ];

    /** Uzbek davlat raqami shablonlari: D — raqam, L — harf */
    private const PLATE_TEMPLATES = [
        'DDDDDLLL', // 40 854 DBA — yuridik shaxs
        'DDDDDDLL', // 40 3184 BA — tirkama
        'DDLDDDLL', // 01 A 123 BC — jismoniy shaxs
    ];

    private const REGION_CODES = ['01', '10', '20', '25', '30', '40', '50', '60', '70', '75', '80', '85', '90', '95'];

    public function __construct(private Ocr $ocr) {}

    /**
     * @param  list<Piece>  $pieces  rasmlardan kesib olingan bo'laklar
     * @param  list<string>  $extraTexts  matnli PDF lardan olingan matn (litsenziya)
     */
    public function read(array $pieces, array $extraTexts = []): ReadResult
    {
        foreach ($pieces as $piece) {
            $this->classify($piece);

            // Har bir variant boshqa maydonlarni yaxshiroq o'qiydi — keyin "ovoz beramiz"
            if ($piece->kind !== Piece::OTHER) {
                $piece->texts[] = $this->normalizeQuotes($this->ocr->text($piece->image, Ocr::GRAY));
            }
            if (in_array($piece->kind, [Piece::TEX_FRONT, Piece::TEX_BACK], true)) {
                $piece->texts[] = $this->normalizeQuotes($this->ocr->text($piece->image, Ocr::BINARY));
            }
        }

        $result = new ReadResult;
        $result->pieces = $pieces;

        $passports = array_values(array_filter($pieces, fn (Piece $p) => $p->kind === Piece::PASSPORT));
        foreach ($passports as $passport) {
            $this->readPassport($passport, $result);
            if ($result->passportValid) {
                break;
            }
        }

        $result->vehicles = $this->readVehicles($pieces);

        $licenseTexts = $extraTexts;
        foreach ($pieces as $piece) {
            if ($piece->kind === Piece::LICENSE) {
                array_push($licenseTexts, ...$piece->texts);
            }
        }
        foreach ($licenseTexts as $text) {
            $company = $this->findCompany($text);
            if ($company !== null) {
                $result->company = $company;
                $result->companyFromLicense = true;
                break;
            }
        }

        // Litsenziyadan topilmasa — texpasportdagi "4. EGASI" (qo'shtirnoqli "..." MCHJ ko'rinishi afzal)
        if ($result->company === null) {
            foreach ($result->sortedVehicles() as $vehicle) {
                foreach ($vehicle->front?->texts ?? [] as $text) {
                    $company = $this->findCompany($this->fieldValue($text, 4) ?? '');
                    if ($company !== null) {
                        $result->company = $company;
                        break 2;
                    }
                }
            }
        }
        if ($result->company === null) {
            foreach ($result->sortedVehicles() as $vehicle) {
                if ($vehicle->owner !== null) {
                    $result->company = $vehicle->owner;
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * Bo'lak turini aniqlaydi; ishonch past bo'lsa 180/90/270 gradusga aylantirib ko'radi.
     */
    private function classify(Piece $piece): void
    {
        $best = null;

        foreach ([0, 180, 90, 270] as $angle) {
            $image = $angle === 0 ? $piece->image : imagerotate($piece->image, $angle, 0xFFFFFF);
            // Asl registr saqlanadi: qiymatni o'ng ustundagi kichik harfli axlatdan shu bilan ajratamiz
            $text = $this->normalizeQuotes($this->ocr->text($image));
            [$kind, $score] = $this->score(mb_strtoupper($text));

            if ($best === null || $score > $best['score']) {
                $best = compact('angle', 'image', 'text', 'kind', 'score');
            }

            if ($score >= self::CONFIDENT_SCORE) {
                break;
            }
        }

        $piece->image = $best['image'];
        $piece->texts = [$best['text']];
        $piece->kind = $best['score'] > 0 ? $best['kind'] : Piece::OTHER;
    }

    /**
     * @return array{string,int} [tur, topilgan kalit so'zlar soni]
     */
    private function score(string $text): array
    {
        $bestKind = Piece::OTHER;
        $bestScore = 0;

        foreach (self::KEYWORDS as $kind => $words) {
            $score = 0;
            foreach ($words as $word) {
                if (str_contains($text, $word)) {
                    $score++;
                }
            }
            // Passportning MRZ qatori — eng ishonchli belgi
            if ($kind === Piece::PASSPORT && preg_match('/[PI].{0,2}UZ.?[A-Z]{3,}<</', str_replace(' ', '', $text))) {
                $score += 3;
            }
            // Mayda yorliqlar yomon o'qiladi, katta qiymatlar va maydon raqamlari esa yaxshi
            if ($kind === Piece::TEX_BACK) {
                $score += min(3, preg_match_all('/\(?KG\)/', $text));
                $score += intdiv($this->fieldMarkers($text, 10, 19), 2);
            }
            if ($kind === Piece::TEX_FRONT) {
                $score += intdiv($this->fieldMarkers($text, 1, 8), 2);
                if ($this->anyPlate($text) !== null) {
                    $score++;
                }
            }
            if ($score > $bestScore) {
                $bestKind = $kind;
                $bestScore = $score;
            }
        }

        return [$bestKind, $bestScore];
    }

    /**
     * Matnda "N." ko'rinishidagi nechta turli maydon raqami bor ($from..$to oralig'ida).
     */
    private function fieldMarkers(string $text, int $from, int $to): int
    {
        preg_match_all('/(?<![\d.,])(\d{1,2})\s*[.,]\s+(?=\S)/', $text, $m);

        return count(array_filter(array_unique(array_map('intval', $m[1])), fn (int $n) => $n >= $from && $n <= $to));
    }

    private function readPassport(Piece $piece, ReadResult $result): void
    {
        // MRZ ni alohida, faqat ruxsat etilgan belgilar bilan ham o'qiymiz — bu aniqroq
        $h = imagesy($piece->image);
        $bottom = imagecrop($piece->image, [
            'x' => 0, 'y' => (int) ($h * 0.7), 'width' => imagesx($piece->image), 'height' => $h - (int) ($h * 0.7),
        ]);
        $mrzText = $this->ocr->text($bottom, Ocr::GRAY, 6, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<');

        $mrzNumbers = [];
        $candidates = [];
        foreach ([...$piece->texts, $mrzText] as $text) {
            $mrz = Mrz::parse($text);
            $result->driverName ??= $mrz['name'];

            foreach ($mrz['numbers'] as [$number, $check]) {
                $mrzNumbers[] = [$number, $check];
                $candidates[] = $number;
            }

            // Sahifaning yuqorisidagi "PASPORT RAQAMI / PASSPORT No." maydoni: FB0099786
            foreach (preg_split('/[^A-Z0-9]+/', strtoupper($text)) ?: [] as $token) {
                if (strlen($token) === 9) {
                    $candidates[] = Mrz::fixNumber($token);
                }
            }
        }

        $candidates = array_values(array_unique(array_filter(
            $candidates,
            fn (string $c) => preg_match('/^[A-Z]{2}\d{7}$/', $c) === 1,
        )));

        // MRZ nazorat raqami mos kelgani (MRZ dagi raqam OCR da boshini yo'qotgan bo'lsa ham — oxiri mos)
        foreach ($candidates as $candidate) {
            foreach ($mrzNumbers as [$number, $check]) {
                if (Mrz::checkDigit($candidate) === $check && str_ends_with($candidate, ltrim($number, '<'))) {
                    $result->passportNumber = $candidate;
                    $result->passportValid = true;

                    return;
                }
            }
        }

        // Tasdiqlanmagan bo'lsa ham — MRZ dagisi, bo'lmasa sahifadagisi
        $result->passportNumber ??= $candidates[0] ?? null;
    }

    /**
     * Texpasport old tomonlaridan moshinalarni yig'adi va orqa tomonlarni ularga juftlaydi.
     *
     * @param  list<Piece>  $pieces
     * @return list<Vehicle>
     */
    private function readVehicles(array $pieces): array
    {
        $vehicles = [];
        foreach ($pieces as $piece) {
            if ($piece->kind !== Piece::TEX_FRONT) {
                continue;
            }

            $vehicle = new Vehicle;
            $vehicle->front = $piece;
            $vehicle->plate = $this->votePlate($piece->texts);
            $vehicle->model = $this->voteField($piece->texts, 2);
            $vehicle->owner = $this->voteField($piece->texts, 4);
            $vehicles[] = $vehicle;
        }

        $backs = array_values(array_filter($pieces, fn (Piece $p) => $p->kind === Piece::TEX_BACK));
        $unpaired = [];

        foreach ($backs as $back) {
            $vehicle = $this->matchByPlate($back, $vehicles) ?? $this->matchByRow($back, $vehicles);
            if ($vehicle !== null) {
                $vehicle->back = $back;
            } else {
                $unpaired[] = $back;
            }
        }

        // Qolganlarini yuborilgan tartibda juftlaymiz
        foreach ($unpaired as $back) {
            $vehicle = null;
            foreach ($vehicles as $candidate) {
                if ($candidate->back === null) {
                    $vehicle = $candidate;
                    break;
                }
            }
            if ($vehicle === null) {
                // Old tomoni yo'q orqa tomon — baribir PDF ga tushsin
                $vehicle = new Vehicle;
                $vehicles[] = $vehicle;
            }
            $vehicle->back = $back;
        }

        foreach ($vehicles as $vehicle) {
            if ($vehicle->back !== null) {
                $vehicle->type = $this->voteField($vehicle->back->texts, 10);
            }
            $vehicle->isTrailer = $this->isTrailer($vehicle);
        }

        return $vehicles;
    }

    /**
     * Orqa tomonning "19. ALOHIDA BELGILAR" ida ko'pincha moshina raqami yoziladi.
     *
     * @param  list<Vehicle>  $vehicles
     */
    private function matchByPlate(Piece $back, array $vehicles): ?Vehicle
    {
        $compact = preg_replace('/[^A-Z0-9]/', '', strtoupper(implode("\n", $back->texts)));

        foreach ($vehicles as $vehicle) {
            if ($vehicle->back === null && $vehicle->plate !== null && str_contains($compact, $vehicle->plate)) {
                return $vehicle;
            }
        }

        return null;
    }

    /**
     * Bitta rasmda (kollaj) old va orqa tomon odatda yonma-yon — bir qatorda turadi.
     *
     * @param  list<Vehicle>  $vehicles
     */
    private function matchByRow(Piece $back, array $vehicles): ?Vehicle
    {
        $best = null;
        foreach ($vehicles as $vehicle) {
            if ($vehicle->back === null && $vehicle->front->sameRowAs($back)) {
                if ($best === null || abs($vehicle->front->centerY() - $back->centerY()) < abs($best->front->centerY() - $back->centerY())) {
                    $best = $vehicle;
                }
            }
        }

        return $best;
    }

    private function isTrailer(Vehicle $vehicle): bool
    {
        $backText = mb_strtoupper(($vehicle->type ?? '').' '.implode(' ', $vehicle->back?->texts ?? []));
        foreach (self::TRAILER_WORDS as $word) {
            if (str_contains($backText, $word)) {
                return true;
            }
        }

        if ($vehicle->plate !== null && preg_match('/^\d{6}[A-Z]{2}$/', $vehicle->plate)) {
            return true;
        }

        foreach (self::TRAILER_BRANDS as $brand) {
            if ($vehicle->model !== null && str_contains($vehicle->model, $brand)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Har bir OCR variantidan raqam olib, eng ko'p uchraganini tanlaydi.
     *
     * @param  list<string>  $texts
     */
    private function votePlate(array $texts): ?string
    {
        $votes = [];
        foreach ($texts as $text) {
            $plate = $this->plateFrom($this->fieldValue($text, 1) ?? '') ?? $this->anyPlate($text);
            if ($plate !== null) {
                $votes[$plate] = ($votes[$plate] ?? 0) + 1;
            }
        }

        return $this->winner($votes);
    }

    /**
     * Matnli maydon: har bir variant qiymatidagi so'zlar boshqa variantlarda ham uchrasa "ovoz" oladi.
     * Eng ko'p ovozli variant olinadi, oxiridagi faqat bitta variantda chiqqan so'zlar (axlat) kesiladi.
     *
     * @param  list<string>  $texts
     */
    private function voteField(array $texts, int $number): ?string
    {
        $values = [];
        foreach ($texts as $text) {
            $value = $this->fieldValue($text, $number);
            if ($value !== null) {
                $values[] = explode(' ', $value);
            }
        }

        if ($values === []) {
            return null;
        }
        if (count($values) === 1) {
            return implode(' ', $values[0]);
        }

        $best = null;
        foreach ($values as $i => $tokens) {
            $support = [];
            foreach ($tokens as $token) {
                $count = 0;
                foreach ($values as $j => $other) {
                    if ($i !== $j && in_array($token, $other, true)) {
                        $count++;
                    }
                }
                $support[] = $count;
            }

            $score = array_sum($support);
            if ($best === null || $score > $best['score']) {
                $best = compact('tokens', 'support', 'score');
            }
        }

        $tokens = $best['tokens'];
        $support = $best['support'];
        while (count($tokens) > 1 && end($support) === 0) {
            array_pop($tokens);
            array_pop($support);
        }

        return implode(' ', $tokens);
    }

    /**
     * @param  array<string, int>  $votes  birinchi uchragan — teng ovozda ustun
     */
    private function winner(array $votes): ?string
    {
        if ($votes === []) {
            return null;
        }

        $max = max($votes);

        return (string) array_search($max, $votes, true);
    }

    /**
     * Texpasportdagi raqamli maydon qiymati: "2. SCHMITZ SKO24" → "SCHMITZ SKO24".
     * Chapdagi yorliq ustuni va o'ngdagi viloyatlar ro'yxati OCR da axlat bo'lib chiqadi —
     * qiymat katta harflarda yozilgani uchun kichik harfli so'zdan keyin to'xtaymiz.
     */
    private function fieldValue(string $text, int $number): ?string
    {
        $lines = preg_split('/\R/', $text) ?: [];

        foreach ($lines as $line) {
            if (! preg_match('/(?<![\d.,])'.$number.'\s*[.,]\s*(.+)$/u', $line, $m)) {
                continue;
            }

            $value = $this->cleanValue($m[1]);
            if ($value === '') {
                continue;
            }

            return $value;
        }

        return null;
    }

    private function cleanValue(string $raw): string
    {
        $kept = [];
        foreach (preg_split('/\s+/u', trim($raw)) ?: [] as $token) {
            $letters = preg_replace('/[^\p{L}]/u', '', $token);
            $lower = preg_replace('/[^\p{Ll}]/u', '', $token);
            $lowerCount = mb_strlen($lower);

            // Kichik harfli so'z — o'ng ustundagi axlat, qiymat tugadi
            if ($lowerCount >= 2 && $lowerCount * 2 >= mb_strlen($letters)) {
                break;
            }
            if (in_array(mb_strtoupper($token), self::NOISE_WORDS, true)) {
                break;
            }
            $kept[] = mb_strtoupper($token);
        }

        // trim() ko'p baytli belgilarni (—) buzadi — preg_replace /u bilan
        return preg_replace('/^[\s\-—–|_.,:;=]+|[\s\-—–|_.,:;=]+$/u', '', implode(' ', $kept));
    }

    private function anyPlate(string $text): ?string
    {
        foreach (preg_split('/[^A-Z0-9]+/', strtoupper($text)) ?: [] as $token) {
            if (($plate = $this->plateFrom($token)) !== null) {
                return $plate;
            }
        }

        return null;
    }

    /**
     * OCR adashtirgan harf/raqamlarni (O↔0, B↔8, ...) shablonga qarab tuzatadi.
     */
    private function plateFrom(string $value): ?string
    {
        $value = preg_replace('/[^A-Z0-9]/', '', strtoupper($value));
        $toDigit = ['O' => '0', 'Q' => '0', 'D' => '0', 'I' => '1', 'L' => '1', 'Z' => '2', 'S' => '5', 'G' => '6', 'B' => '8', 'T' => '7'];
        $toLetter = ['0' => 'O', '1' => 'I', '2' => 'Z', '4' => 'A', '5' => 'S', '6' => 'G', '8' => 'B'];

        // Raqamdan keyin yopishib qolgan axlat bo'lishi mumkin — 8 belgili har bir bo'lakni sinaymiz.
        // Eng kam tuzatish talab qilgani olinadi (403184BA ni 40318ABA qilib "tuzatib" qo'ymaslik uchun).
        $best = null;
        for ($offset = 0; $offset + 8 <= strlen($value); $offset++) {
            $candidate = substr($value, $offset, 8);

            foreach (self::PLATE_TEMPLATES as $template) {
                $plate = '';
                $fixes = 0;
                for ($i = 0; $i < 8; $i++) {
                    $char = $candidate[$i];
                    if ($template[$i] === 'D' && ! ctype_digit($char)) {
                        $char = $toDigit[$char] ?? null;
                        $fixes++;
                    } elseif ($template[$i] === 'L' && ! ctype_alpha($char)) {
                        $char = $toLetter[$char] ?? null;
                        $fixes++;
                    }
                    if ($char === null) {
                        continue 2;
                    }
                    $plate .= $char;
                }

                if ($fixes <= 2 && in_array(substr($plate, 0, 2), self::REGION_CODES, true)
                    && ($best === null || $fixes < $best[1])) {
                    $best = [$plate, $fixes];
                }
            }
        }

        if ($best !== null) {
            return $best[0];
        }

        return null;
    }

    /**
     * "TEMUR OLTIARIQ SERVIS" MCHJ, MCHJ «...», ООО "..." kabi firma nomini topadi.
     */
    private function findCompany(string $text): ?string
    {
        $text = mb_strtoupper(preg_replace('/[«»“”„]/u', '"', $this->normalizeQuotes($text)));
        $forms = "MCHJ|MAS'ULIYATI CHEKLANGAN JAMIYATI?|MASULIYATI CHEKLANGAN JAMIYATI?|XK|XUSUSIY KORXONA|AJ|QK|OK|ООО|МЧЖ|ХК|АЖ";

        if (preg_match('/"\s*([^"\n]{2,80}?)\s*"\s*('.$forms.')\b/u', $text, $m)) {
            return '"'.$m[1].'" '.$this->shortForm($m[2]);
        }
        if (preg_match('/\b('.$forms.')\s*"\s*([^"\n]{2,80}?)\s*"/u', $text, $m)) {
            return '"'.$m[2].'" '.$this->shortForm($m[1]);
        }
        if (preg_match("/([\p{Lu}0-9' \-]{3,80}?)\s+(".$forms.')\b/u', $text, $m)) {
            return '"'.trim($m[1]).'" '.$this->shortForm($m[2]);
        }

        return null;
    }

    private function shortForm(string $form): string
    {
        return str_contains($form, 'CHEKLANGAN') ? 'MCHJ' : $form;
    }

    private function normalizeQuotes(string $text): string
    {
        $text = str_replace(['‘', '’', '`', 'ʻ', 'ʼ', '´'], "'", $text);

        return str_replace(['“', '”', '„', '«', '»', '″'], '"', $text);
    }
}
