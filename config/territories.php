<?php

return [
    // Official permanent ISTAT link. It must be refreshed deliberately rather
    // than queried by every customer form, so territory lookup remains fast,
    // private and available during an external outage.
    'istat_municipalities_url' => env('ISTAT_MUNICIPALITIES_URL', 'https://www.istat.it/storage/codici-unita-amministrative/Elenco-comuni-italiani.xlsx'),
    'istat_source_version' => env('ISTAT_MUNICIPALITIES_SOURCE_VERSION', 'ISTAT current catalogue'),

    // The Agenzia delle Entrate annual instructions publish the municipality
    // cadastral codes used in the Italian Codice Fiscale.  This is kept
    // separate from ISTAT because the ISTAT municipality workbook does not
    // contain those fiscal place codes.
    'cadastral_codes_url' => env('AGENZIA_CADASTRAL_CODES_URL', 'https://infoprecompilata.agenziaentrate.gov.it/portale/documents/d/guest/730_istruzioni_2026.pdf'),
    'cadastral_codes_source_version' => env('AGENZIA_CADASTRAL_CODES_SOURCE_VERSION', 'Agenzia delle Entrate 730 instructions 2026'),
];
