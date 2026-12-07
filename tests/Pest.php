<?php

declare( strict_types=1 );

uses()->afterEach(
	function () {
		unset( $GLOBALS['redirects_test'] );
	}
)->in( 'Unit' );
