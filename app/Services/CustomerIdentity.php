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

    // DM 23 December 1976, arts. 2, 5, 6, 7: omocodia substitutions
    // are allowed only in numeric positions; checksum the actual code.
    private const DIGITS = ['L' => '0', 'M' => '1', 'N' => '2', 'P' => '3', 'Q' => '4', 'R' => '5', 'S' => '6', 'T' => '7', 'U' => '8', 'V' => '9'];

    private const CODE_PATTERN = '[A-Z]{6}[0-9LMNPQRSTUV]{2}[ABCDEHLMPRST][0-9LMNPQRSTUV]{2}[A-Z][0-9LMNPQRSTUV]{3}[A-Z]';

    public function parseHealthCard(string $barcode): string
    {
        $scan = strtoupper(preg_replace('/\s+/', '', $barcode));
        preg_match_all('/(?=('.self::CODE_PATTERN.'))/', $scan, $matches);
        $codes = array_values(array_unique(array_filter($matches[1] ?? [], fn ($code) => $this->isValid($code))));
        if (count($codes) !== 1) {
            throw ValidationException::withMessages(['barcode' => 'Enter or scan one valid Italian Codice Fiscale. The raw barcode was not stored.']);
        }

        return $codes[0];
    }

    /** Decode a structurally valid personal CF using local territory mappings. */
    public function decode(string $code, ?string $dateHint = null): array
    {
        $code = strtoupper(trim($code));
        if (! $this->isValid($code)) {
            throw ValidationException::withMessages(['barcode' => 'Enter a valid Italian Codice Fiscale.']);
        }
        $parts = $this->decodedParts($code);
        $dates = $this->candidateDates($parts);
        $confirmedDate = $dateHint !== null && in_array($dateHint, $dates, true) ? $dateHint : null;
        $lookupDates = $confirmedDate !== null ? [$confirmedDate] : $dates;
        $place = $parts['place'];
        $municipality = null;
        $country = null;
        if (str_starts_with($place, 'Z')) {
            // Foreign codes identify the state, never a foreign city.
            $matches = TerritoryCountry::where('fiscal_code_place', $place)->where('code', '!=', 'IT')->get(['code', 'name']);
            if ($matches->count() === 1) {
                $country = $matches->first();
            }
        } else {
            // Historical mappings can share a cadastral code. Do not guess.
            $catalogue = app(ItalianFiscalMunicipalities::class);
            $query = TerritoryMunicipality::where('cadastral_code', $place);
            if (! $query->exists()) {
                $catalogue->ensure($place, $lookupDates);
            }
            $matches = $query->get(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code', 'cadastral_source_version', 'active', 'valid_from', 'valid_to']);
            $compatible = fn ($row, $date) => (! $row->valid_from || $date >= $row->valid_from->format('Y-m-d'))
                && (! $row->valid_to || $date <= $row->valid_to->format('Y-m-d'))
                && ($row->cadastral_source_version !== ItalianFiscalMunicipalities::VERSION || $catalogue->permitsDate($place, $date));
            $possible = $matches->filter(fn ($row) => collect($lookupDates)->contains(fn ($date) => $compatible($row, $date)));
            if ($possible->count() === 1 && count($lookupDates) > 0) {
                $match = $possible->first();
                if (($match->active || $match->valid_from || $match->valid_to)
                    && collect($lookupDates)->every(fn ($date) => $compatible($match, $date))) {
                    $municipality = $match->only(['id', 'istat_code', 'name', 'province_code', 'region_name', 'cadastral_code']);
                    $country = TerritoryCountry::query()->firstOrCreate(['code' => 'IT'], ['name' => 'Italy', 'source' => 'ISO 3166-1 / Symfony Intl'])->only(['code', 'name']);
                }
            }
        }

        return [
            'fiscal_code' => $code,
            'sex' => $parts['sex'],
            'date_of_birth' => $confirmedDate ?? (count($dates) === 1 ? $dates[0] : null),
            'date_candidates' => $dates,
            'place_code' => $place,
            'birth_municipality' => $municipality,
            'birth_country' => $country,
        ];
    }

    private function decodedParts(string $code): array
    {
        $year = (int) strtr(substr($code, 6, 2), self::DIGITS);
        $month = array_search($code[8], self::MONTHS, true) + 1;
        $encodedDay = (int) strtr(substr($code, 9, 2), self::DIGITS);
        $female = $encodedDay > 40;

        return [
            'year' => $year, 'month' => $month, 'day' => $encodedDay - ($female ? 40 : 0),
            'sex' => $female ? 'female' : 'male',
            'place' => $code[11].strtr(substr($code, 12, 3), self::DIGITS),
        ];
    }

    private function candidateDates(array $parts): array
    {
        $today = CarbonImmutable::today();
        $dates = [];
        // Modern CRM records from 1900 onward. Never choose between two
        // possible centuries using an age heuristic.
        for ($century = 1900; $century <= $today->year; $century += 100) {
            $year = $century + $parts['year'];
            if (! checkdate($parts['month'], $parts['day'], $year)) {
                continue;
            }
            $date = sprintf('%04d-%02d-%02d', $year, $parts['month'], $parts['day']);
            if ($date <= $today->format('Y-m-d')) {
                $dates[] = $date;
            }
        }

        return $dates;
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
        if (! preg_match('/^'.self::CODE_PATTERN.'$/D', $code)
            || $this->controlCharacter(substr($code, 0, 15)) !== substr($code, 15, 1)) {
            return false;
        }

        // A matching check character alone does not admit impossible dates.
        return count($this->candidateDates($this->decodedParts($code))) > 0;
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
