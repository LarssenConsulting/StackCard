<?php

/*
 * End of security fixes for the PHP branches StackCard finds on servers (App\Support\PhpVersions).
 * A package from the Ubuntu archive is fixed by Canonical for as long as its Ubuntu release is, whatever
 * php.net says; any other package (PPA, other repository, unknown) follows php.net. A branch or release
 * missing here gives the status « inconnu ». Servers pick up a change at their next inventory.
 * Dates are the last day of support, in UTC.
 */
return [
    // A support end closer than this is shown as « fin proche ».
    'warning_months' => 6,

    // php.net, « Supported Versions » / « Unsupported Branches » (end of security support).
    'php' => [
        '5.6' => '2018-12-31',
        '7.0' => '2019-01-10',
        '7.1' => '2019-12-01',
        '7.2' => '2020-11-30',
        '7.3' => '2021-12-06',
        '7.4' => '2022-11-28',
        '8.0' => '2023-11-26',
        '8.1' => '2025-12-31',
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
    ],

    // Ubuntu LTS: end of standard security maintenance, and of ESM (Ubuntu Pro, `esm-infra` enabled).
    // Canonical announces the exact day late: the end of April is used until then, which errs on the early side.
    'ubuntu' => [
        '20.04' => ['standard' => '2025-05-31', 'esm' => '2030-04-30'],
        '22.04' => ['standard' => '2027-04-30', 'esm' => '2032-04-30'],
        '24.04' => ['standard' => '2029-04-30', 'esm' => '2034-04-30'],
        '26.04' => ['standard' => '2031-04-30', 'esm' => '2036-04-30'],
    ],
];
