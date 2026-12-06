<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\SortDate;

check( 'api sort wins over posting date', '2026-01-02 03:04:05' === SortDate::from( '2026-01-02 03:04:05', 1764900300 ) );
check( 'earlier listing position sorts newer', SortDate::api_sort( '2026-12-06 10:00:00', 0 ) > SortDate::api_sort( '2026-12-06 10:00:00', 1 ) );
check( 'api_sort subtracts position seconds', '2026-12-06 09:58:20' === SortDate::api_sort( '2026-12-06 10:00:00', 100 ), SortDate::api_sort( '2026-12-06 10:00:00', 100 ) );
check( 'no api sort uses posting date', '2025-12-05 02:05:00' === SortDate::from( null, 1764900300 ), SortDate::from( null, 1764900300 ) );
check( 'bare link sorts last at BARE', '1971-01-01 00:00:00' === SortDate::from( null, null ) && SortDate::BARE === SortDate::from( null, null ) );

finish();
