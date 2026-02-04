<?php
// Template Name: Debug

if( ! is_user_logged_in() )
	exit;

if( isset($_GET['clean']) ){
	file_put_contents( WP_CONTENT_DIR . '/debug.log' , "");
}

echo "<pre>";
echo file_get_contents( WP_CONTENT_DIR . '/debug.log' );
echo "</pre>";