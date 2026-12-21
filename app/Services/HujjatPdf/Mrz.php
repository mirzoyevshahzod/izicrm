<?php

namespace App\Services\HujjatPdf;

/**
 * Passport (TD3: "P<UZB...") va ID-karta (TD1: "I<UZB...") ning mashina o'qiydigan qatorlari.
 * Hujjat raqami nazorat raqami bilan tekshiriladi.
 */
class Mrz
{
    /**
     * @return array{name: ?string, numbers: list<array{string,int}>}
     *                                                                numbers — [MRZ dagi raqam (OCR boshini yo'qotgan bo'lishi mumkin), nazorat raqami]
     */
    public static function parse(string $text): array
    {
        $lines = [];
        foreach (preg_split('/\R/', strtoupper($text)) ?: [] as $line) {
            $line = preg_replace('/[^A-Z0-9<]/', '', $line);
            if (strlen($line) >= 20) {
                $lines[] = $line;
            }
        }

        $result = ['name' => null, 'numbers' => []];

        foreach ($lines as $line) {
            // TD3 1-qator: P<UZBFAMILIYA<<ISM<OTASINING<ISMI<<<<
            // OCR "P<UZB" ni ba'zan "PEUZI", "P<UZ8" qilib o'qiydi
            if ($result['name'] === null && preg_match('/^.{0,3}P[<KE]?UZ[B8I]([A-Z]{2,}<<[A-Z<]+)/', $line, $m)) {
                $result['name'] = self::name($m[1]);
            }
            // TD1 3-qator: FAMILIYA<<ISM<OTASINING<ISMI<<<
            if ($result['name'] === null && preg_match('/^([A-Z]{2,})<<([A-Z][A-Z<]+)$/', $line, $m) && ! str_contains($line, 'UZB')) {
                $result['name'] = self::name($m[1].'<<'.$m[2]);
            }

            // TD3 2-qator: FB00997863UZB8406114M... ; TD1 1-qator: I<UZBAD12345678...
            if (preg_match('/([A-Z0-9<]{6,9})(\d)UZB\d{6}/', $line, $m)
                || preg_match('/I[<K]UZB([A-Z0-9<]{9})(\d)/', $line, $m)) {
                $result['numbers'][] = [self::fixNumber($m[1]), (int) $m[2]];
            }
        }

        return $result;
    }

    public static function checkDigit(string $value): int
    {
        $weights = [7, 3, 1];
        $sum = 0;
        foreach (str_split($value) as $i => $char) {
            $v = match (true) {
                ctype_digit($char) => (int) $char,
                ctype_alpha($char) => ord($char) - 55,
                default => 0,
            };
            $sum += $v * $weights[$i % 3];
        }

        return $sum % 10;
    }

    /**
     * O'zbek passport raqami: 2 harf + 7 raqam (AA1234567). O↔0, B↔8 kabi OCR xatolarini tuzatadi.
     */
    public static function fixNumber(string $value): string
    {
        $toLetter = ['0' => 'O', '1' => 'I', '2' => 'Z', '4' => 'A', '5' => 'S', '6' => 'G', '8' => 'B'];
        $toDigit = ['O' => '0', 'Q' => '0', 'D' => '0', 'I' => '1', 'L' => '1', 'Z' => '2', 'S' => '5', 'G' => '6', 'B' => '8'];

        // Oxirgi 7 belgi — raqam, oldidagilar (odatda 2 ta, OCR birini yo'qotgan bo'lishi mumkin) — harf
        $value = rtrim($value, '<');
        $letters = max(0, strlen($value) - 7);

        $fixed = '';
        foreach (str_split($value) as $i => $char) {
            $fixed .= $i < $letters ? ($toLetter[$char] ?? $char) : ($toDigit[$char] ?? $char);
        }

        return $fixed;
    }

    private static function name(string $value): ?string
    {
        $parts = explode('<<', trim($value, '<'), 2);
        $surname = str_replace('<', ' ', $parts[0]);
        $given = trim(preg_replace('/<+/', ' ', $parts[1] ?? ''));

        $name = trim($surname.' '.$given);

        return $name === '' ? null : $name;
    }
}
