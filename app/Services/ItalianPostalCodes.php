<?php

namespace App\Services;

final class ItalianPostalCodes
{
    /** @var array{municipalities?: array<string, list<string>>, aliases?: array<string, array{vendor_key: string, cadastral: string}>}|null */
    private ?array $catalogue = null;

    /** @return list<string> */
    public function forMunicipality(string $istat, ?string $province, bool $active, ?string $cadastral): array
    {
        if (! $active || ! preg_match('/^\d{1,6}$/D', $istat) || ! preg_match('/^[A-Z]{2}$/D', $province ?? '')) {
            return [];
        }

        $this->catalogue ??= $this->loadCatalogue();

        $key = str_pad($istat, 6, '0', STR_PAD_LEFT).':'.$province;
        $alias = $this->catalogue['aliases'][$key] ?? null;
        if ($alias !== null && $alias['cadastral'] === $cadastral) {
            $key = $alias['vendor_key'];
        }

        return $this->catalogue['municipalities'][$key] ?? [];
    }

    /** @return array{municipalities?: array<string, list<string>>, aliases?: array<string, array{vendor_key: string, cadastral: string}>} */
    private function loadCatalogue(): array
    {
        $path = resource_path('data/italian-cap/garda-2026-12-18.json');
        if (! is_readable($path)) {
            return [];
        }

        return json_decode(file_get_contents($path) ?: '', true) ?? [];
    }
}
