<?php

namespace App\Services;

use App\Models\TerritoryCountry;
use App\Models\TerritoryMunicipality;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Italian customer identity helpers. Raw health-card scans are never stored. */
class CustomerIdentity
{
    private const MONTHS = ['A', 'B', 'C', 'D', 'E', 'H', 'L', 'M', 'P', 'R', 'S', 'T'];

    private const ODD = [
        '0' => 1, '1' => 0, '2' => 5, '3' => 7, '4' => 9, '5' => 13, '6' => 15, '7' => 17, '8' => 19, '9' => 21,
        'A' => 1, 'B' => 0, 'C' => 5, 'D' => 7, 'E' => 9, 'F' => 13, 'G' => 15, 'H' => 17, 'I' => 19, 'J' => 21,
        'K' => 2, 'L' => 4, 'M' => 18, 'N' => 20, 'O' => 11, 'P' => 3, 'Q' => 6, 'R' => 8, 'S' => 12, 'T' => 14,
        'U' => 16, 'V' => 10, 'W' => 22, 'X' => 25, 'Y' => 24, 'Z' => 23,
    ];

    public function parseHealthCard(string $barcode): string
    {
        $scan = strtoupper(preg_replace('/\s+/', '', $barcode));
        preg_match('/[A-Z]{6}[0-9]{2}[ABCDEHLMPRST][0-9]{2}[A-Z][0-9]{3}[A-Z]/', $scan, $match);
        $code = $match[0] ?? '';
        if (! $this->isValid($code)) {
            throw ValidationException::withMessages(['barcode' => 'The scan does not contain a valid Italian Codice Fiscale. The raw barcode was not stored.']);
        }

        return $code;
    }

    public function generate(array $data): string
    {
        $date = CarbonImmutable::createFromFormat('Y-m-d', $data['date_of_birth']);
        $place = $this->placeCode($data);
        $sex = strtolower((string) $data['sex']);
        if (! in_array($sex, ['female', 'f', 'male', 'm'], true)) {
            throw ValidationException::withMessages(['sex' => 'Select female or male to generate a Codice Fiscale.']);
        }
        $day = $date->day + (in_array($sex, ['female', 'f'], true) ? 40 : 0);
        $body = $this->namePart($data['last_name'], false)
            .$this->namePart($data['first_name'], true)
            .substr($date->year, -2)
            .self::MONTHS[$date->month - 1]
            .str_pad((string) $day, 2, '0', STR_PAD_LEFT)
            .$place;

        return $body.$this->controlCharacter($body);
    }

    public function isValid(string $code): bool
    {
        $code = strtoupper(trim($code));
        if (! preg_match('/^[A-Z]{6}[0-9]{2}[ABCDEHLMPRST][0-9]{2}[A-Z][0-9]{3}[A-Z]$/', $code)) {
            return false;
        }

        return $this->controlCharacter(substr($code, 0, 15)) === substr($code, 15, 1);
    }

    private function placeCode(array $data): string
    {
        if (! empty($data['birth_municipality_id'])) {
            $municipality = TerritoryMunicipality::findOrFail($data['birth_municipality_id']);
            if (! $municipality->cadastral_code) {
                throw ValidationException::withMessages(['birth_municipality_id' => 'This municipality does not yet have a verified fiscal place code. Use a health-card scan or ask an administrator to review its historical municipality mapping.']);
            }

            return $municipality->cadastral_code;
        }

        $country = TerritoryCountry::where('code', strtoupper((string) ($data['birth_country_code'] ?? '')))->first();
        if (! $country || ! $country->fiscal_code_place) {
            throw ValidationException::withMessages(['birth_country_code' => 'This foreign country has no approved Italian fiscal-code place mapping yet.']);
        }

        return $country->fiscal_code_place;
    }

    private function namePart(string $value, bool $givenName): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
        // Normalize case before discarding non-letters.  Applying the
        // uppercase-only expression first would silently remove lower-case
        // letters (for example, "Rossi" became "RXX").
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($ascii));
        $consonants = preg_replace('/[AEIOU]/', '', $letters);
        if ($givenName && strlen($consonants) >= 4) {
            return $consonants[0].$consonants[2].$consonants[3];
        }

        return substr(str_pad($consonants.preg_replace('/[^AEIOU]/', '', $letters).'XXX', 3, 'X'), 0, 3);
    }

    private function controlCharacter(string $body): string
    {
        $sum = 0;
        foreach (str_split($body) as $index => $character) {
            $sum += $index % 2 === 0 ? self::ODD[$character] : ord($character) - (ctype_alpha($character) ? 65 : 48);
        }

        return chr(65 + ($sum % 26));
    }
}
