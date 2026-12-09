<?php

return [
    // Official permanent ISTAT link. It must be refreshed deliberately rather
    // than queried by every customer form, so territory lookup remains fast,
    // private and available during an external outage.
    'istat_municipalities_url' => env('ISTAT_MUNICIPALITIES_URL', 'https://www.istat.it/storage/codici-unita-amministrative/Elenco-comuni-italiani.xlsx'),
    'istat_source_version' => env('ISTAT_MUNICIPALITIES_SOURCE_VERSION', 'ISTAT current catalogue'),
];
