<?php
require __DIR__ . '/check.php';
require dirname( __DIR__ ) . '/vendor/autoload.php';

use ArchiveForReddit\ViewState;

$state = ViewState::from_query( array( 'pg' => 'abc', 'view' => 'nonsense', 'source' => 'bogus', 'kind' => array( 'x' ) ) );
check( 'junk page is 1', 1 === $state->pg && 1 === ViewState::from_query( array( 'pg' => '-4' ) )->pg && 1 === ViewState::from_query( array( 'pg' => '0' ) )->pg );
check( 'junk view, source and kind fall back to the defaults', array() === $state->to_query(), $state->to_query() );
check( 'a real page number is kept', 7 === ViewState::from_query( array( 'pg' => '7' ) )->pg );

$filtered = ViewState::from_query( array( 'pg' => '4', 'q' => 'x' ) );
check( 'filter change resets page', 1 === $filtered->with( array( 'q' => 'y' ) )->pg && 1 === $filtered->with( array( 'view' => 'gallery' ) )->pg );

$s = ViewState::from_query( array( 'q' => 'x', 'sub' => 'cork' ) )->with( array( 'pg' => 3 ) );
check( 'page change keeps filters', 3 === $s->pg && 'x' === $s->q && 'cork' === $s->sub, $s );

$full = ViewState::from_query( array( 'view' => 'gallery', 'pg' => '3', 'q' => 'fog & rain', 'source' => 'saved', 'kind' => 'post', 'sub' => 'itookapicture' ) );
check( 'non-default state round-trips through the query', $full == ViewState::from_query( $full->to_query() ), $full->to_query() );
check( 'defaults omitted from query', array() === ViewState::from_query( array() )->to_query() && array( 'pg' => 2 ) === ViewState::from_query( array( 'pg' => '2', 'view' => 'list', 'q' => '' ) )->to_query() );
check( 'unknown keys ignored', array() === ViewState::from_query( array( 'evil' => '1', 'p' => '5', 'page_id' => '3' ) )->to_query() );
check( 'page size follows the view', 50 === ViewState::from_query( array() )->page_size() && 60 === ViewState::from_query( array( 'view' => 'gallery' ) )->page_size() );

finish();
